package pl.tomekf1846.Agent.Agent.Streaming;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.time.Duration;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Optional;

final class StreamProcess implements AutoCloseable {
    private static final Duration STOP_TIMEOUT = Duration.ofSeconds(5);

    private final MonitorDescriptor monitor;
    private final Path streamDirectory;
    private final Path logFile;
    private final int targetWidth;
    private final int targetHeight;
    private final int fps;
    private final String bitrate;
    private final int latencyMs;
    private final int segmentDurationMs;
    private final GraphicsAdapterDetector detector = new GraphicsAdapterDetector();

    private Process process;
    private List<String> command;

    StreamProcess(MonitorDescriptor monitor,
                  Path streamDirectory,
                  Path logFile,
                  int targetWidth,
                  int targetHeight,
                  int fps,
                  String bitrate,
                  int latencyMs,
                  int segmentDurationMs) {
        this.monitor = monitor;
        this.streamDirectory = streamDirectory;
        this.logFile = logFile;
        this.targetWidth = targetWidth;
        this.targetHeight = targetHeight;
        this.fps = fps;
        this.bitrate = bitrate;
        this.latencyMs = Math.max(0, latencyMs);
        this.segmentDurationMs = Math.max(1, segmentDurationMs);
    }

    synchronized void start() throws IOException {
        if (process != null && process.isAlive()) {
            return;
        }
        Files.createDirectories(streamDirectory);
        Files.createDirectories(logFile.getParent());
        command = buildCommand();
        ProcessBuilder builder = new ProcessBuilder(command);
        builder.directory(streamDirectory.toFile());
        builder.redirectErrorStream(true);
        builder.redirectOutput(ProcessBuilder.Redirect.appendTo(logFile.toFile()));
        process = builder.start();
        AgentLogger.log(LogCategory.INFO,
                String.format(Locale.ROOT,
                        "FFmpeg stream for monitor %d started with command: %s",
                        monitor.id(),
                        describeCommand()));
    }

    synchronized int waitFor() throws InterruptedException {
        Process proc = process;
        if (proc == null) {
            return 0;
        }
        return proc.waitFor();
    }

    synchronized void stop() {
        Process proc = process;
        if (proc == null) {
            return;
        }
        proc.destroy();
        try {
            if (!proc.waitFor(STOP_TIMEOUT.toMillis(), java.util.concurrent.TimeUnit.MILLISECONDS)) {
                proc.destroyForcibly();
            }
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
        process = null;
    }

    @Override
    public void close() {
        stop();
    }

    private List<String> buildCommand() throws IOException {
        StreamingBackend backend = detector.detect();
        String ffmpeg = resolveExecutable(backend);
        int captureWidth = Math.max(16, monitor.width());
        int captureHeight = Math.max(16, monitor.height());

        double segmentSeconds = Math.max(0.05d, segmentDurationMs / 1000.0d);
        int gop = segmentDurationMs < 1000 ? fps : Math.max(2, fps * 2);

        List<String> args = new ArrayList<>();
        args.add(ffmpeg);
        args.add("-hide_banner");
        args.add("-loglevel");
        args.add("error");
        args.add("-stats_period");
        args.add("1");
        args.add("-thread_queue_size");
        args.add("1024");
        args.add("-re");
        args.add("-fflags");
        args.add("+genpts+nobuffer");

        addHardwareAccelerationArgs(args, backend);

        args.add("-f");
        args.add("gdigrab");
        args.add("-probesize");
        args.add("50M");
        args.add("-analyzeduration");
        args.add("100M");
        args.add("-draw_mouse");
        args.add("1");
        args.add("-framerate");
        args.add(Integer.toString(fps));
        args.add("-offset_x");
        args.add(Integer.toString(Math.max(0, monitor.offsetX())));
        args.add("-offset_y");
        args.add(Integer.toString(Math.max(0, monitor.offsetY())));
        args.add("-video_size");
        args.add(captureWidth + "x" + captureHeight);
        args.add("-i");
        args.add("desktop");

        args.add("-avoid_negative_ts");
        args.add("make_zero");

        args.add("-vf");
        args.add(String.format(Locale.ROOT,
                "setpts=N/(%1$d*TB),fps=%1$d,scale=%2$d:%3$d:flags=bicubic,setsar=1",
                fps,
                targetWidth,
                targetHeight));

        addEncoderArgs(args, backend);

        args.add("-b:v");
        args.add(bitrate);
        args.add("-maxrate");
        args.add(bitrate);
        args.add("-bufsize");
        args.add("12M");
        args.add("-g");
        args.add(Integer.toString(Math.max(2, gop)));
        args.add("-keyint_min");
        args.add(Integer.toString(Math.max(1, gop)));
        args.add("-sc_threshold");
        args.add("0");
        args.add("-force_key_frames");
        args.add(String.format(Locale.ROOT, "expr:gte(t,n_forced*%.3f)", segmentSeconds));

        args.add("-f");
        args.add("hls");
        args.add("-hls_time");
        args.add(String.format(Locale.ROOT, "%.3f", segmentSeconds));
        args.add("-hls_list_size");
        args.add("0");
        args.add("-start_number");
        args.add("1");
        args.add("-hls_flags");
        args.add("append_list+delete_segments+independent_segments+omit_endlist+program_date_time+split_by_time");
        args.add("-hls_segment_type");
        args.add("fmp4");
        args.add("-hls_fmp4_init_filename");
        args.add("init.m4s");
        args.add("-hls_segment_filename");
        args.add(streamDirectory.resolve("segment-%05d.m4s").toString());
        args.add(streamDirectory.resolve("playlist.m3u8").toString());
        return args;
    }

    private void addHardwareAccelerationArgs(List<String> args, StreamingBackend backend) {
        switch (backend) {
            case NVIDIA -> {
                args.add("-hwaccel");
                args.add("cuda");
            }
            case INTEL, AMD -> {
                args.add("-hwaccel");
                args.add("d3d11va");
            }
            case CPU_FALLBACK -> {
                // No hardware acceleration flags.
            }
        }
    }

    private void addEncoderArgs(List<String> args, StreamingBackend backend) {
        switch (backend) {
            case NVIDIA -> {
                args.add("-c:v");
                args.add("h264_nvenc");
                args.add("-preset");
                args.add("p4");
                args.add("-tune");
                args.add("ll");
                args.add("-bf");
                args.add("0");
            }
            case INTEL -> {
                args.add("-c:v");
                args.add("h264_qsv");
                args.add("-preset");
                args.add("veryfast");
                args.add("-bf");
                args.add("0");
            }
            case AMD -> {
                args.add("-c:v");
                args.add("h264_amf");
                args.add("-quality");
                args.add("balanced");
                args.add("-bf");
                args.add("0");
            }
            case CPU_FALLBACK -> {
                args.add("-c:v");
                args.add("libx264");
                args.add("-preset");
                args.add("veryfast");
                args.add("-tune");
                args.add("zerolatency");
                args.add("-bf");
                args.add("0");
            }
        }
    }

    private String resolveExecutable(StreamingBackend backend) throws IOException {
        String explicit = System.getenv("REMOTEACCESOR_FFMPEG_PATH");
        if (explicit != null && !explicit.isBlank()) {
            return explicit;
        }
        Optional<Path> bundled = FfmpegExecutableResolver.resolveExecutable(backend);
        return bundled.map(Path::toString).orElse("ffmpeg");
    }

    private String describeCommand() {
        if (command == null || command.isEmpty()) {
            return "";
        }
        StringBuilder builder = new StringBuilder();
        for (String part : command) {
            if (!builder.isEmpty()) {
                builder.append(' ');
            }
            if (part.indexOf(' ') >= 0) {
                builder.append('"').append(part.replace("\"", "\\\"")).append('"');
            } else {
                builder.append(part);
            }
        }
        return builder.toString();
    }
}

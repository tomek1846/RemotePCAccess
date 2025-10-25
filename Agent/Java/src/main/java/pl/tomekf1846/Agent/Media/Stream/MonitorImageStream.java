package pl.tomekf1846.Agent.Media.Stream;

import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Streaming.FfmpegExecutableResolver;
import pl.tomekf1846.Agent.Streaming.GraphicsAdapterDetector;
import pl.tomekf1846.Agent.Streaming.StreamingBackend;

import java.awt.Rectangle;
import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.nio.file.FileVisitResult;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.SimpleFileVisitor;
import java.nio.file.StandardWatchEventKinds;
import java.nio.file.WatchEvent;
import java.nio.file.WatchKey;
import java.nio.file.WatchService;
import java.nio.file.attribute.BasicFileAttributes;
import java.time.Duration;
import java.time.Instant;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Objects;
import java.util.Optional;
import java.util.Set;
import java.util.concurrent.CopyOnWriteArraySet;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicReference;
import java.util.function.Supplier;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

final class MonitorImageStream implements AutoCloseable {

    private static final Pattern SEGMENT_PATTERN = Pattern.compile("segment-([0-9]+)\\.m4s");
    private static final String INIT_SEGMENT_NAME = "init.m4s";

    private final ScreenStreamerConfig config;
    private final HttpClient httpClient;
    private final String endpointBase;
    private final String applicationId;
    private final String token;
    private final Supplier<Boolean> runningSupplier;
    private final AtomicReference<MonitorInfo> infoRef = new AtomicReference<>();
    private final AtomicBoolean running = new AtomicBoolean(false);
    private final GraphicsAdapterDetector detector = new GraphicsAdapterDetector();

    private final Set<String> processedSegments = new CopyOnWriteArraySet<>();

    private volatile Thread workerThread;
    private volatile Thread watcherThread;
    private volatile Thread logThread;
    private volatile Process ffmpegProcess;
    private volatile Path workingDirectory;
    private volatile long lastSuccessfulUpload;

    MonitorImageStream(ScreenStreamerConfig config,
                       HttpClient httpClient,
                       String endpointBase,
                       String applicationId,
                       String token,
                       MonitorInfo info,
                       Supplier<Boolean> runningSupplier) {
        this.config = Objects.requireNonNull(config, "config");
        this.httpClient = Objects.requireNonNull(httpClient, "httpClient");
        this.endpointBase = Objects.requireNonNull(endpointBase, "endpointBase");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
        this.runningSupplier = Objects.requireNonNull(runningSupplier, "runningSupplier");
        this.infoRef.set(Objects.requireNonNull(info, "info"));
    }

    void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }
        lastSuccessfulUpload = System.currentTimeMillis();
        workerThread = new Thread(this::runLoop, "monitor-stream-worker-" + infoRef.get().id());
        workerThread.setDaemon(true);
        workerThread.start();
    }

    void update(MonitorInfo info) {
        if (info != null) {
            infoRef.set(info);
        }
    }

    boolean isHealthy() {
        long now = System.currentTimeMillis();
        long threshold = config.segmentDuration().toMillis() * 6L;
        threshold = Math.max(threshold, 2_000L);
        return running.get() && (now - lastSuccessfulUpload) < threshold;
    }

    @Override
    public void close() {
        if (!running.compareAndSet(true, false)) {
            running.set(false);
        }
        Thread thread = workerThread;
        if (thread != null) {
            thread.interrupt();
            try {
                thread.join(1500L);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
            }
        }
        workerThread = null;
        shutdownProcess();
        stopThread(watcherThread);
        watcherThread = null;
        stopThread(logThread);
        logThread = null;
        cleanupWorkingDirectory();
    }

    private void runLoop() {
        while (running.get() && Boolean.TRUE.equals(runningSupplier.get())) {
            try {
                MonitorInfo info = infoRef.get();
                prepareWorkingDirectory(info);
                startFfmpegProcess(info);
                startWatcherThread();
                waitForProcess();
            } catch (InterruptedException interrupted) {
                Thread.currentThread().interrupt();
                break;
            } catch (Exception error) {
                AgentLogger.log(LogCategory.ERROR,
                        String.format(Locale.ROOT,
                                "FFmpeg stream for monitor %s failed: %s",
                                infoRef.get().id(),
                                error.getMessage()),
                        error);
            } finally {
                shutdownProcess();
                stopThread(watcherThread);
                watcherThread = null;
                stopThread(logThread);
                logThread = null;
                cleanupWorkingDirectory();
                processedSegments.clear();
            }

            if (running.get()) {
                sleep(config.uploadRetryDelay());
            }
        }
    }

    private void startWatcherThread() {
        if (workingDirectory == null) {
            return;
        }
        watcherThread = new Thread(() -> watchSegments(workingDirectory),
                "monitor-stream-watch-" + infoRef.get().id());
        watcherThread.setDaemon(true);
        watcherThread.start();
    }

    private void waitForProcess() throws InterruptedException {
        Process process = ffmpegProcess;
        if (process == null) {
            return;
        }
        int exitCode = process.waitFor();
        AgentLogger.log(LogCategory.WARNING,
                String.format(Locale.ROOT,
                        "FFmpeg process for monitor %s exited with code %d",
                        infoRef.get().id(),
                        exitCode));
    }

    private void startFfmpegProcess(MonitorInfo info) throws IOException {
        List<String> command = buildCommand(info);
        ProcessBuilder builder = new ProcessBuilder(command);
        builder.directory(workingDirectory.toFile());
        builder.redirectErrorStream(false);
        AgentLogger.log(LogCategory.INFO,
                String.format(Locale.ROOT,
                        "Starting FFmpeg stream for monitor %s (%dx%d@%dfps)",
                        info.id(),
                        info.width(),
                        info.height(),
                        config.targetFps()));
        AgentLogger.log(LogCategory.INFO,
                String.format(Locale.ROOT,
                        "FFmpeg command for monitor %s: %s",
                        info.id(),
                        formatCommand(command)));
        Process process = builder.start();
        ffmpegProcess = process;
        logThread = startLogThread(process.getErrorStream());
    }

    private Thread startLogThread(InputStream errorStream) {
        Thread thread = new Thread(() -> pumpLogs(errorStream),
                "monitor-stream-ffmpeg-log-" + infoRef.get().id());
        thread.setDaemon(true);
        thread.start();
        return thread;
    }

    private void pumpLogs(InputStream stream) {
        try (BufferedReader reader = new BufferedReader(new InputStreamReader(stream, StandardCharsets.UTF_8))) {
            String line;
            while ((line = reader.readLine()) != null && running.get()) {
                AgentLogger.log(LogCategory.INFO,
                        String.format(Locale.ROOT, "[ffmpeg:%s] %s", infoRef.get().id(), line));
            }
        } catch (IOException ignored) {
        }
    }

    private void shutdownProcess() {
        Process process = ffmpegProcess;
        if (process != null) {
            process.destroy();
            try {
                if (!process.waitFor(2, TimeUnit.SECONDS)) {
                    process.destroyForcibly();
                }
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
            }
        }
        ffmpegProcess = null;
    }

    private void watchSegments(Path directory) {
        try (WatchService watchService = directory.getFileSystem().newWatchService()) {
            directory.register(watchService, StandardWatchEventKinds.ENTRY_CREATE, StandardWatchEventKinds.ENTRY_MODIFY);
            processExistingFiles(directory);
            while (running.get() && Boolean.TRUE.equals(runningSupplier.get())) {
                WatchKey key = watchService.poll(500, TimeUnit.MILLISECONDS);
                if (key == null) {
                    continue;
                }
                for (WatchEvent<?> event : key.pollEvents()) {
                    if (event.kind() == StandardWatchEventKinds.OVERFLOW) {
                        continue;
                    }
                    Path relative = (Path) event.context();
                    if (relative == null) {
                        continue;
                    }
                    Path candidate = directory.resolve(relative);
                    handleSegment(candidate);
                }
                key.reset();
            }
        } catch (InterruptedException interrupted) {
            Thread.currentThread().interrupt();
        } catch (IOException e) {
            AgentLogger.log(LogCategory.ERROR,
                    String.format(Locale.ROOT,
                            "Segment watcher for monitor %s failed: %s",
                            infoRef.get().id(), e.getMessage()),
                    e);
        }
    }

    private void processExistingFiles(Path directory) throws IOException {
        try (var stream = Files.list(directory)) {
            stream.filter(Files::isRegularFile)
                    .forEach(this::handleSegment);
        }
    }

    private void handleSegment(Path file) {
        if (file == null || !Files.isRegularFile(file)) {
            return;
        }
        String name = file.getFileName().toString();
        if (processedSegments.contains(name)) {
            return;
        }
        if (name.equalsIgnoreCase("manifest.mpd")) {
            return;
        }
        boolean init = INIT_SEGMENT_NAME.equals(name);
        Matcher matcher = SEGMENT_PATTERN.matcher(name);
        int sequence;
        if (init) {
            sequence = 0;
        } else if (matcher.matches()) {
            sequence = Integer.parseInt(matcher.group(1));
        } else {
            return;
        }

        if (!awaitStableFile(file)) {
            return;
        }

        try {
            byte[] data = Files.readAllBytes(file);
            uploadSegment(file, sequence, init, data);
            processedSegments.add(name);
            Files.deleteIfExists(file);
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Failed to process segment %s for monitor %s: %s",
                            name,
                            infoRef.get().id(),
                            e.getMessage()),
                    e);
        }
    }

    private boolean awaitStableFile(Path file) {
        long previousSize = -1L;
        for (int attempt = 0; attempt < 20; attempt++) {
            try {
                long size = Files.size(file);
                if (size > 0 && size == previousSize) {
                    return true;
                }
                previousSize = size;
            } catch (IOException ignored) {
            }
            try {
                Thread.sleep(25L);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                return false;
            }
        }
        return false;
    }

    private void uploadSegment(Path file, int sequence, boolean init, byte[] data) {
        MonitorInfo info = infoRef.get();
        try {
            URI uri = buildUploadUri(info, sequence, init);
            HttpRequest request = HttpRequest.newBuilder(uri)
                    .timeout(config.requestTimeout())
                    .header("Content-Type", "video/mp4")
                    .POST(HttpRequest.BodyPublishers.ofByteArray(data))
                    .build();
            HttpResponse<Void> response = httpClient.send(request, HttpResponse.BodyHandlers.discarding());
            if (response.statusCode() >= 200 && response.statusCode() < 300) {
                lastSuccessfulUpload = System.currentTimeMillis();
            } else {
                AgentLogger.log(LogCategory.WARNING,
                        String.format(Locale.ROOT,
                                "Segment upload for monitor %s failed with HTTP %d",
                                info.id(),
                                response.statusCode()));
            }
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        } catch (Exception error) {
            AgentLogger.log(LogCategory.ERROR,
                    String.format(Locale.ROOT,
                            "Segment upload failed for monitor %s: %s",
                            info.id(),
                            error.getMessage()),
                    error);
        }
    }

    private URI buildUploadUri(MonitorInfo info, int sequence, boolean init) {
        StringBuilder builder = new StringBuilder(endpointBase);
        if (!endpointBase.contains("?")) {
            builder.append('?');
        } else {
            builder.append('&');
        }
        append(builder, "action", "push_segment");
        append(builder, "application_id", applicationId);
        append(builder, "token", token);
        append(builder, "monitor", info.id());
        append(builder, "sequence", Integer.toString(sequence));
        append(builder, "init", init ? "1" : "0");
        append(builder, "fps", Integer.toString(config.targetFps()));
        append(builder, "width", Integer.toString(config.targetWidth()));
        append(builder, "height", Integer.toString(config.targetHeight()));
        append(builder, "bitrate", config.videoBitrate());
        append(builder, "codec", "h264");
        append(builder, "segment_duration", Long.toString(config.segmentDuration().toMillis()));
        append(builder, "timestamp", Long.toString(Instant.now().toEpochMilli()));
        return URI.create(builder.toString());
    }

    private void append(StringBuilder builder, String key, String value) {
        if (value == null) {
            return;
        }
        if (builder.charAt(builder.length() - 1) != '?' && builder.charAt(builder.length() - 1) != '&') {
            builder.append('&');
        }
        builder.append(URLEncoder.encode(key, StandardCharsets.UTF_8));
        builder.append('=');
        builder.append(URLEncoder.encode(value, StandardCharsets.UTF_8));
    }

    private void prepareWorkingDirectory(MonitorInfo info) throws IOException {
        Path base = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveBaseDir(), "StreamSegments");
        workingDirectory = AgentDirectories.ensureSubDirectory(base, "monitor-" + info.id());
        cleanupDirectory(workingDirectory);
    }

    private void cleanupWorkingDirectory() {
        Path directory = workingDirectory;
        if (directory == null) {
            return;
        }
        try {
            cleanupDirectory(directory);
        } catch (IOException ignored) {
        }
    }

    private void cleanupDirectory(Path directory) throws IOException {
        if (directory == null || !Files.isDirectory(directory)) {
            return;
        }
        Files.walkFileTree(directory, new SimpleFileVisitor<>() {
            @Override
            public FileVisitResult visitFile(Path file, BasicFileAttributes attrs) throws IOException {
                Files.deleteIfExists(file);
                return FileVisitResult.CONTINUE;
            }
        });
    }

    private List<String> buildCommand(MonitorInfo info) {
        StreamingBackend backend = detector.detect();
        String os = System.getProperty("os.name", "").toLowerCase(Locale.ROOT);

        List<String> command = new ArrayList<>();
        command.add(resolveFfmpegExecutable());
        command.add("-hide_banner");
        command.add("-loglevel");
        command.add("warning");
        command.add("-stats_period");
        command.add("1");
        command.add("-thread_queue_size");
        command.add("8192");

        determineHardwareAcceleration(backend, os).ifPresent(hw -> {
            command.add("-hwaccel");
            command.add(hw);
        });

        Rectangle bounds = info.bounds();
        int captureWidth = Math.max(16, bounds.width);
        int captureHeight = Math.max(16, bounds.height);

        if (os.contains("win")) {
            command.add("-f");
            command.add("gdigrab");
            command.add("-offset_x");
            command.add(Integer.toString(Math.max(0, bounds.x)));
            command.add("-offset_y");
            command.add(Integer.toString(Math.max(0, bounds.y)));
            command.add("-video_size");
            command.add(captureWidth + "x" + captureHeight);
            command.add("-framerate");
            command.add(Integer.toString(config.targetFps()));
            command.add("-draw_mouse");
            command.add("1");
            command.add("-i");
            command.add("desktop");
        } else if (os.contains("mac")) {
            command.add("-f");
            command.add("avfoundation");
            command.add("-framerate");
            command.add(Integer.toString(config.targetFps()));
            command.add("-video_size");
            command.add(captureWidth + "x" + captureHeight);
            command.add("-i");
            command.add("1");
        } else {
            command.add("-f");
            command.add("x11grab");
            command.add("-framerate");
            command.add(Integer.toString(config.targetFps()));
            command.add("-video_size");
            command.add(captureWidth + "x" + captureHeight);
            command.add("-i");
            String display = Optional.ofNullable(System.getenv("DISPLAY"))
                    .filter(s -> !s.isBlank())
                    .orElse(":0.0");
            command.add(display + "+" + Math.max(0, bounds.x) + "," + Math.max(0, bounds.y));
        }

        command.add("-pix_fmt");
        command.add("yuv420p");
        command.add("-vf");
        command.add(buildScaleFilter());
        command.addAll(buildEncoderArgs(backend, os));

        command.add("-b:v");
        command.add(config.videoBitrate());
        command.add("-maxrate");
        command.add(config.videoBitrate());
        command.add("-bufsize");
        command.add(deriveBufferSize(config.videoBitrate()));

        int fps = Math.max(1, config.targetFps());
        command.add("-g");
        command.add(Integer.toString(fps * 2));
        command.add("-keyint_min");
        command.add(Integer.toString(fps));
        command.add("-force_key_frames");
        command.add(String.format(Locale.ROOT, "expr:gte(t,n_forced*%.3f)", config.segmentDuration().toMillis() / 1000.0));

        command.add("-f");
        command.add("dash");
        command.add("-streaming");
        command.add("1");
        command.add("-use_template");
        command.add("1");
        command.add("-use_timeline");
        command.add("0");
        command.add("-window_size");
        command.add("8");
        command.add("-extra_window_size");
        command.add("4");
        command.add("-remove_at_exit");
        command.add("0");
        command.add("-write_prft");
        command.add("0");
        command.add("-min_seg_duration");
        long minSegmentMicros = Math.max(1L, config.segmentDuration().toNanos() / 1_000L);
        command.add(Long.toString(minSegmentMicros));
        command.add("-seg_duration");
        command.add(String.format(Locale.ROOT, "%.3f", config.segmentDuration().toMillis() / 1000.0));
        command.add("-frag_type");
        command.add("duration");
        command.add("-init_seg_name");
        command.add(INIT_SEGMENT_NAME);
        command.add("-media_seg_name");
        command.add("segment-%05d.m4s");
        command.add("manifest.mpd");
        return command;
    }

    private String buildScaleFilter() {
        return String.format(Locale.ROOT,
                "scale=%d:%d:flags=bicubic,setsar=1",
                config.targetWidth(),
                config.targetHeight());
    }

    private List<String> buildEncoderArgs(StreamingBackend backend, String osName) {
        List<String> args = new ArrayList<>();
        switch (backend) {
            case NVIDIA -> {
                args.add("-c:v");
                args.add("h264_nvenc");
                args.add("-preset");
                args.add("p1");
                args.add("-tune");
                args.add("ll");
                args.add("-rc-lookahead");
                args.add("0");
                args.add("-bf");
                args.add("0");
            }
            case INTEL -> {
                if (osName.contains("win")) {
                    args.add("-c:v");
                    args.add("h264_qsv");
                    args.add("-preset");
                    args.add("veryfast");
                    args.add("-tune");
                    args.add("lowlatency");
                    args.add("-bf");
                    args.add("0");
                } else if (osName.contains("mac")) {
                    args.addAll(buildCpuFallbackEncoderArgs());
                } else {
                    args.add("-c:v");
                    args.add("h264_vaapi");
                    args.add("-profile:v");
                    args.add("main");
                    args.add("-bf");
                    args.add("0");
                }
            }
            case AMD -> {
                if (osName.contains("win")) {
                    args.add("-c:v");
                    args.add("h264_amf");
                    args.add("-usage");
                    args.add("ultralowlatency");
                    args.add("-rc");
                    args.add("cbr");
                    args.add("-bf");
                    args.add("0");
                } else if (osName.contains("mac")) {
                    args.addAll(buildCpuFallbackEncoderArgs());
                } else {
                    args.add("-c:v");
                    args.add("h264_vaapi");
                    args.add("-profile:v");
                    args.add("main");
                    args.add("-bf");
                    args.add("0");
                }
            }
            default -> {
                args.addAll(buildCpuFallbackEncoderArgs());
            }
        }
        return args;
    }

    private List<String> buildCpuFallbackEncoderArgs() {
        List<String> args = new ArrayList<>();
        args.add("-c:v");
        args.add("libx264");
        args.add("-preset");
        args.add("ultrafast");
        args.add("-tune");
        args.add("zerolatency");
        args.add("-x264opts");
        args.add("keyint=60:min-keyint=30:scenecut=0");
        args.add("-bf");
        args.add("0");
        return args;
    }

    private Optional<String> determineHardwareAcceleration(StreamingBackend backend, String osName) {
        return switch (backend) {
            case NVIDIA -> Optional.of("cuda");
            case INTEL -> {
                if (osName.contains("win")) {
                    yield Optional.of("qsv");
                }
                if (osName.contains("mac")) {
                    yield Optional.empty();
                }
                yield Optional.of("vaapi");
            }
            case AMD -> {
                if (osName.contains("win")) {
                    yield Optional.of("dxva2");
                }
                if (osName.contains("mac")) {
                    yield Optional.empty();
                }
                yield Optional.of("vaapi");
            }
            default -> Optional.empty();
        };
    }

    private String formatCommand(List<String> command) {
        StringBuilder builder = new StringBuilder();
        for (String arg : command) {
            if (builder.length() > 0) {
                builder.append(' ');
            }
            if (arg == null) {
                continue;
            }
            boolean needsQuoting = arg.contains(" ") || arg.contains("\t") || arg.contains("\"");
            if (needsQuoting) {
                builder.append('"');
                for (int i = 0; i < arg.length(); i++) {
                    char ch = arg.charAt(i);
                    if (ch == '"') {
                        builder.append('\\');
                    }
                    builder.append(ch);
                }
                builder.append('"');
            } else {
                builder.append(arg);
            }
        }
        return builder.toString();
    }

    private String deriveBufferSize(String bitrate) {
        long bitsPerSecond = parseBitrate(bitrate);
        if (bitsPerSecond <= 0) {
            return bitrate;
        }
        long buffer = bitsPerSecond * 2;
        if (buffer % 1_000_000 == 0) {
            return (buffer / 1_000_000) + "M";
        }
        if (buffer % 1_000 == 0) {
            return (buffer / 1_000) + "k";
        }
        return Long.toString(buffer);
    }

    private long parseBitrate(String bitrate) {
        if (bitrate == null || bitrate.isBlank()) {
            return -1L;
        }
        String normalized = bitrate.trim().toUpperCase(Locale.ROOT);
        long multiplier = 1L;
        if (normalized.endsWith("K")) {
            multiplier = 1_000L;
            normalized = normalized.substring(0, normalized.length() - 1);
        } else if (normalized.endsWith("M")) {
            multiplier = 1_000_000L;
            normalized = normalized.substring(0, normalized.length() - 1);
        } else if (normalized.endsWith("G")) {
            multiplier = 1_000_000_000L;
            normalized = normalized.substring(0, normalized.length() - 1);
        }
        try {
            double value = Double.parseDouble(normalized);
            return (long) Math.max(0, Math.round(value * multiplier));
        } catch (NumberFormatException ignored) {
            return -1L;
        }
    }

    private String resolveFfmpegExecutable() {
        String configured = System.getenv("REMOTEACCESOR_FFMPEG_PATH");
        if (configured != null && !configured.isBlank()) {
            return configured;
        }
        StreamingBackend backend = detector.detect();
        try {
            Optional<Path> embedded = FfmpegExecutableResolver.resolveExecutable(backend);
            if (embedded.isPresent()) {
                return embedded.get().toAbsolutePath().toString();
            }
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Unable to deploy bundled FFmpeg executable for monitor %s: %s",
                            infoRef.get().id(),
                            e.getMessage()),
                    e);
        }
        return "ffmpeg";
    }

    private void sleep(Duration duration) {
        try {
            Thread.sleep(duration.toMillis());
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }

    private void stopThread(Thread thread) {
        if (thread == null) {
            return;
        }
        thread.interrupt();
        try {
            thread.join(1000L);
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }
}

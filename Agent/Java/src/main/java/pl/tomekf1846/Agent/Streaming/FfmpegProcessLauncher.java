package pl.tomekf1846.Agent.Streaming;

import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.awt.Rectangle;
import java.io.IOException;
import java.io.InputStream;
import java.net.JarURLConnection;
import java.net.URI;
import java.net.URISyntaxException;
import java.net.URL;
import java.nio.file.Files;
import java.nio.file.FileSystem;
import java.nio.file.FileSystemAlreadyExistsException;
import java.nio.file.FileSystemNotFoundException;
import java.nio.file.FileSystems;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.util.ArrayList;
import java.util.EnumMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Optional;
import java.util.stream.Stream;

/**
 * Responsible for deploying the correct FFmpeg executable and creating the streaming process.
 */
public final class FfmpegProcessLauncher {

    private static final Map<StreamingBackend, String> EXECUTABLE_MAPPING = new EnumMap<>(StreamingBackend.class);

    static {
        EXECUTABLE_MAPPING.put(StreamingBackend.NVIDIA, "ffmpeg.exe");
        EXECUTABLE_MAPPING.put(StreamingBackend.INTEL, "ffmpeg.exe");
        EXECUTABLE_MAPPING.put(StreamingBackend.AMD, "ffmpeg.exe");
        EXECUTABLE_MAPPING.put(StreamingBackend.CPU_FALLBACK, "ffmpeg.exe");
    }

    private final Path binariesDirectory;

    public FfmpegProcessLauncher() {
        try {
            this.binariesDirectory = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveBaseDir(), "Bin");
        } catch (IOException e) {
            throw new IllegalStateException("Unable to prepare FFmpeg binary directory", e);
        }
    }

    /**
     * Launches the FFmpeg process tailored for the detected backend.
     *
     * @param backend  detected backend profile.
     * @param config   stream configuration.
     * @param region   screen region to capture.
     * @param fps      effective frames per second.
     * @return running process instance.
     * @throws IOException if FFmpeg cannot be launched.
     */
    public Process launch(StreamingBackend backend, StreamConfiguration config, Rectangle region, int fps)
            throws IOException {
        Objects.requireNonNull(backend, "backend");
        Objects.requireNonNull(config, "config");
        Objects.requireNonNull(region, "region");
        Path executable = deployExecutable(backend);
        List<String> command = buildCommand(executable, backend, config, region, fps);
        ProcessBuilder builder = new ProcessBuilder(command);
        builder.directory(binariesDirectory.toFile());
        builder.redirectErrorStream(false);
        AgentLogger.log(LogCategory.INFO,
                "Starting FFmpeg with profile " + backend + " targeting " + config.udpTarget());
        return builder.start();
    }

    Path deployExecutable(StreamingBackend backend) throws IOException {
        String resourceName = EXECUTABLE_MAPPING.get(backend);
        if (resourceName == null) {
            throw new IOException("No FFmpeg binary mapping for backend " + backend);
        }
        Path target = binariesDirectory.resolve(resourceName);
        if (Files.isRegularFile(target)) {
            return target;
        }
        Files.createDirectories(binariesDirectory);
        try (InputStream in = openExecutableStream(resourceName)) {
            if (in == null) {
                throw new IOException("Missing embedded FFmpeg executable: " + resourceName);
            }
            Files.copy(in, target, StandardCopyOption.REPLACE_EXISTING);
        }
        target.toFile().setExecutable(true, false);
        return target;
    }

    List<String> buildCommand(Path executable,
                              StreamingBackend backend,
                              StreamConfiguration config,
                              Rectangle region,
                              int fps) {
        List<String> command = new ArrayList<>();
        command.add(executable.toAbsolutePath().toString());
        command.add("-hide_banner");
        command.add("-loglevel");
        command.add("info");
        command.add("-stats_period");
        command.add("1");
        command.add("-y");

        command.addAll(buildCaptureArgs(region, fps));
        command.addAll(buildLowLatencyArgs());

        switch (backend) {
            case INTEL -> command.addAll(buildIntelEncoderArgs());
            case NVIDIA -> command.addAll(buildNvidiaEncoderArgs());
            case AMD -> command.addAll(buildAmdEncoderArgs());
            case CPU_FALLBACK -> command.addAll(buildSoftwareEncoderArgs());
            default -> throw new IllegalStateException("Unsupported backend " + backend);
        }

        command.add("-b:v");
        command.add(config.videoBitrate());

        String maxRate = config.videoBitrate();
        String bufferSize = deriveBufferSize(maxRate);
        if (bufferSize != null) {
            command.add("-maxrate");
            command.add(maxRate);
            command.add("-minrate");
            command.add(maxRate);
            command.add("-bufsize");
            command.add(bufferSize);
        }

        int keyframeInterval = Math.max(2, fps * 2);
        command.add("-g");
        command.add(Integer.toString(keyframeInterval));
        command.add("-keyint_min");
        command.add(Integer.toString(Math.max(1, fps)));

        command.add("-pix_fmt");
        command.add("yuv420p");

        command.add("-f");
        command.add("mpegts");
        command.add("-flush_packets");
        command.add("1");
        command.add("-max_delay");
        command.add("0");
        command.add(config.udpTarget());
        return command;
    }

    private List<String> buildCaptureArgs(Rectangle region, int fps) {
        List<String> args = new ArrayList<>();
        CaptureProfile profile = CaptureProfile.detect();
        args.add("-thread_queue_size");
        args.add("8192");
        args.add("-framerate");
        args.add(Integer.toString(Math.max(1, fps)));
        args.add("-probesize");
        args.add("32");
        args.add("-analyzeduration");
        args.add("0");

        switch (profile) {
            case WINDOWS_DDA -> {
                args.add("-f");
                args.add("ddagrab");
                args.add("-offset_x");
                args.add(Integer.toString(Math.max(0, region.x)));
                args.add("-offset_y");
                args.add(Integer.toString(Math.max(0, region.y)));
                args.add("-video_size");
                args.add(Math.max(1, region.width) + "x" + Math.max(1, region.height));
                args.add("-draw_mouse");
                args.add("1");
                args.add("-i");
                args.add("desktop");
            }
            case WINDOWS_GDI -> {
                args.add("-f");
                args.add("gdigrab");
                args.add("-offset_x");
                args.add(Integer.toString(Math.max(0, region.x)));
                args.add("-offset_y");
                args.add(Integer.toString(Math.max(0, region.y)));
                args.add("-video_size");
                args.add(Math.max(1, region.width) + "x" + Math.max(1, region.height));
                args.add("-draw_mouse");
                args.add("1");
                args.add("-i");
                args.add("desktop");
            }
            case LINUX_X11 -> {
                args.add("-f");
                args.add("x11grab");
                args.add("-video_size");
                args.add(Math.max(1, region.width) + "x" + Math.max(1, region.height));
                args.add("-i");
                String display = Optional.ofNullable(System.getenv("DISPLAY")).filter(s -> !s.isBlank()).orElse(":0.0");
                args.add(display + "+" + Math.max(0, region.x) + "+" + Math.max(0, region.y));
            }
            case MACOS_AVF -> {
                args.add("-f");
                args.add("avfoundation");
                args.add("-video_size");
                args.add(Math.max(1, region.width) + "x" + Math.max(1, region.height));
                args.add("-i");
                args.add("1");
            }
        }
        return args;
    }

    private List<String> buildLowLatencyArgs() {
        List<String> args = new ArrayList<>();
        args.add("-use_wallclock_as_timestamps");
        args.add("1");
        args.add("-fflags");
        args.add("+genpts+nobuffer");
        args.add("-flags");
        args.add("low_delay");
        args.add("-avioflags");
        args.add("direct");
        args.add("-vsync");
        args.add("0");
        return args;
    }

    private List<String> buildIntelEncoderArgs() {
        List<String> args = new ArrayList<>();
        args.add("-hwaccel");
        args.add("qsv");
        args.add("-c:v");
        args.add("h264_qsv");
        args.add("-preset");
        args.add("veryfast");
        args.add("-look_ahead");
        args.add("0");
        args.add("-tune");
        args.add("lowlatency");
        args.add("-bf");
        args.add("0");
        return args;
    }

    private List<String> buildNvidiaEncoderArgs() {
        List<String> args = new ArrayList<>();
        args.add("-hwaccel");
        args.add("d3d11va");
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
        args.add("-no-scenecut");
        args.add("1");
        return args;
    }

    private List<String> buildAmdEncoderArgs() {
        List<String> args = new ArrayList<>();
        args.add("-c:v");
        args.add("h264_amf");
        args.add("-usage");
        args.add("ultralowlatency");
        args.add("-rc");
        args.add("cbr");
        args.add("-bf");
        args.add("0");
        return args;
    }

    private List<String> buildSoftwareEncoderArgs() {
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

    private String deriveBufferSize(String bitrate) {
        long bitsPerSecond = parseBitrate(bitrate);
        if (bitsPerSecond <= 0) {
            return null;
        }
        long buffer = bitsPerSecond * 2; // 2s buffer keeps latency low but stable.
        return formatBitrate(buffer);
    }

    private long parseBitrate(String bitrate) {
        if (bitrate == null || bitrate.isBlank()) {
            return -1;
        }
        String normalized = bitrate.trim().toUpperCase(Locale.ROOT);
        try {
            long multiplier = 1;
            if (normalized.endsWith("K")) {
                multiplier = 1_000;
                normalized = normalized.substring(0, normalized.length() - 1);
            } else if (normalized.endsWith("M")) {
                multiplier = 1_000_000;
                normalized = normalized.substring(0, normalized.length() - 1);
            } else if (normalized.endsWith("G")) {
                multiplier = 1_000_000_000L;
                normalized = normalized.substring(0, normalized.length() - 1);
            }
            double value = Double.parseDouble(normalized);
            return (long) Math.max(0, Math.round(value * multiplier));
        } catch (NumberFormatException ex) {
            AgentLogger.log(LogCategory.WARNING,
                    "Unable to parse bitrate '" + bitrate + "' – skipping buffer configuration");
            return -1;
        }
    }

    private String formatBitrate(long bitsPerSecond) {
        if (bitsPerSecond <= 0) {
            return null;
        }
        if (bitsPerSecond % 1_000_000_000L == 0) {
            return (bitsPerSecond / 1_000_000_000L) + "G";
        }
        if (bitsPerSecond % 1_000_000 == 0) {
            return (bitsPerSecond / 1_000_000) + "M";
        }
        if (bitsPerSecond % 1_000 == 0) {
            return (bitsPerSecond / 1_000) + "k";
        }
        return Long.toString(bitsPerSecond);
    }

    private enum CaptureProfile {
        WINDOWS_DDA,
        WINDOWS_GDI,
        LINUX_X11,
        MACOS_AVF;

        static CaptureProfile detect() {
            String os = System.getProperty("os.name", "").toLowerCase(Locale.ROOT);
            if (os.contains("win")) {
                String version = System.getProperty("os.version", "");
                if (supportsDesktopDuplication(version)) {
                    return WINDOWS_DDA;
                }
                return WINDOWS_GDI;
            }
            if (os.contains("mac")) {
                return MACOS_AVF;
            }
            return LINUX_X11;
        }

        private static boolean supportsDesktopDuplication(String version) {
            try {
                String[] parts = version.split("\\.");
                int major = parts.length > 0 ? Integer.parseInt(parts[0]) : 0;
                return major >= 10; // Windows 8+ expose Desktop Duplication.
            } catch (Exception ignored) {
                return false;
            }
        }
    }

    private InputStream openExecutableStream(String resourceName) throws IOException {
        InputStream direct = getClass().getResourceAsStream("/" + resourceName);
        if (direct != null) {
            return direct;
        }
        List<String> defaultCandidates = List.of(
                "ffmpeg/" + resourceName,
                "ffmpeg/bin/" + resourceName
        );
        ClassLoader loader = getClass().getClassLoader();
        for (String candidate : defaultCandidates) {
            InputStream stream = loader.getResourceAsStream(candidate);
            if (stream != null) {
                return stream;
            }
        }

        try {
            return findExecutableInResourceTree(loader, resourceName);
        } catch (URISyntaxException e) {
            throw new IOException("Unable to resolve FFmpeg resources", e);
        }
    }

    private InputStream findExecutableInResourceTree(ClassLoader loader, String resourceName)
            throws IOException, URISyntaxException {
        var resources = loader.getResources("ffmpeg");
        while (resources.hasMoreElements()) {
            URL url = resources.nextElement();
            String protocol = url.getProtocol();
            if ("file".equalsIgnoreCase(protocol)) {
                Path directory = Path.of(url.toURI());
                InputStream stream = locateExecutableInPath(loader, directory, resourceName, "ffmpeg");
                if (stream != null) {
                    return stream;
                }
            } else if ("jar".equalsIgnoreCase(protocol)) {
                JarURLConnection connection = (JarURLConnection) url.openConnection();
                URI jarUri = connection.getJarFileURL().toURI();
                String entryName = Optional.ofNullable(connection.getEntryName()).orElse("");
                boolean created = false;
                FileSystem fs;
                try {
                    fs = FileSystems.newFileSystem(jarUri, Map.of());
                    created = true;
                } catch (FileSystemAlreadyExistsException e) {
                    fs = FileSystems.getFileSystem(jarUri);
                } catch (FileSystemNotFoundException e) {
                    continue;
                }
                try {
                    Path rootPath = entryName.isBlank() ? fs.getPath("ffmpeg") : fs.getPath(entryName);
                    InputStream stream = locateExecutableInPath(loader, rootPath, resourceName, "ffmpeg");
                    if (stream != null) {
                        return stream;
                    }
                } finally {
                    if (created) {
                        fs.close();
                    }
                }
            }
        }
        return null;
    }

    private InputStream locateExecutableInPath(ClassLoader loader,
                                               Path rootPath,
                                               String resourceName,
                                               String resourcePrefix) throws IOException {
        Path match = findExecutablePath(rootPath, resourceName);
        if (match == null) {
            return null;
        }
        Path relative = rootPath.relativize(match);
        String candidate = resourcePrefix + "/" + relative.toString().replace('\\', '/');
        return loader.getResourceAsStream(candidate);
    }

    private Path findExecutablePath(Path rootPath, String resourceName) throws IOException {
        if (!Files.exists(rootPath)) {
            return null;
        }
        try (Stream<Path> paths = Files.walk(rootPath)) {
            return paths
                    .filter(Files::isRegularFile)
                    .filter(path -> path.getFileName().toString().equalsIgnoreCase(resourceName))
                    .findFirst()
                    .orElse(null);
        }
    }
}

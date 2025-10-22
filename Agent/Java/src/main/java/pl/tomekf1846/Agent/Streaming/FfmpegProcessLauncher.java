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
        command.add("-f");
        command.add("gdigrab");
        command.add("-framerate");
        command.add(Integer.toString(Math.max(1, fps)));
        command.add("-offset_x");
        command.add(Integer.toString(Math.max(0, region.x)));
        command.add("-offset_y");
        command.add(Integer.toString(Math.max(0, region.y)));
        command.add("-video_size");
        command.add(Math.max(1, region.width) + "x" + Math.max(1, region.height));
        command.add("-i");
        command.add("desktop");

        switch (backend) {
            case INTEL -> {
                command.add("-hwaccel");
                command.add("qsv");
                command.add("-c:v");
                command.add("h264_qsv");
                command.add("-preset");
                command.add("veryfast");
                command.add("-tune");
                command.add("lowlatency");
            }
            case NVIDIA -> {
                command.add("-hwaccel");
                command.add("d3d11va");
                command.add("-c:v");
                command.add("h264_nvenc");
                command.add("-preset");
                command.add("p1");
                command.add("-tune");
                command.add("ll");
            }
            case AMD -> {
                command.add("-c:v");
                command.add("h264_amf");
                command.add("-usage");
                command.add("ultralowlatency");
            }
            case CPU_FALLBACK -> {
                command.add("-c:v");
                command.add("libx264");
                command.add("-preset");
                command.add("ultrafast");
                command.add("-tune");
                command.add("zerolatency");
            }
            default -> throw new IllegalStateException("Unsupported backend " + backend);
        }

        command.add("-b:v");
        command.add(config.videoBitrate());
        command.add("-pix_fmt");
        command.add("yuv420p");
        command.add("-f");
        command.add("mpegts");
        command.add(config.udpTarget());
        return command;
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

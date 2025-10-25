package pl.tomekf1846.Agent.Streaming;

import pl.tomekf1846.Agent.AgentDirectories;

import java.io.IOException;
import java.io.InputStream;
import java.net.JarURLConnection;
import java.net.URI;
import java.net.URISyntaxException;
import java.net.URL;
import java.nio.file.FileSystem;
import java.nio.file.FileSystemAlreadyExistsException;
import java.nio.file.FileSystemNotFoundException;
import java.nio.file.FileSystems;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.util.EnumMap;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Optional;
import java.util.stream.Stream;

/**
 * Deploys the bundled FFmpeg executable into a writable directory and returns its path.
 */
public final class FfmpegExecutableResolver {

    private static final Map<StreamingBackend, String> WINDOWS_EXECUTABLE_MAPPING = new EnumMap<>(StreamingBackend.class);

    static {
        WINDOWS_EXECUTABLE_MAPPING.put(StreamingBackend.NVIDIA, "ffmpeg.exe");
        WINDOWS_EXECUTABLE_MAPPING.put(StreamingBackend.INTEL, "ffmpeg.exe");
        WINDOWS_EXECUTABLE_MAPPING.put(StreamingBackend.AMD, "ffmpeg.exe");
        WINDOWS_EXECUTABLE_MAPPING.put(StreamingBackend.CPU_FALLBACK, "ffmpeg.exe");
    }

    private FfmpegExecutableResolver() {
    }

    /**
     * Ensures that the FFmpeg executable for the supplied backend is deployed to a writable location.
     *
     * @param backend the detected streaming backend.
     * @return an optional path to the deployed executable; empty when no bundled binary is available for the OS.
     * @throws IOException when the executable cannot be deployed.
     */
    public static Optional<Path> resolveExecutable(StreamingBackend backend) throws IOException {
        Objects.requireNonNull(backend, "backend");
        if (!isWindows()) {
            return Optional.empty();
        }
        String resourceName = WINDOWS_EXECUTABLE_MAPPING.getOrDefault(backend, "ffmpeg.exe");
        Path binariesDirectory = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveBaseDir(), "Bin");
        Path target = binariesDirectory.resolve(resourceName);
        if (Files.isRegularFile(target) && Files.isReadable(target)) {
            return Optional.of(target);
        }
        Files.createDirectories(binariesDirectory);
        try (InputStream in = openExecutableStream(resourceName)) {
            if (in == null) {
                throw new IOException("Missing embedded FFmpeg executable: " + resourceName);
            }
            Files.copy(in, target, StandardCopyOption.REPLACE_EXISTING);
        }
        target.toFile().setExecutable(true, false);
        return Optional.of(target);
    }

    private static boolean isWindows() {
        String os = System.getProperty("os.name", "");
        return os.toLowerCase(Locale.ROOT).contains("win");
    }

    private static InputStream openExecutableStream(String resourceName) throws IOException {
        InputStream direct = FfmpegExecutableResolver.class.getResourceAsStream("/" + resourceName);
        if (direct != null) {
            return direct;
        }
        var loader = FfmpegExecutableResolver.class.getClassLoader();
        for (String candidate : new String[]{"ffmpeg/" + resourceName, "ffmpeg/bin/" + resourceName}) {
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

    private static InputStream findExecutableInResourceTree(ClassLoader loader, String resourceName)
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

    private static InputStream locateExecutableInPath(ClassLoader loader,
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

    private static Path findExecutablePath(Path rootPath, String resourceName) throws IOException {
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

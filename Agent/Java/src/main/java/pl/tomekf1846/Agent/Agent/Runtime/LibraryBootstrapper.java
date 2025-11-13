package pl.tomekf1846.Agent.Agent.Runtime;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.AgentDirectories;

import java.io.IOException;
import java.io.InputStream;
import java.net.URI;
import java.nio.file.Files;
import java.nio.file.Path;
import java.security.MessageDigest;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;

/**
 * Downloads optional runtime libraries into the shared {@code Libraries}
 * directory so that large third-party dependencies do not have to be bundled
 * directly inside the agent or panel executables.
 */
public final class LibraryBootstrapper {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final String MANIFEST_RESOURCE = "/runtime-libraries.json";

    private LibraryBootstrapper() {
    }

    public static void ensureBaseLibraries() {
        try {
            Files.createDirectories(AgentDirectories.resolveLibrariesDir());
        } catch (IOException e) {
            System.err.println("[Libraries] Failed to prepare base directory: " + e.getMessage());
            return;
        }

        try (InputStream manifestStream = LibraryBootstrapper.class.getResourceAsStream(MANIFEST_RESOURCE)) {
            if (manifestStream == null) {
                System.out.println("[Libraries] No runtime manifest bundled with the installer.");
                return;
            }
            Map<String, Object> manifest = MAPPER.readValue(manifestStream, new TypeReference<>() { });
            Object librariesNode = manifest.get("libraries");
            if (!(librariesNode instanceof List<?> list) || list.isEmpty()) {
                System.out.println("[Libraries] Runtime manifest does not define downloadable libraries.");
                return;
            }
            for (Object entry : list) {
                if (!(entry instanceof Map<?, ?> rawEntry)) {
                    continue;
                }
                processLibraryDefinition(rawEntry);
            }
        } catch (Exception e) {
            System.err.println("[Libraries] Unable to process runtime library manifest: " + e.getMessage());
        }
    }

    private static void processLibraryDefinition(Map<?, ?> rawEntry) {
        String name = getString(rawEntry, "name");
        String url = getString(rawEntry, "url");
        String checksum = getString(rawEntry, "sha256");
        if (name == null || url == null) {
            return;
        }

        try {
            Path targetDir = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveLibrariesDir(), name);
            String fileName = determineFileName(url);
            Path targetFile = targetDir.resolve(fileName);
            if (Files.isRegularFile(targetFile)) {
                if (checksum == null || checksumMatches(targetFile, checksum)) {
                    System.out.println("[Libraries] Reusing cached library " + name + ".");
                    return;
                }
                Files.delete(targetFile);
            }
            System.out.println("[Libraries] Downloading " + name + " from " + url);
            byte[] payload = HttpUtil.getBytes(url);
            Files.write(targetFile, payload);
            if (checksum != null && !checksumMatches(targetFile, checksum)) {
                Files.deleteIfExists(targetFile);
                System.err.println("[Libraries] Checksum mismatch for " + name + ".");
            }
        } catch (Exception e) {
            System.err.println("[Libraries] Failed to download library '" + name + "': " + e.getMessage());
        }
    }

    private static boolean checksumMatches(Path file, String expected) throws Exception {
        MessageDigest digest = MessageDigest.getInstance("SHA-256");
        byte[] computed;
        try (InputStream in = Files.newInputStream(file)) {
            byte[] buffer = new byte[8192];
            int read;
            while ((read = in.read(buffer)) > 0) {
                digest.update(buffer, 0, read);
            }
            computed = digest.digest();
        }
        StringBuilder builder = new StringBuilder();
        for (byte b : computed) {
            builder.append(String.format(Locale.ROOT, "%02x", b));
        }
        return builder.toString().equalsIgnoreCase(expected);
    }

    private static String determineFileName(String url) {
        try {
            String path = URI.create(url).getPath();
            if (path != null) {
                int slash = path.lastIndexOf('/') + 1;
                if (slash > 0 && slash < path.length()) {
                    return path.substring(slash);
                }
            }
        } catch (Exception ignored) {
        }
        return url.replaceAll("[^A-Za-z0-9._-]", "_");
    }

    private static String getString(Map<?, ?> map, String key) {
        Object value = map.get(key);
        if (value == null) {
            return null;
        }
        String text = Objects.toString(value, "").trim();
        return text.isEmpty() ? null : text;
    }
}

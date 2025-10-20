package pl.tomekf1846.Agent.Media.Stream;

import dev.onvoid.webrtc.PeerConnectionFactory;

import java.io.IOException;
import java.io.InputStream;
import java.util.LinkedHashMap;
import java.util.Map;
import java.util.jar.Attributes;
import java.util.jar.Manifest;

final class WebRtcLibraryInfo {
    private static final String LIBRARY_NAME = "webrtc-java";
    private static final String VERSION = detectVersion();

    private WebRtcLibraryInfo() {
    }

    static String library() {
        return LIBRARY_NAME;
    }

    static String version() {
        return VERSION;
    }

    static Map<String, Object> descriptor() {
        Map<String, Object> map = new LinkedHashMap<>();
        map.put("library", LIBRARY_NAME);
        map.put("version", VERSION);
        return Map.copyOf(map);
    }

    private static String detectVersion() {
        String version = packageVersion();
        if (version != null) {
            return version;
        }
        version = manifestVersion();
        if (version != null) {
            return version;
        }
        return "unknown";
    }

    private static String packageVersion() {
        Package pkg = PeerConnectionFactory.class.getPackage();
        if (pkg == null) {
            return null;
        }
        String version = trimToNull(pkg.getImplementationVersion());
        if (version != null) {
            return version;
        }
        return trimToNull(pkg.getSpecificationVersion());
    }

    private static String manifestVersion() {
        try (InputStream input = PeerConnectionFactory.class.getClassLoader()
                .getResourceAsStream("META-INF/MANIFEST.MF")) {
            if (input == null) {
                return null;
            }
            Manifest manifest = new Manifest(input);
            Attributes attributes = manifest.getMainAttributes();
            if (attributes == null) {
                return null;
            }
            String version = trimToNull(attributes.getValue("Implementation-Version"));
            if (version != null) {
                return version;
            }
            version = trimToNull(attributes.getValue("Specification-Version"));
            if (version != null) {
                return version;
            }
            return trimToNull(attributes.getValue("Version"));
        } catch (IOException e) {
            return null;
        }
    }

    private static String trimToNull(String value) {
        if (value == null) {
            return null;
        }
        String trimmed = value.trim();
        return trimmed.isEmpty() ? null : trimmed;
    }
}

package pl.tomekf1846.Agent.Panel.Auth;

import com.fasterxml.jackson.databind.ObjectMapper;
import org.cef.CefApp;
import pl.tomekf1846.Agent.Main;

import java.lang.reflect.Method;
import java.net.Inet4Address;
import java.net.InetAddress;
import java.net.NetworkInterface;
import java.nio.charset.StandardCharsets;
import java.util.Base64;
import java.util.Enumeration;
import java.util.LinkedHashMap;
import java.util.Map;

/**
 * Captures basic runtime information about the panel environment so it can be securely
 * transmitted to the backend alongside every authenticated request. The snapshot is encoded
 * to JSON and Base64 to keep the HTTP headers compact while still being structured.
 */
public final class PanelEnvironmentSnapshot {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private final String computerName;
    private final String osName;
    private final String osVersion;
    private final String osArch;
    private final String javaVersion;
    private final String javaRuntimeVersion;
    private final String javaVendor;
    private final String cefVersion;
    private final String chromiumVersion;
    private final String jcefVersion;
    private final String localIp;

    private PanelEnvironmentSnapshot(
            String computerName,
            String osName,
            String osVersion,
            String osArch,
            String javaVersion,
            String javaRuntimeVersion,
            String javaVendor,
            String cefVersion,
            String chromiumVersion,
            String jcefVersion,
            String localIp
    ) {
        this.computerName = computerName;
        this.osName = osName;
        this.osVersion = osVersion;
        this.osArch = osArch;
        this.javaVersion = javaVersion;
        this.javaRuntimeVersion = javaRuntimeVersion;
        this.javaVendor = javaVendor;
        this.cefVersion = cefVersion;
        this.chromiumVersion = chromiumVersion;
        this.jcefVersion = jcefVersion;
        this.localIp = localIp;
    }

    public static PanelEnvironmentSnapshot collect() {
        String computer = determineComputerName();
        String osName = safeProperty("os.name");
        String osVersion = safeProperty("os.version");
        String osArch = safeProperty("os.arch");
        String javaVersion = safeProperty("java.version");
        String javaRuntime = safeProperty("java.runtime.version");
        String javaVendor = safeProperty("java.vendor");
        String localIp = determineLocalIp();

        CefVersionInfo cef = readCefVersion();

        return new PanelEnvironmentSnapshot(
                computer,
                osName,
                osVersion,
                osArch,
                javaVersion,
                javaRuntime,
                javaVendor,
                cef.cefVersion,
                cef.chromiumVersion,
                cef.jcefVersion,
                localIp
        );
    }

    public String localIp() {
        return localIp;
    }

    public String encode() {
        Map<String, Object> payload = new LinkedHashMap<>();
        payload.put("panel_version", Main.PANEL_VERSION);
        payload.put("agent_version", Main.AGENT_VERSION);
        payload.put("computer_name", safeValue(computerName));
        payload.put("local_ip", safeValue(localIp));

        Map<String, String> system = new LinkedHashMap<>();
        system.put("os_name", safeValue(osName));
        system.put("os_version", safeValue(osVersion));
        system.put("os_arch", safeValue(osArch));
        payload.put("system", system);

        Map<String, String> libraries = new LinkedHashMap<>();
        libraries.put("Java", buildJavaLabel());
        if (jcefVersion != null && !jcefVersion.isBlank()) {
            libraries.put("JCEF", jcefVersion);
        }
        if (cefVersion != null && !cefVersion.isBlank()) {
            libraries.put("CEF", cefVersion);
        }
        if (chromiumVersion != null && !chromiumVersion.isBlank()) {
            libraries.put("Chromium", chromiumVersion);
        }
        payload.put("libraries", libraries);

        try {
            byte[] json = MAPPER.writeValueAsBytes(payload);
            return Base64.getEncoder().encodeToString(json);
        } catch (Exception e) {
            throw new IllegalStateException("Failed to encode panel environment payload", e);
        }
    }

    private String buildJavaLabel() {
        StringBuilder builder = new StringBuilder();
        if (javaVersion != null && !javaVersion.isBlank()) {
            builder.append(javaVersion.trim());
        }
        if (javaRuntimeVersion != null && !javaRuntimeVersion.isBlank()) {
            if (builder.length() > 0) {
                builder.append(" (runtime ").append(javaRuntimeVersion.trim()).append(')');
            } else {
                builder.append(javaRuntimeVersion.trim());
            }
        }
        if (javaVendor != null && !javaVendor.isBlank()) {
            builder.append(" – ").append(javaVendor.trim());
        }
        return builder.toString();
    }

    private static String safeProperty(String key) {
        try {
            String value = System.getProperty(key);
            return value != null ? value.trim() : "";
        } catch (SecurityException ignored) {
            return "";
        }
    }

    private static String safeValue(String value) {
        return value == null ? "" : value.trim();
    }

    private static String determineComputerName() {
        String name = System.getenv("COMPUTERNAME");
        if (name == null || name.isBlank()) {
            name = System.getenv("HOSTNAME");
        }
        if (name == null || name.isBlank()) {
            try {
                InetAddress localhost = InetAddress.getLocalHost();
                name = localhost.getHostName();
            } catch (Exception ignored) {
                name = "";
            }
        }
        return name != null ? name.trim() : "";
    }

    private static String determineLocalIp() {
        try {
            Enumeration<NetworkInterface> interfaces = NetworkInterface.getNetworkInterfaces();
            while (interfaces != null && interfaces.hasMoreElements()) {
                NetworkInterface iface = interfaces.nextElement();
                if (iface == null || !iface.isUp() || iface.isLoopback() || iface.isVirtual()) {
                    continue;
                }
                Enumeration<InetAddress> addresses = iface.getInetAddresses();
                while (addresses != null && addresses.hasMoreElements()) {
                    InetAddress addr = addresses.nextElement();
                    if (addr instanceof Inet4Address && !addr.isLoopbackAddress()) {
                        String host = addr.getHostAddress();
                        if (host != null && !host.isBlank()) {
                            return host;
                        }
                    }
                }
            }
        } catch (Exception ignored) {
            // Ignored – fall back to default path.
        }
        try {
            InetAddress localhost = InetAddress.getLocalHost();
            if (localhost instanceof Inet4Address) {
                return localhost.getHostAddress();
            }
        } catch (Exception ignored) {
            // ignore
        }
        return "";
    }

    private static CefVersionInfo readCefVersion() {
        try {
            CefApp cefApp = CefApp.getInstance();
            if (cefApp == null) {
                return CefVersionInfo.empty();
            }

            Object versionObj = cefApp.getVersion();
            if (versionObj == null) {
                return CefVersionInfo.empty();
            }
            String cefVersion = invokeVersionAccessor(versionObj, "getCefVersion", "cefVersion");
            String chromiumVersion = invokeVersionAccessor(versionObj, "getChromiumVersion", "chromiumVersion");
            String jcefVersion = invokeVersionAccessor(versionObj, "getJcefVersion", "jcefVersion");
            return new CefVersionInfo(cefVersion, chromiumVersion, jcefVersion);
        } catch (Throwable ignored) {
            return CefVersionInfo.empty();
        }
    }

    private static String invokeVersionAccessor(Object target, String methodName, String fieldName) {
        try {
            Method method = target.getClass().getMethod(methodName);
            Object value = method.invoke(target);
            if (value != null) {
                return value.toString().trim();
            }
        } catch (Exception ignored) {
            // Fallback to field access below.
        }
        try {
            var field = target.getClass().getField(fieldName);
            Object value = field.get(target);
            if (value != null) {
                return value.toString().trim();
            }
        } catch (Exception ignored) {
            // ignore, final fallback to empty string
        }
        return "";
    }

    private static final class CefVersionInfo {
        private final String cefVersion;
        private final String chromiumVersion;
        private final String jcefVersion;

        private CefVersionInfo(String cefVersion, String chromiumVersion, String jcefVersion) {
            this.cefVersion = cefVersion;
            this.chromiumVersion = chromiumVersion;
            this.jcefVersion = jcefVersion;
        }

        private static CefVersionInfo empty() {
            return new CefVersionInfo("", "", "");
        }
    }
}


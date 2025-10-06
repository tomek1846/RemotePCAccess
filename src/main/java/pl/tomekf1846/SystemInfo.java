package pl.tomekf1846;

import com.sun.management.OperatingSystemMXBean;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.lang.management.ManagementFactory;
import java.net.InetAddress;
import java.nio.charset.StandardCharsets;
import java.time.Instant;
import java.time.ZoneId;
import java.time.ZoneOffset;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.List;
import java.util.Map;

public class SystemInfo {
    private static final String UNKNOWN_LABEL = "Nieokreślono";

    public static Map<String, Object> collect() {
        System.out.println("[SystemInfo] Collecting local hardware information");
        Map<String, Object> map = new HashMap<>();

        String computerName = System.getenv("COMPUTERNAME");
        if (computerName == null) {
            try {
                computerName = InetAddress.getLocalHost().getHostName();
            } catch (Exception e) {
                computerName = UNKNOWN_LABEL;
            }
        }

        computerName = normalizeValue(computerName);

        String cpu = normalizeValue(readCpuModelWindows());
        String gpu = normalizeValue(readGpuModelWindows());
        long ram = totalRamMb();
        String osName = normalizeValue(System.getProperty("os.name", UNKNOWN_LABEL));
        String osVersion = System.getProperty("os.version", "");
        String osArch = System.getProperty("os.arch", "");
        String agentVersion = normalizeVersion(determineAgentVersion());

        map.put("computer_name", computerName);
        map.put("cpu", cpu);
        map.put("gpu", gpu);
        map.put("ram_mb", ram);
        map.put("os_name", osName);
        String composedVersion = composeOsVersion(osVersion, osArch);
        map.put("os_version", composedVersion.isBlank() ? UNKNOWN_LABEL : composedVersion);
        map.put("os", buildOsDisplay(osName, osVersion, osArch));
        map.put("agent_version", agentVersion);
        map.putAll(AgentRuntimeInfo.collect());
        map.put("collected_at", AgentTimestamps.now());
        ZoneId systemZone = ZoneId.systemDefault();
        map.put("timezone", systemZone.getId());
        ZoneOffset currentOffset = systemZone.getRules().getOffset(Instant.now());
        map.put("timezone_offset_seconds", currentOffset.getTotalSeconds());

        System.out.println("[SystemInfo] Snapshot -> computer=" + computerName
                + ", cpu=" + cpu
                + ", gpu=" + gpu
                + ", ram_mb=" + ram
                + ", os=" + map.get("os"));

        return map;
    }

    private static String buildOsDisplay(String name, String version, String arch) {
        StringBuilder builder = new StringBuilder();
        String sanitizedName = sanitizeComponent(name);
        if (sanitizedName != null) {
            builder.append(sanitizedName);
        }
        String composed = composeOsVersion(version, arch);
        if (!composed.isBlank()) {
            if (builder.length() > 0) {
                builder.append(' ');
            }
            builder.append(composed);
        }
        if (builder.length() == 0) {
            return UNKNOWN_LABEL;
        }
        return builder.toString().trim();
    }

    private static String composeOsVersion(String version, String arch) {
        StringBuilder builder = new StringBuilder();
        String sanitizedVersion = sanitizeComponent(version);
        String sanitizedArch = sanitizeComponent(arch);
        if (sanitizedVersion != null) {
            builder.append(sanitizedVersion);
        }
        if (sanitizedArch != null) {
            if (builder.length() > 0) {
                builder.append(' ');
            }
            builder.append('(').append(sanitizedArch).append(')');
        }
        return builder.toString();
    }

    private static String determineAgentVersion() {
        String configured = System.getProperty("systeminfo.agent.version");
        if (configured != null && !configured.isBlank()) {
            return configured.trim();
        }
        Package pkg = SystemInfo.class.getPackage();
        if (pkg != null && pkg.getImplementationVersion() != null) {
            return pkg.getImplementationVersion();
        }
        String envVersion = System.getenv("SYSTEMINFO_AGENT_VERSION");
        if (envVersion != null && !envVersion.isBlank()) {
            return envVersion.trim();
        }
        return Main.AGENT_VERSION;
    }

    private static String readCpuModelWindows() {
        try {
            String cmd = "powershell.exe -NoProfile -Command \"(Get-CimInstance Win32_Processor).Name\"";
            Process p = Runtime.getRuntime().exec(cmd);
            try (var br = new BufferedReader(new InputStreamReader(p.getInputStream(), StandardCharsets.UTF_8))) {
                String line = br.readLine();
                if (line != null && !line.isBlank()) return line.trim();
            }
        } catch (Exception ignored) {}
        return UNKNOWN_LABEL;
    }

    private static String readGpuModelWindows() {
        try {
            String cmd = "powershell.exe -NoProfile -Command \"Get-CimInstance Win32_VideoController | Select-Object -ExpandProperty Name\"";
            Process p = Runtime.getRuntime().exec(cmd);
            try (var br = new BufferedReader(new InputStreamReader(p.getInputStream(), StandardCharsets.UTF_8))) {
                List<String> models = new ArrayList<>();
                String line;
                while ((line = br.readLine()) != null) {
                    String trimmed = line.trim();
                    if (!trimmed.isEmpty() && !models.contains(trimmed)) {
                        models.add(trimmed);
                    }
                }
                if (!models.isEmpty()) {
                    return String.join(", ", models);
                }
            }
        } catch (Exception ignored) {}
        return UNKNOWN_LABEL;
    }

    private static String normalizeValue(String value) {
        if (value == null) {
            return UNKNOWN_LABEL;
        }
        String trimmed = value.trim();
        if (trimmed.isEmpty() || trimmed.equalsIgnoreCase("unknown") || trimmed.equalsIgnoreCase("null")) {
            return UNKNOWN_LABEL;
        }
        return trimmed;
    }

    private static String normalizeVersion(String value) {
        String normalized = normalizeValue(value);
        return UNKNOWN_LABEL.equals(normalized) ? Main.AGENT_VERSION : normalized;
    }

    private static String sanitizeComponent(String value) {
        if (value == null) {
            return null;
        }
        String trimmed = value.trim();
        if (trimmed.isEmpty()) {
            return null;
        }
        if (trimmed.equalsIgnoreCase(UNKNOWN_LABEL) || trimmed.equalsIgnoreCase("unknown")
                || trimmed.equalsIgnoreCase("null")) {
            return null;
        }
        return trimmed;
    }

    private static long totalRamMb() {
        try {
            OperatingSystemMXBean os = (OperatingSystemMXBean) ManagementFactory.getOperatingSystemMXBean();
            return os.getTotalMemorySize() / (1024 * 1024);
        } catch (Exception e) {
            return 0;
        }
    }
}

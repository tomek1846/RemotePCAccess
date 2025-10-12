package pl.tomekf1846.Agent.System;

import com.sun.management.OperatingSystemMXBean;
import pl.tomekf1846.Agent.Main;
import pl.tomekf1846.Agent.Runtime.AgentRuntimeInfo;
import pl.tomekf1846.Agent.Runtime.AgentTimestamps;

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
import java.awt.DisplayMode;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
import java.util.Locale;
import java.util.Map;

public class SystemInfo {
    private static final String UNKNOWN_LABEL = "Nieokreślono";

    public static Map<String, Object> collect() {
        System.out.println("[SystemInfo] Collecting local hardware information");
        Map<String, Object> map = new HashMap<>();

        map.put("gps_supported", GpsProbe.isSupported());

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
        collectMonitorInfo(map);

        Map<String, Object> gpsSnapshot = GpsProbe.isSupported() ? GpsProbe.collect() : null;
        if (gpsSnapshot != null && !gpsSnapshot.isEmpty()) {
            Object moduleName = gpsSnapshot.get("module_name");
            if (moduleName instanceof String module && !module.isBlank()) {
                map.put("gps_module_name", module.trim());
            }

            Object location = gpsSnapshot.get("location");
            if (location instanceof Map<?, ?> locationMap && !locationMap.isEmpty()) {
                map.put("gps_location", locationMap);
            }

            Object provider = gpsSnapshot.get("provider");
            if (provider instanceof String prov && !prov.isBlank()) {
                map.put("gps_provider", prov.trim());
            }
        }

        System.out.println("[SystemInfo] Snapshot -> computer=" + computerName
                + ", cpu=" + cpu
                + ", gpu=" + gpu
                + ", ram_mb=" + ram
                + ", os=" + map.get("os"));

        return map;
    }

    private static void collectMonitorInfo(Map<String, Object> map) {
        List<Map<String, String>> monitors = new ArrayList<>();
        int monitorCount = 0;

        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            GraphicsDevice[] devices = environment.getScreenDevices();
            if (devices != null) {
                monitorCount = devices.length;
                for (int i = 0; i < devices.length; i++) {
                    GraphicsDevice device = devices[i];
                    if (device == null) {
                        continue;
                    }

                    Map<String, String> entry = new HashMap<>();
                    entry.put("label", buildMonitorLabel(device.getIDstring(), i + 1));
                    String resolution = formatMonitorResolution(device.getDisplayMode());
                    if (resolution != null) {
                        entry.put("resolution", resolution);
                    }
                    monitors.add(entry);
                }
            }
        } catch (HeadlessException e) {
            System.out.println("[SystemInfo] Pomijam zbieranie monitorów – środowisko headless: " + e.getMessage());
        } catch (Throwable t) {
            System.out.println("[SystemInfo] Nie udało się zebrać informacji o monitorach: " + t.getMessage());
        }

        map.put("monitor_count", monitorCount);
        if (!monitors.isEmpty()) {
            map.put("monitors", monitors);
        }
        if (monitorCount > 0) {
            System.out.println("[SystemInfo] Wykryto monitory: " + monitorCount);
            System.out.println("[SystemInfo] Szczegóły monitorów: " + monitors);
        }
    }

    private static String buildMonitorLabel(String rawLabel, int index) {
        if (rawLabel != null) {
            String trimmed = rawLabel.trim();
            if (!trimmed.isEmpty()) {
                String cleaned = trimmed.replace("\\\\", "");
                while (cleaned.startsWith(".")) {
                    cleaned = cleaned.substring(1);
                }
                String lower = cleaned.toLowerCase(Locale.ROOT);
                if (lower.startsWith("display")) {
                    String suffix = cleaned.substring("display".length()).replaceAll("^0+", "");
                    if (!suffix.isEmpty()) {
                        return "Monitor " + suffix;
                    }
                }
                if (cleaned.isEmpty()) {
                    return "Monitor " + index;
                }
                return cleaned;
            }
        }
        return "Monitor " + index;
    }

    private static String formatMonitorResolution(DisplayMode mode) {
        if (mode == null) {
            return null;
        }

        int width = mode.getWidth();
        int height = mode.getHeight();
        if (width <= 0 || height <= 0) {
            return null;
        }

        StringBuilder builder = new StringBuilder();
        builder.append(width).append('x').append(height);

        int refreshRate = mode.getRefreshRate();
        if (refreshRate > DisplayMode.REFRESH_RATE_UNKNOWN) {
            builder.append(" @").append(refreshRate).append("Hz");
        }

        int bitDepth = mode.getBitDepth();
        if (bitDepth > DisplayMode.BIT_DEPTH_MULTI) {
            builder.append(", ").append(bitDepth).append("-bit");
        }

        return builder.toString();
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

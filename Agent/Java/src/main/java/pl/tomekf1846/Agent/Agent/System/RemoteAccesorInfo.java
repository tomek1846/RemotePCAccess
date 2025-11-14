package pl.tomekf1846.Agent.Agent.System;

import com.sun.management.OperatingSystemMXBean;
import pl.tomekf1846.Agent.Main;
import pl.tomekf1846.Agent.Agent.Runtime.AgentRuntimeInfo;
import pl.tomekf1846.Agent.Agent.Runtime.AgentTimestamps;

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

public class RemoteAccesorInfo {
    private static final String UNKNOWN_LABEL = "Nieokreślono";

    public static Map<String, Object> collect() {
        System.out.println("[RemoteAccesor] Collecting local hardware information");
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
        String panelVersion = normalizeVersion(Main.PANEL_VERSION);

        map.put("computer_name", computerName);
        map.put("cpu", cpu);
        map.put("gpu", gpu);
        map.put("ram_mb", ram);
        map.put("os_name", osName);
        String composedVersion = composeOsVersion(osVersion, osArch);
        map.put("os_version", composedVersion.isBlank() ? UNKNOWN_LABEL : composedVersion);
        map.put("os", buildOsDisplay(osName, osVersion, osArch));
        map.put("agent_version", agentVersion);
        map.put("panel_version", panelVersion);
        map.putAll(AgentRuntimeInfo.collect());
        map.put("collected_at", AgentTimestamps.now());
        ZoneId systemZone = ZoneId.systemDefault();
        map.put("timezone", systemZone.getId());
        ZoneOffset currentOffset = systemZone.getRules().getOffset(Instant.now());
        map.put("timezone_offset_seconds", currentOffset.getTotalSeconds());
        collectMonitorInfo(map);

        System.out.println("[RemoteAccesor] Snapshot -> computer=" + computerName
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
            System.out.println("[RemoteAccesor] Pomijam zbieranie monitorów – środowisko headless: " + e.getMessage());
        } catch (Throwable t) {
            System.out.println("[RemoteAccesor] Nie udało się zebrać informacji o monitorach: " + t.getMessage());
        }

        map.put("monitor_count", monitorCount);
        if (!monitors.isEmpty()) {
            map.put("monitors", monitors);
        }
        if (monitorCount > 0) {
            System.out.println("[RemoteAccesor] Wykryto monitory: " + monitorCount);
            System.out.println("[RemoteAccesor] Szczegóły monitorów: " + monitors);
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
            if (!builder.isEmpty()) {
                builder.append(' ');
            }
            builder.append(composed);
        }
        if (builder.isEmpty()) {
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
            if (!builder.isEmpty()) {
                builder.append(' ');
            }
            builder.append('(').append(sanitizedArch).append(')');
        }
        return builder.toString();
    }

    private static String determineAgentVersion() {
        String configured = System.getProperty("remoteaccesor.agent.version");
        if ((configured == null || configured.isBlank())) {
            configured = System.getProperty("remoteaccesor.agent.version");
        }
        if (configured != null && !configured.isBlank()) {
            return configured.trim();
        }
        Package pkg = RemoteAccesorInfo.class.getPackage();
        if (pkg != null && pkg.getImplementationVersion() != null) {
            return pkg.getImplementationVersion();
        }
        String envVersion = System.getenv("REMOTEACCESOR_AGENT_VERSION");
        if (envVersion == null || envVersion.isBlank()) {
            envVersion = System.getenv("REMOTEACCESOR_AGENT_VERSION");
        }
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

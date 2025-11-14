package pl.tomekf1846.Agent.Agent.System;

import com.sun.management.OperatingSystemMXBean;
import pl.tomekf1846.Agent.Main;
import pl.tomekf1846.Agent.Agent.Runtime.AgentRuntimeInfo;
import pl.tomekf1846.Agent.Agent.Runtime.AgentTimestamps;

import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStreamReader;
import java.lang.management.ManagementFactory;
import java.net.InetAddress;
import java.net.Inet4Address;
import java.net.Inet6Address;
import java.net.NetworkInterface;
import java.net.SocketException;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.time.Instant;
import java.time.ZoneId;
import java.time.ZoneOffset;
import java.util.ArrayList;
import java.util.Collections;
import java.util.Comparator;
import java.util.HashMap;
import java.util.LinkedHashSet;
import java.util.List;
import java.awt.DisplayMode;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
import java.util.Locale;
import java.util.Map;
import java.util.Set;
import java.util.concurrent.TimeUnit;

public class RemoteAccesorInfo {
    private static final String UNKNOWN_LABEL = "Nieokreślono";
    private static final long PUBLIC_IP_CACHE_TTL_MS = 5 * 60 * 1000L;
    private static volatile String cachedPublicIp;
    private static volatile long cachedPublicIpAt;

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
        String hostname = determineHostname();

        map.put("computer_name", computerName);
        if (hostname != null) {
            map.put("hostname", hostname);
        }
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
        collectNetworkInfo(map);
        collectUserInfo(map);

        System.out.println("[RemoteAccesor] Snapshot -> computer=" + computerName
                + ", cpu=" + cpu
                + ", gpu=" + gpu
                + ", ram_mb=" + ram
                + ", os=" + map.get("os"));

        return map;
    }

    private static void collectNetworkInfo(Map<String, Object> map) {
        List<String> localIps = collectLocalIpAddresses();
        if (!localIps.isEmpty()) {
            map.put("local_ip", localIps.get(0));
            map.put("local_ip_addresses", localIps);
        }
        List<String> localMacs = collectLocalMacAddresses();
        if (!localMacs.isEmpty()) {
            map.put("local_mac_addresses", localMacs);
        }
        String publicIp = resolvePublicIp();
        if (publicIp != null) {
            map.put("public_ip", publicIp);
        }
    }

    private static void collectUserInfo(Map<String, Object> map) {
        String currentUser = sanitizeUserName(determineCurrentUser());
        if (currentUser != null) {
            map.put("current_user", currentUser);
        }

        List<String> localUsers = collectLocalUsers();
        if (!localUsers.isEmpty()) {
            map.put("local_users", localUsers);
        }
    }

    private static String determineHostname() {
        try {
            String envHostname = System.getenv("COMPUTERNAME");
            if (envHostname != null && !envHostname.isBlank()) {
                return envHostname.trim();
            }
            InetAddress localhost = InetAddress.getLocalHost();
            if (localhost != null) {
                String hostName = localhost.getHostName();
                if (hostName != null && !hostName.isBlank()) {
                    return hostName.trim();
                }
            }
        } catch (Exception ignored) {
        }
        return null;
    }

    private static List<String> collectLocalIpAddresses() {
        List<String> ipv4 = new ArrayList<>();
        List<String> ipv6 = new ArrayList<>();
        try {
            var interfaces = NetworkInterface.getNetworkInterfaces();
            if (interfaces == null) {
                return Collections.emptyList();
            }
            while (interfaces.hasMoreElements()) {
                NetworkInterface networkInterface = interfaces.nextElement();
                if (networkInterface == null || !networkInterface.isUp()
                        || networkInterface.isLoopback() || networkInterface.isVirtual()) {
                    continue;
                }
                var addresses = networkInterface.getInetAddresses();
                while (addresses.hasMoreElements()) {
                    InetAddress address = addresses.nextElement();
                    if (address == null || address.isLoopbackAddress()
                            || address.isLinkLocalAddress()) {
                        continue;
                    }
                    String sanitized = sanitizeIpAddress(address);
                    if (sanitized == null) {
                        continue;
                    }
                    if (address instanceof Inet4Address) {
                        if (!ipv4.contains(sanitized)) {
                            ipv4.add(sanitized);
                        }
                    } else if (address instanceof Inet6Address) {
                        if (!ipv6.contains(sanitized)) {
                            ipv6.add(sanitized);
                        }
                    }
                }
            }
        } catch (SocketException ignored) {
        }

        ipv4.sort(Comparator.naturalOrder());
        ipv6.sort(Comparator.naturalOrder());
        List<String> combined = new ArrayList<>(ipv4.size() + ipv6.size());
        combined.addAll(ipv4);
        combined.addAll(ipv6);
        return combined;
    }

    private static List<String> collectLocalMacAddresses() {
        List<String> macs = new ArrayList<>();
        try {
            var interfaces = NetworkInterface.getNetworkInterfaces();
            if (interfaces == null) {
                return macs;
            }
            while (interfaces.hasMoreElements()) {
                NetworkInterface networkInterface = interfaces.nextElement();
                if (networkInterface == null || !networkInterface.isUp()
                        || networkInterface.isLoopback() || networkInterface.isVirtual()) {
                    continue;
                }
                byte[] hardware = networkInterface.getHardwareAddress();
                String formatted = formatMacAddress(hardware);
                if (formatted != null && !macs.contains(formatted)) {
                    macs.add(formatted);
                }
            }
        } catch (SocketException ignored) {
        }

        macs.sort(Comparator.naturalOrder());
        return macs;
    }

    private static String formatMacAddress(byte[] hardwareAddress) {
        if (hardwareAddress == null || hardwareAddress.length == 0) {
            return null;
        }

        StringBuilder builder = new StringBuilder(hardwareAddress.length * 3 - 1);
        for (int i = 0; i < hardwareAddress.length; i++) {
            builder.append(String.format(Locale.ROOT, "%02X", hardwareAddress[i] & 0xFF));
            if (i < hardwareAddress.length - 1) {
                builder.append(':');
            }
        }

        String value = builder.toString();
        return value.isEmpty() ? null : value;
    }

    private static String sanitizeIpAddress(InetAddress address) {
        if (address == null) {
            return null;
        }
        String hostAddress = address.getHostAddress();
        if (hostAddress == null) {
            return null;
        }
        String trimmed = hostAddress.trim();
        if (trimmed.isEmpty()) {
            return null;
        }
        int scopeIndex = trimmed.indexOf('%');
        if (scopeIndex > -1) {
            trimmed = trimmed.substring(0, scopeIndex);
        }
        return trimmed.isEmpty() ? null : trimmed;
    }

    private static String determineCurrentUser() {
        String envUser = System.getenv("USERNAME");
        if (envUser != null && !envUser.isBlank()) {
            return envUser.trim();
        }
        String propertyUser = System.getProperty("user.name");
        if (propertyUser != null && !propertyUser.isBlank()) {
            return propertyUser.trim();
        }
        List<String> whoami = executeCommand("whoami");
        if (!whoami.isEmpty()) {
            return whoami.get(0);
        }
        return null;
    }

    private static List<String> collectLocalUsers() {
        Set<String> users = new LinkedHashSet<>();

        List<String> powershellUsers = executeCommand(
                "powershell.exe",
                "-NoProfile",
                "-Command",
                "Try { Get-LocalUser | Select-Object -ExpandProperty Name } Catch { }"
        );
        for (String line : powershellUsers) {
            String sanitized = sanitizeUserName(line);
            if (sanitized != null) {
                users.add(sanitized);
            }
        }

        if (users.isEmpty()) {
            List<String> netUserLines = executeCommand("cmd.exe", "/c", "net user");
            for (String entry : parseNetUserOutput(netUserLines)) {
                String sanitized = sanitizeUserName(entry);
                if (sanitized != null) {
                    users.add(sanitized);
                }
            }
        }

        return new ArrayList<>(users);
    }

    private static List<String> executeCommand(String... command) {
        if (command == null || command.length == 0) {
            return Collections.emptyList();
        }

        Process process = null;
        List<String> lines = new ArrayList<>();
        try {
            process = new ProcessBuilder(command)
                    .redirectErrorStream(true)
                    .start();
            try (BufferedReader reader = new BufferedReader(
                    new InputStreamReader(process.getInputStream(), StandardCharsets.UTF_8))) {
                String line;
                while ((line = reader.readLine()) != null) {
                    String trimmed = line.trim();
                    if (!trimmed.isEmpty()) {
                        lines.add(trimmed);
                    }
                }
            }
            process.waitFor(5, TimeUnit.SECONDS);
        } catch (IOException | InterruptedException e) {
            if (e instanceof InterruptedException) {
                Thread.currentThread().interrupt();
            }
        } finally {
            if (process != null) {
                process.destroy();
            }
        }

        return lines;
    }

    private static List<String> parseNetUserOutput(List<String> lines) {
        if (lines == null || lines.isEmpty()) {
            return Collections.emptyList();
        }

        List<String> result = new ArrayList<>();
        boolean inListing = false;
        for (String line : lines) {
            if (line.contains("The command completed")) {
                break;
            }
            if (!inListing) {
                if (line.matches("[-]{5,}.*")) {
                    inListing = true;
                }
                continue;
            }
            if (line.matches("[-]{5,}.*")) {
                continue;
            }
            for (String token : line.split("\\s+")) {
                String trimmed = token.trim();
                if (!trimmed.isEmpty()) {
                    result.add(trimmed);
                }
            }
        }

        return result;
    }

    private static String sanitizeUserName(String value) {
        if (value == null) {
            return null;
        }
        String trimmed = value.trim();
        if (trimmed.isEmpty()) {
            return null;
        }
        if (trimmed.equalsIgnoreCase("unknown") || trimmed.equalsIgnoreCase("nieokreślono")) {
            return null;
        }
        return trimmed;
    }

    private static String resolvePublicIp() {
        long now = System.currentTimeMillis();
        String cached = cachedPublicIp;
        if (cached != null && (now - cachedPublicIpAt) < PUBLIC_IP_CACHE_TTL_MS) {
            return cached;
        }

        try {
            URL endpoint = new URL("https://api.ipify.org");
            try (BufferedReader reader = new BufferedReader(new InputStreamReader(endpoint.openStream(), StandardCharsets.UTF_8))) {
                String line = reader.readLine();
                if (line != null) {
                    String trimmed = line.trim();
                    if (!trimmed.isEmpty()) {
                        cachedPublicIp = trimmed;
                        cachedPublicIpAt = now;
                        return trimmed;
                    }
                }
            }
        } catch (Exception ignored) {
        }

        return cachedPublicIp;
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

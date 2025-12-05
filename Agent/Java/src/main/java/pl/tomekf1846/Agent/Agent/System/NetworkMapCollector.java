package pl.tomekf1846.Agent.Agent.System;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Runtime.AgentTimestamps;

import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStreamReader;
import java.net.Inet4Address;
import java.net.Inet6Address;
import java.net.InetAddress;
import java.net.InterfaceAddress;
import java.net.NetworkInterface;
import java.net.SocketException;
import java.util.ArrayList;
import java.util.Collections;
import java.util.Enumeration;
import java.util.LinkedHashMap;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Set;
import java.util.concurrent.TimeUnit;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

public final class NetworkMapCollector {
    private static final Pattern WINDOWS_ARP = Pattern.compile("^(?:\\s*)(\\d+\\.\\d+\\.\\d+\\.\\d+)\\s+([0-9a-fA-F][0-9a-fA-F:-]+)\\s+([A-Za-z]+)");
    private static final Pattern LINUX_ARP = Pattern.compile("^.*?\\((\\d+\\.\\d+\\.\\d+\\.\\d+)\\)\\s+at\\s+([0-9A-Fa-f:]{11,})\\s+\\[([A-Za-z]+)\\]\\s+on\\s+(\\S+)");

    private NetworkMapCollector() {
    }

    public static Map<String, Object> collect() {
        Map<String, Object> result = new LinkedHashMap<>();
        String timestamp = AgentTimestamps.now();
        result.put("collected_at", timestamp);

        List<Map<String, Object>> interfaces = collectInterfaces();
        result.put("interfaces", interfaces);

        Map<String, Map<String, Object>> devices = new LinkedHashMap<>();
        addLocalDevice(devices, interfaces, timestamp);
        collectArpDevices(devices, interfaces, timestamp);

        result.put("devices", new ArrayList<>(devices.values()));

        Map<String, Object> summary = new LinkedHashMap<>();
        summary.put("device_count", devices.size());
        summary.put("interface_count", interfaces.size());
        long gatewayCount = devices.values().stream()
                .filter(entry -> Boolean.TRUE.equals(entry.get("is_gateway")))
                .count();
        summary.put("gateway_count", (int) gatewayCount);
        List<String> notes = new ArrayList<>();
        if (devices.isEmpty()) {
            notes.add("Nie znaleziono urządzeń w tabeli ARP.");
        }
        summary.put("notes", notes);
        result.put("summary", summary);

        return result;
    }

    private static void addLocalDevice(Map<String, Map<String, Object>> devices,
                                       List<Map<String, Object>> interfaces,
                                       String timestamp) {
        String mac = firstInterfaceMac(interfaces);
        String ip = firstInterfaceAddress(interfaces);
        String key = normalizeDeviceKey(mac, ip);
        if (key == null) {
            return;
        }
        Map<String, Object> device = new LinkedHashMap<>();
        device.put("device_key", key);
        device.put("mac", mac);
        device.put("ip", ip);
        device.put("name", detectHostname());
        device.put("category", "Ten komputer");
        device.put("source", "agent");
        device.put("last_seen", timestamp);
        mergeDevice(devices, device);
    }

    private static void collectArpDevices(Map<String, Map<String, Object>> devices,
                                          List<Map<String, Object>> interfaces,
                                          String timestamp) {
        List<String> gatewayCandidates = collectGatewayCandidates(interfaces);
        List<String> lines = readCommandLines("arp", "-a");
        for (String line : lines) {
            ParsedArpEntry entry = parseArpLine(line);
            if (entry == null) {
                continue;
            }
            String key = normalizeDeviceKey(entry.mac(), entry.ip());
            if (key == null) {
                continue;
            }
            boolean isGateway = gatewayCandidates.contains(entry.ip()) || looksLikeGateway(entry.ip());
            Map<String, Object> device = new LinkedHashMap<>();
            device.put("device_key", key);
            device.put("ip", entry.ip());
            if (entry.mac() != null) {
                device.put("mac", entry.mac());
            }
            device.put("source", "arp");
            if (entry.interfaceName() != null) {
                device.put("interface", entry.interfaceName());
            }
            device.put("category", guessCategory(isGateway, entry.interfaceName()));
            device.put("is_gateway", isGateway);
            device.put("note", entry.kind());
            device.put("last_seen", timestamp);
            mergeDevice(devices, device);
        }
    }

    private static String detectHostname() {
        try {
            String envName = System.getenv("COMPUTERNAME");
            if (envName != null && !envName.isBlank()) {
                return envName.trim();
            }
        } catch (Exception ignored) {
        }
        try {
            InetAddress localHost = InetAddress.getLocalHost();
            if (localHost != null && localHost.getHostName() != null) {
                return localHost.getHostName();
            }
        } catch (Exception ignored) {
        }
        return "Agent";
    }

    private static List<Map<String, Object>> collectInterfaces() {
        List<Map<String, Object>> result = new ArrayList<>();
        try {
            Enumeration<NetworkInterface> enumeration = NetworkInterface.getNetworkInterfaces();
            if (enumeration == null) {
                return result;
            }
            while (enumeration.hasMoreElements()) {
                NetworkInterface iface = enumeration.nextElement();
                if (iface == null) {
                    continue;
                }
                try {
                    if (!iface.isUp()) {
                        continue;
                    }
                } catch (SocketException e) {
                    continue;
                }

                List<String> ipv4 = new ArrayList<>();
                List<String> ipv6 = new ArrayList<>();
                String gateway = null;

                for (InterfaceAddress address : iface.getInterfaceAddresses()) {
                    if (address == null || address.getAddress() == null) {
                        continue;
                    }
                    InetAddress inetAddress = address.getAddress();
                    String sanitized = sanitizeAddress(inetAddress.getHostAddress());
                    if (sanitized == null) {
                        continue;
                    }
                    if (inetAddress instanceof Inet4Address) {
                        ipv4.add(sanitized);
                        if (gateway == null) {
                            gateway = guessGateway(address);
                        }
                    } else if (inetAddress instanceof Inet6Address) {
                        ipv6.add(sanitized);
                    }
                }

                Map<String, Object> item = new LinkedHashMap<>();
                item.put("name", iface.getName());
                item.put("display_name", iface.getDisplayName());
                item.put("type", guessInterfaceType(iface));
                if (!ipv4.isEmpty()) {
                    item.put("ipv4", ipv4);
                }
                if (!ipv6.isEmpty()) {
                    item.put("ipv6", ipv6);
                }
                if (gateway != null) {
                    item.put("gateway", gateway);
                }
                String mac = formatMac(iface);
                if (mac != null) {
                    item.put("mac", mac);
                }
                result.add(item);
            }
        } catch (SocketException e) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się pobrać interfejsów sieciowych: " + e.getMessage(), e);
        }
        return result;
    }

    private static String guessGateway(InterfaceAddress address) {
        try {
            if (!(address.getAddress() instanceof Inet4Address inet4)) {
                return null;
            }
            short prefix = address.getNetworkPrefixLength();
            if (prefix <= 0 || prefix > 32) {
                return null;
            }
            int mask = prefix == 32 ? -1 : (int) (0xFFFFFFFFL << (32 - prefix));
            byte[] raw = inet4.getAddress();
            int addr = ((raw[0] & 0xFF) << 24) | ((raw[1] & 0xFF) << 16) | ((raw[2] & 0xFF) << 8) | (raw[3] & 0xFF);
            int network = addr & mask;
            int gateway = network | 0x01;
            return ((gateway >> 24) & 0xFF) + "." + ((gateway >> 16) & 0xFF) + "." + ((gateway >> 8) & 0xFF) + "." + (gateway & 0xFF);
        } catch (Exception ignored) {
            return null;
        }
    }

    private static String guessInterfaceType(NetworkInterface iface) {
        try {
            if (iface.isLoopback()) {
                return "loopback";
            }
            if (iface.isVirtual()) {
                return "virtual";
            }
        } catch (SocketException ignored) {
        }
        String name = iface.getDisplayName() != null ? iface.getDisplayName() : iface.getName();
        String lower = name != null ? name.toLowerCase(Locale.ROOT) : "";
        if (lower.contains("wi-fi") || lower.contains("wifi") || lower.contains("wlan")) {
            return "wifi";
        }
        if (lower.contains("ethernet") || lower.contains("eth") || lower.contains("lan")) {
            return "ethernet";
        }
        return "unknown";
    }

    private static List<String> collectGatewayCandidates(List<Map<String, Object>> interfaces) {
        Set<String> gateways = new LinkedHashSet<>();
        for (Map<String, Object> iface : interfaces) {
            Object candidate = iface.get("gateway");
            if (candidate instanceof String gateway && !gateway.isBlank()) {
                gateways.add(gateway.trim());
            }
        }
        return new ArrayList<>(gateways);
    }

    private static ParsedArpEntry parseArpLine(String line) {
        if (line == null || line.isBlank()) {
            return null;
        }
        Matcher linux = LINUX_ARP.matcher(line.trim());
        if (linux.find()) {
            String ip = linux.group(1);
            String mac = normalizeMac(linux.group(2));
            String kind = linux.group(3);
            String iface = linux.group(4);
            if (ip != null && !ip.isBlank()) {
                return new ParsedArpEntry(ip.trim(), mac, kind, iface);
            }
        }

        Matcher windows = WINDOWS_ARP.matcher(line.trim());
        if (windows.find()) {
            String ip = windows.group(1);
            String rawMac = windows.group(2);
            String kind = windows.group(3);
            String mac = normalizeMac(rawMac);
            if (ip != null && !ip.isBlank()) {
                return new ParsedArpEntry(ip.trim(), mac, kind, null);
            }
        }
        return null;
    }

    private static List<String> readCommandLines(String... command) {
        ProcessBuilder builder = new ProcessBuilder(command);
        builder.redirectErrorStream(true);
        try {
            Process process = builder.start();
            boolean finished = process.waitFor(4, TimeUnit.SECONDS);
            if (!finished) {
                process.destroyForcibly();
            }
            List<String> lines = new ArrayList<>();
            try (BufferedReader reader = new BufferedReader(new InputStreamReader(process.getInputStream()))) {
                String line;
                while ((line = reader.readLine()) != null) {
                    lines.add(line);
                }
            }
            return lines;
        } catch (IOException | InterruptedException e) {
            if (e instanceof InterruptedException) {
                Thread.currentThread().interrupt();
            }
            AgentLogger.log(LogCategory.WARNING, "Nie udało się odczytać tabeli ARP: " + e.getMessage());
            return Collections.emptyList();
        }
    }

    private static String firstInterfaceAddress(List<Map<String, Object>> interfaces) {
        for (Map<String, Object> iface : interfaces) {
            Object list = iface.get("ipv4");
            if (list instanceof List<?>) {
                for (Object entry : (List<?>) list) {
                    if (entry instanceof String value && !value.isBlank()) {
                        return value.trim();
                    }
                }
            }
        }
        return null;
    }

    private static String firstInterfaceMac(List<Map<String, Object>> interfaces) {
        for (Map<String, Object> iface : interfaces) {
            Object mac = iface.get("mac");
            if (mac instanceof String value && !value.isBlank()) {
                return value.trim();
            }
        }
        return null;
    }

    private static String sanitizeAddress(String raw) {
        if (raw == null) {
            return null;
        }
        String trimmed = raw.trim();
        if (trimmed.isEmpty()) {
            return null;
        }
        int scopeIndex = trimmed.indexOf('%');
        if (scopeIndex > -1) {
            trimmed = trimmed.substring(0, scopeIndex);
        }
        return trimmed.isEmpty() ? null : trimmed;
    }

    private static String formatMac(NetworkInterface iface) {
        try {
            return formatMac(iface.getHardwareAddress());
        } catch (SocketException ignored) {
            return null;
        }
    }

    private static String formatMac(byte[] hardwareAddress) {
        if (hardwareAddress == null || hardwareAddress.length == 0) {
            return null;
        }
        StringBuilder builder = new StringBuilder(hardwareAddress.length * 3);
        for (int i = 0; i < hardwareAddress.length; i++) {
            builder.append(String.format(Locale.ROOT, "%02X", hardwareAddress[i] & 0xFF));
            if (i < hardwareAddress.length - 1) {
                builder.append(":");
            }
        }
        String value = builder.toString();
        return value.isEmpty() ? null : value;
    }

    private static String normalizeMac(String mac) {
        if (mac == null) {
            return null;
        }
        String normalized = mac.trim().replace('-', ':').toUpperCase(Locale.ROOT);
        if (normalized.isEmpty() || normalized.contains("<")) {
            return null;
        }
        return normalized;
    }

    private static boolean looksLikeGateway(String ip) {
        return ip != null && ip.endsWith(".1");
    }

    private static String normalizeDeviceKey(String mac, String ip) {
        if (mac != null && !mac.isBlank()) {
            return "mac:" + mac.toLowerCase(Locale.ROOT);
        }
        if (ip != null && !ip.isBlank()) {
            return "ip:" + ip.trim();
        }
        return null;
    }

    private static void mergeDevice(Map<String, Map<String, Object>> devices, Map<String, Object> candidate) {
        String key = (String) candidate.get("device_key");
        if (key == null || key.isBlank()) {
            return;
        }
        Map<String, Object> existing = devices.get(key);
        if (existing == null) {
            devices.put(key, candidate);
            return;
        }
        for (Map.Entry<String, Object> entry : candidate.entrySet()) {
            String entryKey = entry.getKey();
            Object value = entry.getValue();
            if (value == null) {
                continue;
            }
            Object current = existing.get(entryKey);
            if (current == null || (current instanceof String && ((String) current).isBlank())) {
                existing.put(entryKey, value);
            }
        }
    }

    private static String guessCategory(boolean isGateway, String iface) {
        if (isGateway) {
            return "Brama / router";
        }
        if (iface != null) {
            String lower = iface.toLowerCase(Locale.ROOT);
            if (lower.contains("wifi") || lower.contains("wlan")) {
                return "Urządzenie Wi-Fi";
            }
            if (lower.contains("eth") || lower.contains("lan")) {
                return "Urządzenie przewodowe";
            }
        }
        return "Urządzenie w sieci";
    }

    private record ParsedArpEntry(String ip, String mac, String kind, String interfaceName) {
    }
}

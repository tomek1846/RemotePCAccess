package pl.tomekf1846.Agent.Agent.System;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.net.DatagramPacket;
import java.net.DatagramSocket;
import java.net.InetAddress;
import java.util.ArrayList;
import java.util.Collection;
import java.util.HashSet;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Set;

public final class WakeOnLanManager {
    private WakeOnLanManager() {
    }

    public record WakeRequest(String displayName,
                              List<String> macAddresses,
                              List<String> localIps,
                              String publicIp,
                              int port) {
    }

    public record WakeResult(boolean success, String message, int packetsSent, int macCount) {
    }

    public static WakeRequest fromPayload(Map<String, Object> payload) {
        if (payload == null) {
            return null;
        }
        Map<String, Object> target = extractMap(payload.get("target"));

        List<String> macAddresses = mergeStringLists(
                extractStringList(payload.get("target_mac_addresses")),
                extractStringList(payload.get("mac_addresses")),
                extractStringList(target != null ? target.get("mac_addresses") : null)
        );

        List<String> localIps = mergeStringLists(
                extractStringList(payload.get("target_local_ips")),
                extractStringList(payload.get("local_ips")),
                extractStringList(target != null ? target.get("local_ips") : null)
        );

        String primaryLocalIp = sanitizeString(payload.get("target_local_ip"));
        if (primaryLocalIp == null && target != null) {
            primaryLocalIp = sanitizeString(target.get("local_ip"));
        }
        if (primaryLocalIp != null && !localIps.contains(primaryLocalIp)) {
            localIps.add(primaryLocalIp);
        }

        String displayName = sanitizeString(payload.get("target_display_name"));
        if (displayName == null && target != null) {
            displayName = sanitizeString(target.get("display_name"));
        }

        String publicIp = sanitizeString(payload.get("target_public_ip"));
        if (publicIp == null && target != null) {
            publicIp = sanitizeString(target.get("public_ip"));
        }

        int port = sanitizePort(payload.get("target_port"));
        if (port <= 0 && target != null) {
            port = sanitizePort(target.get("port"));
        }
        if (port <= 0) {
            port = 9;
        }

        return new WakeRequest(displayName, macAddresses, localIps, publicIp, port);
    }

    public static WakeResult dispatch(WakeRequest request) {
        if (request == null) {
            return new WakeResult(false, "Brak danych docelowych Wake-on-LAN.", 0, 0);
        }

        List<String> macs = request.macAddresses() != null ? request.macAddresses() : List.of();
        Set<String> normalizedMacs = new HashSet<>();
        for (String mac : macs) {
            String normalized = normalizeMac(mac);
            if (normalized != null) {
                normalizedMacs.add(normalized);
            }
        }
        if (normalizedMacs.isEmpty()) {
            return new WakeResult(false, "Brak prawidłowych adresów MAC do wysłania pakietu.", 0, 0);
        }

        Set<String> broadcastTargets = new LinkedHashSet<>();
        broadcastTargets.add("255.255.255.255");
        List<String> ips = request.localIps() != null
                ? request.localIps().stream().map(Object::toString).toList()
                : List.of();
        for (String ip : ips) {
            String broadcast = toBroadcastAddress(ip);
            if (broadcast != null) {
                broadcastTargets.add(broadcast);
            }
        }
        String publicIp = normalizeIpv4(request.publicIp());
        if (publicIp != null) {
            broadcastTargets.add(publicIp);
        }

        int packets = 0;
        int macCount = 0;
        for (String mac : normalizedMacs) {
            boolean macDelivered = false;
            byte[] packet = buildMagicPacket(mac);
            if (packet == null) {
                continue;
            }
            for (String target : broadcastTargets) {
                if (sendMagicPacket(packet, target, request.port())) {
                    macDelivered = true;
                    packets++;
                }
            }
            if (macDelivered) {
                macCount++;
            } else {
                // attempt default broadcast if nothing delivered yet
                if (sendMagicPacket(packet, "255.255.255.255", request.port())) {
                    packets++;
                    macCount++;
                }
            }
        }

        boolean success = macCount > 0;
        String label = request.displayName() != null ? request.displayName() : "komputera";
        String message;
        if (success) {
            message = String.format(Locale.ROOT, "Wysłano sygnał Wake-on-LAN do %d adresów MAC (%d pakietów) dla %s.",
                    macCount, packets, label);
            AgentLogger.log(LogCategory.TASK, message);
        } else {
            message = "Nie udało się wysłać sygnału Wake-on-LAN.";
            AgentLogger.log(LogCategory.WARNING, message);
        }
        return new WakeResult(success, message, packets, macCount);
    }

    private static boolean sendMagicPacket(byte[] packet, String address, int port) {
        if (packet == null || address == null || address.isBlank()) {
            return false;
        }
        try (DatagramSocket socket = new DatagramSocket()) {
            socket.setBroadcast(true);
            InetAddress target = InetAddress.getByName(address);
            DatagramPacket datagramPacket = new DatagramPacket(packet, packet.length, target, port);
            socket.send(datagramPacket);
            return true;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się wysłać pakietu Wake-on-LAN na adres " + address
                    + ": " + e.getMessage());
            return false;
        }
    }

    private static byte[] buildMagicPacket(String mac) {
        String normalized = normalizeMac(mac);
        if (normalized == null) {
            return null;
        }
        byte[] macBytes = parseMac(normalized);
        if (macBytes == null) {
            return null;
        }
        byte[] packet = new byte[6 + 16 * macBytes.length];
        for (int i = 0; i < 6; i++) {
            packet[i] = (byte) 0xFF;
        }
        for (int i = 6; i < packet.length; i += macBytes.length) {
            System.arraycopy(macBytes, 0, packet, i, macBytes.length);
        }
        return packet;
    }

    private static byte[] parseMac(String mac) {
        if (mac == null) {
            return null;
        }
        String sanitized = mac.replace("-", ":");
        String[] parts = sanitized.split(":");
        if (parts.length != 6) {
            return null;
        }
        byte[] bytes = new byte[6];
        try {
            for (int i = 0; i < 6; i++) {
                bytes[i] = (byte) Integer.parseInt(parts[i], 16);
            }
        } catch (NumberFormatException e) {
            return null;
        }
        return bytes;
    }

    private static String normalizeMac(String mac) {
        if (mac == null) {
            return null;
        }
        String trimmed = mac.trim();
        if (trimmed.isEmpty()) {
            return null;
        }

        String cleaned = trimmed.replaceAll("[^0-9A-Fa-f]", "");
        if (cleaned.length() != 12) {
            return null;
        }

        cleaned = cleaned.toUpperCase(Locale.ROOT);

        StringBuilder builder = new StringBuilder(17);
        for (int i = 0; i < cleaned.length(); i += 2) {
            if (i > 0) {
                builder.append(':');
            }
            builder.append(cleaned, i, i + 2);
        }
        return builder.toString();
    }

    private static String toBroadcastAddress(String ip) {
        String normalized = normalizeIpv4(ip);
        if (normalized == null) {
            return null;
        }
        String[] parts = normalized.split("\\.");
        if (parts.length != 4) {
            return null;
        }
        parts[3] = "255";
        return String.join(".", parts);
    }

    private static String normalizeIpv4(String ip) {
        if (ip == null) {
            return null;
        }
        String trimmed = ip.trim();
        if (trimmed.isEmpty()) {
            return null;
        }
        String[] parts = trimmed.split("\\.");
        if (parts.length != 4) {
            return null;
        }
        for (String part : parts) {
            try {
                int value = Integer.parseInt(part);
                if (value < 0 || value > 255) {
                    return null;
                }
            } catch (NumberFormatException e) {
                return null;
            }
        }
        return trimmed;
    }

    private static int sanitizePort(Object value) {
        if (value instanceof Number number) {
            int candidate = number.intValue();
            if (candidate > 0 && candidate <= 65535) {
                return candidate;
            }
        }
        if (value instanceof String text) {
            try {
                int candidate = Integer.parseInt(text.trim());
                if (candidate > 0 && candidate <= 65535) {
                    return candidate;
                }
            } catch (NumberFormatException ignored) {
            }
        }
        return -1;
    }

    private static String sanitizeString(Object value) {
        if (value == null) {
            return null;
        }
        if (value instanceof String text) {
            String trimmed = text.trim();
            return trimmed.isEmpty() ? null : trimmed;
        }
        if (value instanceof Number number) {
            return Objects.toString(number);
        }
        return null;
    }

    @SuppressWarnings("unchecked")
    private static Map<String, Object> extractMap(Object value) {
        if (value instanceof Map<?, ?> map) {
            try {
                return (Map<String, Object>) map;
            } catch (ClassCastException ignored) {
                return null;
            }
        }
        return null;
    }

    private static List<String> extractStringList(Object value) {
        List<String> result = new ArrayList<>();
        if (value == null) {
            return result;
        }
        if (value instanceof String text) {
            String trimmed = text.trim();
            if (!trimmed.isEmpty()) {
                result.add(trimmed);
            }
            return result;
        }
        if (value instanceof Collection<?> collection) {
            for (Object entry : collection) {
                String sanitized = sanitizeString(entry);
                if (sanitized != null) {
                    result.add(sanitized);
                }
            }
            return result;
        }
        if (value.getClass().isArray()) {
            int length = java.lang.reflect.Array.getLength(value);
            for (int i = 0; i < length; i++) {
                Object entry = java.lang.reflect.Array.get(value, i);
                String sanitized = sanitizeString(entry);
                if (sanitized != null) {
                    result.add(sanitized);
                }
            }
        }
        return result;
    }

    @SafeVarargs
    private static List<String> mergeStringLists(List<String>... lists) {
        Set<String> combined = new LinkedHashSet<>();
        for (List<String> list : lists) {
            if (list == null) {
                continue;
            }
            for (String entry : list) {
                if (entry != null && !entry.isBlank()) {
                    combined.add(entry.trim());
                }
            }
        }
        return new ArrayList<>(combined);
    }
}

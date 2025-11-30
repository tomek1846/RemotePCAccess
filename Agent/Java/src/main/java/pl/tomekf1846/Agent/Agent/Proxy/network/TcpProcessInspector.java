package pl.tomekf1846.Agent.Agent.Proxy.network;

import io.netty.channel.Channel;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.net.InetSocketAddress;
import java.net.SocketAddress;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Optional;
import java.util.concurrent.TimeUnit;

/**
 * Best-effort process resolver for inbound TCP connections handled by the proxy.
 * <p>
 * The implementation is Windows oriented and relies on {@code netstat} and {@code tasklist}
 * utilities to infer which process owns a socket that connected to the proxy. When the
 * lookup fails or runs on a non-Windows platform the methods quietly return an empty result.
 */
public final class TcpProcessInspector {

    public record ProcessDetails(String name, String path) {
        public static ProcessDetails empty() {
            return new ProcessDetails("", "");
        }

        public boolean isEmpty() {
            return (name == null || name.isBlank()) && (path == null || path.isBlank());
        }
    }

    public Optional<ProcessDetails> findProcess(Channel channel) {
        if (channel == null) {
            return Optional.empty();
        }
        return findProcess(channel.localAddress(), channel.remoteAddress());
    }

    public Optional<ProcessDetails> findProcess(SocketAddress local, SocketAddress remote) {
        if (!isWindows() || !(local instanceof InetSocketAddress localAddr)
                || !(remote instanceof InetSocketAddress remoteAddr)) {
            return Optional.empty();
        }

        Optional<Integer> pid = lookupPid(localAddr, remoteAddr);
        if (pid.isEmpty()) {
            return Optional.empty();
        }

        String name = lookupProcessName(pid.get());
        String path = lookupProcessPath(pid.get());
        if ((name == null || name.isBlank()) && (path == null || path.isBlank())) {
            return Optional.empty();
        }
        return Optional.of(new ProcessDetails(safeValue(name), safeValue(path)));
    }

    private Optional<Integer> lookupPid(InetSocketAddress local, InetSocketAddress remote) {
        List<String> lines = runCommand("netstat", "-ano", "-p", "tcp");
        if (lines.isEmpty()) {
            return Optional.empty();
        }

        String localHost = normalizeHost(local.getAddress().getHostAddress());
        String remoteHost = normalizeHost(remote.getAddress().getHostAddress());
        int localPort = local.getPort();
        int remotePort = remote.getPort();

        for (String line : lines) {
            NetstatEntry entry = NetstatEntry.parse(line);
            if (entry == null) {
                continue;
            }
            if (!"tcp".equals(entry.protocol)) {
                continue;
            }
            if (!entry.matches(localHost, localPort, remoteHost, remotePort)) {
                continue;
            }
            return Optional.of(entry.pid);
        }
        return Optional.empty();
    }

    private String lookupProcessName(int pid) {
        List<String> output = runCommand("cmd.exe", "/c", "tasklist /FI \"PID eq " + pid + "\" /FO CSV /NH");
        if (output.isEmpty()) {
            return "";
        }
        String line = output.get(0).trim();
        if (line.isEmpty() || line.startsWith("INFO:")) {
            return "";
        }
        String[] tokens = line.split(",");
        if (tokens.length == 0) {
            return "";
        }
        return stripQuotes(tokens[0]);
    }

    private String lookupProcessPath(int pid) {
        List<String> lines = runCommand("powershell.exe", "-NoProfile", "-Command",
                "(Get-Process -Id " + pid + " | Select-Object -First 1 -ExpandProperty Path)");
        if (lines.isEmpty()) {
            return "";
        }
        return lines.get(0).trim();
    }

    private static List<String> runCommand(String... command) {
        try {
            Process process = new ProcessBuilder(command)
                    .redirectErrorStream(true)
                    .start();
            boolean finished = process.waitFor(3, TimeUnit.SECONDS);
            if (!finished) {
                process.destroy();
                return List.of();
            }
            List<String> lines = new ArrayList<>();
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
            return lines;
        } catch (Exception e) {
            return List.of();
        }
    }

    private static boolean isWindows() {
        String os = System.getProperty("os.name", "").toLowerCase(Locale.ROOT);
        return os.contains("win");
    }

    private static String normalizeHost(String host) {
        if (host == null) {
            return "";
        }
        String normalized = host.trim();
        if (normalized.startsWith("[")) {
            normalized = normalized.substring(1);
        }
        if (normalized.endsWith("]")) {
            normalized = normalized.substring(0, normalized.length() - 1);
        }
        return normalized;
    }

    private static String stripQuotes(String value) {
        if (value == null) {
            return "";
        }
        String result = value.trim();
        if (result.startsWith("\"") && result.endsWith("\"")) {
            result = result.substring(1, result.length() - 1);
        }
        return result;
    }

    private static String safeValue(String value) {
        return value != null ? value : "";
    }

    private record NetstatEntry(String protocol, String localHost, int localPort, String remoteHost, int remotePort,
                                int pid) {
        static NetstatEntry parse(String line) {
            if (line == null || line.isBlank()) {
                return null;
            }
            String[] tokens = line.trim().split("\\s+");
            if (tokens.length < 5) {
                return null;
            }

            String protocol = tokens[0].toLowerCase(Locale.ROOT);
            Address local = Address.parse(tokens[1]);
            Address remote = Address.parse(tokens[2]);
            if (local == null || remote == null) {
                return null;
            }

            String pidToken = tokens[tokens.length - 1];
            int pid;
            try {
                pid = Integer.parseInt(pidToken);
            } catch (NumberFormatException e) {
                return null;
            }
            return new NetstatEntry(protocol, local.host, local.port, remote.host, remote.port, pid);
        }

        boolean matches(String expectedLocalHost, int expectedLocalPort, String expectedRemoteHost, int expectedRemotePort) {
            boolean localPortMatches = expectedLocalPort == localPort;
            boolean remotePortMatches = expectedRemotePort == remotePort;
            if (!localPortMatches || !remotePortMatches) {
                return false;
            }
            boolean localHostMatches = "0.0.0.0".equals(localHost) || "::".equals(localHost)
                    || expectedLocalHost.equalsIgnoreCase(localHost);
            boolean remoteHostMatches = "0.0.0.0".equals(remoteHost) || "::".equals(remoteHost)
                    || expectedRemoteHost.equalsIgnoreCase(remoteHost);
            return localHostMatches && remoteHostMatches;
        }

        private record Address(String host, int port) {
            static Address parse(String value) {
                if (value == null || value.isBlank()) {
                    return null;
                }
                String trimmed = value.trim();
                int colon = trimmed.lastIndexOf(':');
                if (colon <= 0 || colon == trimmed.length() - 1) {
                    return null;
                }
                String host = normalizeHost(trimmed.substring(0, colon));
                int port;
                try {
                    port = Integer.parseInt(trimmed.substring(colon + 1));
                } catch (NumberFormatException e) {
                    return null;
                }
                return new Address(host, port);
            }
        }
    }
}

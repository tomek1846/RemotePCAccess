package pl.tomekf1846;

import com.sun.management.OperatingSystemMXBean;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.lang.management.ManagementFactory;
import java.net.InetAddress;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.List;
import java.util.Map;

public class SystemInfo {

    public static Map<String, Object> collect() {
        System.out.println("[SystemInfo] Collecting local hardware information");
        Map<String, Object> map = new HashMap<>();

        String computerName = System.getenv("COMPUTERNAME");
        if (computerName == null) {
            try {
                computerName = InetAddress.getLocalHost().getHostName();
            } catch (Exception e) {
                computerName = "UNKNOWN";
            }
        }

        String cpu = readCpuModelWindows();
        String gpu = readGpuModelWindows();
        long ram = totalRamMb();
        String osName = System.getProperty("os.name", "UNKNOWN");
        String osVersion = System.getProperty("os.version", "");
        String osArch = System.getProperty("os.arch", "");
        String agentVersion = determineAgentVersion();

        map.put("computer_name", computerName);
        map.put("cpu", cpu);
        map.put("gpu", gpu);
        map.put("ram_mb", ram);
        map.put("os_name", osName);
        map.put("os_version", composeOsVersion(osVersion, osArch));
        map.put("os", buildOsDisplay(osName, osVersion, osArch));
        map.put("agent_version", agentVersion);
        map.put("collected_at", AgentTimestamps.now());

        System.out.println("[SystemInfo] Snapshot -> computer=" + computerName
                + ", cpu=" + cpu
                + ", gpu=" + gpu
                + ", ram_mb=" + ram
                + ", os=" + map.get("os"));

        return map;
    }

    private static String buildOsDisplay(String name, String version, String arch) {
        StringBuilder builder = new StringBuilder();
        if (name != null && !name.isBlank()) {
            builder.append(name.trim());
        }
        String composed = composeOsVersion(version, arch);
        if (!composed.isBlank()) {
            if (builder.length() > 0) {
                builder.append(' ');
            }
            builder.append(composed);
        }
        return builder.toString().trim();
    }

    private static String composeOsVersion(String version, String arch) {
        StringBuilder builder = new StringBuilder();
        if (version != null && !version.isBlank()) {
            builder.append(version.trim());
        }
        if (arch != null && !arch.isBlank()) {
            if (builder.length() > 0) {
                builder.append(' ');
            }
            builder.append('(').append(arch.trim()).append(')');
        }
        return builder.toString();
    }

    private static String determineAgentVersion() {
        Package pkg = SystemInfo.class.getPackage();
        if (pkg != null && pkg.getImplementationVersion() != null) {
            return pkg.getImplementationVersion();
        }
        String envVersion = System.getenv("SYSTEMINFO_AGENT_VERSION");
        if (envVersion != null && !envVersion.isBlank()) {
            return envVersion.trim();
        }
        return "dev";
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
        return "UNKNOWN";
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
        return "UNKNOWN";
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

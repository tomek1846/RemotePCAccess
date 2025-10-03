package pl.tomekf1846;

import com.sun.management.OperatingSystemMXBean;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.lang.management.ManagementFactory;
import java.net.InetAddress;
import java.nio.charset.StandardCharsets;
import java.util.HashMap;
import java.util.Map;

public class SystemInfo {
    public static Map<String, Object> collect() {
        Map<String, Object> map = new HashMap<>();

        String computerName = System.getenv("COMPUTERNAME");
        if (computerName == null) {
            try { computerName = InetAddress.getLocalHost().getHostName(); }
            catch (Exception e) { computerName = "UNKNOWN"; }
        }

        String cpu = readCpuModelWindows();

        long ram = totalRamMb();

        map.put("computer_name", computerName);
        map.put("cpu", cpu);
        map.put("ram_mb", ram);

        return map;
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

    private static long totalRamMb() {
        try {
            OperatingSystemMXBean os = (OperatingSystemMXBean) ManagementFactory.getOperatingSystemMXBean();
            return os.getTotalMemorySize() / (1024 * 1024);
        } catch (Exception e) {
            return 0;
        }
    }
}
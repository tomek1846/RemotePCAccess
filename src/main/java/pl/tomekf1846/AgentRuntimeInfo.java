package pl.tomekf1846;

import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStreamReader;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;

public final class AgentRuntimeInfo {
    private static final String STARTUP_SHORTCUT_PRIMARY = "Systeminfo Agent.lnk";
    private static final String STARTUP_SHORTCUT_FALLBACK = "SysInfo.lnk";

    private AgentRuntimeInfo() {
    }

    public static Map<String, Object> collect() {
        Map<String, Object> data = new HashMap<>();
        data.put("agent_is_admin", isRunningAsAdmin());
        data.put("agent_autostart_enabled", isAutostartEnabled());
        return data;
    }

    public static boolean isRunningAsAdmin() {
        Process process = null;
        try {
            process = new ProcessBuilder("cmd.exe", "/c", "net session")
                    .redirectErrorStream(true)
                    .start();

            try (BufferedReader reader = new BufferedReader(new InputStreamReader(process.getInputStream()))) {
                while (reader.readLine() != null) {
                    // consume output
                }
            }

            int exitCode = process.waitFor();
            return exitCode == 0;
        } catch (IOException | InterruptedException e) {
            if (e instanceof InterruptedException) {
                Thread.currentThread().interrupt();
            }
            return false;
        } finally {
            if (process != null) {
                process.destroy();
            }
        }
    }

    public static boolean isAutostartEnabled() {
        String appData = System.getenv().getOrDefault("APPDATA", "");
        if (appData.isBlank()) {
            return false;
        }

        try {
            Path startupDir = Path.of(appData, "Microsoft", "Windows", "Start Menu", "Programs", "Startup");
            if (!Files.isDirectory(startupDir)) {
                return false;
            }

            if (Files.exists(startupDir.resolve(STARTUP_SHORTCUT_PRIMARY))) {
                return true;
            }

            return Files.exists(startupDir.resolve(STARTUP_SHORTCUT_FALLBACK));
        } catch (Exception e) {
            return false;
        }
    }

    public static boolean requestElevationPrompt() {
        String message = "Nadaj agentowi Systeminfo uprawnienia administratora.";
        String script = String.format(Locale.ROOT,
                "Start-Process -FilePath 'cmd.exe' -Verb RunAs -ArgumentList '/c','title Systeminfo Agent && echo %s && timeout /T 8'",
                message.replace("'", ""));

        try {
            new ProcessBuilder("powershell.exe", "-NoProfile", "-Command", script).start();
            return true;
        } catch (IOException e) {
            return false;
        }
    }
}
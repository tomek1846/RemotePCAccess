package pl.tomekf1846.Agent.Agent.Runtime;

import org.jetbrains.annotations.NotNull;
import pl.tomekf1846.Agent.Main;
import pl.tomekf1846.Agent.Agent.System.AgentFeatureToggles;
import pl.tomekf1846.Agent.Agent.System.InputLockManager;

import java.io.BufferedReader;
import java.io.File;
import java.io.IOException;
import java.io.InputStreamReader;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.TimeUnit;

public final class AgentRuntimeInfo {

    private AgentRuntimeInfo() {
    }

    public static Map<String, Object> collect() {
        Map<String, Object> data = new HashMap<>();
        data.put("agent_is_admin", isRunningAsAdmin());
        data.put("agent_autostart_enabled", isAutostartEnabled());
        data.put("screen_streaming_enabled", isScreenStreamingEnabled());
        data.put("locks", InputLockManager.getInstance().toPayload());
        return data;
    }

    public static String detectActiveUser() {
        String envUser = sanitizeUserName(System.getenv("USERNAME"));
        if (envUser != null) {
            return envUser;
        }

        String propertyUser = sanitizeUserName(System.getProperty("user.name"));
        if (propertyUser != null) {
            return propertyUser;
        }

        String whoami = sanitizeUserName(runCommandFirstLine("whoami"));
        if (whoami != null) {
            return whoami;
        }

        return "Żaden użytkownik nie jest zalogowany";
    }

    public static Path findAgentBinary() {
        return locateAgentJar();
    }

    public static boolean isScreenStreamingEnabled() {
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.SCREEN_STREAMING)) {
            return false;
        }
        String systemProperty = System.getProperty("remoteaccessor.media.streaming.enabled");
        if (systemProperty != null) {
            return parseBooleanFlag(systemProperty);
        }
        String environmentVariable = System.getenv("REMOTEACCESOR_MEDIA_STREAMING_ENABLED");
        if (environmentVariable != null) {
            return parseBooleanFlag(environmentVariable);
        }
        return true;
    }

    public static boolean isRunningAsAdmin() {
        Process process = null;
        try {
            process = new ProcessBuilder("cmd.exe", "/c", "net session")
                    .redirectErrorStream(true)
                    .start();

            try (BufferedReader reader = new BufferedReader(new InputStreamReader(process.getInputStream()))) {
                while (reader.readLine() != null) {
                    /* Consume output. */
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
        return AutostartManager.detect().enabled();
    }

    public static boolean requestElevationPrompt() {
        if (isRunningAsAdmin()) {
            return true;
        }

        Path javaExecutable = locateJavaExecutable();
        Path agentJar = locateAgentJar();

        if (javaExecutable != null && agentJar != null) {
            String script = getString(agentJar, javaExecutable);

            try {
                Process process = new ProcessBuilder("powershell.exe", "-NoProfile", "-WindowStyle", "Hidden", "-Command", script)
                        .start();
                boolean success = waitForElevationProcess(process);
                if (success) {
                    scheduleGracefulExit();
                    return true;
                }
            } catch (IOException e) {
                /* Fall back to legacy prompt. */
            }
        }
        return false;
    }

    private static @NotNull String getString(Path agentJar, Path javaExecutable) {
        Path workingDir = agentJar.getParent();
        String workingDirString = workingDir != null ? workingDir.toString() : agentJar.toString();

        return String.format(Locale.ROOT,
                "$java='%s';$jar='%s';$dir='%s';Start-Process -FilePath $java -ArgumentList @('-jar', $jar) -Verb RunAs -WorkingDirectory $dir -WindowStyle Hidden",
                escapeForSingleQuotes(javaExecutable.toString()),
                escapeForSingleQuotes(agentJar.toString()),
                escapeForSingleQuotes(workingDirString));
    }

    private static boolean waitForElevationProcess(Process process) {
        if (process == null) {
            return false;
        }
        try {
            boolean finished = process.waitFor(30, TimeUnit.SECONDS);
            if (!finished) {
                process.destroy();
                process.waitFor(5, TimeUnit.SECONDS);
                return false;
            }
            int exitCode = process.exitValue();
            if (exitCode == 0) {
                return true;
            }
            if (exitCode == 1223) {
                System.out.println("[AgentRuntimeInfo] Elevation prompt cancelled by user.");
            } else {
                System.out.println("[AgentRuntimeInfo] Elevation process exited with code " + exitCode + ".");
            }
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
        return false;
    }

    private static void scheduleGracefulExit() {
        new Thread(() -> {
            try {
                Thread.sleep(5_000L);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
            }
            System.exit(0);
        }, "AgentElevationExit").start();
    }

    public static Path findJavaExecutable() {
        return locateJavaExecutable();
    }

    private static String runCommandFirstLine(String... command) {
        if (command == null || command.length == 0) {
            return null;
        }

        Process process = null;
        try {
            process = new ProcessBuilder(command)
                    .redirectErrorStream(true)
                    .start();

            try (BufferedReader reader = new BufferedReader(new InputStreamReader(process.getInputStream(), StandardCharsets.UTF_8))) {
                String line;
                while ((line = reader.readLine()) != null) {
                    String trimmed = line.trim();
                    if (!trimmed.isEmpty()) {
                        return trimmed;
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

        return null;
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

    private static Path locateJavaExecutable() {
        String javaHome = System.getProperty("java.home");
        if (javaHome == null || javaHome.isBlank()) {
            return null;
        }

        Path javaw = Path.of(javaHome, "bin", "javaw.exe");
        if (Files.isRegularFile(javaw)) {
            return javaw;
        }

        Path javaExe = Path.of(javaHome, "bin", "java.exe");
        if (Files.isRegularFile(javaExe)) {
            return javaExe;
        }

        return null;
    }

    private static Path locateAgentJar() {
        try {
            var codeSource = Main.class.getProtectionDomain().getCodeSource();
            if (codeSource != null) {
                Path location = Path.of(codeSource.getLocation().toURI());
                if (Files.isRegularFile(location)) {
                    return location;
                }
            }
        } catch (Exception ignored) {
        }

        String classPath = System.getProperty("java.class.path");
        if (classPath != null && !classPath.isBlank()) {
            for (String entry : classPath.split(File.pathSeparator)) {
                if (entry.isBlank()) {
                    continue;
                }
                Path candidate = Path.of(entry.trim());
                if (Files.isRegularFile(candidate)
                        && entry.toLowerCase(Locale.ROOT).endsWith(".jar")) {
                    return candidate;
                }
            }
        }

        return null;
    }

    private static String escapeForSingleQuotes(String value) {
        return value.replace("'", "''");
    }

    private static boolean parseBooleanFlag(String value) {
        if (value == null) {
            return false;
        }
        String normalized = value.trim().toLowerCase(Locale.ROOT);
        return normalized.equals("1")
                || normalized.equals("true")
                || normalized.equals("yes")
                || normalized.equals("on");
    }
}

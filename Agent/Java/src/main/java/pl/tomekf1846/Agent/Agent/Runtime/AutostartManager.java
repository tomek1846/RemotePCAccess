package pl.tomekf1846.Agent.Agent.Runtime;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Shell.PowershellRunner;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Locale;

public final class AutostartManager {
    private static final String SHORTCUT_PRIMARY = "RemoteAccessor Agent.lnk";
    private static final String SHORTCUT_FALLBACK = "SysInfo.lnk";
    private static final String TASK_NAME = "RemoteAccessorAgentAutostart";

    private AutostartManager() {
    }

    public enum Mode {
        USER,
        ADMIN,
        DISABLED
    }

    public record Status(boolean enabled, Mode mode) {
    }

    public record Result(boolean success, String message) {
    }

    public static Status detect() {
        try {
            if (hasAdminScheduledTask()) {
                return new Status(true, Mode.ADMIN);
            }
            if (hasStartupShortcut()) {
                return new Status(true, Mode.USER);
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Autostart detection failed: " + e.getMessage(), e);
        }
        return new Status(false, Mode.DISABLED);
    }

    public static Result configure(Mode mode) {
        if (mode == null) {
            return new Result(false, "Nie wybrano trybu autostartu.");
        }

        try {
            if (mode == Mode.DISABLED) {
                return disableAutostart();
            }
            if (mode == Mode.ADMIN) {
                return enableAdminMode();
            }
            return enableUserMode();
        } catch (IOException e) {
            AgentLogger.log(LogCategory.ERROR, "Autostart configuration I/O error: " + e.getMessage(), e);
            return new Result(false, "Błąd operacji na plikach autostartu.");
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            return new Result(false, "Operacja została przerwana.");
        }
    }

    private static Result disableAutostart() {
        cleanupScheduledTask();
        removeStartupShortcuts();

        Status status = detect();
        if (!status.enabled()) {
            return new Result(true, "Autostart został wyłączony.");
        }
        return new Result(false, "Nie udało się potwierdzić wyłączenia autostartu.");
    }

    private static Result enableUserMode() throws IOException, InterruptedException {
        Path startupDir = resolveStartupDirectory();
        if (startupDir == null) {
            return new Result(false, "Nie udało się odnaleźć katalogu autostartu.");
        }

        Path javaExecutable = AgentRuntimeInfo.findJavaExecutable();
        if (javaExecutable == null) {
            return new Result(false, "Nie odnaleziono środowiska Java.");
        }

        Path agentJar = AgentRuntimeInfo.findAgentBinary();
        if (agentJar == null) {
            return new Result(false, "Nie odnaleziono pliku agenta.");
        }

        cleanupScheduledTask();
        removeStartupShortcuts();

        String command = buildUserShortcutCommand(startupDir, javaExecutable, agentJar);
        PowershellRunner.Result result = PowershellRunner.runCommand(command);
        if (!result.isSuccess()) {
            return new Result(false, extractMessage(result.output()));
        }

        Status status = detect();
        if (status.enabled() && status.mode() == Mode.USER) {
            return new Result(true, "Autostart został ustawiony dla bieżącego użytkownika.");
        }
        return new Result(false, "Nie udało się potwierdzić konfiguracji autostartu.");
    }

    private static Result enableAdminMode() throws IOException, InterruptedException {
        if (!AgentRuntimeInfo.isRunningAsAdmin()) {
            return new Result(false, "Agent nie posiada uprawnień administratora.");
        }

        Path javaExecutable = AgentRuntimeInfo.findJavaExecutable();
        if (javaExecutable == null) {
            return new Result(false, "Nie odnaleziono środowiska Java.");
        }

        Path agentJar = AgentRuntimeInfo.findAgentBinary();
        if (agentJar == null) {
            return new Result(false, "Nie odnaleziono pliku agenta.");
        }

        cleanupScheduledTask();
        removeStartupShortcuts();

        String script = buildAdminTaskScript(javaExecutable, agentJar);
        PowershellRunner.Result result = PowershellRunner.runCommand(script);
        if (!result.isSuccess()) {
            return new Result(false, extractMessage(result.output()));
        }

        Status status = detect();
        if (status.enabled() && status.mode() == Mode.ADMIN) {
            return new Result(true, "Autostart administratora został skonfigurowany jako usługa systemowa.");
        }
        return new Result(false, "Nie udało się potwierdzić konfiguracji autostartu administratora.");
    }

    private static void cleanupScheduledTask() {
        String script = String.format(Locale.ROOT,
                "try { Unregister-ScheduledTask -TaskName '%s' -Confirm:$false -ErrorAction SilentlyContinue } catch { }",
                escape(TASK_NAME));
        runSilently(script);
    }

    private static boolean hasAdminScheduledTask() throws IOException, InterruptedException {
        String script = String.format(Locale.ROOT,
                "$task = Get-ScheduledTask -TaskName '%s' -ErrorAction SilentlyContinue; " +
                        "if ($task -and $task.Principal -and $task.Principal.UserId -eq 'SYSTEM') { exit 0 } else { exit 1 }",
                escape(TASK_NAME));
        PowershellRunner.Result result = PowershellRunner.runCommand(script);
        return result.isSuccess();
    }

    private static void removeStartupShortcuts() {
        Path startupDir = resolveStartupDirectory();
        if (startupDir == null) {
            return;
        }
        String script = String.format(Locale.ROOT,
                "$startup='%s'; if (-not [string]::IsNullOrWhiteSpace($startup)) { " +
                        "$primary = Join-Path $startup '%s'; " +
                        "$legacy = Join-Path $startup '%s'; " +
                        "Remove-Item -Path $primary -ErrorAction SilentlyContinue; " +
                        "Remove-Item -Path $legacy -ErrorAction SilentlyContinue; }",
                escape(startupDir.toString()),
                escape(SHORTCUT_PRIMARY),
                escape(SHORTCUT_FALLBACK));
        runSilently(script);
    }

    private static boolean hasStartupShortcut() {
        Path startupDir = resolveStartupDirectory();
        if (startupDir == null || !Files.isDirectory(startupDir)) {
            return false;
        }
        return Files.exists(startupDir.resolve(SHORTCUT_PRIMARY))
                || Files.exists(startupDir.resolve(SHORTCUT_FALLBACK));
    }

    private static Path resolveStartupDirectory() {
        String appData = System.getenv().getOrDefault("APPDATA", "");
        if (appData.isBlank()) {
            return null;
        }
        try {
            Path path = Path.of(appData, "Microsoft", "Windows", "Start Menu", "Programs", "Startup");
            return Files.isDirectory(path) ? path : null;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Failed to resolve startup directory: " + e.getMessage(), e);
            return null;
        }
    }

    private static String buildUserShortcutCommand(Path startupDir, Path javaExecutable, Path agentJar) {
        String workingDir = agentJar.getParent() != null ? agentJar.getParent().toString() : agentJar.toString();
        String shortcutPath = startupDir.resolve(SHORTCUT_PRIMARY).toString();
        String iconLocation = agentJar + ",0";

        return String.format(Locale.ROOT,
                "try { " +
                        "$shell = New-Object -ComObject WScript.Shell; " +
                        "$shortcut = $shell.CreateShortcut('%s'); " +
                        "$shortcut.TargetPath = '%s'; " +
                        "$shortcut.Arguments = '%s'; " +
                        "$shortcut.WorkingDirectory = '%s'; " +
                        "$shortcut.IconLocation = '%s'; " +
                        "$shortcut.WindowStyle = 7; " +
                        "$shortcut.Save(); " +
                        "exit 0; } catch { Write-Error $_.Exception.Message; exit 1 }",
                escape(shortcutPath),
                escape(javaExecutable.toString()),
                escape("-jar \"" + agentJar + "\""),
                escape(workingDir),
                escape(iconLocation));
    }

    private static String buildAdminTaskScript(Path javaExecutable, Path agentJar) {
        String workingDir = agentJar.getParent() != null ? agentJar.getParent().toString() : agentJar.toString();
        return String.format(Locale.ROOT,
                "$name='%s';" +
                        "$exe='%s';" +
                        "$args='-jar \"%s\"';" +
                        "$work='%s';" +
                        "$action = New-ScheduledTaskAction -Execute $exe -Argument $args -WorkingDirectory $work;" +
                        "$trigger = New-ScheduledTaskTrigger -AtStartup;" +
                        "$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries " +
                        "-MultipleInstances Parallel -RestartCount 10 -RestartInterval (New-TimeSpan -Minutes 1) " +
                        "-ExecutionTimeLimit (New-TimeSpan -Hours 12);" +
                        "$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest;" +
                        "Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings " +
                        "-Principal $principal -Force;",
                escape(TASK_NAME),
                escape(javaExecutable.toString()),
                escape(agentJar.toString()),
                escape(workingDir));
    }

    private static void runSilently(String script) {
        try {
            PowershellRunner.runCommand(script);
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING, "Cleanup PowerShell I/O error: " + e.getMessage(), e);
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }

    private static String escape(String value) {
        return value.replace("'", "''");
    }

    private static String extractMessage(String output) {
        if (output == null) {
            return "Operacja nie powiodła się.";
        }
        String trimmed = output.trim();
        if (trimmed.isEmpty()) {
            return "Operacja nie powiodła się.";
        }
        if (trimmed.length() > 400) {
            return trimmed.substring(0, 400) + "...";
        }
        return trimmed;
    }
}

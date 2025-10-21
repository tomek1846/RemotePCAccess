package pl.tomekf1846.Agent.Runtime;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Shell.PowershellRunner;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Locale;

public final class AutostartManager {
    private static final String SHORTCUT_PRIMARY = "RemoteAccesor Agent.lnk";
    private static final String SHORTCUT_FALLBACK = "SysInfo.lnk";
    private static final String TASK_NAME = "RemoteAccesorAgentAutostart";

    private AutostartManager() {
    }

    public enum Mode {
        USER,
        ADMIN
    }

    public record Status(boolean enabled, Mode mode) {
        public boolean isAdmin() {
            return enabled && mode == Mode.ADMIN;
        }
    }

    public record Result(boolean success, String message) {
    }

    public static Status detect() {
        try {
            if (hasScheduledTask()) {
                return new Status(true, Mode.ADMIN);
            }
            if (hasStartupShortcut()) {
                return new Status(true, Mode.USER);
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Autostart detection failed: " + e.getMessage(), e);
        }
        return new Status(false, null);
    }

    public static Result configure(Mode mode) {
        if (mode == null) {
            return new Result(false, "Nie wybrano trybu autostartu.");
        }

        if (mode == Mode.ADMIN && !AgentRuntimeInfo.isRunningAsAdmin()) {
            return new Result(false, "Agent nie posiada uprawnień administratora.");
        }

        try {
            return mode == Mode.ADMIN ? enableAdminMode() : enableUserMode();
        } catch (IOException e) {
            AgentLogger.log(LogCategory.ERROR, "Autostart configuration I/O error: " + e.getMessage(), e);
            return new Result(false, "Błąd operacji na plikach autostartu.");
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            return new Result(false, "Operacja została przerwana.");
        }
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
        Path javaExecutable = AgentRuntimeInfo.findJavaExecutable();
        if (javaExecutable == null) {
            return new Result(false, "Nie odnaleziono środowiska Java.");
        }

        Path agentJar = AgentRuntimeInfo.findAgentBinary();
        if (agentJar == null) {
            return new Result(false, "Nie odnaleziono pliku agenta.");
        }

        removeStartupShortcuts();

        String command = buildScheduledTaskCommand(javaExecutable, agentJar);
        PowershellRunner.Result result = PowershellRunner.runCommand(command);
        if (!result.isSuccess()) {
            return new Result(false, extractMessage(result.output()));
        }

        Status status = detect();
        if (status.enabled() && status.mode() == Mode.ADMIN) {
            return new Result(true, "Zarejestrowano zadanie autostartu z uprawnieniami administratora.");
        }
        return new Result(false, "Nie udało się potwierdzić utworzenia zadania autostartu.");
    }

    private static void cleanupScheduledTask() {
        String script = String.format(Locale.ROOT,
                "try { Unregister-ScheduledTask -TaskName '%s' -Confirm:\$false -ErrorAction SilentlyContinue } catch { }",
                escape(TASK_NAME));
        runSilently(script);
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

    private static boolean hasScheduledTask() {
        Path tasksPath = resolveTaskPath();
        return tasksPath != null && Files.exists(tasksPath);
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

    private static Path resolveTaskPath() {
        String systemRoot = System.getenv().getOrDefault("SystemRoot", "");
        if (systemRoot.isBlank()) {
            systemRoot = System.getenv().getOrDefault("WINDIR", "C:\\Windows");
        }
        try {
            return Path.of(systemRoot, "System32", "Tasks", TASK_NAME);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Failed to resolve task path: " + e.getMessage(), e);
            return null;
        }
    }

    private static String buildUserShortcutCommand(Path startupDir, Path javaExecutable, Path agentJar) {
        String workingDir = agentJar.getParent() != null ? agentJar.getParent().toString() : agentJar.toString();
        String shortcutPath = startupDir.resolve(SHORTCUT_PRIMARY).toString();
        String iconLocation = agentJar.toString() + ",0";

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

    private static String buildScheduledTaskCommand(Path javaExecutable, Path agentJar) {
        String workingDir = agentJar.getParent() != null ? agentJar.getParent().toString() : agentJar.toString();
        String arguments = "-jar \"" + agentJar + "\"";

        return String.format(Locale.ROOT,
                "try { " +
                        "Import-Module ScheduledTasks -ErrorAction SilentlyContinue | Out-Null; " +
                        "Unregister-ScheduledTask -TaskName '%s' -Confirm:\$false -ErrorAction SilentlyContinue | Out-Null; " +
                        "$startup = [Environment]::GetFolderPath('Startup'); " +
                        "if (-not [string]::IsNullOrWhiteSpace($startup)) { " +
                        "$primary = Join-Path $startup '%s'; " +
                        "$legacy = Join-Path $startup '%s'; " +
                        "Remove-Item -Path $primary -ErrorAction SilentlyContinue; " +
                        "Remove-Item -Path $legacy -ErrorAction SilentlyContinue; } " +
                        "$action = New-ScheduledTaskAction -Execute '%s' -Argument '%s' -WorkingDirectory '%s'; " +
                        "$trigger = New-ScheduledTaskTrigger -AtLogOn; " +
                        "$principal = New-ScheduledTaskPrincipal -UserId $env:USERNAME -LogonType Interactive -RunLevel Highest; " +
                        "$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable; " +
                        "Register-ScheduledTask -TaskName '%s' -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null; " +
                        "exit 0; } catch { Write-Error $_.Exception.Message; exit 1 }",
                escape(TASK_NAME),
                escape(SHORTCUT_PRIMARY),
                escape(SHORTCUT_FALLBACK),
                escape(javaExecutable.toString()),
                escape(arguments),
                escape(workingDir),
                escape(TASK_NAME));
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

package pl.tomekf1846.Agent.Agent.System;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Shell.PowershellRunner;

import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStreamReader;
import java.nio.charset.StandardCharsets;
import java.util.Locale;
import java.util.concurrent.TimeUnit;

public final class UserSessionManager {
    private UserSessionManager() {
    }

    public enum CredentialType {
        PASSWORD,
        PIN,
        NONE;

        public static CredentialType fromString(String value) {
            if (value == null) {
                return PASSWORD;
            }
            String normalized = value.trim().toLowerCase(Locale.ROOT);
            return switch (normalized) {
                case "pin" -> PIN;
                case "none", "brak" -> NONE;
                default -> PASSWORD;
            };
        }

        public boolean requiresSecret() {
            return this != NONE;
        }
    }

    public record Result(boolean success, String message) {
    }

    public static Result logoutCurrentUser() throws Exception {
        ensureWindows();
        Process process = new ProcessBuilder("shutdown", "/l", "/f")
                .redirectErrorStream(true)
                .start();
        boolean finished = process.waitFor(10, TimeUnit.SECONDS);
        if (!finished) {
            process.destroyForcibly();
            throw new IllegalStateException("Polecenie wylogowania przekroczyło limit czasu.");
        }
        int exitCode = process.exitValue();
        if (exitCode != 0) {
            String output = readProcessOutput(process);
            if (output.isBlank()) {
                output = "Polecenie shutdown zakończyło się kodem " + exitCode + '.';
            }
            throw new IllegalStateException(output.trim());
        }

        AgentLogger.log(LogCategory.TASK, "Wylogowywanie bieżącej sesji użytkownika zostało zainicjowane.");
        return new Result(true, "Wylogowywanie zostało zainicjowane.");
    }

    public static Result loginUser(String username, String credential, CredentialType credentialType) throws Exception {
        ensureWindows();
        String sanitizedUser = sanitizeUser(username);
        if (sanitizedUser == null) {
            throw new IllegalArgumentException("Nazwa użytkownika nie może być pusta.");
        }
        CredentialType resolvedType = credentialType != null ? credentialType : CredentialType.PASSWORD;
        String secret = credential;
        if (secret == null) {
            secret = "";
        }
        if (resolvedType.requiresSecret() && secret.trim().isEmpty()) {
            throw new IllegalArgumentException("Dla wybranego typu logowania wymagane jest hasło lub PIN.");
        }

        AgentLogger.log(LogCategory.TASK, "Próba zdalnego logowania użytkownika '" + sanitizedUser
                + "' (typ danych: " + resolvedType.name().toLowerCase(Locale.ROOT) + ")");

        String script = buildLoginScript(sanitizedUser, secret);
        PowershellRunner.Result result;
        try {
            result = PowershellRunner.runCommand(script);
        } catch (IOException | InterruptedException e) {
            if (e instanceof InterruptedException) {
                Thread.currentThread().interrupt();
            }
            throw new IllegalStateException("Nie udało się uruchomić polecenia logowania: " + e.getMessage(), e);
        }

        if (!result.isSuccess()) {
            String output = result.output();
            if (output == null || output.trim().isEmpty()) {
                output = "Polecenie PowerShell zakończyło się kodem " + result.exitCode() + '.';
            }
            throw new IllegalStateException(output.trim());
        }

        return new Result(true, "Rozpoczęto logowanie użytkownika " + sanitizedUser + '.');
    }

    private static String buildLoginScript(String username, String credential) {
        String userLiteral = toPowerShellString(username);
        String secretLiteral = toPowerShellString(credential);
        String explorerLiteral = toPowerShellString("explorer.exe");
        String cmdLiteral = toPowerShellString("cmd.exe");

        return String.join(" ",
                "$ErrorActionPreference = 'Stop';",
                "$user = " + userLiteral + ';',
                "$password = " + secretLiteral + ';',
                "$secure = ConvertTo-SecureString $password -AsPlainText -Force;",
                "$credential = New-Object System.Management.Automation.PSCredential ($user, $secure);",
                "$shell = Join-Path $env:SystemRoot 'System32';",
                "$explorerPath = Join-Path $env:SystemRoot " + explorerLiteral + ';',
                "if (-not (Test-Path $explorerPath)) { $explorerPath = " + explorerLiteral + " }",
                "try {",
                "    Start-Process -FilePath $explorerPath -Credential $credential -LoadUserProfile | Out-Null;",
                "} catch {",
                "    $cmdPath = Join-Path $shell " + cmdLiteral + ';',
                "    if (-not (Test-Path $cmdPath)) { $cmdPath = " + cmdLiteral + " }",
                "    Start-Process -FilePath $cmdPath -Credential $credential -ArgumentList '/c','exit' -LoadUserProfile | Out-Null;",
                "}",
                "Start-Sleep -Milliseconds 250;",
                "Write-Output 'OK'"
        );
    }

    private static String toPowerShellString(String value) {
        String text = value != null ? value : "";
        return "'" + text.replace("'", "''") + "'";
    }

    private static void ensureWindows() {
        String os = System.getProperty("os.name", "");
        if (os == null || !os.toLowerCase(Locale.ROOT).contains("windows")) {
            throw new UnsupportedOperationException("Zdalne logowanie i wylogowywanie użytkowników jest obsługiwane tylko w systemie Windows.");
        }
    }

    private static String sanitizeUser(String value) {
        if (value == null) {
            return null;
        }
        String trimmed = value.trim();
        return trimmed.isEmpty() ? null : trimmed;
    }

    private static String readProcessOutput(Process process) {
        StringBuilder builder = new StringBuilder();
        try (BufferedReader reader = new BufferedReader(new InputStreamReader(process.getInputStream(), StandardCharsets.UTF_8))) {
            String line;
            while ((line = reader.readLine()) != null) {
                if (!line.isBlank()) {
                    if (builder.length() > 0) {
                        builder.append('\n');
                    }
                    builder.append(line.trim());
                }
            }
        } catch (IOException ignored) {
        }
        return builder.toString();
    }
}

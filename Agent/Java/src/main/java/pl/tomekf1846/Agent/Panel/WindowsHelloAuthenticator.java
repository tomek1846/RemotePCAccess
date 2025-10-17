package pl.tomekf1846.Agent.Panel;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Objects;
import java.util.concurrent.TimeUnit;

/**
 * Performs Windows Hello authentication by invoking the Windows Runtime API
 * through a PowerShell helper script. The script asks the user to verify their
 * identity using the Windows Hello prompt and returns a well-defined exit code
 * that is mapped to {@link Status} values.
 */
final class WindowsHelloAuthenticator {
    private static final long COMMAND_TIMEOUT_MILLIS = TimeUnit.MINUTES.toMillis(2);
    private static final String AUTH_PROMPT = "Potwierdź swoją tożsamość w Panelu Agenta";
    private static final String POWERSHELL_SCRIPT =
            "& {" +
            " [Windows.Security.Credentials.UI.UserConsentVerifier, Windows, ContentType = WindowsRuntime] | Out-Null;" +
            " $availability = [Windows.Security.Credentials.UI.UserConsentVerifier]::CheckAvailabilityAsync().GetAwaiter().GetResult();" +
            " switch ($availability) {" +
            "  ([Windows.Security.Credentials.UI.UserConsentVerifierAvailability]::Available) {" +
            "      $result = [Windows.Security.Credentials.UI.UserConsentVerifier]::RequestVerificationAsync('" + AUTH_PROMPT + "').GetAwaiter().GetResult();" +
            "      switch ($result) {" +
            "          ([Windows.Security.Credentials.UI.UserConsentVerificationResult]::Verified) { exit 0 }" +
            "          ([Windows.Security.Credentials.UI.UserConsentVerificationResult]::Canceled) { exit 20 }" +
            "          ([Windows.Security.Credentials.UI.UserConsentVerificationResult]::DeviceBusy) { exit 10 }" +
            "          ([Windows.Security.Credentials.UI.UserConsentVerificationResult]::Retry) { exit 11 }" +
            "          ([Windows.Security.Credentials.UI.UserConsentVerificationResult]::Timeout) { exit 12 }" +
            "          default { exit 1 }" +
            "      }" +
            "  }" +
            "  ([Windows.Security.Credentials.UI.UserConsentVerifierAvailability]::DeviceBusy) { exit 10 }" +
            "  default { exit 2 }" +
            " }" +
            "}";
    private static final List<String> POWERSHELL_EXECUTABLES = List.of("powershell.exe", "pwsh.exe");

    boolean isSupported() {
        String os = System.getProperty("os.name", "").toLowerCase(Locale.ROOT);
        return os.contains("windows");
    }

    Result authenticate() {
        if (!isSupported()) {
            return new Result(Status.UNAVAILABLE, "System operacyjny nie wspiera Windows Hello");
        }

        for (String executable : POWERSHELL_EXECUTABLES) {
            Result result = runAuthenticationCommand(executable);
            if (result.status() != Status.ERROR || !Objects.equals(result.diagnostic(), executable + " not found")) {
                return result;
            }
        }

        return new Result(Status.ERROR, "Nie znaleziono środowiska PowerShell");
    }

    private Result runAuthenticationCommand(String executable) {
        List<String> command = new ArrayList<>();
        command.add(executable);
        command.add("-NoLogo");
        command.add("-NoProfile");
        command.add("-NonInteractive");
        command.add("-Command");
        command.add(POWERSHELL_SCRIPT);

        ProcessBuilder builder = new ProcessBuilder(command);
        builder.redirectErrorStream(true);

        Process process;
        try {
            process = builder.start();
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się uruchomić " + executable + ": " + e.getMessage());
            return new Result(Status.ERROR, executable + " not found");
        }

        String output;
        boolean finished;
        try {
            finished = process.waitFor(COMMAND_TIMEOUT_MILLIS, TimeUnit.MILLISECONDS);
        } catch (InterruptedException interrupted) {
            Thread.currentThread().interrupt();
            process.destroyForcibly();
            return new Result(Status.ERROR, "Przerwano oczekiwanie na wynik Windows Hello");
        }

        if (!finished) {
            process.destroyForcibly();
            return new Result(Status.ERROR, "Przekroczono limit czasu podczas oczekiwania na Windows Hello");
        }

        try {
            output = readStream(process.getInputStream());
        } catch (IOException e) {
            return new Result(Status.ERROR, "Nie udało się odczytać wyjścia Windows Hello: " + e.getMessage());
        }

        int exitCode = process.exitValue();
        Status status = interpretExitCode(exitCode);
        AgentLogger.log(LogCategory.INFO, "Windows Hello zakończone kodem " + exitCode + " i statusem " + status);
        if (output != null && !output.isBlank()) {
            AgentLogger.log(LogCategory.INFO, "Windows Hello output: " + output.trim());
        }
        return new Result(status, output == null ? "" : output.trim());
    }

    private Status interpretExitCode(int exitCode) {
        return switch (exitCode) {
            case 0 -> Status.SUCCESS;
            case 2 -> Status.UNAVAILABLE;
            case 10, 11, 12 -> Status.RETRY;
            case 20 -> Status.USER_CANCELLED;
            case 1 -> Status.FAILED;
            default -> Status.ERROR;
        };
    }

    private String readStream(InputStream stream) throws IOException {
        try (BufferedReader reader = new BufferedReader(new InputStreamReader(stream, StandardCharsets.UTF_8))) {
            StringBuilder builder = new StringBuilder();
            String line;
            while ((line = reader.readLine()) != null) {
                if (builder.length() > 0) {
                    builder.append(System.lineSeparator());
                }
                builder.append(line);
            }
            return builder.toString();
        }
    }

    enum Status {
        SUCCESS,
        UNAVAILABLE,
        USER_CANCELLED,
        RETRY,
        FAILED,
        ERROR
    }

    record Result(Status status, String diagnostic) {
    }
}

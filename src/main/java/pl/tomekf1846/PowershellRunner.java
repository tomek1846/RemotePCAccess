package pl.tomekf1846;

import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.TimeUnit;

public final class PowershellRunner {
    private PowershellRunner() {}

    public static Result runCommand(String command) throws IOException, InterruptedException {
        if (command == null) {
            throw new IllegalArgumentException("Command cannot be null");
        }

        ProcessBuilder builder = new ProcessBuilder(
                "powershell.exe",
                "-NoLogo",
                "-NoProfile",
                "-NonInteractive",
                "-ExecutionPolicy",
                "Bypass",
                "-Command",
                command
        );
        builder.redirectErrorStream(true);

        long startedAt = System.nanoTime();
        Process process = builder.start();
        byte[] outputBytes;
        try (InputStream stream = process.getInputStream()) {
            outputBytes = stream.readAllBytes();
        } catch (IOException ioException) {
            process.destroyForcibly();
            throw ioException;
        }

        int exitCode;
        try {
            exitCode = process.waitFor();
        } catch (InterruptedException interrupted) {
            process.destroyForcibly();
            Thread.currentThread().interrupt();
            throw interrupted;
        }

        long durationMs = TimeUnit.NANOSECONDS.toMillis(System.nanoTime() - startedAt);
        String output = new String(outputBytes, StandardCharsets.UTF_8);

        return new Result(exitCode, output, durationMs);
    }

    public record Result(int exitCode, String output, long durationMs) {
        public boolean isSuccess() {
            return exitCode == 0;
        }

        public String output() {
            return output != null ? output : "";
        }
    }
}
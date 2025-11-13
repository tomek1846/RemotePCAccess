package pl.tomekf1846.Agent.Agent.Shell;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.nio.file.Path;
import java.util.concurrent.TimeUnit;

public final class PowershellRunner {
    private static final long COMMAND_TIMEOUT_MS = TimeUnit.MINUTES.toMillis(2);
    private static final String DEFAULT_PROMPT = "PS C:\\>";
    private PowershellRunner() {
    }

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
        Path directory = ShellContext.workingDirectory();
        if (directory != null) {
            builder.directory(directory.toFile());
        }

        long startedAt = System.nanoTime();
        Process process = builder.start();
        ByteArrayOutputStream buffer = new ByteArrayOutputStream();

        Thread reader = new Thread(() -> {
            try (InputStream stream = process.getInputStream()) {
                stream.transferTo(buffer);
            } catch (IOException ignored) {
                /* Ignored on purpose – process output is best-effort only. */
            }
        }, "powershell-runner-reader");
        reader.setDaemon(true);
        reader.start();

        boolean finished = process.waitFor(COMMAND_TIMEOUT_MS, TimeUnit.MILLISECONDS);
        if (!finished) {
            process.destroyForcibly();
            reader.join(TimeUnit.SECONDS.toMillis(5));
            long durationMs = TimeUnit.NANOSECONDS.toMillis(System.nanoTime() - startedAt);
            String output = buffer.toString(StandardCharsets.UTF_8);
            if (!output.isEmpty() && !output.endsWith("\n")) {
                output += '\n';
            }
            output += "Polecenie zostało przerwane po przekroczeniu limitu czasu ("
                    + TimeUnit.MILLISECONDS.toSeconds(COMMAND_TIMEOUT_MS) + " s).";
            return new Result(-1, output, durationMs, true);
        }

        int exitCode;
        try {
            exitCode = process.exitValue();
        } catch (IllegalThreadStateException illegalState) {
            exitCode = process.waitFor();
        }

        reader.join();

        long durationMs = TimeUnit.NANOSECONDS.toMillis(System.nanoTime() - startedAt);
        String output = buffer.toString(StandardCharsets.UTF_8);

        return new Result(exitCode, output, durationMs, false);
    }

    public static String currentPrompt() {
        Path workingDirectory = ShellContext.workingDirectory();
        if (workingDirectory == null) {
            return DEFAULT_PROMPT;
        }

        String normalized = workingDirectory.toString().replace('/', '\\');
        if (normalized.isBlank()) {
            return DEFAULT_PROMPT;
        }

        if (!normalized.endsWith("\\")) {
            normalized += '\\';
        }

        return "PS " + normalized + '>';
    }

    public record Result(int exitCode, String output, long durationMs, boolean timedOut) {
        public boolean isSuccess() {
            return exitCode == 0 && !timedOut;
        }

        public boolean timedOut() {
            return timedOut;
        }

        public String output() {
            return output != null ? output : "";
        }
    }
}

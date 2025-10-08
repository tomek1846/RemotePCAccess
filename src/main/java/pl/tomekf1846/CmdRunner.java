package pl.tomekf1846;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.TimeUnit;

public final class CmdRunner {
    private static final long COMMAND_TIMEOUT_MS = TimeUnit.MINUTES.toMillis(2);
    private static final String DEFAULT_PROMPT = "C:\\>";

    private CmdRunner() {
    }

    public static PowershellRunner.Result runCommand(String command) throws IOException, InterruptedException {
        if (command == null) {
            throw new IllegalArgumentException("Command cannot be null");
        }

        ProcessBuilder builder = new ProcessBuilder("cmd.exe", "/C", command);
        builder.redirectErrorStream(true);

        long startedAt = System.nanoTime();
        Process process = builder.start();
        ByteArrayOutputStream buffer = new ByteArrayOutputStream();

        Thread reader = new Thread(() -> {
            try (InputStream stream = process.getInputStream()) {
                stream.transferTo(buffer);
            } catch (IOException ignored) {
                // Best-effort only.
            }
        }, "cmd-runner-reader");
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
            return new PowershellRunner.Result(-1, output, durationMs, true);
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

        return new PowershellRunner.Result(exitCode, output, durationMs, false);
    }

    public static String currentPrompt() {
        String workingDirectory = System.getProperty("user.dir");
        if (workingDirectory == null || workingDirectory.isBlank()) {
            return DEFAULT_PROMPT;
        }

        String normalized = workingDirectory.replace('/', '\\');
        if (normalized.endsWith("\\")) {
            normalized = normalized.substring(0, normalized.length() - 1);
        }
        if (normalized.isBlank()) {
            return DEFAULT_PROMPT;
        }

        return normalized + '>';
    }
}
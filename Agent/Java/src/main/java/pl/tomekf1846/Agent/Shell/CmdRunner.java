package pl.tomekf1846.Agent.Shell;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Locale;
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
        String trimmed = command.trim();
        if (trimmed.isEmpty()) {
            return new PowershellRunner.Result(0, System.lineSeparator(), 0L, false);
        }

        if (isCdCommand(trimmed)) {
            return handleCd(trimmed);
        }

        Path directory = ShellContext.workingDirectory();
        ProcessBuilder builder = new ProcessBuilder("cmd.exe", "/C", command);
        builder.redirectErrorStream(true);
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
                /* Best-effort only. */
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

        return normalized + '>';
    }
    private static boolean isCdCommand(String command) {
        String lower = command.toLowerCase(Locale.ROOT);
        return lower.equals("cd") || lower.startsWith("cd ");
    }

    private static PowershellRunner.Result handleCd(String command) {
        String argument = command.substring(2).trim();
        if (argument.isEmpty()) {
            Path current = ShellContext.workingDirectory();
            String output = current != null ? current.toString() : System.getProperty("user.dir", ".");
            return new PowershellRunner.Result(0, output + System.lineSeparator(), 0L, false);
        }

        Path target = ShellContext.resolve(argument.replace('"', ' ').trim());
        if (Files.isDirectory(target)) {
            ShellContext.workingDirectory(target);
            return new PowershellRunner.Result(0, target.toString() + System.lineSeparator(), 0L, false);
        }

        String message = "System nie może odnaleźć określonej ścieżki: " + target;
        return new PowershellRunner.Result(1, message + System.lineSeparator(), 0L, false);
    }
}
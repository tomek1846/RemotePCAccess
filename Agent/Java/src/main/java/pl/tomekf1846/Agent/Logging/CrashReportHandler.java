package pl.tomekf1846.Agent.Logging;

import java.io.BufferedReader;
import java.io.BufferedWriter;
import java.io.IOException;
import java.io.PrintWriter;
import java.io.StringWriter;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardOpenOption;
import java.time.LocalDateTime;
import java.time.format.DateTimeFormatter;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.function.Supplier;

public final class CrashReportHandler {
    private static final DateTimeFormatter FILE_FORMATTER = DateTimeFormatter.ofPattern("yyyy-MM-dd_HH-mm-ss");
    private static final AtomicBoolean INSTALLED = new AtomicBoolean(false);

    private CrashReportHandler() {
    }

    public static void install(Path crashReportsDir, Supplier<Path> logFileSupplier) {
        Objects.requireNonNull(crashReportsDir, "crashReportsDir");
        Objects.requireNonNull(logFileSupplier, "logFileSupplier");
        if (!INSTALLED.compareAndSet(false, true)) {
            return;
        }

        Thread.UncaughtExceptionHandler previous = Thread.getDefaultUncaughtExceptionHandler();
        Thread.setDefaultUncaughtExceptionHandler((thread, throwable) -> {
            try {
                Files.createDirectories(crashReportsDir);
                Path report = createCrashReport(crashReportsDir, thread, throwable, logFileSupplier.get());
                AgentLogger.log(LogCategory.ERROR, "Unhandled exception zapisany w raporcie: " + report, throwable);
            } catch (Exception e) {
                System.err.println("[CrashReportHandler] Nie udało się zapisać raportu: " + e.getMessage());
            } finally {
                if (previous != null) {
                    previous.uncaughtException(thread, throwable);
                } else {
                    throwable.printStackTrace(System.err);
                }
            }
        });
    }

    private static Path createCrashReport(Path crashReportsDir, Thread thread, Throwable throwable, Path logFile) throws IOException {
        String timestamp = FILE_FORMATTER.format(LocalDateTime.now());
        Path report = crashReportsDir.resolve("crash-" + timestamp + ".log");
        int counter = 1;
        while (Files.exists(report)) {
            report = crashReportsDir.resolve("crash-" + timestamp + "-" + counter + ".log");
            counter++;
        }

        try (BufferedWriter writer = Files.newBufferedWriter(report, StandardCharsets.UTF_8,
                StandardOpenOption.CREATE_NEW, StandardOpenOption.WRITE)) {
            writer.write("---- RemoteAccesor Crash Report ----");
            writer.newLine();
            writer.write("Time: " + timestamp);
            writer.newLine();
            writer.write("Thread: " + thread.getName());
            writer.newLine();
            writer.newLine();
            writer.write("Stacktrace:");
            writer.newLine();
            writer.write(renderStackTrace(throwable));
            writer.newLine();

            if (logFile != null && Files.exists(logFile)) {
                writer.write("---- Latest Log ----");
                writer.newLine();
                try (BufferedReader reader = Files.newBufferedReader(logFile, StandardCharsets.UTF_8)) {
                    char[] buffer = new char[8192];
                    int read;
                    while ((read = reader.read(buffer)) != -1) {
                        writer.write(buffer, 0, read);
                    }
                }
            }
        }

        return report;
    }

    private static String renderStackTrace(Throwable throwable) {
        if (throwable == null) {
            return "<no throwable provided>";
        }
        StringWriter stringWriter = new StringWriter();
        throwable.printStackTrace(new PrintWriter(stringWriter));
        return stringWriter.toString();
    }
}

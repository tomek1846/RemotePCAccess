package pl.tomekf1846.Agent.Logging;

import java.io.BufferedReader;
import java.io.BufferedWriter;
import java.io.IOException;
import java.io.PrintWriter;
import java.io.StringWriter;
import java.nio.charset.StandardCharsets;
import java.nio.file.DirectoryStream;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardOpenOption;
import java.nio.file.attribute.FileTime;
import java.time.LocalDateTime;
import java.time.ZoneId;
import java.time.format.DateTimeFormatter;
import java.util.Locale;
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

    public static void harvestJvmCrashLogs(Path crashReportsDir, Path... searchDirs) throws IOException {
        Objects.requireNonNull(crashReportsDir, "crashReportsDir");
        Files.createDirectories(crashReportsDir);
        if (searchDirs == null || searchDirs.length == 0) {
            return;
        }

        for (Path dir : searchDirs) {
            if (dir == null || !Files.isDirectory(dir)) {
                continue;
            }
            harvestInDirectory(crashReportsDir, dir, "hs_err_pid*.log");
            harvestInDirectory(crashReportsDir, dir, "replay_pid*.log");
        }
    }

    private static void harvestInDirectory(Path crashReportsDir, Path directory, String glob) throws IOException {
        try (DirectoryStream<Path> stream = Files.newDirectoryStream(directory, glob)) {
            for (Path candidate : stream) {
                if (!Files.isRegularFile(candidate)) {
                    continue;
                }
                try {
                    persistNativeCrashLog(crashReportsDir, candidate);
                } catch (IOException e) {
                    AgentLogger.log(LogCategory.ERROR,
                            "Nie udało się przenieść raportu JVM z " + candidate + ": " + e.getMessage(), e);
                }
            }
        }
    }

    private static void persistNativeCrashLog(Path crashReportsDir, Path crashLog) throws IOException {
        FileTime fileTime = Files.getLastModifiedTime(crashLog);
        LocalDateTime crashTimestamp = LocalDateTime.ofInstant(fileTime.toInstant(), ZoneId.systemDefault());
        String timestamp = FILE_FORMATTER.format(crashTimestamp);
        String baseName = "native-crash-" + timestamp + ".log";
        Path target = crashReportsDir.resolve(baseName);
        int counter = 1;
        while (Files.exists(target)) {
            target = crashReportsDir.resolve(String.format(Locale.ROOT, "native-crash-%s-%d.log", timestamp, counter));
            counter++;
        }

        StringBuilder builder = new StringBuilder();
        builder.append("Original file: ").append(crashLog.toAbsolutePath()).append(System.lineSeparator());
        builder.append("Captured at: ").append(timestamp).append(System.lineSeparator()).append(System.lineSeparator());
        builder.append(Files.readString(crashLog));

        Files.writeString(target, builder.toString(), StandardCharsets.UTF_8,
                StandardOpenOption.CREATE_NEW, StandardOpenOption.WRITE);
        Files.deleteIfExists(crashLog);
        AgentLogger.log(LogCategory.INFO, "Przeniesiono raport awarii JVM do: " + target);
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

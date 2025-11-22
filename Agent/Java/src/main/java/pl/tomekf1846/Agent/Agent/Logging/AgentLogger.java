package pl.tomekf1846.Agent.Agent.Logging;

import java.io.BufferedInputStream;
import java.io.BufferedOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardOpenOption;
import java.time.Instant;
import java.time.ZoneOffset;
import java.time.LocalDateTime;
import java.time.format.DateTimeFormatter;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicReference;
import java.util.concurrent.BlockingQueue;
import java.util.concurrent.LinkedBlockingQueue;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.zip.GZIPOutputStream;

public final class AgentLogger {
    private static final DateTimeFormatter FORMATTER = DateTimeFormatter.ISO_OFFSET_DATE_TIME;
    private static final AtomicReference<LogContext> CONTEXT = new AtomicReference<>(LogContext.empty());
    private static final DateTimeFormatter ARCHIVE_FORMATTER = DateTimeFormatter.ofPattern("yyyy-MM-dd_HH-mm-ss");
    private static final BlockingQueue<LogTask> QUEUE = new LinkedBlockingQueue<>(1024);
    private static final AtomicBoolean WORKER_STARTED = new AtomicBoolean();
    private static volatile Path logsDirectory;
    private static volatile Path localLogFile;
    private static RemoteLogClient remoteClient;
    private static volatile LogForwarder externalForwarder;

    private AgentLogger() {
    }

    public static void initialize(String baseUrl) {
        remoteClient = new RemoteLogClient(baseUrl);
    }

    public static synchronized void attachLocalLogDirectory(Path directory) {
        logsDirectory = directory;
        if (directory == null) {
            localLogFile = null;
            return;
        }
        try {
            Files.createDirectories(directory);
            rotateLatestLog(directory);
            localLogFile = directory.resolve("latest.log");
        } catch (IOException io) {
            System.err.println("[AgentLogger] Unable to initialize log directory: " + io.getMessage());
            logsDirectory = null;
            localLogFile = null;
        }
    }

    public static Path getCurrentLocalLogFile() {
        return localLogFile;
    }

    public static void updateCredentials(String applicationId, String token) {
        CONTEXT.updateAndGet(ctx -> ctx.withCredentials(applicationId, token));
    }

    public static void updateResponseId(String responseId) {
        CONTEXT.updateAndGet(ctx -> ctx.withResponseId(responseId));
    }

    public static void updateLastHeartbeat(Instant instant) {
        CONTEXT.updateAndGet(ctx -> ctx.withLastHeartbeat(instant));
    }

    public static void attachExternalForwarder(LogForwarder forwarder) {
        externalForwarder = forwarder;
    }

    public static void log(LogCategory category, String message) {
        log(category, message, null);
    }

    public static void log(LogCategory category, String message, Throwable throwable) {
        Objects.requireNonNull(category, "category");
        ensureWorker();
        Instant now = Instant.now();
        LogTask task = new LogTask(category, message, throwable, now);
        if (!QUEUE.offer(task)) {
            processLog(task);
        }
    }

    private static void ensureWorker() {
        if (WORKER_STARTED.compareAndSet(false, true)) {
            Thread worker = new Thread(() -> {
                try {
                    while (true) {
                        LogTask task = QUEUE.take();
                        processLog(task);
                    }
                } catch (InterruptedException interrupted) {
                    Thread.currentThread().interrupt();
                } finally {
                    WORKER_STARTED.set(false);
                    if (!QUEUE.isEmpty()) {
                        ensureWorker();
                    }
                }
            }, "agent-log-writer");
            worker.setDaemon(true);
            worker.start();
        }
    }

    private static void processLog(LogTask task) {
        if (task == null) {
            return;
        }
        String message = task.message();
        String printable = '[' + task.category().name() + "] " + (message == null ? "null" : message);
        System.out.println(printable);
        if (task.throwable() != null) {
            task.throwable().printStackTrace(System.out);
        }
        writeLocal(task.category(), message, task.timestamp(), task.throwable());
        try {
            sendRemote(task.category(), message, task.timestamp(), task.throwable());
        } catch (Exception error) {
            System.err.println("[AgentLogger] Failed to send remote log: " + error.getMessage());
        }
        try {
            forwardExternal(task.category(), message);
        } catch (Exception error) {
            System.err.println("[AgentLogger] Failed to forward websocket log: " + error.getMessage());
        }
    }

    private static void writeLocal(LogCategory category, String message, Instant timestamp, Throwable throwable) {
        Path target = localLogFile;
        if (target == null) {
            return;
        }
        try {
            Path parent = logsDirectory;
            if (parent != null) {
                Files.createDirectories(parent);
            }
            StringBuilder line = new StringBuilder()
                    .append(FORMATTER.format(timestamp.atOffset(ZoneOffset.UTC)))
                    .append(' ')
                    .append(category.name())
                    .append(" - ")
                    .append(message)
                    .append(System.lineSeparator());
            if (throwable != null) {
                line.append(throwable).append(System.lineSeparator());
            }
            Files.writeString(target, line.toString(), StandardOpenOption.CREATE, StandardOpenOption.APPEND);
        } catch (IOException io) {
            System.err.println("[AgentLogger] Unable to write local log: " + io.getMessage());
        }
    }

    private static void sendRemote(LogCategory category, String message, Instant timestamp, Throwable throwable) {
        RemoteLogClient client = remoteClient;
        if (client == null) {
            return;
        }
        LogContext context = CONTEXT.get();
        if (!context.hasCredentials()) {
            return;
        }
        String composed = throwable == null ? message : message + " | " + throwable;
        RemoteLogEntry entry = new RemoteLogEntry(
                context.applicationId(),
                context.token(),
                context.responseId(),
                context.lastHeartbeatAt(),
                category,
                composed,
                timestamp
        );
        client.sendLog(entry);
    }

    private static void forwardExternal(LogCategory category, String message) {
        LogForwarder forwarder = externalForwarder;
        if (forwarder != null) {
            forwarder.forward(category, message);
        }
    }

    private static void rotateLatestLog(Path directory) throws IOException {
        Path latest = directory.resolve("latest.log");
        if (!Files.exists(latest) || !Files.isRegularFile(latest)) {
            return;
        }

        String timestamp = ARCHIVE_FORMATTER.format(LocalDateTime.now());
        Path archive = directory.resolve(timestamp + ".log.gz");
        int counter = 1;
        while (Files.exists(archive)) {
            archive = directory.resolve(timestamp + "-" + counter + ".log.gz");
            counter++;
        }

        try (InputStream in = new BufferedInputStream(Files.newInputStream(latest));
             OutputStream out = new BufferedOutputStream(new GZIPOutputStream(Files.newOutputStream(archive)))) {
            in.transferTo(out);
        }

        Files.delete(latest);
    }

    private record LogTask(LogCategory category, String message, Throwable throwable, Instant timestamp) {
    }

    @FunctionalInterface
    public interface LogForwarder {
        void forward(LogCategory category, String message);
    }

    private record LogContext(String applicationId, String token, String responseId, Instant lastHeartbeatAt) {
        static LogContext empty() {
            return new LogContext(null, null, null, null);
        }

        boolean hasCredentials() {
            return applicationId != null && !applicationId.isBlank()
                    && token != null && !token.isBlank();
        }

        LogContext withCredentials(String newApplicationId, String newToken) {
            if (Objects.equals(newApplicationId, applicationId) && Objects.equals(newToken, token)) {
                return this;
            }
            return new LogContext(newApplicationId, newToken, responseId, lastHeartbeatAt);
        }

        LogContext withResponseId(String newResponseId) {
            if (Objects.equals(newResponseId, responseId)) {
                return this;
            }
            return new LogContext(applicationId, token, newResponseId, lastHeartbeatAt);
        }

        LogContext withLastHeartbeat(Instant instant) {
            if (Objects.equals(instant, lastHeartbeatAt)) {
                return this;
            }
            return new LogContext(applicationId, token, responseId, instant);
        }
    }
}

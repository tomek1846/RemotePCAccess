package pl.tomekf1846.Agent.Logging;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardOpenOption;
import java.time.Instant;
import java.time.ZoneOffset;
import java.time.format.DateTimeFormatter;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicReference;

public final class AgentLogger {
    private static final DateTimeFormatter FORMATTER = DateTimeFormatter.ISO_OFFSET_DATE_TIME;
    private static final AtomicReference<LogContext> CONTEXT = new AtomicReference<>(LogContext.empty());
    private static volatile Path localLogFile;
    private static RemoteLogClient remoteClient;

    private AgentLogger() {
    }

    public static void initialize(String baseUrl) {
        remoteClient = new RemoteLogClient(baseUrl);
    }

    public static void attachLocalLog(Path logFile) {
        localLogFile = logFile;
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

    public static void log(LogCategory category, String message) {
        log(category, message, null);
    }

    public static void log(LogCategory category, String message, Throwable throwable) {
        Objects.requireNonNull(category, "category");
        Instant now = Instant.now();
        String printable = '[' + category.name() + "] " + message;
        System.out.println(printable);
        if (throwable != null) {
            throwable.printStackTrace(System.out);
        }
        writeLocal(category, message, now, throwable);
        sendRemote(category, message, now, throwable);
    }

    private static void writeLocal(LogCategory category, String message, Instant timestamp, Throwable throwable) {
        Path target = localLogFile;
        if (target == null) {
            return;
        }
        try {
            Path parent = target.getParent();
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

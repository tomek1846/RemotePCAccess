package pl.tomekf1846.Agent.Agent.Proxy.logging;

import pl.tomekf1846.Agent.AgentDirectories;

import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardOpenOption;
import java.time.Instant;

public final class FilteringAuditLog {
    private final Path logFile;

    public FilteringAuditLog() throws IOException {
        Path dir = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveLogsDir(), "WebFiltering");
        this.logFile = dir.resolve("audit.log");
        if (Files.notExists(logFile)) {
            Files.createFile(logFile);
        }
    }

    public synchronized void log(String applicationId, String mode, String url, String action, String user,
            String applicationName, String applicationPath) {
        String sanitizedUser = user != null ? user : "";
        String sanitizedApp = applicationName != null ? applicationName : "";
        String sanitizedPath = applicationPath != null ? applicationPath : "";
        String line = Instant.now() + "\t" + applicationId + "\t" + mode + "\t" + action + "\t" + sanitizedUser
                + "\t" + sanitizedApp + "\t" + sanitizedPath + "\t" + url + System.lineSeparator();
        try {
            Files.writeString(logFile, line, StandardCharsets.UTF_8, StandardOpenOption.APPEND);
        } catch (IOException ignored) {
        }
    }
}

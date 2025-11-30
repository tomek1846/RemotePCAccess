package pl.tomekf1846.Agent.Agent.Proxy.alerts;

import java.time.Instant;
import java.util.Objects;

public record BlockEvent(String applicationId, String mode, String originalUrl, String host, Instant timestamp,
                         String clientIp, String reason, String userName, String processName, String processPath) {
    public BlockEvent(String applicationId, String mode, String originalUrl, String host, Instant timestamp,
                      String clientIp, String reason, String userName, String processName, String processPath) {
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.mode = Objects.requireNonNull(mode, "mode");
        this.originalUrl = Objects.requireNonNull(originalUrl, "originalUrl");
        this.host = Objects.requireNonNull(host, "host");
        this.timestamp = Objects.requireNonNull(timestamp, "timestamp");
        this.clientIp = Objects.requireNonNull(clientIp, "clientIp");
        this.reason = reason;
        this.userName = userName != null ? userName : "";
        this.processName = processName != null ? processName : "";
        this.processPath = processPath != null ? processPath : "";
    }
}

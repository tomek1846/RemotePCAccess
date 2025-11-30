package pl.tomekf1846.Agent.Agent.Proxy.events;

import java.time.Instant;
import java.util.Objects;

public record NavigationEvent(String applicationId, String mode, String destination, String originalUrl,
                              Instant timestamp, String clientIp, String userName, String processName,
                              String processPath) {
    public NavigationEvent(String applicationId, String mode, String destination, String originalUrl,
                           Instant timestamp, String clientIp, String userName, String processName,
                           String processPath) {
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.mode = mode;
        this.destination = destination != null ? destination : "";
        this.originalUrl = originalUrl != null ? originalUrl : "";
        this.timestamp = Objects.requireNonNull(timestamp, "timestamp");
        this.clientIp = clientIp;
        this.userName = userName != null ? userName : "";
        this.processName = processName != null ? processName : "";
        this.processPath = processPath != null ? processPath : "";
    }
}

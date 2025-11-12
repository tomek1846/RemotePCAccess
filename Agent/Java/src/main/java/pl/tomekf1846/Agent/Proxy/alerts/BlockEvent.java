package pl.tomekf1846.Agent.Proxy.alerts;

import java.time.Instant;
import java.util.Objects;

public final class BlockEvent {
    private final String applicationId;
    private final String mode;
    private final String originalUrl;
    private final String host;
    private final Instant timestamp;
    private final String clientIp;
    private final String reason;

    public BlockEvent(String applicationId, String mode, String originalUrl, String host, Instant timestamp,
            String clientIp, String reason) {
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.mode = Objects.requireNonNull(mode, "mode");
        this.originalUrl = Objects.requireNonNull(originalUrl, "originalUrl");
        this.host = Objects.requireNonNull(host, "host");
        this.timestamp = Objects.requireNonNull(timestamp, "timestamp");
        this.clientIp = Objects.requireNonNull(clientIp, "clientIp");
        this.reason = reason;
    }

    public String applicationId() {
        return applicationId;
    }

    public String mode() {
        return mode;
    }

    public String originalUrl() {
        return originalUrl;
    }

    public String host() {
        return host;
    }

    public Instant timestamp() {
        return timestamp;
    }

    public String clientIp() {
        return clientIp;
    }

    public String reason() {
        return reason;
    }
}

package pl.tomekf1846.Agent.Proxy.events;

import java.time.Instant;
import java.util.Objects;

public final class NavigationEvent {
    private final String applicationId;
    private final String mode;
    private final String destination;
    private final String originalUrl;
    private final Instant timestamp;
    private final String clientIp;

    public NavigationEvent(String applicationId, String mode, String destination, String originalUrl,
            Instant timestamp, String clientIp) {
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.mode = mode;
        this.destination = destination != null ? destination : "";
        this.originalUrl = originalUrl != null ? originalUrl : "";
        this.timestamp = Objects.requireNonNull(timestamp, "timestamp");
        this.clientIp = clientIp;
    }

    public String applicationId() {
        return applicationId;
    }

    public String mode() {
        return mode;
    }

    public String destination() {
        return destination;
    }

    public String originalUrl() {
        return originalUrl;
    }

    public Instant timestamp() {
        return timestamp;
    }

    public String clientIp() {
        return clientIp;
    }
}

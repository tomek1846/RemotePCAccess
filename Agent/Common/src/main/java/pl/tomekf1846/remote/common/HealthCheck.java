package pl.tomekf1846.remote.common;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.time.Duration;
import java.time.Instant;
import java.util.concurrent.atomic.AtomicReference;

/**
 * A trivial health check helper shared between all modules.
 */
public final class HealthCheck {
    private static final Logger LOGGER = LoggerFactory.getLogger(HealthCheck.class);
    private final AtomicReference<Instant> lastHeartbeat = new AtomicReference<>(Instant.now());

    public void heartbeat() {
        Instant now = Instant.now();
        lastHeartbeat.set(now);
        LOGGER.debug("Heartbeat captured at {}", now);
    }

    public boolean isAlive(Duration timeout) {
        Instant reference = lastHeartbeat.get();
        return reference.isAfter(Instant.now().minus(timeout));
    }
}

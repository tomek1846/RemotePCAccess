package pl.tomekf1846.Agent.Agent.Logging;

import java.time.Instant;

public record RemoteLogEntry(
        String applicationId,
        String token,
        String responseId,
        Instant lastHeartbeatAt,
        LogCategory category,
        String message,
        Instant timestamp
) {
}

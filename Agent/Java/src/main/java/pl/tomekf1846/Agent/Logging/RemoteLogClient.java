package pl.tomekf1846.Agent.Logging;

import com.fasterxml.jackson.databind.ObjectMapper;
import org.jetbrains.annotations.NotNull;
import pl.tomekf1846.Agent.API.HttpUtil;

import java.util.HashMap;
import java.util.Map;

public final class RemoteLogClient {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final String baseUrl;

    public RemoteLogClient(String baseUrl) {
        this.baseUrl = baseUrl;
    }

    public void sendLog(RemoteLogEntry entry) {
        if (entry == null || entry.applicationId() == null || entry.token() == null) {
            return;
        }
        try {
            Map<String, Object> payload = getStringObjectMap(entry);

            String body = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/logs.php", body);
        } catch (InterruptedException ie) {
            Thread.currentThread().interrupt();
        } catch (Exception ex) {
            System.err.println("[RemoteLogClient] Failed to send remote log: " + ex.getMessage());
            ex.printStackTrace();
        }
    }

    @NotNull
    private static Map<String, Object> getStringObjectMap(RemoteLogEntry entry) {
        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", entry.applicationId());
        payload.put("token", entry.token());
        payload.put("category", entry.category().name());
        payload.put("message", entry.message());
        payload.put("timestamp", entry.timestamp().toString());
        if (entry.responseId() != null && !entry.responseId().isBlank()) {
            payload.put("response_id", entry.responseId());
        }
        if (entry.lastHeartbeatAt() != null) {
            payload.put("last_heartbeat_at", entry.lastHeartbeatAt().toString());
        }
        return payload;
    }

}
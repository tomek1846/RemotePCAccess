package pl.tomekf1846.Agent.Logging;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.API.HttpUtil;

import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.Collections;
import java.util.HashMap;
import java.util.List;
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

            String body = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/logs.php", body);
        } catch (InterruptedException ie) {
            Thread.currentThread().interrupt();
        } catch (Exception ex) {
            System.err.println("[RemoteLogClient] Failed to send remote log: " + ex.getMessage());
            ex.printStackTrace();
        }
    }

    public List<Map<String, Object>> fetchLogs(String applicationId, String token, int limit) {
        if (applicationId == null || token == null) {
            return Collections.emptyList();
        }
        try {
            StringBuilder query = new StringBuilder("?application_id=")
                    .append(URLEncoder.encode(applicationId, StandardCharsets.UTF_8))
                    .append("&token=").append(URLEncoder.encode(token, StandardCharsets.UTF_8));
            if (limit > 0) {
                query.append("&limit=").append(limit);
            }
            String response = HttpUtil.get(baseUrl + "/logs.php" + query);
            Map<String, Object> parsed = MAPPER.readValue(response, new TypeReference<>() {});
            Object entries = parsed.get("logs");
            if (entries instanceof List<?> list) {
                return (List<Map<String, Object>>) list;
            }
        } catch (InterruptedException ie) {
            Thread.currentThread().interrupt();
        } catch (Exception ex) {
            System.err.println("[RemoteLogClient] Failed to fetch remote logs: " + ex.getMessage());
            ex.printStackTrace();
        }
        return Collections.emptyList();
    }
}
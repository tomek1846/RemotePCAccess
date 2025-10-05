package pl.tomekf1846;

import com.fasterxml.jackson.databind.ObjectMapper;

import java.util.HashMap;
import java.util.Map;

public final class StatusReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private StatusReporter() {}

    public static void sendOnlineHeartbeat(String baseUrl, String applicationId, String token, int heartbeatIntervalSeconds) {
        sendStatus(baseUrl, applicationId, token, "ONLINE", heartbeatIntervalSeconds);
    }

    public static void sendOffline(String baseUrl, String applicationId, String token) {
        sendStatus(baseUrl, applicationId, token, "OFFLINE", null);
    }

    private static void sendStatus(String baseUrl, String applicationId, String token, String status, Integer heartbeatInterval) {
        if (applicationId == null || token == null) {
            return;
        }
        try {
            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", applicationId);
            payload.put("token", token);
            payload.put("status", status);

            String timestamp = AgentTimestamps.now();
            payload.put("timestamp", timestamp);
            payload.put("heartbeat_at", timestamp);
            if (heartbeatInterval != null) {
                payload.put("heartbeat_interval", heartbeatInterval);
            }

            Map<String, Object> runtime = AgentRuntimeInfo.collect();
            payload.put("agent_is_admin", runtime.get("agent_is_admin"));
            payload.put("agent_autostart_enabled", runtime.get("agent_autostart_enabled"));

            String json = MAPPER.writeValueAsString(payload);
            String response = HttpUtil.postJson(baseUrl + "/status.php", json);
            System.out.println("[StatusReporter] Sending status update: " + json);
            System.out.println("[StatusReporter] Server response: " + response);
            HttpUtil.postJson(baseUrl + "/status.php", json);
            System.out.println("[StatusReporter] Status update sent.");
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            System.out.println("[StatusReporter] Status update interrupted: " + e.getMessage());
        } catch (Exception e) {
            System.out.println("[StatusReporter] Failed to send status update: " + e.getMessage());
            e.printStackTrace();
        }
    }
}

package pl.tomekf1846.Agent.Agent.Tasks;

import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.API.WebSocketGateway;
import pl.tomekf1846.Agent.Agent.API.WebSocketGatewayHolder;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Runtime.AgentRuntimeInfo;
import pl.tomekf1846.Agent.Agent.Runtime.AgentTimestamps;

import java.time.Instant;
import java.util.HashMap;
import java.util.Map;

public final class StatusReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private StatusReporter() {
    }

    public static void sendOnlineHeartbeat(String baseUrl,
                                           String applicationId,
                                           String token,
                                           int heartbeatIntervalSeconds) {
        Instant now = Instant.now();
        if (sendStatus(baseUrl, applicationId, token, "ONLINE", heartbeatIntervalSeconds, now)) {
            AgentLogger.updateLastHeartbeat(now);
        }
    }

    public static void sendOffline(String baseUrl, String applicationId, String token) {
        sendStatus(baseUrl, applicationId, token, "OFFLINE", null, Instant.now());
    }

    private static boolean sendStatus(String baseUrl,
                                      String applicationId,
                                      String token,
                                      String status,
                                      Integer heartbeatInterval,
                                      Instant heartbeatAt) {
        if (applicationId == null || token == null) {
            return false;
        }
        try {
            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", applicationId);
            payload.put("token", token);
            payload.put("status", status);

            String timestamp = AgentTimestamps.format(heartbeatAt);
            payload.put("timestamp", timestamp);
            payload.put("heartbeat_at", timestamp);
            if (heartbeatInterval != null) {
                payload.put("heartbeat_interval", heartbeatInterval);
            }

            Map<String, Object> runtime = AgentRuntimeInfo.collect();
            payload.put("agent_is_admin", runtime.get("agent_is_admin"));
            payload.put("agent_autostart_enabled", runtime.get("agent_autostart_enabled"));
            if (runtime.get("locks") != null) {
                payload.put("locks", runtime.get("locks"));
            }

            String currentUser = AgentRuntimeInfo.detectActiveUser();
            payload.put("current_user", currentUser != null ? currentUser : "Nieokreślone");

            if (sendStatusOverWebsocket(payload)) {
                AgentLogger.log(LogCategory.INFO, "Status update " + status + " acknowledged over WebSocket");
                return true;
            }

            String json = MAPPER.writeValueAsString(payload);
            String response = HttpUtil.postJson(baseUrl + "/status.php", json);
            AgentLogger.log(LogCategory.INFO, "Status update " + status + " acknowledged: " + response);
            return true;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            AgentLogger.log(LogCategory.WARNING, "Status update interrupted: " + e.getMessage());
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to send status update: " + e.getMessage(), e);
        }
        return false;
    }

    private static boolean sendStatusOverWebsocket(Map<String, Object> payload) {
        try {
            WebSocketGateway gateway = WebSocketGatewayHolder.get().orElse(null);
            if (gateway == null) {
                return false;
            }
            gateway.connect((String) payload.get("application_id"), (String) payload.get("token"));
            gateway.sendHello((String) payload.get("application_id"), (String) payload.get("token"), payload).join();
            return true;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "WebSocket status delivery failed: " + e.getMessage());
            return false;
        }
    }
}

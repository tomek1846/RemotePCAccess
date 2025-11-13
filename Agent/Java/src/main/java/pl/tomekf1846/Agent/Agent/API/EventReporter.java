package pl.tomekf1846.Agent.Agent.API;

import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Runtime.AgentTimestamps;

import java.util.HashMap;
import java.util.Map;

public final class EventReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private EventReporter() {
    }

    public static void reportLifecycle(String baseUrl,
                                       String applicationId,
                                       String token,
                                       String eventType,
                                       boolean success,
                                       String details) {
        Map<String, Object> event = new HashMap<>();
        event.put("type", eventType);
        event.put("status", success ? "success" : "failure");
        if (details != null && !details.isBlank()) {
            event.put("details", details);
        }
        reportEvent(baseUrl, applicationId, token, event);
    }

    public static void reportEvent(String baseUrl,
                                   String applicationId,
                                   String token,
                                   Map<String, Object> event) {
        if (applicationId == null || applicationId.isBlank()
                || token == null || token.isBlank()
                || event == null || event.isEmpty()) {
            return;
        }

        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("timestamp", AgentTimestamps.now());
        payload.put("event", event);

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/events.php", json);
            AgentLogger.log(LogCategory.TASK, "Event delivered: " + event.get("type"));
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            AgentLogger.log(LogCategory.WARNING, "Event sending interrupted: " + e.getMessage());
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to send event: " + e.getMessage(), e);
        }
    }
}

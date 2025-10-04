package pl.tomekf1846;

import com.fasterxml.jackson.databind.ObjectMapper;

import java.time.LocalDateTime;
import java.time.format.DateTimeFormatter;
import java.util.HashMap;
import java.util.Map;

public final class EventReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final DateTimeFormatter MYSQL_DATETIME_FORMATTER =
            DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");

    private EventReporter() {}

    public static void reportLifecycle(String baseUrl, String applicationId, String token,
                                       String eventType, boolean success, String details) {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            return;
        }

        Map<String, Object> event = new HashMap<>();
        event.put("type", eventType);
        event.put("status", success ? "success" : "failure");
        if (details != null && !details.isBlank()) {
            event.put("details", details);
        }

        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("timestamp", LocalDateTime.now().format(MYSQL_DATETIME_FORMATTER));
        payload.put("event", event);

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/events.php", json);
        } catch (Exception e) {
            e.printStackTrace();
        }
    }
}
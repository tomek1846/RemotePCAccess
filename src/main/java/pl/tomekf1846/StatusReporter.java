package pl.tomekf1846;

import com.fasterxml.jackson.databind.ObjectMapper;

import java.time.ZonedDateTime;
import java.time.format.DateTimeFormatter;
import java.util.HashMap;
import java.util.Map;

public final class StatusReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final DateTimeFormatter ISO_FORMATTER = DateTimeFormatter.ISO_OFFSET_DATE_TIME;

    private StatusReporter() {}

    public static void sendOnlineHeartbeat(String baseUrl, String applicationId, String token) {
        sendStatus(baseUrl, applicationId, token, "ONLINE");
    }

    public static void sendOffline(String baseUrl, String applicationId, String token) {
        sendStatus(baseUrl, applicationId, token, "OFFLINE");
    }

    private static void sendStatus(String baseUrl, String applicationId, String token, String status) {
        if (applicationId == null || token == null) {
            return;
        }
        try {
            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", applicationId);
            payload.put("token", token);
            payload.put("status", status);
            payload.put("timestamp", ZonedDateTime.now().format(ISO_FORMATTER));

            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/UPDATESTATUS.php", json);
        } catch (Exception e) {
            e.printStackTrace();
        }
    }
}
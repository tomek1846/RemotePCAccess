package pl.tomekf1846;

import com.fasterxml.jackson.databind.ObjectMapper;

import java.time.LocalDateTime;
import java.time.format.DateTimeFormatter;
import java.util.HashMap;
import java.util.Map;

public final class HardwareReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final DateTimeFormatter MYSQL_DATETIME_FORMATTER =
            DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");

    private HardwareReporter() {}

    public static void sendSnapshot(String baseUrl, String applicationId, String token) {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            return;
        }

        Map<String, Object> hardware = SystemInfo.collect();
        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("timestamp", LocalDateTime.now().format(MYSQL_DATETIME_FORMATTER));
        payload.put("hardware", hardware);

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/hardware.php", json);
        } catch (Exception e) {
            e.printStackTrace();
        }
    }
}
package pl.tomekf1846;

import com.fasterxml.jackson.databind.ObjectMapper;

import java.util.HashMap;
import java.util.Map;

public final class HardwareReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private HardwareReporter() {}

    public static boolean sendSnapshot(String baseUrl, String applicationId, String token) {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            System.out.println("[HardwareReporter] Skipping snapshot – brak applicationId lub tokenu");
            return false;
        }

        Map<String, Object> hardware = SystemInfo.collect();
        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("timestamp", AgentTimestamps.now());
        payload.put("hardware", hardware);

        try {
            String json = MAPPER.writeValueAsString(payload);
            System.out.println("[HardwareReporter] Sending hardware snapshot: " + json);
            HttpUtil.postJson(baseUrl + "/hardware.php", json);
            System.out.println("[HardwareReporter] Hardware snapshot sent.");
            return true;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            System.out.println("[HardwareReporter] Snapshot sending interrupted: " + e.getMessage());
            return false;
        } catch (Exception e) {
            System.out.println("[HardwareReporter] Failed to send hardware snapshot: " + e.getMessage());
            e.printStackTrace();
            return false;
        }
    }
}
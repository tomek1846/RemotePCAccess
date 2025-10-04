package pl.tomekf1846;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.util.HashMap;
import java.util.Map;

public final class LocationReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private LocationReporter() {
    }

    public static boolean sendSnapshot(String baseUrl, String applicationId, String token) {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            return false;
        }

        try {
            System.out.println("[LocationReporter] Fetching location data from ipinfo.io");
            String ipinfoRaw = HttpUtil.get("https://ipinfo.io/json");
            Map<String, Object> ipinfo = MAPPER.readValue(ipinfoRaw, new TypeReference<Map<String, Object>>() {
            });

            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", applicationId);
            payload.put("token", token);
            payload.put("timestamp", AgentTimestamps.now());
            payload.put("location", ipinfo);

            String json = MAPPER.writeValueAsString(payload);
            System.out.println("[LocationReporter] Sending location snapshot: " + json);
            HttpUtil.postJson(baseUrl + "/location.php", json);
            System.out.println("[LocationReporter] Location snapshot sent.");
            return true;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            System.out.println("[LocationReporter] Snapshot interrupted: " + e.getMessage());
            return false;
        } catch (Exception e) {
            System.out.println("[LocationReporter] Failed to send location snapshot: " + e.getMessage());
            e.printStackTrace();
            return false;
        }
    }
}
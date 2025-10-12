package pl.tomekf1846.Agent.System;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Runtime.AgentTimestamps;

import java.util.HashMap;
import java.util.Map;

public final class LocationReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private LocationReporter() {
    }

    public static boolean sendLocation(String baseUrl, String applicationId, String token) {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            AgentLogger.log(LogCategory.WARNING, "Skipping location snapshot – missing application id or token");
            return false;
        }

        boolean success = false;
        try {
            AgentLogger.log(LogCategory.INFO, "Fetching location data from ipinfo.io");
            String ipinfoRaw = HttpUtil.get("https://ipinfo.io/json");
            Map<String, Object> ipinfo = MAPPER.readValue(ipinfoRaw, new TypeReference<Map<String, Object>>() {
            });

            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", applicationId);
            payload.put("token", token);
            payload.put("timestamp", AgentTimestamps.now());
            payload.put("location", ipinfo);

            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/location.php", json);
            AgentLogger.log(LogCategory.INFO, "Location snapshot sent");
            success = true;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            AgentLogger.log(LogCategory.WARNING, "Location snapshot interrupted: " + e.getMessage());
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to send location snapshot: " + e.getMessage(), e);
            e.printStackTrace();
        }
        boolean gpsSuccess = GpsReporter.sendSnapshot(baseUrl, applicationId, token);
        return success || gpsSuccess;
    }
}
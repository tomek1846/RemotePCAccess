package pl.tomekf1846.Agent.System;

import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Runtime.AgentTimestamps;

import java.util.HashMap;
import java.util.Map;

public final class GpsReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private GpsReporter() {
    }

    public static boolean sendSnapshot(String baseUrl, String applicationId, String token) {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            return false;
        }

        if (!GpsProbe.isSupported()) {
            return false;
        }

        Map<String, Object> snapshot = GpsProbe.collect();
        if (snapshot == null || snapshot.isEmpty()) {
            return false;
        }

        Object locationObj = snapshot.get("location");
        if (!(locationObj instanceof Map<?, ?> location) || location.isEmpty()) {
            return false;
        }

        Double latitude = extractDouble(location.get("latitude"));
        Double longitude = extractDouble(location.get("longitude"));
        if (latitude == null || longitude == null) {
            return false;
        }

        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("timestamp", AgentTimestamps.now());

        Map<String, Object> normalizedLocation = new HashMap<>();
        normalizedLocation.put("latitude", latitude);
        normalizedLocation.put("longitude", longitude);

        Double accuracy = extractDouble(location.get("accuracy_m"));
        if (accuracy == null) {
            accuracy = extractDouble(location.get("accuracy"));
        }
        if (accuracy != null) {
            normalizedLocation.put("accuracy_m", accuracy);
        }

        Double altitude = extractDouble(location.get("altitude_m"));
        if (altitude == null) {
            altitude = extractDouble(location.get("altitude"));
        }
        if (altitude != null) {
            normalizedLocation.put("altitude_m", altitude);
        }

        Double speed = extractDouble(location.get("speed_mps"));
        if (speed == null) {
            speed = extractDouble(location.get("speed"));
        }
        if (speed != null) {
            normalizedLocation.put("speed_mps", speed);
        }

        Object provider = snapshot.get("provider");
        if (provider instanceof String prov && !prov.isBlank()) {
            payload.put("provider", prov.trim());
            normalizedLocation.put("provider", prov.trim());
        } else if (location.get("provider") instanceof String providerLabel && !providerLabel.isBlank()) {
            normalizedLocation.put("provider", providerLabel.trim());
        }

        Object capturedAt = location.get("captured_at");
        if (capturedAt instanceof String ts && !ts.isBlank()) {
            normalizedLocation.put("captured_at", ts.trim());
        }

        normalizedLocation.put("source", "gps");
        payload.put("location", normalizedLocation);

        Object moduleName = snapshot.get("module_name");
        if (moduleName instanceof String module && !module.isBlank()) {
            payload.put("module_name", module.trim());
        }

        Object moduleId = snapshot.get("module_id");
        if (moduleId instanceof String id && !id.isBlank()) {
            payload.put("module_id", id.trim());
        }

        payload.put("raw", snapshot);

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/gps.php", json);
            AgentLogger.log(LogCategory.INFO, "GPS snapshot sent");
            return true;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            AgentLogger.log(LogCategory.WARNING, "GPS snapshot interrupted: " + e.getMessage());
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to send GPS snapshot: " + e.getMessage(), e);
        }
        return false;
    }

    private static Double extractDouble(Object value) {
        if (value instanceof Number number) {
            return number.doubleValue();
        }
        if (value instanceof String text) {
            String trimmed = text.trim();
            if (trimmed.isEmpty()) {
                return null;
            }
            try {
                return Double.parseDouble(trimmed.replace(',', '.'));
            } catch (NumberFormatException ignored) {
                return null;
            }
        }
        return null;
    }
}

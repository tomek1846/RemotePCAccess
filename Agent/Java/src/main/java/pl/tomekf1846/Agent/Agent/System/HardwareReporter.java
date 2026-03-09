package pl.tomekf1846.Agent.Agent.System;

import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Runtime.AgentTimestamps;

import java.util.HashMap;
import java.util.Map;

public final class HardwareReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private HardwareReporter() {
    }

    public static boolean sendSnapshot(String baseUrl, String applicationId, String token) {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            AgentLogger.log(LogCategory.WARNING, "Skipping hardware snapshot – missing application id or token");
            return false;
        }

        Map<String, Object> hardware = RemoteAccessorInfo.collect();
        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("timestamp", AgentTimestamps.now());
        payload.put("hardware", hardware);

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/hardware.php", json);
            AgentLogger.log(LogCategory.INFO, "Hardware snapshot sent");
            return true;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            AgentLogger.log(LogCategory.WARNING, "Hardware snapshot interrupted: " + e.getMessage());
            return false;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to send hardware snapshot: " + e.getMessage(), e);
            e.printStackTrace();
            return false;
        }
    }
}

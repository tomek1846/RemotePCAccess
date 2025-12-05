package pl.tomekf1846.Agent.Agent.System;

import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Runtime.AgentTimestamps;

import java.util.HashMap;
import java.util.Map;

public final class NetworkMapReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private NetworkMapReporter() {
    }

    public static boolean sendSnapshot(String baseUrl, String applicationId, String token) {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            AgentLogger.log(LogCategory.WARNING, "Pominięto mapę sieci – brak identyfikatora lub tokenu");
            return false;
        }

        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("timestamp", AgentTimestamps.now());
        payload.put("map", NetworkMapCollector.collect());

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/network_map_report.php", json);
            AgentLogger.log(LogCategory.INFO, "Mapa sieci została wysłana na serwer");
            return true;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            AgentLogger.log(LogCategory.WARNING, "Przesyłanie mapy sieci przerwane: " + e.getMessage());
            return false;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Nie udało się wysłać mapy sieci: " + e.getMessage(), e);
            return false;
        }
    }
}

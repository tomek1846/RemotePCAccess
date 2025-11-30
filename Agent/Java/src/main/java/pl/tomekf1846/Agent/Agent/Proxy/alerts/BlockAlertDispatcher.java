package pl.tomekf1846.Agent.Agent.Proxy.alerts;

import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.time.format.DateTimeFormatter;
import java.util.HashMap;
import java.util.Map;
import java.util.Objects;
import java.util.concurrent.Executors;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.TimeUnit;

public final class BlockAlertDispatcher implements AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final ScheduledExecutorService executor = Executors.newSingleThreadScheduledExecutor(r -> {
        Thread t = new Thread(r, "block-alerts");
        t.setDaemon(true);
        return t;
    });
    private final String baseUrl;

    public BlockAlertDispatcher(String baseUrl) {
        this.baseUrl = Objects.requireNonNull(baseUrl, "baseUrl");
    }

    public void dispatch(BlockEvent event) {
        executor.execute(() -> sendWithRetry(event, 0));
    }

    private void sendWithRetry(BlockEvent event, int attempt) {
        try {
            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", event.applicationId());
            payload.put("mode", event.mode());
            payload.put("original_url", event.originalUrl());
            payload.put("original_host", event.host());
            payload.put("ts", DateTimeFormatter.ISO_INSTANT.format(event.timestamp()));
            payload.put("client_ip", event.clientIp());
            if (event.reason() != null && !event.reason().isBlank()) {
                payload.put("reason", event.reason());
            }
            if (event.userName() != null && !event.userName().isBlank()) {
                payload.put("user_name", event.userName());
            }
            if (event.processName() != null && !event.processName().isBlank()) {
                payload.put("application_name", event.processName());
            }
            if (event.processPath() != null && !event.processPath().isBlank()) {
                payload.put("application_path", event.processPath());
            }
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/alerts.php", json);
            AgentLogger.log(LogCategory.INFO, "Zgłoszono blokadę: " + json);
        } catch (Exception e) {
            if (attempt >= 5) {
                AgentLogger.log(LogCategory.ERROR, "Nie udało się wysłać alertu blokady: " + e.getMessage(), e);
                return;
            }
            long delay = (long) Math.pow(2, attempt);
            AgentLogger.log(LogCategory.WARNING,
                    "Błąd wysyłania alertu (próba " + attempt + ") – ponowienie za " + delay + "s: " + e.getMessage());
            executor.schedule(() -> sendWithRetry(event, attempt + 1), delay, TimeUnit.SECONDS);
        }
    }

    @Override
    public void close() {
        executor.shutdownNow();
    }
}

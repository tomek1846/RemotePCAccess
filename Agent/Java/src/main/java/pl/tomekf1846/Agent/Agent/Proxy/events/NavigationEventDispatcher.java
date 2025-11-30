package pl.tomekf1846.Agent.Agent.Proxy.events;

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

public final class NavigationEventDispatcher implements AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final ScheduledExecutorService executor = Executors.newSingleThreadScheduledExecutor(r -> {
        Thread thread = new Thread(r, "navigation-events");
        thread.setDaemon(true);
        return thread;
    });
    private final String baseUrl;

    public NavigationEventDispatcher(String baseUrl) {
        this.baseUrl = Objects.requireNonNull(baseUrl, "baseUrl");
    }

    public void report(NavigationEvent event) {
        if (event == null) {
            return;
        }
        executor.execute(() -> sendWithRetry(event, 0));
    }

    private void sendWithRetry(NavigationEvent event, int attempt) {
        try {
            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", event.applicationId());
            payload.put("destination", event.destination());
            payload.put("original_url", event.originalUrl());
            payload.put("clicked_at", DateTimeFormatter.ISO_INSTANT.format(event.timestamp()));
            if (event.mode() != null && !event.mode().isBlank()) {
                payload.put("mode", event.mode());
            }
            if (event.clientIp() != null && !event.clientIp().isBlank()) {
                payload.put("client_ip", event.clientIp());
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
            String endpoint = baseUrl.endsWith("/")
                    ? baseUrl + "navigation.php"
                    : baseUrl + "/navigation.php";
            HttpUtil.postJson(endpoint, json);
        } catch (Exception error) {
            if (attempt >= 5) {
                AgentLogger.log(LogCategory.ERROR, "Nie udało się zgłosić odwiedzonej strony: " + error.getMessage(), error);
                return;
            }
            long delay = Math.min(30L, 1L << attempt);
            AgentLogger.log(LogCategory.WARNING,
                    "Błąd wysyłania historii odwiedzin (próba " + attempt + ") – ponawiam za " + delay + "s: "
                            + error.getMessage());
            executor.schedule(() -> sendWithRetry(event, attempt + 1), delay, TimeUnit.SECONDS);
        }
    }

    @Override
    public void close() {
        executor.shutdownNow();
    }
}

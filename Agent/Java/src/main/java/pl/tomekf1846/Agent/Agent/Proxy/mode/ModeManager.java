package pl.tomekf1846.Agent.Agent.Proxy.mode;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Proxy.FilterMode;

import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.time.Duration;
import java.util.List;
import java.util.Objects;
import java.util.concurrent.CopyOnWriteArrayList;
import java.util.concurrent.Executors;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.TimeUnit;

public final class ModeManager implements AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final String baseUrl;
    private final String applicationId;
    private final HttpClient client;
    private final List<ModeChangeListener> listeners = new CopyOnWriteArrayList<>();
    private final ScheduledExecutorService scheduler = Executors.newSingleThreadScheduledExecutor(r -> {
        Thread t = new Thread(r, "mode-refresh");
        t.setDaemon(true);
        return t;
    });
    private volatile FilterMode currentMode;
    private volatile FilterMode manualOverride;

    public ModeManager(String baseUrl, String applicationId) {
        this.baseUrl = Objects.requireNonNull(baseUrl, "baseUrl");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.client = HttpUtil.newInsecureBuilder()
                .connectTimeout(Duration.ofSeconds(10))
                .build();
    }

    public synchronized void start() {
        refreshMode();
        scheduler.scheduleAtFixedRate(this::refreshMode, 15, 15, TimeUnit.SECONDS);
    }

    public void addListener(ModeChangeListener listener) {
        listeners.add(listener);
    }

    public FilterMode currentMode() {
        return currentMode;
    }

    public synchronized void overrideMode(FilterMode newMode) {
        if (newMode == null) {
            return;
        }
        this.manualOverride = newMode;
        updateMode(newMode);
    }

    private void refreshMode() {
        if (manualOverride != null) {
            updateMode(manualOverride);
            return;
        }
        String url = baseUrl + "/internet-mode.php?application_id=" + urlEncodedApplicationId();
        try {
            HttpRequest request = HttpRequest.newBuilder(URI.create(url))
                    .header("Accept", "application/json")
                    .GET()
                    .build();
            HttpResponse<String> response = client.send(request, HttpResponse.BodyHandlers.ofString());
            if (response.statusCode() / 100 != 2) {
                throw new IllegalStateException("HTTP " + response.statusCode());
            }
            JsonNode node = MAPPER.readTree(response.body());
            String modeName = node.path("mode").asText();
            updateMode(FilterMode.fromDisplayName(modeName));
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Nie udało się pobrać trybu urządzenia z " + url + ": " + e.getMessage(), e);
        }
    }

    private void updateMode(FilterMode newMode) {
        if (newMode == null) {
            return;
        }
        FilterMode previous = this.currentMode;
        this.currentMode = newMode;
        if (previous != newMode) {
            AgentLogger.log(LogCategory.INFO, "Zmieniono tryb filtrowania na " + newMode.displayName());
            for (ModeChangeListener listener : listeners) {
                try {
                    listener.onModeChanged(newMode);
                } catch (Exception e) {
                    AgentLogger.log(LogCategory.ERROR,
                            "Listener trybu zgłosił błąd: " + e.getMessage(), e);
                }
            }
        }
    }

    @Override
    public synchronized void close() {
        scheduler.shutdownNow();
    }

    private String urlEncodedApplicationId() {
        return java.net.URLEncoder.encode(applicationId, java.nio.charset.StandardCharsets.UTF_8);
    }
}

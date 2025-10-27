package pl.tomekf1846.Agent.Proxy.mode;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Proxy.FilterMode;

import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.net.http.WebSocket;
import java.time.Duration;
import java.util.List;
import java.util.Objects;
import java.util.concurrent.CompletionStage;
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
    private final ScheduledExecutorService reconnectExecutor = Executors.newSingleThreadScheduledExecutor(r -> {
        Thread t = new Thread(r, "mode-ws-reconnect");
        t.setDaemon(true);
        return t;
    });
    private volatile FilterMode currentMode;
    private volatile WebSocket socket;
    private volatile boolean closed;

    public ModeManager(String baseUrl, String applicationId) {
        this.baseUrl = Objects.requireNonNull(baseUrl, "baseUrl");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.client = HttpClient.newBuilder()
                .connectTimeout(Duration.ofSeconds(10))
                .build();
    }

    public synchronized void start() {
        if (closed) {
            throw new IllegalStateException("Mode manager is closed");
        }
        refreshMode();
        openWebSocket();
    }

    public void addListener(ModeChangeListener listener) {
        listeners.add(listener);
    }

    public FilterMode currentMode() {
        return currentMode;
    }

    private void refreshMode() {
        String url = baseUrl + "/device/" + applicationId + "/mode";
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

    private void openWebSocket() {
        try {
            URI uri = URI.create(baseUrl.replaceFirst("^http", "ws") + "/device/" + applicationId + "/mode/ws");
            socket = client.newWebSocketBuilder()
                    .connectTimeout(Duration.ofSeconds(10))
                    .buildAsync(uri, new Listener())
                    .join();
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Nie udało się nawiązać połączenia WebSocket: " + e.getMessage(), e);
            scheduleReconnect();
        }
    }

    private void scheduleReconnect() {
        if (closed) {
            return;
        }
        reconnectExecutor.schedule(this::openWebSocket, 5, TimeUnit.SECONDS);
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
        closed = true;
        reconnectExecutor.shutdownNow();
        if (socket != null) {
            socket.abort();
            socket = null;
        }
    }

    private final class Listener implements WebSocket.Listener {
        @Override
        public void onOpen(WebSocket webSocket) {
            AgentLogger.log(LogCategory.INFO, "Połączono z kanałem WebSocket trybu filtrowania");
            WebSocket.Listener.super.onOpen(webSocket);
        }

        @Override
        public CompletionStage<?> onText(WebSocket webSocket, CharSequence data, boolean last) {
            try {
                JsonNode node = MAPPER.readTree(data.toString());
                if (node.has("mode")) {
                    updateMode(FilterMode.fromDisplayName(node.get("mode").asText()));
                }
            } catch (Exception e) {
                AgentLogger.log(LogCategory.ERROR, "Błąd parsowania komunikatu WebSocket: " + e.getMessage(), e);
            }
            return WebSocket.Listener.super.onText(webSocket, data, last);
        }

        @Override
        public void onError(WebSocket webSocket, Throwable error) {
            AgentLogger.log(LogCategory.ERROR, "Błąd WebSocket: " + error.getMessage(), error);
            scheduleReconnect();
        }

        @Override
        public CompletionStage<?> onClose(WebSocket webSocket, int statusCode, String reason) {
            AgentLogger.log(LogCategory.WARNING,
                    "Rozłączono kanał trybu filtrowania (" + statusCode + ": " + reason + ")");
            scheduleReconnect();
            return WebSocket.Listener.super.onClose(webSocket, statusCode, reason);
        }
    }
}

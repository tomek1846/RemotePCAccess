package pl.tomekf1846.Agent.Agent.Tasks;

import com.fasterxml.jackson.core.JsonProcessingException;
import com.fasterxml.jackson.databind.ObjectMapper;
import okhttp3.OkHttpClient;
import okhttp3.Request;
import okhttp3.WebSocket;
import okhttp3.WebSocketListener;
import okio.ByteString;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.io.Closeable;
import java.net.URI;
import java.time.Duration;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.TimeUnit;

/**
 * Minimalny klient WebSocket dla agenta. Utrzymuje połączenie z serwerem pośrednim
 * i wysyła statusy/logi zamiast heartbeatów HTTP.
 */
public final class WebSocketBridge implements Closeable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final Duration CONNECT_TIMEOUT = Duration.ofSeconds(10);
    private static final Duration WRITE_TIMEOUT = Duration.ofSeconds(10);

    private final OkHttpClient client;
    private final String webSocketUrl;
    private volatile WebSocket socket;
    private volatile String applicationId;
    private volatile String token;

    public WebSocketBridge(String baseApiUrl) {
        this.webSocketUrl = deriveWebSocketUrl(baseApiUrl);
        this.client = new OkHttpClient.Builder()
                .connectTimeout(CONNECT_TIMEOUT)
                .writeTimeout(WRITE_TIMEOUT)
                .pingInterval(15, TimeUnit.SECONDS)
                .build();
    }

    public synchronized void start(String applicationId, String token, String agentVersion) {
        this.applicationId = applicationId;
        this.token = token;
        Request request = new Request.Builder()
                .url(webSocketUrl)
                .build();
        this.socket = client.newWebSocket(request, new BridgeListener(agentVersion));
    }

    public void sendStatus(String status) {
        if (status == null || status.isEmpty()) {
            return;
        }
        Map<String, Object> payload = new HashMap<>();
        payload.put("type", "status");
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("status", status.toUpperCase(Locale.ROOT));
        payload.put("at", System.currentTimeMillis());
        send(payload);
    }

    public void sendLog(LogCategory level, String message) {
        Map<String, Object> payload = new HashMap<>();
        payload.put("type", "log");
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("level", level != null ? level.name() : "INFO");
        payload.put("message", message);
        payload.put("at", System.currentTimeMillis());
        send(payload);
    }

    @Override
    public synchronized void close() {
        if (socket != null) {
            try {
                socket.close(1000, "shutdown");
            } catch (Exception ignored) {
                // ignore
            }
            socket = null;
        }
        client.dispatcher().executorService().shutdown();
    }

    private void send(Map<String, Object> payload) {
        WebSocket current = socket;
        if (current == null) {
            return;
        }
        try {
            current.send(MAPPER.writeValueAsString(payload));
        } catch (JsonProcessingException e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to encode WebSocket payload: " + e.getMessage(), e);
        }
    }

    private String deriveWebSocketUrl(String baseApiUrl) {
        if (baseApiUrl == null || baseApiUrl.isBlank()) {
            return "ws://localhost:8081";
        }
        String trimmed = baseApiUrl;
        while (trimmed.endsWith("/")) {
            trimmed = trimmed.substring(0, trimmed.length() - 1);
        }
        String wsScheme;
        try {
            URI uri = URI.create(trimmed);
            String scheme = uri.getScheme();
            if (scheme == null) {
                wsScheme = "ws";
            } else if (scheme.startsWith("https")) {
                wsScheme = "wss";
            } else {
                wsScheme = "ws";
            }
            String hostPort = uri.getAuthority();
            String path = uri.getPath();
            if (path == null) {
                path = "";
            }
            if (!path.endsWith("/API")) {
                path = path + "/API";
            }
            return wsScheme + "://" + hostPort + path + "/WebSocket";
        } catch (IllegalArgumentException e) {
            return trimmed.replaceFirst("^https?", "ws") + "/WebSocket";
        }
    }

    private final class BridgeListener extends WebSocketListener {
        private final String agentVersion;

        BridgeListener(String agentVersion) {
            this.agentVersion = agentVersion;
        }

        @Override
        public void onOpen(WebSocket webSocket, okhttp3.Response response) {
            Map<String, Object> hello = new HashMap<>();
            hello.put("type", "hello");
            hello.put("role", "agent");
            hello.put("application_id", applicationId);
            hello.put("token", token);
            hello.put("agent_version", agentVersion);
            send(hello);
            AgentLogger.log(LogCategory.INFO, "WebSocket bridge connected to panel");
        }

        @Override
        public void onFailure(WebSocket webSocket, Throwable t, okhttp3.Response response) {
            AgentLogger.log(LogCategory.ERROR, "WebSocket bridge failure: " + t.getMessage(), t);
        }

        @Override
        public void onClosing(WebSocket webSocket, int code, String reason) {
            AgentLogger.log(LogCategory.INFO, "WebSocket bridge closing: " + code + " " + reason);
        }

        @Override
        public void onClosed(WebSocket webSocket, int code, String reason) {
            AgentLogger.log(LogCategory.INFO, "WebSocket bridge closed: " + code + " " + reason);
        }

        @Override
        public void onMessage(WebSocket webSocket, String text) {
            AgentLogger.log(LogCategory.DEBUG, "WS message: " + text);
        }

        @Override
        public void onMessage(WebSocket webSocket, ByteString bytes) {
            AgentLogger.log(LogCategory.DEBUG, "WS binary message: " + bytes.hex());
        }
    }
}

package pl.tomekf1846.Agent.Agent.API;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.io.IOException;
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.WebSocket;
import java.net.http.WebSocket.Builder;
import java.net.http.WebSocket.Listener;
import java.nio.ByteBuffer;
import java.time.Instant;
import java.util.Collections;
import java.util.Map;
import java.util.UUID;
import java.util.concurrent.BlockingQueue;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.CompletionStage;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.LinkedBlockingQueue;
import java.util.function.Consumer;

/**
 * Lightweight WebSocket gateway for secure bidirectional agent communication.
 * All messages are JSON envelopes with the following minimal structure:
 * <pre>
 * {"type":"hello","application_id":"...","token":"...","payload":{...},"correlation_id":"..."}
 * </pre>
 */
public final class WebSocketGateway implements Listener, AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final URI endpoint;
    private final HttpClient httpClient;
    private final Consumer<String> diagnosticLogger;
    private final BlockingQueue<Map<String, Object>> pendingCommands = new LinkedBlockingQueue<>();
    private final Map<String, CompletableFuture<Map<String, Object>>> awaiting = new ConcurrentHashMap<>();

    private volatile WebSocket socket;

    public WebSocketGateway(String endpointUrl, Consumer<String> diagnosticLogger) {
        this.endpoint = URI.create(endpointUrl);
        this.httpClient = HttpClient.newBuilder().build();
        this.diagnosticLogger = diagnosticLogger != null ? diagnosticLogger : msg -> { };
    }

    public synchronized CompletableFuture<Void> connect(String applicationId, String token) {
        if (socket != null) {
            return CompletableFuture.completedFuture(null);
        }
        Builder builder = httpClient.newWebSocketBuilder();
        return builder.buildAsync(endpoint, this)
                .thenCompose(ws -> {
                    socket = ws;
                    if (applicationId != null && token != null) {
                        return sendHello(applicationId, token, Collections.emptyMap());
                    }
                    return CompletableFuture.completedFuture(null);
                })
                .exceptionally(ex -> {
                    AgentLogger.log(LogCategory.ERROR, "WebSocket connection failed: " + ex.getMessage(), ex);
                    return null;
                });
    }

    public boolean isConnected() {
        return socket != null && socket.isOutputClosed() == false && socket.isInputClosed() == false;
    }

    public CompletableFuture<Map<String, Object>> sendRegister(Map<String, Object> payload) {
        return sendWithAck("register", payload, null, null);
    }

    public CompletableFuture<Void> sendHello(String applicationId, String token, Map<String, Object> payload) {
        return send("hello", payload, applicationId, token);
    }

    public CompletableFuture<Void> sendData(String applicationId, String token, Map<String, Object> payload) {
        return send("data", payload, applicationId, token);
    }

    public CompletableFuture<Void> sendModuleMessage(String applicationId, String token, Map<String, Object> payload) {
        return send("modules", payload, applicationId, token);
    }

    public CompletableFuture<Void> sendLog(String applicationId, String token, Map<String, Object> payload) {
        return send("log", payload, applicationId, token);
    }

    public BlockingQueue<Map<String, Object>> getPendingCommands() {
        return pendingCommands;
    }

    private CompletableFuture<Void> send(String type, Map<String, Object> payload, String applicationId, String token) {
        return sendWithAck(type, payload, applicationId, token).thenApply(map -> null);
    }

    private CompletableFuture<Map<String, Object>> sendWithAck(String type,
                                                                Map<String, Object> payload,
                                                                String applicationId,
                                                                String token) {
        if (!isConnected()) {
            CompletableFuture<Map<String, Object>> failed = new CompletableFuture<>();
            failed.completeExceptionally(new IllegalStateException("WebSocket is not connected"));
            return failed;
        }
        String correlationId = UUID.randomUUID().toString();
        Map<String, Object> envelope = Map.of(
                "type", type,
                "application_id", applicationId,
                "token", token,
                "payload", payload != null ? payload : Collections.emptyMap(),
                "correlation_id", correlationId,
                "sent_at", Instant.now().toString()
        );
        CompletableFuture<Map<String, Object>> ackFuture = new CompletableFuture<>();
        awaiting.put(correlationId, ackFuture);
        try {
            String json = MAPPER.writeValueAsString(envelope);
            socket.sendText(json, true);
        } catch (Exception e) {
            awaiting.remove(correlationId);
            ackFuture.completeExceptionally(e);
        }
        return ackFuture;
    }

    @Override
    public void onOpen(WebSocket webSocket) {
        Listener.super.onOpen(webSocket);
        diagnosticLogger.accept("WebSocket connection established: " + endpoint);
    }

    @Override
    public CompletionStage<?> onText(WebSocket webSocket, CharSequence data, boolean last) {
        try {
            Map<String, Object> message = MAPPER.readValue(data.toString(), new TypeReference<>() { });
            String correlationId = (String) message.get("correlation_id");
            if (correlationId != null && awaiting.containsKey(correlationId)) {
                awaiting.remove(correlationId).complete(message);
            }
            String type = String.valueOf(message.getOrDefault("type", ""));
            if ("action".equalsIgnoreCase(type) || "command".equalsIgnoreCase(type)) {
                Object payload = message.get("payload");
                if (payload instanceof Map<?, ?> mapPayload) {
                    pendingCommands.offer((Map<String, Object>) mapPayload);
                }
            }
        } catch (IOException e) {
            AgentLogger.log(LogCategory.ERROR, "Unable to parse WebSocket message: " + e.getMessage(), e);
        }
        return Listener.super.onText(webSocket, data, last);
    }

    @Override
    public CompletionStage<?> onBinary(WebSocket webSocket, ByteBuffer data, boolean last) {
        diagnosticLogger.accept("Ignoring unexpected binary WebSocket frame");
        return Listener.super.onBinary(webSocket, data, last);
    }

    @Override
    public CompletionStage<?> onClose(WebSocket webSocket, int statusCode, String reason) {
        diagnosticLogger.accept("WebSocket closed with status " + statusCode + " (" + reason + ")");
        socket = null;
        return Listener.super.onClose(webSocket, statusCode, reason);
    }

    @Override
    public void onError(WebSocket webSocket, Throwable error) {
        AgentLogger.log(LogCategory.ERROR, "WebSocket error: " + error.getMessage(), error);
    }

    @Override
    public void close() {
        WebSocket current = socket;
        if (current != null) {
            try {
                current.sendClose(WebSocket.NORMAL_CLOSURE, "client_shutdown");
            } catch (Exception ignored) {
                // best-effort
            }
        }
    }
}

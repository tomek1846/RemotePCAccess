package pl.tomekf1846.Agent.Media;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import dev.onvoid.webrtc.RTCIceCandidate;
import dev.onvoid.webrtc.RTCSessionDescription;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.io.IOException;
import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.time.Duration;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Optional;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.TimeUnit;

public final class WebRtcSignalingClient {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final Duration REQUEST_TIMEOUT = Duration.ofSeconds(10);
    private final HttpClient httpClient;
    private final String applicationId;
    private final String token;
    private final URI baseUri;

    public WebRtcSignalingClient(String baseUrl, String applicationId, String token, HttpClient httpClient) {
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
        this.httpClient = Objects.requireNonNull(httpClient, "httpClient");
        String normalized = baseUrl.endsWith("/") ? baseUrl : baseUrl + "/";
        this.baseUri = URI.create(normalized + "webrtc_signaling.php");
    }

    public CompletableFuture<Void> publishOffer(String monitorId,
                                          String offerId,
                                          RTCSessionDescription description,
                                          List<RTCIceCandidate> candidates,
                                          Map<String, Object> monitorDescriptor) {
        Map<String, Object> payload = new LinkedHashMap<>();
        payload.put("action", "publish_offer");
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("monitor", monitorId);
        payload.put("offer_id", offerId);
        payload.put("offer", encodeDescription(description));
        payload.put("candidates", encodeCandidates(candidates));
        payload.put("descriptor", monitorDescriptor);
        return postJson(payload).orTimeout(REQUEST_TIMEOUT.toMillis(), TimeUnit.MILLISECONDS);
    }

    public CompletableFuture<Optional<AnswerPayload>> pollAnswer(String monitorId, String offerId) {
        Map<String, String> params = new LinkedHashMap<>();
        params.put("action", "poll_answer");
        params.put("application_id", applicationId);
        params.put("token", token);
        params.put("monitor", monitorId);
        params.put("offer_id", offerId);
        URI uri = withParams(params);
        HttpRequest request = HttpRequest.newBuilder(uri)
                .timeout(REQUEST_TIMEOUT)
                .header("Accept", "application/json")
                .GET()
                .build();
        return httpClient.sendAsync(request, HttpResponse.BodyHandlers.ofString())
                .thenApply(response -> {
                    if (response.statusCode() >= 400) {
                        AgentLogger.log(LogCategory.ERROR, "Failed to poll WebRTC answer: HTTP " + response.statusCode());
                        return Optional.empty();
                    }
                    try {
                        Map<String, Object> body = MAPPER.readValue(response.body(), new TypeReference<>() {});
                        Object successRaw = body.get("success");
                        boolean success = successRaw instanceof Boolean && (Boolean) successRaw;
                        if (!success) {
                            return Optional.empty();
                        }
                        Map<String, Object> answerMap = castMap(body.get("answer"));
                        if (answerMap == null) {
                            return Optional.empty();
                        }
                        RTCSessionDescription description = decodeDescription(answerMap);
                        List<RTCIceCandidate> candidates = decodeCandidateList(body.get("candidates"));
                        return Optional.of(new AnswerPayload(description, candidates));
                    } catch (IOException e) {
                        AgentLogger.log(LogCategory.ERROR, "Failed to decode signaling response: " + e.getMessage(), e);
                        return Optional.empty();
                    }
                });
    }

    public CompletableFuture<Void> submitIceCandidates(String monitorId, String offerId, List<RTCIceCandidate> candidates, String origin) {
        if (candidates == null || candidates.isEmpty()) {
            return CompletableFuture.completedFuture(null);
        }
        Map<String, Object> payload = new LinkedHashMap<>();
        payload.put("action", "submit_ice");
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("monitor", monitorId);
        payload.put("offer_id", offerId);
        payload.put("origin", origin);
        payload.put("candidates", encodeCandidates(candidates));
        return postJson(payload).orTimeout(REQUEST_TIMEOUT.toMillis(), TimeUnit.MILLISECONDS);
    }

    public CompletableFuture<Optional<List<RTCIceCandidate>>> pollRemoteIce(String monitorId, String offerId, String target) {
        Map<String, String> params = new LinkedHashMap<>();
        params.put("action", "poll_ice");
        params.put("application_id", applicationId);
        params.put("token", token);
        params.put("monitor", monitorId);
        params.put("offer_id", offerId);
        params.put("target", target);
        URI uri = withParams(params);
        HttpRequest request = HttpRequest.newBuilder(uri)
                .timeout(REQUEST_TIMEOUT)
                .header("Accept", "application/json")
                .GET()
                .build();
        return httpClient.sendAsync(request, HttpResponse.BodyHandlers.ofString())
                .thenApply(response -> {
                    if (response.statusCode() >= 400) {
                        AgentLogger.log(LogCategory.ERROR, "Failed to poll remote ICE: HTTP " + response.statusCode());
                        return Optional.empty();
                    }
                    try {
                        Map<String, Object> body = MAPPER.readValue(response.body(), new TypeReference<>() {});
                        Object successRaw = body.get("success");
                        boolean success = successRaw instanceof Boolean && (Boolean) successRaw;
                        if (!success) {
                            return Optional.empty();
                        }
                        List<RTCIceCandidate> candidates = decodeCandidateList(body.get("candidates"));
                        if (candidates == null || candidates.isEmpty()) {
                            return Optional.empty();
                        }
                        return Optional.of(candidates);
                    } catch (IOException e) {
                        AgentLogger.log(LogCategory.ERROR, "Failed to decode ICE response: " + e.getMessage(), e);
                        return Optional.empty();
                    }
                });
    }

    private CompletableFuture<Void> postJson(Map<String, Object> payload) {
        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpRequest request = HttpRequest.newBuilder(baseUri)
                    .timeout(REQUEST_TIMEOUT)
                    .header("Content-Type", "application/json")
                    .header("Accept", "application/json")
                    .POST(HttpRequest.BodyPublishers.ofString(json))
                    .build();
            return httpClient.sendAsync(request, HttpResponse.BodyHandlers.discarding())
                    .thenAccept(response -> {
                        if (response.statusCode() >= 400) {
                            AgentLogger.log(LogCategory.ERROR, "Signaling request failed: HTTP " + response.statusCode());
                        }
                    });
        } catch (IOException e) {
            CompletableFuture<Void> future = new CompletableFuture<>();
            future.completeExceptionally(e);
            return future;
        }
    }

    private URI withParams(Map<String, String> params) {
        StringBuilder builder = new StringBuilder(baseUri.toString());
        boolean first = !builder.toString().contains("?");
        for (Map.Entry<String, String> entry : params.entrySet()) {
            if (entry.getValue() == null) {
                continue;
            }
            builder.append(first ? '?' : '&');
            first = false;
            builder.append(URLEncoder.encode(entry.getKey(), StandardCharsets.UTF_8));
            builder.append('=');
            builder.append(URLEncoder.encode(entry.getValue(), StandardCharsets.UTF_8));
        }
        return URI.create(builder.toString());
    }

    private static Map<String, Object> encodeDescription(RTCSessionDescription description) {
        if (description == null) {
            return Collections.emptyMap();
        }
        Map<String, Object> map = new LinkedHashMap<>();
        map.put("type", description.sdpType.toString().toLowerCase(Locale.ROOT));
        map.put("sdp", description.sdp);
        return map;
    }

    private static List<Map<String, Object>> encodeCandidates(List<RTCIceCandidate> candidates) {
        if (candidates == null || candidates.isEmpty()) {
            return Collections.emptyList();
        }
        return candidates.stream()
                .filter(Objects::nonNull)
                .map(candidate -> {
                    Map<String, Object> map = new LinkedHashMap<>();
                    map.put("candidate", candidate.sdp);
                    map.put("sdp_mid", candidate.sdpMid);
                    map.put("sdp_mline_index", candidate.sdpMLineIndex);
                    String serverUrl = candidate.serverUrl;
                    if (serverUrl != null) {
                        String trimmed = serverUrl.trim();
                        if (!trimmed.isEmpty()) {
                            map.put("server_url", trimmed);
                        }
                    }
                    return map;
                })
                .toList();
    }

    private static Map<String, Object> castMap(Object value) {
        if (!(value instanceof Map<?, ?> raw)) {
            return null;
        }
        Map<String, Object> result = new LinkedHashMap<>();
        for (Map.Entry<?, ?> entry : raw.entrySet()) {
            if (entry.getKey() == null) {
                continue;
            }
            result.put(entry.getKey().toString(), entry.getValue());
        }
        return result;
    }

    private static RTCSessionDescription decodeDescription(Map<String, Object> map) {
        if (map == null) {
            return null;
        }
        Object typeRaw = map.get("type");
        Object sdpRaw = map.get("sdp");
        if (!(sdpRaw instanceof String sdp) || !(typeRaw instanceof String typeString)) {
            return null;
        }
        String normalized = typeString.toUpperCase(Locale.ROOT);
        dev.onvoid.webrtc.RTCSdpType type;
        try {
            type = dev.onvoid.webrtc.RTCSdpType.valueOf(normalized);
        } catch (IllegalArgumentException e) {
            return null;
        }
        return new RTCSessionDescription(type, sdp);
    }

    private static List<RTCIceCandidate> decodeCandidateList(Object raw) {
        if (!(raw instanceof List<?> list)) {
            return Collections.emptyList();
        }
        return list.stream()
                .map(WebRtcSignalingClient::castMap)
                .filter(Objects::nonNull)
                .map(map -> {
                    Object candidateRaw = map.get("candidate");
                    Object midRaw = map.get("sdp_mid");
                    Object indexRaw = map.get("sdp_mline_index");
                    if (!(candidateRaw instanceof String candidate)) {
                        return null;
                    }
                    String sdpMid = midRaw instanceof String ? (String) midRaw : null;
                    int sdpMLineIndex = indexRaw instanceof Number ? ((Number) indexRaw).intValue() : 0;
                    String serverUrl = null;
                    Object serverRaw = map.get("server_url");
                    if (serverRaw == null) {
                        serverRaw = map.get("serverUrl");
                    }
                    if (serverRaw instanceof String value) {
                        String trimmed = value.trim();
                        if (!trimmed.isEmpty()) {
                            serverUrl = trimmed;
                        }
                    }
                    RTCIceCandidate iceCandidate = serverUrl != null
                            ? new RTCIceCandidate(sdpMid, sdpMLineIndex, candidate, serverUrl)
                            : new RTCIceCandidate(sdpMid, sdpMLineIndex, candidate);
                    return iceCandidate;
                })
                .filter(Objects::nonNull)
                .toList();
    }

    public static final class AnswerPayload {
        public final RTCSessionDescription description;
        public final List<RTCIceCandidate> candidates;

        public AnswerPayload(RTCSessionDescription description, List<RTCIceCandidate> candidates) {
            this.description = description;
            this.candidates = candidates == null ? Collections.emptyList() : List.copyOf(candidates);
        }
    }
}

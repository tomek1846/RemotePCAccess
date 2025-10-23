package pl.tomekf1846.Agent.Media.Stream;

import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.Collection;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.Objects;

final class MonitorMetadataPublisher {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private final java.util.function.Supplier<ScreenStreamerConfig> configSupplier;
    private final HttpClient httpClient;
    private final String endpointBase;
    private final String applicationId;
    private final String token;

    private volatile String lastSignature = "";
    private volatile long lastSentAt = 0L;

    MonitorMetadataPublisher(java.util.function.Supplier<ScreenStreamerConfig> configSupplier,
                              HttpClient httpClient, String endpointBase, String applicationId, String token) {
        this.configSupplier = Objects.requireNonNull(configSupplier, "configSupplier");
        this.httpClient = Objects.requireNonNull(httpClient, "httpClient");
        this.endpointBase = Objects.requireNonNull(endpointBase, "endpointBase");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
    }

    void send(Collection<MonitorInfo> monitors, Collection<String> activeMonitors,
              boolean streaming, boolean force) {
        long now = System.currentTimeMillis();
        String signature = computeSignature(monitors, activeMonitors, streaming);
        ScreenStreamerConfig config = config();
        if (!force && signature.equals(lastSignature)
                && (now - lastSentAt) < config.metadataRefreshInterval().toMillis()) {
            return;
        }
        lastSignature = signature;
        lastSentAt = now;

        Collection<String> active = activeMonitors == null ? List.of() : activeMonitors;
        Map<String, Object> payload = new LinkedHashMap<>();
        payload.put("streaming", streaming);
        payload.put("target_fps", config.targetFps());
        payload.put("target_width", config.targetWidth());
        payload.put("target_height", config.targetHeight());
        payload.put("bitrate", config.videoBitrate());
        payload.put("segment_duration_ms", config.segmentDuration().toMillis());
        payload.put("transport", Map.of(
                "type", "cmaf",
                "format", "video/mp4",
                "codec", "h264",
                "segment_duration_ms", config.segmentDuration().toMillis()
        ));
        List<Map<String, Object>> monitorPayload = new ArrayList<>();
        for (MonitorInfo monitor : monitors) {
            Map<String, Object> descriptor = new LinkedHashMap<>();
            descriptor.put("id", monitor.id());
            descriptor.put("label", monitor.label());
            descriptor.put("device_id", monitor.deviceId());
            descriptor.put("width", monitor.width());
            descriptor.put("height", monitor.height());
            descriptor.put("refresh_hz", monitor.refreshRate());
            descriptor.put("primary", monitor.primary());
            descriptor.put("streaming", active.contains(monitor.id()));
            descriptor.put("target_fps", config.targetFps());
            descriptor.put("target_width", config.targetWidth());
            descriptor.put("target_height", config.targetHeight());
            descriptor.put("bitrate", config.videoBitrate());
            descriptor.put("segment_duration_ms", config.segmentDuration().toMillis());
            descriptor.put("transport", Map.of(
                    "type", "cmaf",
                    "format", "video/mp4",
                    "codec", "h264",
                    "segment_duration_ms", config.segmentDuration().toMillis()
            ));
            monitorPayload.add(descriptor);
        }
        payload.put("monitors", monitorPayload);
        if (!active.isEmpty()) {
            payload.put("active_monitors", List.copyOf(active));
        }
        postJson(payload);
    }

    void reset() {
        lastSignature = "";
        lastSentAt = 0L;
    }

    private void postJson(Map<String, Object> payload) {
        try {
            String json = MAPPER.writeValueAsString(payload);
            URI uri = buildUri(Map.of());
            HttpRequest request = HttpRequest.newBuilder(uri)
                    .timeout(config().requestTimeout())
                    .header("Content-Type", "application/json")
                    .POST(HttpRequest.BodyPublishers.ofString(json))
                    .build();
            httpClient.sendAsync(request, HttpResponse.BodyHandlers.discarding())
                    .exceptionally(error -> {
                        AgentLogger.log(LogCategory.ERROR,
                                "Failed to send stream metadata: " + error.getMessage(), error);
                        return null;
                    });
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Failed to encode stream metadata: " + e.getMessage(), e);
        }
    }

    private String computeSignature(Collection<MonitorInfo> monitors,
                                    Collection<String> activeMonitors,
                                    boolean streaming) {
        ScreenStreamerConfig config = config();
        Collection<String> active = activeMonitors == null ? List.of() : activeMonitors;
        StringBuilder builder = new StringBuilder(streaming ? '1' : '0');
        builder.append('|').append(config.targetFps());
        builder.append('|').append(config.targetWidth()).append('x').append(config.targetHeight());
        builder.append('|').append(config.videoBitrate());
        builder.append('|').append(config.segmentDuration().toMillis());
        for (MonitorInfo monitor : monitors) {
            builder.append('|').append(monitor.id())
                    .append(':').append(monitor.width())
                    .append('x').append(monitor.height())
                    .append('@').append(monitor.refreshRate());
            if (active.contains(monitor.id())) {
                builder.append('*');
            }
        }
        return builder.toString();
    }

    private URI buildUri(Map<String, String> extraParams) {
        StringBuilder builder = new StringBuilder(endpointBase);
        Map<String, String> params = new LinkedHashMap<>();
        params.put("application_id", applicationId);
        params.put("token", token);
        params.putAll(extraParams);
        boolean first = true;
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

    private ScreenStreamerConfig config() {
        ScreenStreamerConfig cfg = configSupplier.get();
        if (cfg == null) {
            throw new IllegalStateException("Screen streamer configuration supplier returned null");
        }
        return cfg;
    }
}

package pl.tomekf1846.Agent.Agent.Streaming;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import org.jetbrains.annotations.NotNull;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.io.IOException;
import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.nio.file.Path;
import java.time.Duration;
import java.util.Collection;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.Executors;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;

public final class ScreenManager implements AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final int DEFAULT_TARGET_WIDTH = 1920;
    private static final int DEFAULT_TARGET_HEIGHT = 1080;
    private static final int DEFAULT_FPS = 30;
    private static final String DEFAULT_BITRATE = "6M";
    private static final int DEFAULT_LATENCY_MS = 0;
    private static final int DEFAULT_SEGMENT_DURATION_MS = 1000;

    private final String baseUrl;
    private final String applicationId;
    private final String token;
    private final HttpClient httpClient;
    private final URI statusEndpoint;

    private final AtomicBoolean running = new AtomicBoolean(false);
    private final Map<Integer, ScreenStreamer> streamers = new ConcurrentHashMap<>();
    private final ScheduledExecutorService executor = Executors.newScheduledThreadPool(3, runnable -> {
        Thread thread = new Thread(runnable, "screen-manager-" + runnable.hashCode());
        thread.setDaemon(true);
        return thread;
    });

    private volatile StreamSettingsBundle settingsBundle = StreamSettingsBundle.defaultBundle();
    private final AtomicBoolean configurationDirty = new AtomicBoolean(true);

    public ScreenManager(String baseUrl, String applicationId, String token) {
        this.baseUrl = Objects.requireNonNull(baseUrl, "baseUrl");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = token;
        this.httpClient = HttpUtil.newInsecureBuilder()
                .connectTimeout(Duration.ofSeconds(5))
                .version(HttpClient.Version.HTTP_1_1)
                .build();
        this.statusEndpoint = buildStatusEndpoint(baseUrl);
    }

    public void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }
        AgentLogger.log(LogCategory.INFO, "Starting screen streaming manager");
        refreshConfiguration();
        refreshMonitors();
        executor.scheduleWithFixedDelay(this::refreshConfiguration, 5, 5, TimeUnit.SECONDS);
        executor.scheduleWithFixedDelay(this::refreshMonitors, 5, 5, TimeUnit.SECONDS);
        executor.scheduleWithFixedDelay(this::reportStatuses, 5, 5, TimeUnit.SECONDS);
    }

    @Override
    public void close() {
        if (!running.compareAndSet(true, false)) {
            running.set(false);
        }
        executor.shutdownNow();
        for (ScreenStreamer streamer : streamers.values()) {
            try {
                streamer.close();
            } catch (Exception e) {
                AgentLogger.log(LogCategory.WARNING,
                        "Failed to stop streamer for monitor " + streamer.descriptor().id() + ": " + e.getMessage());
            }
        }
        sendOfflineStatuses();
        streamers.clear();
    }

    private void refreshConfiguration() {
        if (!running.get()) {
            return;
        }
        URI endpoint = buildConfigurationEndpoint();
        if (endpoint == null) {
            return;
        }
        try {
            StreamSettingsBundle fetched = fetchConfigurationFromServer(endpoint);
            if (fetched != null && !fetched.equals(settingsBundle)) {
                settingsBundle = fetched;
                configurationDirty.set(true);
                StreamSettings defaults = fetched.defaults();
                AgentLogger.log(LogCategory.INFO,
                        String.format(Locale.ROOT,
                                "Stream settings updated (%dx%d @ %dfps, bitrate=%s, latency=%dms, segment=%dms)",
                                defaults.width(),
                                defaults.height(),
                                defaults.fps(),
                                defaults.bitrate(),
                                defaults.latencyMs(),
                                defaults.segmentDurationMs()));
            }
        } catch (Exception error) {
            if (error instanceof InterruptedException) {
                Thread.currentThread().interrupt();
                return;
            }
            AgentLogger.log(LogCategory.WARNING,
                    "Failed to refresh stream configuration: " + error.getMessage());
        }
    }

    private void refreshMonitors() {
        if (!running.get()) {
            return;
        }
        MonitorDescriptor[] descriptors = MonitorDescriptor.discover();
        Map<Integer, MonitorDescriptor> discovered = new LinkedHashMap<>();
        for (MonitorDescriptor descriptor : descriptors) {
            discovered.put(descriptor.id(), descriptor);
        }

        if (configurationDirty.getAndSet(false)) {
            for (Integer monitorId : new LinkedHashMap<>(streamers).keySet()) {
                ScreenStreamer restarted = streamers.remove(monitorId);
                if (restarted != null) {
                    AgentLogger.log(LogCategory.INFO,
                            "Restarting stream for monitor " + monitorId + " due to configuration change");
                    restarted.close();
                    sendStatus(restarted.status().withOnline());
                }
            }
        }

        // Stop removed monitors.
        for (Integer monitorId : streamers.keySet()) {
            if (!discovered.containsKey(monitorId)) {
                ScreenStreamer removed = streamers.remove(monitorId);
                if (removed != null) {
                    AgentLogger.log(LogCategory.INFO,
                            "Stopping stream for removed monitor " + monitorId);
                    removed.close();
                    sendStatus(removed.status().withOnline());
                }
            }
        }

        // Start new monitors.
        for (Map.Entry<Integer, MonitorDescriptor> entry : discovered.entrySet()) {
            final int monitorId = entry.getKey();
            streamers.computeIfAbsent(monitorId,
                    id -> startStreamer(entry.getValue(), settingsBundle.resolve(monitorId)));
        }
    }

    private ScreenStreamer startStreamer(MonitorDescriptor descriptor, StreamSettings settings) {
        try {
            Path baseDir = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveBaseDir(), "StreamSegments");
            Path streamDir = AgentDirectories.ensureSubDirectory(baseDir, "monitor-" + descriptor.id());
            Path logFile = streamDir.resolve(String.format(Locale.ROOT, "ffmpeg-monitor-%d.log", descriptor.id()));
            StreamSettings effective = settings != null ? settings : StreamSettings.defaultSettings();
            ScreenStreamer streamer = new ScreenStreamer(descriptor,
                    streamDir,
                    logFile,
                    effective.width(),
                    effective.height(),
                    effective.fps(),
                    effective.bitrate(),
                    effective.latencyMs(),
                    effective.segmentDurationMs(),
                    httpClient,
                    baseUrl,
                    applicationId,
                    token);
            streamer.start();
            AgentLogger.log(LogCategory.INFO,
                    String.format(Locale.ROOT,
                            "Started screen stream for monitor %d (%dx%d @ %dfps, bitrate=%s, latency=%dms, segment=%dms)",
                            descriptor.id(),
                            effective.width(),
                            effective.height(),
                            effective.fps(),
                            effective.bitrate(),
                            effective.latencyMs(),
                            effective.segmentDurationMs()));
            return streamer;
        } catch (IOException e) {
            AgentLogger.log(LogCategory.ERROR,
                    String.format(Locale.ROOT,
                            "Failed to prepare stream directory for monitor %d: %s",
                            descriptor.id(),
                            e.getMessage()),
                    e);
            return null;
        }
    }

    private StreamSettingsBundle fetchConfigurationFromServer(URI endpoint)
            throws IOException, InterruptedException {
        HttpRequest request = HttpRequest.newBuilder(endpoint)
                .timeout(Duration.ofSeconds(5))
                .header("Accept", "application/json")
                .GET()
                .build();
        HttpResponse<String> response = httpClient.send(request, HttpResponse.BodyHandlers.ofString(StandardCharsets.UTF_8));
        if (response.statusCode() < 200 || response.statusCode() >= 300) {
            return null;
        }
        Map<String, Object> payload = MAPPER.readValue(response.body(), new TypeReference<>() { });
        if (!Boolean.TRUE.equals(payload.get("success"))) {
            return null;
        }
        Object configurationObject = payload.get("configuration");
        if (!(configurationObject instanceof Map<?, ?> configurationMapRaw)) {
            return null;
        }
        Map<String, Object> configurationMap = new LinkedHashMap<>();
        configurationMapRaw.forEach((key, value) -> configurationMap.put(String.valueOf(key), value));
        return parseSettingsBundle(configurationMap);
    }

    private StreamSettingsBundle parseSettingsBundle(Map<String, Object> configuration) {
        StreamSettings defaults = parseSettings(configuration, StreamSettings.defaultSettings());
        Map<Integer, StreamSettings> perMonitor = new LinkedHashMap<>();
        Object monitors = configuration.get("monitors");
        if (monitors instanceof Map<?, ?> monitorsMap) {
            monitorsMap.forEach((key, value) -> {
                int monitorId = parseInt(key, -1);
                if (monitorId < 0) {
                    return;
                }
                Map<String, Object> monitorConfig = value instanceof Map<?, ?>
                        ? new LinkedHashMap<>()
                        : Collections.emptyMap();
                if (value instanceof Map<?, ?> map) {
                    map.forEach((entryKey, entryValue) -> monitorConfig.put(String.valueOf(entryKey), entryValue));
                }
                perMonitor.put(monitorId, parseSettings(monitorConfig, defaults));
            });
        }
        return new StreamSettingsBundle(defaults, perMonitor);
    }

    private StreamSettings parseSettings(Map<String, Object> payload, StreamSettings fallback) {
        if (payload == null || payload.isEmpty()) {
            return fallback;
        }
        int width = parseInt(payload.get("width"), fallback.width());
        int height = parseInt(payload.get("height"), fallback.height());
        int fps = parseInt(payload.get("fps"), fallback.fps());
        String bitrate = parseBitrate(payload.get("bitrate"), fallback.bitrate());
        int latencyMs = parseLatency(payload.get("latency_ms"), fallback.latencyMs());
        int segmentDurationMs = parseInt(payload.get("segment_duration_ms"), fallback.segmentDurationMs());
        if (segmentDurationMs <= 0) {
            segmentDurationMs = parseInt(payload.get("segment_duration"), segmentDurationMs);
        }
        return new StreamSettings(width, height, fps, bitrate, latencyMs, segmentDurationMs);
    }

    private int parseInt(Object value, int fallback) {
        if (value instanceof Number number) {
            return Math.max(1, number.intValue());
        }
        if (value instanceof String string) {
            String trimmed = string.trim();
            if (!trimmed.isEmpty()) {
                try {
                    return Math.max(1, Integer.parseInt(trimmed));
                } catch (NumberFormatException ignored) {
                    return fallback;
                }
            }
        }
        return fallback;
    }

    private int parseLatency(Object value, int fallback) {
        if (value instanceof Number number) {
            return Math.max(0, number.intValue());
        }
        if (value instanceof String string) {
            String trimmed = string.trim();
            if (!trimmed.isEmpty()) {
                try {
                    return Math.max(0, Integer.parseInt(trimmed));
                } catch (NumberFormatException ignored) {
                    return fallback;
                }
            }
        }
        return Math.max(0, fallback);
    }

    private String parseBitrate(Object value, String fallback) {
        if (value instanceof Number number) {
            int numeric = number.intValue();
            if (numeric <= 0) {
                return fallback;
            }
            if (numeric % 1_000_000 == 0) {
                return (numeric / 1_000_000) + "M";
            }
            if (numeric % 1000 == 0) {
                return (numeric / 1000) + "k";
            }
            return numeric + "k";
        }
        if (value instanceof String string) {
            String trimmed = string.trim();
            if (!trimmed.isEmpty()) {
                return trimmed;
            }
        }
        return fallback;
    }

    private void reportStatuses() {
        if (!running.get()) {
            return;
        }
        Collection<ScreenStreamer> active = streamers.values();
        for (ScreenStreamer streamer : active) {
            if (streamer == null) {
                continue;
            }
            sendStatus(streamer.status());
        }
    }

    private void sendStatus(MonitorStatus status) {
        if (status == null) {
            return;
        }
        try {
            Map<String, Object> payload = getStringObjectMap(status);
            byte[] body = MAPPER.writeValueAsBytes(payload);
            HttpRequest request = HttpRequest.newBuilder(statusEndpoint)
                    .timeout(Duration.ofSeconds(5))
                    .header("Content-Type", "application/json")
                    .POST(HttpRequest.BodyPublishers.ofByteArray(body))
                    .build();
            httpClient.sendAsync(request, HttpResponse.BodyHandlers.discarding())
                    .exceptionally(error -> {
                        AgentLogger.log(LogCategory.WARNING,
                                "Failed to send stream status: " + error.getMessage());
                        return null;
                    });
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Unable to publish stream status: " + e.getMessage());
        }
    }

    private @NotNull Map<String, Object> getStringObjectMap(MonitorStatus status) {
        Map<String, Object> payload = new LinkedHashMap<>();
        payload.put("application_id", applicationId);
        payload.put("monitor", status.monitorId());
        payload.put("status", status.online() ? "online" : "offline");
        payload.put("fps", status.fps());
        payload.put("width", status.width());
        payload.put("height", status.height());
        payload.put("timestamp", status.timestamp());
        payload.put("agent_latency_ms", Math.max(0, status.latencyMs()));
        if (token != null && !token.isBlank()) {
            payload.put("token", token);
        }
        return payload;
    }

    private void sendOfflineStatuses() {
        for (ScreenStreamer streamer : streamers.values()) {
            sendStatus(streamer.status().withOnline());
        }
    }

    private URI buildConfigurationEndpoint() {
        if (token == null || token.isBlank()) {
            return null;
        }
        String normalized = baseUrl.endsWith("/") ? baseUrl : baseUrl + "/";
        StringBuilder builder = new StringBuilder(normalized)
                .append("media_stream.php?action=configuration")
                .append("&application_id=")
                .append(URLEncoder.encode(applicationId, StandardCharsets.UTF_8));
        builder.append("&token=").append(URLEncoder.encode(token, StandardCharsets.UTF_8));
        return URI.create(builder.toString());
    }

    private URI buildStatusEndpoint(String baseUrl) {
        String normalized = baseUrl.endsWith("/") ? baseUrl : baseUrl + "/";
        return URI.create(normalized + "API/stream_status.php");
    }

    private record StreamSettings(int width, int height, int fps, String bitrate, int latencyMs,
                                  int segmentDurationMs) {
            private StreamSettings(int width, int height, int fps, String bitrate, int latencyMs,
                                   int segmentDurationMs) {
                this.width = Math.max(16, width);
                this.height = Math.max(16, height);
                this.fps = Math.max(1, fps);
                this.bitrate = (bitrate == null || bitrate.isBlank()) ? DEFAULT_BITRATE : bitrate;
                this.latencyMs = Math.max(0, latencyMs);
                this.segmentDurationMs = Math.max(0, segmentDurationMs);
            }

            static StreamSettings defaultSettings() {
                return new StreamSettings(DEFAULT_TARGET_WIDTH, DEFAULT_TARGET_HEIGHT, DEFAULT_FPS, DEFAULT_BITRATE,
                        DEFAULT_LATENCY_MS, DEFAULT_SEGMENT_DURATION_MS);
            }

            @Override
            public boolean equals(Object o) {
                if (this == o) {
                    return true;
                }
                if (!(o instanceof StreamSettings that)) {
                    return false;
                }
                return width == that.width
                        && height == that.height
                        && fps == that.fps
                        && latencyMs == that.latencyMs
                        && segmentDurationMs == that.segmentDurationMs
                        && bitrate.equals(that.bitrate);
            }

            @Override
            public int hashCode() {
                int result = Integer.hashCode(width);
                result = 31 * result + Integer.hashCode(height);
                result = 31 * result + Integer.hashCode(fps);
                result = 31 * result + bitrate.hashCode();
                result = 31 * result + Integer.hashCode(latencyMs);
                result = 31 * result + Integer.hashCode(segmentDurationMs);
                return result;
            }
        }

    private record StreamSettingsBundle(StreamSettings defaults, Map<Integer, StreamSettings> perMonitor) {
            private StreamSettingsBundle(StreamSettings defaults, Map<Integer, StreamSettings> perMonitor) {
                this.defaults = defaults;
                this.perMonitor = Collections.unmodifiableMap(new LinkedHashMap<>(perMonitor));
            }

            static StreamSettingsBundle defaultBundle() {
                return new StreamSettingsBundle(StreamSettings.defaultSettings(), Collections.emptyMap());
            }

            StreamSettings resolve(int monitorId) {
                return perMonitor.getOrDefault(monitorId, defaults);
            }

            @Override
            public boolean equals(Object o) {
                if (this == o) {
                    return true;
                }
                if (!(o instanceof StreamSettingsBundle that)) {
                    return false;
                }
                return defaults.equals(that.defaults) && perMonitor.equals(that.perMonitor);
            }

    }
}

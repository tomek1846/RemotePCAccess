package pl.tomekf1846.Agent.Media.Streaming;

import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.io.IOException;
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.file.Path;
import java.time.Duration;
import java.util.Collection;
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

    private final String baseUrl;
    private final String applicationId;
    private final String token;
    private final HttpClient httpClient;
    private final URI statusEndpoint;

    private final AtomicBoolean running = new AtomicBoolean(false);
    private final Map<Integer, ScreenStreamer> streamers = new ConcurrentHashMap<>();
    private final ScheduledExecutorService executor = Executors.newScheduledThreadPool(2, runnable -> {
        Thread thread = new Thread(runnable, "screen-manager-" + runnable.hashCode());
        thread.setDaemon(true);
        return thread;
    });

    public ScreenManager(String baseUrl, String applicationId, String token) {
        this.baseUrl = Objects.requireNonNull(baseUrl, "baseUrl");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = token;
        this.httpClient = HttpClient.newBuilder()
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
        refreshMonitors();
        executor.scheduleWithFixedDelay(this::refreshMonitors, 10, 10, TimeUnit.SECONDS);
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

    private void refreshMonitors() {
        if (!running.get()) {
            return;
        }
        MonitorDescriptor[] descriptors = MonitorDescriptor.discover();
        Map<Integer, MonitorDescriptor> discovered = new LinkedHashMap<>();
        for (MonitorDescriptor descriptor : descriptors) {
            discovered.put(descriptor.id(), descriptor);
        }

        // Stop removed monitors.
        for (Integer monitorId : streamers.keySet()) {
            if (!discovered.containsKey(monitorId)) {
                ScreenStreamer removed = streamers.remove(monitorId);
                if (removed != null) {
                    AgentLogger.log(LogCategory.INFO,
                            "Stopping stream for removed monitor " + monitorId);
                    removed.close();
                    sendStatus(removed.status().withOnline(false));
                }
            }
        }

        // Start new monitors.
        for (Map.Entry<Integer, MonitorDescriptor> entry : discovered.entrySet()) {
            streamers.computeIfAbsent(entry.getKey(), id -> startStreamer(entry.getValue()));
        }
    }

    private ScreenStreamer startStreamer(MonitorDescriptor descriptor) {
        try {
            Path baseDir = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveBaseDir(), "StreamSegments");
            Path streamDir = AgentDirectories.ensureSubDirectory(baseDir, "monitor-" + descriptor.id());
            Path logFile = streamDir.resolve(String.format(Locale.ROOT, "ffmpeg-monitor-%d.log", descriptor.id()));
            ScreenStreamer streamer = new ScreenStreamer(descriptor,
                    streamDir,
                    logFile,
                    DEFAULT_TARGET_WIDTH,
                    DEFAULT_TARGET_HEIGHT,
                    DEFAULT_FPS,
                    DEFAULT_BITRATE,
                    httpClient,
                    baseUrl,
                    applicationId,
                    token);
            streamer.start();
            AgentLogger.log(LogCategory.INFO,
                    String.format(Locale.ROOT,
                            "Started screen stream for monitor %d (%dx%d @ %dfps)",
                            descriptor.id(),
                            descriptor.width(),
                            descriptor.height(),
                            DEFAULT_FPS));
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
            Map<String, Object> payload = new LinkedHashMap<>();
            payload.put("application_id", applicationId);
            payload.put("monitor", status.monitorId());
            payload.put("status", status.online() ? "online" : "offline");
            payload.put("fps", status.fps());
            payload.put("width", status.width());
            payload.put("height", status.height());
            payload.put("timestamp", status.timestamp());
            if (token != null && !token.isBlank()) {
                payload.put("token", token);
            }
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

    private void sendOfflineStatuses() {
        for (ScreenStreamer streamer : streamers.values()) {
            sendStatus(streamer.status().withOnline(false));
        }
    }

    private URI buildStatusEndpoint(String baseUrl) {
        String normalized = baseUrl.endsWith("/") ? baseUrl : baseUrl + "/";
        return URI.create(normalized + "API/stream_status.php");
    }
}

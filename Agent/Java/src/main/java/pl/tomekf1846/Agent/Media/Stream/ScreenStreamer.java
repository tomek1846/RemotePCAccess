package pl.tomekf1846.Agent.Media.Stream;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.time.Duration;
import java.util.ArrayList;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Set;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.ScheduledFuture;
import java.util.concurrent.ScheduledThreadPoolExecutor;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.concurrent.atomic.AtomicReference;
import java.util.function.Supplier;

public final class ScreenStreamer implements AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final AtomicInteger THREAD_COUNTER = new AtomicInteger();

    private final AtomicReference<ScreenStreamerConfig> configRef;
    private final String applicationId;
    private final String token;
    private final String endpointBase;
    private final HttpClient httpClient;
    private final MonitorMetadataPublisher metadataPublisher;
    private final MonitorDiscovery monitorDiscovery = new MonitorDiscovery();
    private final AtomicBoolean running = new AtomicBoolean(false);
    private final Map<String, MonitorImageStream> streams = new ConcurrentHashMap<>();
    private final Object monitorLock = new Object();

    private ScheduledThreadPoolExecutor executor;
    private ScheduledFuture<?> metadataFuture;

    public ScreenStreamer(String baseUrl, String applicationId, String token) {
        this(baseUrl, applicationId, token, ScreenStreamerConfig.defaults());
    }

    ScreenStreamer(String baseUrl, String applicationId, String token, ScreenStreamerConfig config) {
        Objects.requireNonNull(config, "config");
        this.configRef = new AtomicReference<>(config);
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
        Objects.requireNonNull(baseUrl, "baseUrl");
        String normalized = baseUrl.endsWith("/") ? baseUrl : baseUrl + "/";
        this.endpointBase = normalized + "media_stream.php";
        this.httpClient = HttpClient.newBuilder()
                .connectTimeout(config.requestTimeout())
                .version(HttpClient.Version.HTTP_1_1)
                .build();
        this.metadataPublisher = new MonitorMetadataPublisher(this::config, httpClient, endpointBase, applicationId, token);
    }

    public void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }
        try {
            this.executor = createExecutor();
            reloadConfiguration(true);
            AgentLogger.log(LogCategory.INFO, String.format(Locale.ROOT,
                    "Screen streamer started (CMAF H.264, target=%dx%d@%dfps)",
                    config().targetWidth(),
                    config().targetHeight(),
                    config().targetFps()));
            refreshMonitors();
            metadataFuture = executor.scheduleWithFixedDelay(this::refreshMonitors, 5, 5, TimeUnit.SECONDS);
        } catch (Throwable error) {
            AgentLogger.log(LogCategory.ERROR,
                    "Unable to start screen streamer: " + error.getMessage(), error);
            running.set(false);
            cleanupExecutor();
            metadataPublisher.send(List.of(), Set.of(), false, true);
        }
    }

    private ScheduledThreadPoolExecutor createExecutor() {
        int poolSize = Math.max(2, Runtime.getRuntime().availableProcessors());
        ScheduledThreadPoolExecutor exec = new ScheduledThreadPoolExecutor(poolSize, runnable -> {
            Thread thread = new Thread(runnable, "media-stream-" + THREAD_COUNTER.incrementAndGet());
            thread.setDaemon(true);
            return thread;
        });
        exec.setRemoveOnCancelPolicy(true);
        return exec;
    }

    private void refreshMonitors() {
        if (!running.get()) {
            return;
        }
        try {
            reloadConfiguration(false);
            Map<String, MonitorInfo> discovered = monitorDiscovery.discover();
            Set<String> activeStreamIds;
            synchronized (monitorLock) {
                updateStreamsLocked(discovered);
                activeStreamIds = collectActiveStreams();
            }
            metadataPublisher.send(discovered.values(), activeStreamIds, running.get(), false);
        } catch (Throwable error) {
            AgentLogger.log(LogCategory.ERROR,
                    "Failed to refresh monitors: " + error.getMessage(), error);
        }
    }

    private Set<String> collectActiveStreams() {
        Set<String> active = new LinkedHashSet<>();
        for (Map.Entry<String, MonitorImageStream> entry : streams.entrySet()) {
            if (entry.getValue().isHealthy()) {
                active.add(entry.getKey());
            }
        }
        return active;
    }

    private void updateStreamsLocked(Map<String, MonitorInfo> discovered) {
        Set<String> allowed = selectAllowedMonitors(discovered);
        streams.entrySet().removeIf(entry -> {
            String id = entry.getKey();
            if (!discovered.containsKey(id) || !allowed.contains(id)) {
                entry.getValue().close();
                return true;
            }
            MonitorInfo info = discovered.get(id);
            if (info != null) {
                entry.getValue().update(info);
            }
            return false;
        });
        for (String id : allowed) {
            if (streams.containsKey(id)) {
                continue;
            }
            MonitorInfo info = discovered.get(id);
            if (info == null) {
                continue;
            }
            MonitorImageStream stream = instantiateStream(info);
            if (stream != null) {
                streams.put(id, stream);
                stream.start();
            }
        }
    }

    private MonitorImageStream instantiateStream(MonitorInfo info) {
        Supplier<Boolean> runningSupplier = running::get;
        return new MonitorImageStream(config(), httpClient, endpointBase, applicationId, token, info, runningSupplier);
    }

    private Set<String> selectAllowedMonitors(Map<String, MonitorInfo> discovered) {
        if (discovered.isEmpty()) {
            return Set.of();
        }
        List<MonitorInfo> ordered = new ArrayList<>(discovered.values());
        ordered.sort((a, b) -> {
            int primaryCompare = Boolean.compare(!a.primary(), !b.primary());
            if (primaryCompare != 0) {
                return primaryCompare;
            }
            return Integer.compare(parseMonitorIndex(a.id()), parseMonitorIndex(b.id()));
        });
        Set<String> allowed = new LinkedHashSet<>();
        for (MonitorInfo info : ordered) {
            if (allowed.size() >= config().maxSimultaneousStreams()) {
                break;
            }
            allowed.add(info.id());
        }
        return allowed;
    }

    private static int parseMonitorIndex(String id) {
        if (id == null) {
            return Integer.MAX_VALUE;
        }
        try {
            return Integer.parseInt(id);
        } catch (NumberFormatException e) {
            return Integer.MAX_VALUE;
        }
    }

    @Override
    public void close() {
        if (metadataFuture != null) {
            metadataFuture.cancel(true);
            metadataFuture = null;
        }
        if (!running.compareAndSet(true, false)) {
            running.set(false);
        }
        stopAllStreams();
        cleanupExecutor();
        metadataPublisher.send(List.of(), Set.of(), false, true);
        metadataPublisher.reset();
    }

    private void stopAllStreams() {
        synchronized (monitorLock) {
            streams.values().forEach(MonitorImageStream::close);
            streams.clear();
        }
    }

    private ScreenStreamerConfig config() {
        return configRef.get();
    }

    private void reloadConfiguration(boolean force) {
        ScreenStreamerConfig current = config();
        ScreenStreamerConfig updated = fetchRemoteConfiguration(current);
        if (updated == null || updated.equals(current)) {
            return;
        }
        configRef.set(updated);
        metadataPublisher.reset();
        AgentLogger.log(LogCategory.INFO,
                String.format(Locale.ROOT,
                        "Screen streaming profile updated to %dx%d@%dfps (%s)",
                        updated.targetWidth(),
                        updated.targetHeight(),
                        updated.targetFps(),
                        updated.videoBitrate()));
        if (!force) {
            restartAllStreams();
        }
    }

    private void restartAllStreams() {
        synchronized (monitorLock) {
            streams.values().forEach(MonitorImageStream::close);
            streams.clear();
        }
    }

    private ScreenStreamerConfig fetchRemoteConfiguration(ScreenStreamerConfig fallback) {
        try {
            URI uri = buildConfigUri();
            HttpRequest request = HttpRequest.newBuilder(uri)
                    .timeout(Duration.ofSeconds(5))
                    .GET()
                    .build();
            HttpResponse<String> response = httpClient.send(request, HttpResponse.BodyHandlers.ofString());
            if (response.statusCode() >= 200 && response.statusCode() < 300) {
                Map<String, Object> payload = MAPPER.readValue(response.body(), new TypeReference<>() { });
                return ScreenStreamerConfig.fromMap(fallback, payload);
            }
            AgentLogger.log(LogCategory.WARNING,
                    "Remote configuration request failed with HTTP " + response.statusCode());
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Failed to fetch remote screen streaming configuration: " + e.getMessage());
        }
        return fallback;
    }

    private URI buildConfigUri() {
        StringBuilder builder = new StringBuilder(endpointBase);
        builder.append(endpointBase.contains("?") ? '&' : '?');
        builder.append("action=configuration");
        builder.append('&').append("application_id=")
                .append(URLEncoder.encode(applicationId, StandardCharsets.UTF_8));
        builder.append('&').append("token=")
                .append(URLEncoder.encode(token, StandardCharsets.UTF_8));
        return URI.create(builder.toString());
    }

    private void cleanupExecutor() {
        if (executor != null) {
            executor.shutdownNow();
            executor = null;
        }
    }
}

package pl.tomekf1846.Agent.Media.Stream;

import dev.onvoid.webrtc.PeerConnectionFactory;
import dev.onvoid.webrtc.internal.NativeLoader;
import dev.onvoid.webrtc.media.video.desktop.DesktopSource;
import dev.onvoid.webrtc.media.video.desktop.ScreenCapturer;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Media.WebRtcSignalingClient;

import java.net.http.HttpClient;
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

public final class ScreenStreamer implements AutoCloseable {
    private static final AtomicInteger THREAD_COUNTER = new AtomicInteger();

    private final ScreenStreamerConfig config;
    private final String applicationId;
    private final String token;
    private final String endpointBase;
    private final HttpClient httpClient;
    private final WebRtcSignalingClient signalingClient;
    private final MonitorMetadataPublisher metadataPublisher;
    private final MonitorDiscovery monitorDiscovery = new MonitorDiscovery();
    private final AtomicBoolean running = new AtomicBoolean(false);
    private final Map<String, MonitorStream> streams = new ConcurrentHashMap<>();
    private final Object monitorLock = new Object();

    private ScheduledThreadPoolExecutor executor;
    private ScheduledFuture<?> metadataFuture;
    private PeerConnectionFactory peerConnectionFactory;
    private ScreenCapturer screenCapturer;
    private volatile List<DesktopSource> desktopSources = List.of();

    public ScreenStreamer(String baseUrl, String applicationId, String token) {
        this(baseUrl, applicationId, token, ScreenStreamerConfig.defaults());
    }

    ScreenStreamer(String baseUrl, String applicationId, String token, ScreenStreamerConfig config) {
        this.config = Objects.requireNonNull(config, "config");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
        Objects.requireNonNull(baseUrl, "baseUrl");
        String normalized = baseUrl.endsWith("/") ? baseUrl : baseUrl + "/";
        this.endpointBase = normalized + "media_stream.php";
        this.httpClient = HttpClient.newBuilder()
                .connectTimeout(config.requestTimeout())
                .version(HttpClient.Version.HTTP_1_1)
                .build();
        this.signalingClient = new WebRtcSignalingClient(baseUrl, applicationId, token, httpClient);
        this.metadataPublisher = new MonitorMetadataPublisher(config, httpClient, endpointBase, applicationId, token);
    }

    public void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }
        try {
            NativeLoader.loadLibrary("webrtc-java");
            this.peerConnectionFactory = new PeerConnectionFactory();
            this.screenCapturer = new ScreenCapturer();
            this.executor = createExecutor();
            AgentLogger.log(LogCategory.INFO, String.format(Locale.ROOT,
                    "Screen streamer started (WebRTC, target=%dfps)", config.targetFps()));
            refreshMonitors();
            metadataFuture = executor.scheduleWithFixedDelay(this::refreshMonitors, 10, 10, TimeUnit.SECONDS);
        } catch (Throwable error) {
            AgentLogger.log(LogCategory.ERROR,
                    "Unable to start WebRTC screen streamer: " + error.getMessage(), error);
            running.set(false);
            cleanupExecutor();
            metadataPublisher.send(List.of(), Set.of(), false, true);
        }
    }

    private void refreshMonitors() {
        if (!running.get()) {
            return;
        }
        try {
            MonitorDiscovery.Result result = monitorDiscovery.discover(screenCapturer);
            desktopSources = result.desktopSources();
            Map<String, MonitorInfo> discovered = result.monitors();
            Set<String> activeStreamIds;
            synchronized (monitorLock) {
                updateStreamsLocked(discovered);
                activeStreamIds = Set.copyOf(streams.keySet());
            }
            metadataPublisher.send(discovered.values(), activeStreamIds, running.get(), false);
        } catch (Throwable error) {
            AgentLogger.log(LogCategory.ERROR,
                    "Failed to refresh monitors: " + error.getMessage(), error);
        }
    }

    private ScheduledThreadPoolExecutor createExecutor() {
        int poolSize = Math.max(4, Runtime.getRuntime().availableProcessors());
        ScheduledThreadPoolExecutor exec = new ScheduledThreadPoolExecutor(poolSize, runnable -> {
            Thread thread = new Thread(runnable, "media-stream-" + THREAD_COUNTER.incrementAndGet());
            thread.setDaemon(true);
            return thread;
        });
        exec.setRemoveOnCancelPolicy(true);
        return exec;
    }

    private void updateStreamsLocked(Map<String, MonitorInfo> discovered) {
        Set<String> allowed = selectAllowedMonitors(discovered);
        streams.entrySet().removeIf(entry -> {
            if (!discovered.containsKey(entry.getKey()) || !allowed.contains(entry.getKey())) {
                entry.getValue().close();
                return true;
            }
            return false;
        });
        for (String id : allowed) {
            MonitorInfo info = discovered.get(id);
            if (info == null) {
                continue;
            }
            MonitorStream existing = streams.get(id);
            if (existing != null) {
                existing.update(info, lookupDesktopSource(info));
                continue;
            }
            MonitorStream stream = instantiateStream(info);
            if (stream != null) {
                streams.put(id, stream);
                stream.start();
            }
        }
    }

    private DesktopSource lookupDesktopSource(MonitorInfo info) {
        int index;
        try {
            index = Integer.parseInt(info.id());
        } catch (NumberFormatException e) {
            index = -1;
        }
        if (index >= 0 && index < desktopSources.size()) {
            return desktopSources.get(index);
        }
        return null;
    }

    private MonitorStream instantiateStream(MonitorInfo info) {
        DesktopSource source = lookupDesktopSource(info);
        if (peerConnectionFactory == null || source == null || executor == null) {
            return null;
        }
        return new MonitorStream(config, signalingClient, executor, peerConnectionFactory,
                running::get, info, source);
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
            if (allowed.size() >= config.maxSimultaneousStreams()) {
                break;
            }
            if (lookupDesktopSource(info) != null) {
                allowed.add(info.id());
            }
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
        if (!running.compareAndSet(true, false)) {
            running.set(false);
        }
        if (metadataFuture != null) {
            metadataFuture.cancel(true);
            metadataFuture = null;
        }
        stopAllStreams();
        cleanupExecutor();
        if (screenCapturer != null) {
            try {
                screenCapturer.dispose();
            } catch (Exception ignored) {
            }
            screenCapturer = null;
        }
        if (peerConnectionFactory != null) {
            try {
                peerConnectionFactory.dispose();
            } catch (Exception ignored) {
            }
            peerConnectionFactory = null;
        }
        metadataPublisher.send(List.of(), Set.of(), false, true);
    }

    private void cleanupExecutor() {
        if (executor != null) {
            executor.shutdownNow();
            executor = null;
        }
    }

    private void stopAllStreams() {
        synchronized (monitorLock) {
            streams.values().forEach(MonitorStream::close);
            streams.clear();
        }
    }
}

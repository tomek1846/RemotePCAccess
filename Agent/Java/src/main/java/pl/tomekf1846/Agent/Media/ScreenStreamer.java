package pl.tomekf1846.Agent.Media;

import com.fasterxml.jackson.databind.ObjectMapper;
import dev.onvoid.webrtc.CreateSessionDescriptionObserver;
import dev.onvoid.webrtc.PeerConnectionFactory;
import dev.onvoid.webrtc.PeerConnectionObserver;
import dev.onvoid.webrtc.RTCConfiguration;
import dev.onvoid.webrtc.RTCIceCandidate;
import dev.onvoid.webrtc.RTCIceGatheringState;
import dev.onvoid.webrtc.RTCIceServer;
import dev.onvoid.webrtc.RTCPeerConnection;
import dev.onvoid.webrtc.RTCPeerConnectionState;
import dev.onvoid.webrtc.RTCOfferOptions;
import dev.onvoid.webrtc.RTCSessionDescription;
import dev.onvoid.webrtc.RTCSdpType;
import dev.onvoid.webrtc.RTCSignalingState;
import dev.onvoid.webrtc.SetSessionDescriptionObserver;
import dev.onvoid.webrtc.RTCRtpSender;
import dev.onvoid.webrtc.internal.NativeLoader;
import dev.onvoid.webrtc.media.video.VideoDesktopSource;
import dev.onvoid.webrtc.media.video.VideoTrack;
import dev.onvoid.webrtc.media.video.desktop.DesktopSource;
import dev.onvoid.webrtc.media.video.desktop.ScreenCapturer;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
import java.awt.Rectangle;
import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.text.DecimalFormat;
import java.time.Duration;
import java.time.Instant;
import java.util.ArrayList;
import java.util.Collection;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.UUID;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.CopyOnWriteArrayList;
import java.util.concurrent.ScheduledFuture;
import java.util.concurrent.ScheduledThreadPoolExecutor;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.concurrent.atomic.AtomicReference;

public final class ScreenStreamer implements AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final AtomicInteger THREAD_COUNTER = new AtomicInteger();
    private static final Duration REQUEST_TIMEOUT = Duration.ofSeconds(8);
    private static final Duration METADATA_REFRESH = Duration.ofSeconds(30);
    private static final Duration OFFER_RETRY_INTERVAL = Duration.ofSeconds(10);
    private static final Duration ANSWER_POLL_INTERVAL = Duration.ofSeconds(2);
    private static final Duration ICE_POLL_INTERVAL = Duration.ofSeconds(3);
    private static final Duration ICE_GATHER_TIMEOUT = Duration.ofSeconds(5);
    private static final int TARGET_FPS = 60;
    private static final int MAX_FRAME_WIDTH = 2560;
    private static final int MAX_FRAME_HEIGHT = 1440;
    private static final DecimalFormat FPS_FORMAT = new DecimalFormat("0.0");

    private final String endpointBase;
    private final String applicationId;
    private final String token;
    private final HttpClient httpClient;
    private final WebRtcSignalingClient signalingClient;
    private final AtomicBoolean running = new AtomicBoolean();
    private final Map<String, MonitorStream> streams = new ConcurrentHashMap<>();
    private final Object monitorLock = new Object();

    private ScheduledThreadPoolExecutor executor;
    private ScheduledFuture<?> metadataFuture;
    private volatile String lastMetadataSignature = "";
    private volatile long lastMetadataSentAt = 0L;
    private PeerConnectionFactory peerConnectionFactory;
    private ScreenCapturer screenCapturer;
    private volatile List<DesktopSource> desktopSources = List.of();

    public ScreenStreamer(String baseUrl, String applicationId, String token) {
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
        String normalized = baseUrl.endsWith("/") ? baseUrl : baseUrl + "/";
        this.endpointBase = normalized + "media_stream.php";
        this.httpClient = HttpClient.newBuilder()
                .connectTimeout(Duration.ofSeconds(5))
                .version(HttpClient.Version.HTTP_1_1)
                .build();
        this.signalingClient = new WebRtcSignalingClient(baseUrl, applicationId, token, httpClient);
        FPS_FORMAT.setMaximumFractionDigits(1);
        FPS_FORMAT.setMinimumFractionDigits(1);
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
                    "Screen streamer started (WebRTC, target=%dfps)", TARGET_FPS));
            refreshMonitors();
            metadataFuture = executor.scheduleWithFixedDelay(this::refreshMonitors, 10, 10, TimeUnit.SECONDS);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Unable to start WebRTC screen streamer: " + e.getMessage(), e);
            running.set(false);
            if (executor != null) {
                executor.shutdownNow();
                executor = null;
            }
            if (metadataFuture != null) {
                metadataFuture.cancel(true);
                metadataFuture = null;
            }
            sendMetadata(Collections.emptyList(), false, true);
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

    private void refreshMonitors() {
        if (!running.get()) {
            return;
        }
        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            GraphicsDevice[] devices = environment.getScreenDevices();
            List<DesktopSource> sources;
            try {
                sources = screenCapturer != null ? screenCapturer.getDesktopSources() : List.of();
            } catch (Exception e) {
                sources = List.of();
            }
            desktopSources = sources;
            Map<String, MonitorInfo> discovered = new LinkedHashMap<>();
            for (int index = 0; index < devices.length; index++) {
                GraphicsDevice device = devices[index];
                Rectangle bounds = device.getDefaultConfiguration().getBounds();
                if (bounds == null || bounds.width <= 0 || bounds.height <= 0) {
                    continue;
                }
                String id = Integer.toString(index);
                String label = "Monitor " + (index + 1);
                String deviceId = device.getIDstring();
                MonitorInfo info = new MonitorInfo(
                        id,
                        label,
                        deviceId,
                        device,
                        new Rectangle(bounds),
                        bounds.width,
                        bounds.height,
                        safeRefreshRate(device),
                        index == 0
                );
                discovered.put(id, info);
            }
            updateStreams(discovered);
            sendMetadata(discovered.values(), running.get(), false);
        } catch (HeadlessException e) {
            AgentLogger.log(LogCategory.WARNING, "Screen streaming stopped: headless graphics environment.");
            stopAllStreams();
            sendMetadata(Collections.emptyList(), false, true);
            running.set(false);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to refresh monitors: " + e.getMessage(), e);
        }
    }

    private int safeRefreshRate(GraphicsDevice device) {
        try {
            return device.getDisplayMode() != null && device.getDisplayMode().getRefreshRate() > 0
                    ? device.getDisplayMode().getRefreshRate()
                    : 0;
        } catch (Exception e) {
            return 0;
        }
    }

    private void updateStreams(Map<String, MonitorInfo> discovered) {
        synchronized (monitorLock) {
            streams.entrySet().removeIf(entry -> {
                if (!discovered.containsKey(entry.getKey())) {
                    entry.getValue().stop();
                    return true;
                }
                return false;
            });
            discovered.forEach((id, info) -> {
                MonitorStream existing = streams.get(id);
                if (existing != null) {
                    existing.update(info, lookupDesktopSource(info));
                    return;
                }
                MonitorStream stream = instantiateStream(info);
                if (stream != null) {
                    stream.start();
                    streams.put(id, stream);
                }
            });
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
        if (peerConnectionFactory == null || source == null) {
            return null;
        }
        return new MonitorStream(info, source);
    }

    private void sendMetadata(Collection<MonitorInfo> monitors, boolean streaming, boolean force) {
        long now = System.currentTimeMillis();
        String signature = computeMetadataSignature(monitors, streaming);
        if (!force && signature.equals(lastMetadataSignature)
                && (now - lastMetadataSentAt) < METADATA_REFRESH.toMillis()) {
            return;
        }
        lastMetadataSignature = signature;
        lastMetadataSentAt = now;

        Map<String, Object> payload = new LinkedHashMap<>();
        payload.put("streaming", streaming);
        payload.put("target_fps", TARGET_FPS);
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
            monitorPayload.add(descriptor);
        }
        payload.put("monitors", monitorPayload);
        postJson(payload);
    }

    private String computeMetadataSignature(Collection<MonitorInfo> monitors, boolean streaming) {
        StringBuilder builder = new StringBuilder(streaming ? '1' : '0');
        for (MonitorInfo monitor : monitors) {
            builder.append('|').append(monitor.id())
                    .append(':').append(monitor.width())
                    .append('x').append(monitor.height())
                    .append('@').append(monitor.refreshRate());
        }
        return builder.toString();
    }

    private void postJson(Map<String, Object> payload) {
        try {
            String json = MAPPER.writeValueAsString(payload);
            URI uri = buildUri(Collections.emptyMap());
            HttpRequest request = HttpRequest.newBuilder(uri)
                    .timeout(REQUEST_TIMEOUT)
                    .header("Content-Type", "application/json")
                    .POST(HttpRequest.BodyPublishers.ofString(json))
                    .build();
            httpClient.sendAsync(request, HttpResponse.BodyHandlers.discarding())
                    .exceptionally(error -> {
                        AgentLogger.log(LogCategory.ERROR, "Failed to send stream metadata: " + error.getMessage(), error);
                        return null;
                    });
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to encode stream metadata: " + e.getMessage(), e);
        }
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

    private void stopAllStreams() {
        synchronized (monitorLock) {
            streams.values().forEach(MonitorStream::stop);
            streams.clear();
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
        if (executor != null) {
            executor.shutdownNow();
            executor = null;
        }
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
        sendMetadata(Collections.emptyList(), false, true);
    }

    private final class MonitorStream implements PeerConnectionObserver {
        private final AtomicReference<MonitorInfo> infoRef = new AtomicReference<>();
        private final String id;
        private final AtomicReference<DesktopSource> sourceRef = new AtomicReference<>();
        private final CopyOnWriteArrayList<RTCIceCandidate> localCandidates = new CopyOnWriteArrayList<>();
        private final CopyOnWriteArrayList<RTCIceCandidate> pendingRemoteCandidates = new CopyOnWriteArrayList<>();
        private final AtomicReference<String> lastAnswerSdp = new AtomicReference<>();
        private final AtomicReference<RTCPeerConnectionState> connectionState = new AtomicReference<>(RTCPeerConnectionState.NEW);
        private volatile VideoDesktopSource videoSource;
        private volatile VideoTrack videoTrack;
        private volatile RTCRtpSender videoSender;
        private volatile RTCPeerConnection peerConnection;
        private volatile ScheduledFuture<?> answerPollFuture;
        private volatile ScheduledFuture<?> icePollFuture;
        private volatile ScheduledFuture<?> gatherTimeoutFuture;
        private volatile String currentOfferId;
        private volatile boolean gatheringComplete = false;
        private volatile boolean offerPublished = false;

        private MonitorStream(MonitorInfo info, DesktopSource desktopSource) {
            this.infoRef.set(info);
            this.id = info.id();
            this.sourceRef.set(desktopSource);
        }

        void start() {
            executor.execute(() -> {
                try {
                    initializePeerConnection();
                    negotiate(false);
                } catch (Exception e) {
                    AgentLogger.log(LogCategory.ERROR, "Unable to start WebRTC stream for monitor " + id + ": " + e.getMessage(), e);
                }
            });
        }

        void update(MonitorInfo info, DesktopSource desktopSource) {
            infoRef.set(info);
            if (desktopSource != null) {
                sourceRef.set(desktopSource);
                if (videoSource != null) {
                    try {
                        videoSource.setSourceId(desktopSource.id, true);
                        videoSource.setMaxFrameSize(Math.min(info.width(), MAX_FRAME_WIDTH),
                                Math.min(info.height(), MAX_FRAME_HEIGHT));
                    } catch (Exception e) {
                        AgentLogger.log(LogCategory.WARNING, "Failed to update desktop source for monitor " + id + ": " + e.getMessage());
                    }
                }
            }
        }

        void stop() {
            if (answerPollFuture != null) {
                answerPollFuture.cancel(true);
                answerPollFuture = null;
            }
            if (icePollFuture != null) {
                icePollFuture.cancel(true);
                icePollFuture = null;
            }
            cancelGatherTimeout();
            if (peerConnection != null) {
                RTCRtpSender sender = videoSender;
                if (sender != null) {
                    try {
                        peerConnection.removeTrack(sender);
                    } catch (Throwable ignored) {
                    }
                }
                try {
                    peerConnection.close();
                } catch (Throwable ignored) {
                }
                peerConnection = null;
                videoSender = null;
            }
            if (videoTrack != null) {
                try {
                    videoTrack.dispose();
                } catch (Throwable ignored) {
                }
                videoTrack = null;
            }
            if (videoSource != null) {
                try {
                    videoSource.stop();
                    videoSource.dispose();
                } catch (Throwable ignored) {
                }
                videoSource = null;
            }
            offerPublished = false;
        }

        private void initializePeerConnection() {
            if (peerConnectionFactory == null) {
                throw new IllegalStateException("PeerConnectionFactory not initialized");
            }
            VideoDesktopSource source = new VideoDesktopSource();
            MonitorInfo info = infoRef.get();
            DesktopSource desktopSource = sourceRef.get();
            if (desktopSource != null) {
                source.setSourceId(desktopSource.id, true);
            }
            source.setFrameRate(TARGET_FPS);
            source.setMaxFrameSize(Math.min(info.width(), MAX_FRAME_WIDTH),
                    Math.min(info.height(), MAX_FRAME_HEIGHT));
            source.start();
            videoSource = source;
            videoTrack = peerConnectionFactory.createVideoTrack("monitor-" + id, source);

            RTCConfiguration configuration = new RTCConfiguration();
            RTCIceServer iceServer = new RTCIceServer();
            iceServer.urls = List.of("stun:stun.l.google.com:19302");
            configuration.iceServers = List.of(iceServer);
            peerConnection = peerConnectionFactory.createPeerConnection(configuration, this);
            if (peerConnection == null) {
                throw new IllegalStateException("Unable to create peer connection");
            }
            videoSender = peerConnection.addTrack(videoTrack, List.of("monitor-" + id));
        }

        private void negotiate(boolean iceRestart) {
            if (peerConnection == null) {
                initializePeerConnection();
            }
            if (peerConnection == null) {
                return;
            }
            RTCSessionDescription localDescription = peerConnection.getLocalDescription();
            if (localDescription != null && !iceRestart && Objects.equals(localDescription.sdpType, RTCSdpType.OFFER)) {
                AgentLogger.log(LogCategory.INFO, "Offer already pending for monitor " + id);
                return;
            }
            currentOfferId = UUID.randomUUID().toString();
            lastAnswerSdp.set(null);
            gatheringComplete = false;
            localCandidates.clear();
            offerPublished = false;
            cancelGatherTimeout();
            RTCOfferOptions options = new RTCOfferOptions();
            options.iceRestart = iceRestart;
            CompletableFuture<RTCSessionDescription> offerFuture = createOffer(options);
            offerFuture.thenCompose(offer -> setLocalDescription(offer)
                    .thenApply(ignored -> offer))
                    .whenComplete((offer, error) -> {
                        if (error != null) {
                            AgentLogger.log(LogCategory.ERROR, "Failed to create offer for monitor " + id + ": " + error.getMessage(), error);
                            scheduleRetry();
                            return;
                        }
                        waitForGatheringAndPublish(offer);
                        scheduleGatherTimeout();
                    });
        }

        private void waitForGatheringAndPublish(RTCSessionDescription offer) {
            executor.schedule(() -> publishOfferWhenReady(offer), 200, TimeUnit.MILLISECONDS);
        }

        private void publishOfferWhenReady(RTCSessionDescription offer) {
            if (!running.get()) {
                return;
            }
            if (!gatheringComplete) {
                executor.schedule(() -> publishOfferWhenReady(offer), 200, TimeUnit.MILLISECONDS);
                return;
            }
            cancelGatherTimeout();
            MonitorInfo info = infoRef.get();
            Map<String, Object> descriptor = new LinkedHashMap<>();
            descriptor.put("label", info.label());
            descriptor.put("width", info.width());
            descriptor.put("height", info.height());
            descriptor.put("refresh_hz", info.refreshRate());
            descriptor.put("fps", TARGET_FPS);
            descriptor.put("issued_at", Instant.now().toString());
            List<RTCIceCandidate> candidates = new ArrayList<>(localCandidates);
            signalingClient.publishOffer(id, currentOfferId, offer, candidates, descriptor)
                    .whenComplete((unused, error) -> {
                        if (error != null) {
                            AgentLogger.log(LogCategory.ERROR, "Failed to publish offer for monitor " + id + ": " + error.getMessage(), error);
                            scheduleRetry();
                            return;
                        }
                        offerPublished = true;
                        scheduleAnswerPolling();
                        scheduleRemoteIcePolling();
                    });
        }

        private void scheduleAnswerPolling() {
            if (answerPollFuture != null) {
                answerPollFuture.cancel(true);
            }
            answerPollFuture = executor.scheduleWithFixedDelay(() -> {
                if (!running.get() || peerConnection == null || currentOfferId == null) {
                    return;
                }
                signalingClient.pollAnswer(id, currentOfferId)
                        .thenAccept(optional -> optional.ifPresent(this::applyAnswer))
                        .exceptionally(error -> {
                            AgentLogger.log(LogCategory.ERROR, "Failed to poll answer for monitor " + id + ": " + error.getMessage(), error);
                            return null;
                        });
            }, 1, ANSWER_POLL_INTERVAL.toSeconds(), TimeUnit.SECONDS);
        }

        private void scheduleRemoteIcePolling() {
            if (icePollFuture != null) {
                icePollFuture.cancel(true);
            }
            icePollFuture = executor.scheduleWithFixedDelay(() -> {
                if (!running.get() || peerConnection == null || currentOfferId == null) {
                    return;
                }
                signalingClient.pollRemoteIce(id, currentOfferId, "viewer")
                        .thenAccept(optional -> optional.ifPresent(candidates -> {
                            for (RTCIceCandidate candidate : candidates) {
                                addRemoteCandidate(candidate);
                            }
                        }))
                        .exceptionally(error -> {
                            AgentLogger.log(LogCategory.ERROR, "Failed to poll remote ICE for monitor " + id + ": " + error.getMessage(), error);
                            return null;
                        });
            }, 1, ICE_POLL_INTERVAL.toSeconds(), TimeUnit.SECONDS);
        }

        private void applyAnswer(WebRtcSignalingClient.AnswerPayload payload) {
            if (payload == null || payload.description == null || peerConnection == null) {
                return;
            }
            String descriptionSdp = payload.description.sdp;
            if (descriptionSdp != null && Objects.equals(lastAnswerSdp.get(), descriptionSdp)) {
                AgentLogger.log(LogCategory.INFO,
                        "Ignoring duplicate remote answer for monitor " + id);
                return;
            }
            RTCSessionDescription currentRemoteDescription = peerConnection.getRemoteDescription();
            if (currentRemoteDescription != null
                    && Objects.equals(currentRemoteDescription.sdp, descriptionSdp)
                    && Objects.equals(currentRemoteDescription.sdpType, payload.description.sdpType)) {
                lastAnswerSdp.compareAndSet(null, descriptionSdp);
                AgentLogger.log(LogCategory.INFO,
                        "Remote answer already applied for monitor " + id + ", skipping.");
                return;
            }
            RTCSessionDescription localDescription = peerConnection.getLocalDescription();
            if (localDescription == null || !Objects.equals(localDescription.sdpType, RTCSdpType.OFFER)) {
                AgentLogger.log(LogCategory.WARNING,
                        "Received remote answer for monitor " + id + " but no local offer is pending (state="
                                + peerConnection.getSignalingState() + ")");
                return;
            }
            RTCSignalingState signalingState = peerConnection.getSignalingState();
            if (signalingState != RTCSignalingState.HAVE_LOCAL_OFFER) {
                if (signalingState == RTCSignalingState.STABLE && currentRemoteDescription != null
                        && Objects.equals(currentRemoteDescription.sdp, descriptionSdp)) {
                    lastAnswerSdp.compareAndSet(null, descriptionSdp);
                    AgentLogger.log(LogCategory.INFO,
                            "Remote answer already active for monitor " + id + ", ignoring duplicate.");
                } else {
                    AgentLogger.log(LogCategory.WARNING,
                            "Received remote answer for monitor " + id + " in signaling state " + signalingState
                                    + ", ignoring.");
                }
                return;
            }
            setRemoteDescription(payload.description)
                    .whenComplete((ignored, error) -> {
                        if (error != null) {
                            AgentLogger.log(LogCategory.ERROR, "Failed to set remote description for monitor " + id + ": " + error.getMessage(), error);
                            return;
                        }
                        if (descriptionSdp != null) {
                            lastAnswerSdp.set(descriptionSdp);
                        }
                        if (payload.candidates != null) {
                            payload.candidates.forEach(this::addRemoteCandidate);
                        }
                        if (!pendingRemoteCandidates.isEmpty()) {
                            pendingRemoteCandidates.forEach(this::addRemoteCandidate);
                            pendingRemoteCandidates.clear();
                        }
                    });
        }

        private void addRemoteCandidate(RTCIceCandidate candidate) {
            if (candidate == null || peerConnection == null) {
                return;
            }
            try {
                peerConnection.addIceCandidate(candidate);
            } catch (Exception e) {
                pendingRemoteCandidates.add(candidate);
                AgentLogger.log(LogCategory.WARNING, "Failed to add ICE candidate immediately for monitor " + id + ": " + e.getMessage());
            }
        }

        private void scheduleRetry() {
            if (!running.get()) {
                return;
            }
            executor.schedule(() -> negotiate(true), OFFER_RETRY_INTERVAL.toMillis(), TimeUnit.MILLISECONDS);
        }

        private CompletableFuture<RTCSessionDescription> createOffer(RTCOfferOptions options) {
            CompletableFuture<RTCSessionDescription> future = new CompletableFuture<>();
            peerConnection.createOffer(options, new CreateSessionDescriptionObserver() {
                @Override
                public void onSuccess(RTCSessionDescription rtcSessionDescription) {
                    future.complete(rtcSessionDescription);
                }

                @Override
                public void onFailure(String s) {
                    future.completeExceptionally(new IllegalStateException(s));
                }
            });
            return future;
        }

        private CompletableFuture<Void> setLocalDescription(RTCSessionDescription description) {
            CompletableFuture<Void> future = new CompletableFuture<>();
            peerConnection.setLocalDescription(description, new SetSessionDescriptionObserver() {
                @Override
                public void onSuccess() {
                    future.complete(null);
                }

                @Override
                public void onFailure(String s) {
                    future.completeExceptionally(new IllegalStateException(s));
                }
            });
            return future;
        }

        private CompletableFuture<Void> setRemoteDescription(RTCSessionDescription description) {
            CompletableFuture<Void> future = new CompletableFuture<>();
            peerConnection.setRemoteDescription(description, new SetSessionDescriptionObserver() {
                @Override
                public void onSuccess() {
                    future.complete(null);
                }

                @Override
                public void onFailure(String s) {
                    future.completeExceptionally(new IllegalStateException(s));
                }
            });
            return future;
        }

        @Override
        public void onSignalingChange(RTCSignalingState state) {
            AgentLogger.log(LogCategory.INFO, "Monitor " + id + " signaling state " + state);
        }

        @Override
        public void onConnectionChange(RTCPeerConnectionState state) {
            connectionState.set(state);
            AgentLogger.log(LogCategory.INFO, "Monitor " + id + " connection state " + state);
            if (state == RTCPeerConnectionState.FAILED || state == RTCPeerConnectionState.DISCONNECTED) {
                negotiate(true);
            }
        }

        @Override
        public void onIceCandidate(RTCIceCandidate candidate) {
            if (candidate == null) {
                gatheringComplete = true;
                cancelGatherTimeout();
                return;
            }
            localCandidates.add(candidate);
            submitLocalIceCandidate(candidate);
        }

        private void submitLocalIceCandidate(RTCIceCandidate candidate) {
            if (!offerPublished || currentOfferId == null) {
                return;
            }
            signalingClient.submitIceCandidates(id, currentOfferId, List.of(candidate), "agent")
                    .whenComplete((ignored, error) -> {
                        if (error != null) {
                            AgentLogger.log(LogCategory.WARNING,
                                    "Failed to submit ICE candidate for monitor " + id + ": " + error.getMessage(), error);
                        }
                    });
        }

        @Override
        public void onIceGatheringChange(RTCIceGatheringState state) {
            if (state == RTCIceGatheringState.COMPLETE) {
                gatheringComplete = true;
                cancelGatherTimeout();
            }
        }

        @Override
        public void onStandardizedIceConnectionChange(dev.onvoid.webrtc.RTCIceConnectionState state) {
            PeerConnectionObserver.super.onStandardizedIceConnectionChange(state);
        }

        @Override
        public void onIceConnectionChange(dev.onvoid.webrtc.RTCIceConnectionState state) {
            PeerConnectionObserver.super.onIceConnectionChange(state);
        }

        @Override
        public void onIceConnectionReceivingChange(boolean b) {
            PeerConnectionObserver.super.onIceConnectionReceivingChange(b);
        }

        @Override
        public void onIceCandidateError(dev.onvoid.webrtc.RTCPeerConnectionIceErrorEvent event) {
            PeerConnectionObserver.super.onIceCandidateError(event);
        }

        @Override
        public void onDataChannel(dev.onvoid.webrtc.RTCDataChannel channel) {
            PeerConnectionObserver.super.onDataChannel(channel);
        }

        @Override
        public void onRenegotiationNeeded() {
            PeerConnectionObserver.super.onRenegotiationNeeded();
        }

        @Override
        public void onTrack(dev.onvoid.webrtc.RTCRtpTransceiver transceiver) {
            PeerConnectionObserver.super.onTrack(transceiver);
        }

        private void scheduleGatherTimeout() {
            cancelGatherTimeout();
            gatherTimeoutFuture = executor.schedule(() -> {
                if (gatheringComplete) {
                    return;
                }
                gatheringComplete = true;
                AgentLogger.log(LogCategory.WARNING,
                        "ICE gathering timed out for monitor " + id + ". Publishing offer with partial candidates.");
            }, ICE_GATHER_TIMEOUT.toMillis(), TimeUnit.MILLISECONDS);
        }

        private void cancelGatherTimeout() {
            ScheduledFuture<?> future = gatherTimeoutFuture;
            if (future != null) {
                future.cancel(true);
                gatherTimeoutFuture = null;
            }
        }
    }

}

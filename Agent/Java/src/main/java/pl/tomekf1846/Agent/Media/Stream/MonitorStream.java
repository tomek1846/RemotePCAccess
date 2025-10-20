package pl.tomekf1846.Agent.Media.Stream;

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
import dev.onvoid.webrtc.RTCRtpSender;
import dev.onvoid.webrtc.SetSessionDescriptionObserver;
import dev.onvoid.webrtc.media.video.VideoDesktopSource;
import dev.onvoid.webrtc.media.video.VideoTrack;
import dev.onvoid.webrtc.media.video.desktop.DesktopSource;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Media.WebRtcSignalingClient;

import java.time.Instant;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.UUID;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.CopyOnWriteArrayList;
import java.util.concurrent.ScheduledFuture;
import java.util.concurrent.ScheduledThreadPoolExecutor;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicReference;
import java.util.function.Supplier;

final class MonitorStream implements PeerConnectionObserver, AutoCloseable {
    private final ScreenStreamerConfig config;
    private final WebRtcSignalingClient signalingClient;
    private final ScheduledThreadPoolExecutor executor;
    private final PeerConnectionFactory peerConnectionFactory;
    private final Supplier<Boolean> runningSupplier;
    private final AtomicReference<MonitorInfo> infoRef = new AtomicReference<>();
    private final AtomicReference<DesktopSource> sourceRef = new AtomicReference<>();
    private final AtomicReference<String> lastAnswerSdp = new AtomicReference<>();
    private final AtomicReference<RTCPeerConnectionState> connectionState =
            new AtomicReference<>(RTCPeerConnectionState.NEW);
    private final CopyOnWriteArrayList<RTCIceCandidate> pendingRemoteCandidates = new CopyOnWriteArrayList<>();

    private volatile VideoDesktopSource videoSource;
    private volatile VideoTrack videoTrack;
    private volatile RTCRtpSender videoSender;
    private volatile RTCPeerConnection peerConnection;
    private volatile ScheduledFuture<?> answerPollFuture;
    private volatile ScheduledFuture<?> remoteIceFuture;
    private final AtomicReference<IceSession> iceSessionRef = new AtomicReference<>();
    private volatile String currentOfferId;

    MonitorStream(ScreenStreamerConfig config,
                  WebRtcSignalingClient signalingClient,
                  ScheduledThreadPoolExecutor executor,
                  PeerConnectionFactory peerConnectionFactory,
                  Supplier<Boolean> runningSupplier,
                  MonitorInfo info,
                  DesktopSource desktopSource) {
        this.config = Objects.requireNonNull(config, "config");
        this.signalingClient = Objects.requireNonNull(signalingClient, "signalingClient");
        this.executor = Objects.requireNonNull(executor, "executor");
        this.peerConnectionFactory = Objects.requireNonNull(peerConnectionFactory, "peerConnectionFactory");
        this.runningSupplier = Objects.requireNonNull(runningSupplier, "runningSupplier");
        this.infoRef.set(Objects.requireNonNull(info, "info"));
        this.sourceRef.set(desktopSource);
    }

    void start() {
        executor.execute(() -> {
            try {
                initializePeerConnection();
                negotiate(false);
            } catch (Exception e) {
                AgentLogger.log(LogCategory.ERROR,
                        "Unable to start WebRTC stream for monitor " + infoRef.get().id() + ": " + e.getMessage(), e);
            }
        });
    }

    void update(MonitorInfo info, DesktopSource desktopSource) {
        infoRef.set(info);
        if (desktopSource != null) {
            sourceRef.set(desktopSource);
            VideoDesktopSource source = videoSource;
            if (source != null) {
                try {
                    source.setSourceId(desktopSource.id, true);
                    source.setMaxFrameSize(
                            Math.min(info.width(), config.maxFrameWidth()),
                            Math.min(info.height(), config.maxFrameHeight()));
                } catch (Exception e) {
                    AgentLogger.log(LogCategory.WARNING,
                            "Failed to update desktop source for monitor " + info.id() + ": " + e.getMessage());
                }
            }
        }
    }

    @Override
    public void close() {
        cancelAnswerPolling();
        cancelRemoteIcePolling();
        IceSession session = iceSessionRef.getAndSet(null);
        if (session != null) {
            session.cancel();
        }
        currentOfferId = null;
        RTCPeerConnection connection = peerConnection;
        peerConnection = null;
        if (connection != null) {
            try {
                if (videoSender != null) {
                    connection.removeTrack(videoSender);
                }
            } catch (Exception e) {
                AgentLogger.log(LogCategory.WARNING,
                        "Failed to remove RTP sender for monitor " + infoRef.get().id() + ": " + e.getMessage(), e);
            }
            try {
                connection.close();
            } catch (Exception ignored) {
            }
        }
        videoSender = null;
        VideoTrack track = videoTrack;
        videoTrack = null;
        if (track != null) {
            try {
                track.dispose();
            } catch (Exception e) {
                AgentLogger.log(LogCategory.WARNING,
                        "Failed to dispose video track for monitor " + infoRef.get().id() + ": " + e.getMessage(), e);
            }
        }
        VideoDesktopSource source = videoSource;
        videoSource = null;
        if (source != null) {
            try {
                source.stop();
            } catch (Exception ignored) {
            }
            try {
                source.dispose();
            } catch (Exception e) {
                AgentLogger.log(LogCategory.WARNING,
                        "Failed to dispose desktop source for monitor " + infoRef.get().id() + ": " + e.getMessage(), e);
            }
        }
        pendingRemoteCandidates.clear();
    }

    private void initializePeerConnection() {
        if (peerConnection != null) {
            return;
        }
        VideoDesktopSource source = new VideoDesktopSource();
        MonitorInfo info = infoRef.get();
        DesktopSource desktopSource = sourceRef.get();
        if (desktopSource != null) {
            source.setSourceId(desktopSource.id, true);
        }
        source.setFrameRate(config.targetFps());
        source.setMaxFrameSize(
                Math.min(info.width(), config.maxFrameWidth()),
                Math.min(info.height(), config.maxFrameHeight()));
        source.start();
        videoSource = source;
        videoTrack = peerConnectionFactory.createVideoTrack("monitor-" + info.id(), source);

        RTCConfiguration configuration = new RTCConfiguration();
        RTCIceServer iceServer = new RTCIceServer();
        iceServer.urls = List.of("stun:stun.l.google.com:19302");
        configuration.iceServers = List.of(iceServer);
        peerConnection = peerConnectionFactory.createPeerConnection(configuration, this);
        if (peerConnection == null) {
            throw new IllegalStateException("Unable to create peer connection");
        }
        videoSender = peerConnection.addTrack(videoTrack, List.of("monitor-" + info.id()));
    }

    private void negotiate(boolean iceRestart) {
        if (!Boolean.TRUE.equals(runningSupplier.get())) {
            return;
        }
        if (peerConnection == null) {
            initializePeerConnection();
        }
        if (peerConnection == null) {
            return;
        }
        IceSession newSession = new IceSession(infoRef.get().id());
        IceSession previous = iceSessionRef.getAndSet(newSession);
        if (previous != null) {
            previous.cancel();
        }
        lastAnswerSdp.set(null);
        RTCOfferOptions options = new RTCOfferOptions();
        options.iceRestart = iceRestart;
        createOffer(options)
                .thenCompose(offer -> setLocalDescription(offer).thenApply(ignored -> offer))
                .whenComplete((offer, error) -> {
                    if (error != null) {
                        AgentLogger.log(LogCategory.ERROR,
                                "Failed to create offer for monitor " + infoRef.get().id() + ": " + error.getMessage(), error);
                        scheduleRetry();
                        return;
                    }
                    currentOfferId = newSession.offerId();
                    newSession.awaitCompletion(executor, config)
                            .whenComplete((ignored, gatherError) -> {
                                if (gatherError != null) {
                                    AgentLogger.log(LogCategory.WARNING,
                                            "ICE gathering failed for monitor " + infoRef.get().id() + ": "
                                                    + gatherError.getMessage());
                                    if (iceSessionRef.compareAndSet(newSession, null)) {
                                        currentOfferId = null;
                                    }
                                    scheduleRetry();
                                    return;
                                }
                                publishOffer(newSession, offer);
                            });
                });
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

    private void publishOffer(IceSession session, RTCSessionDescription offer) {
        if (session != iceSessionRef.get()) {
            return;
        }
        MonitorInfo info = infoRef.get();
        Map<String, Object> descriptor = createMonitorDescriptor(info);
        List<RTCIceCandidate> candidates = new ArrayList<>(session.localCandidates());
        signalingClient.publishOffer(info.id(), session.offerId(), offer, candidates, descriptor)
                .whenComplete((unused, error) -> {
                    if (error != null) {
                        AgentLogger.log(LogCategory.ERROR,
                                "Failed to publish offer for monitor " + info.id() + ": " + error.getMessage(), error);
                        scheduleRetry();
                        return;
                    }
                    session.markOfferPublished();
                    scheduleAnswerPolling();
                    scheduleRemoteIcePolling();
                });
    }

    private void scheduleAnswerPolling() {
        cancelAnswerPolling();
        answerPollFuture = executor.scheduleWithFixedDelay(() -> {
            if (!Boolean.TRUE.equals(runningSupplier.get()) || peerConnection == null || currentOfferId == null) {
                return;
            }
            MonitorInfo info = infoRef.get();
            signalingClient.pollAnswer(info.id(), currentOfferId)
                    .thenAccept(optional -> optional.ifPresent(this::applyAnswer))
                    .exceptionally(error -> {
                        AgentLogger.log(LogCategory.ERROR,
                                "Failed to poll answer for monitor " + info.id() + ": " + error.getMessage(), error);
                        return null;
                    });
        }, 1, config.answerPollInterval().toSeconds(), TimeUnit.SECONDS);
    }

    private void cancelAnswerPolling() {
        ScheduledFuture<?> future = answerPollFuture;
        if (future != null) {
            future.cancel(true);
            answerPollFuture = null;
        }
    }

    private void scheduleRemoteIcePolling() {
        cancelRemoteIcePolling();
        remoteIceFuture = executor.scheduleWithFixedDelay(() -> {
            if (!Boolean.TRUE.equals(runningSupplier.get()) || peerConnection == null || currentOfferId == null) {
                return;
            }
            MonitorInfo info = infoRef.get();
            signalingClient.pollRemoteIce(info.id(), currentOfferId, "viewer")
                    .thenAccept(optional -> optional.ifPresent(candidates -> {
                        for (RTCIceCandidate candidate : candidates) {
                            addRemoteCandidate(candidate);
                        }
                    }))
                    .exceptionally(error -> {
                        AgentLogger.log(LogCategory.ERROR,
                                "Failed to poll remote ICE for monitor " + info.id() + ": " + error.getMessage(), error);
                        return null;
                    });
        }, 1, config.remoteIcePollInterval().toSeconds(), TimeUnit.SECONDS);
    }

    private void cancelRemoteIcePolling() {
        ScheduledFuture<?> future = remoteIceFuture;
        if (future != null) {
            future.cancel(true);
            remoteIceFuture = null;
        }
    }

    private void applyAnswer(WebRtcSignalingClient.AnswerPayload payload) {
        if (payload == null || payload.description == null || peerConnection == null) {
            return;
        }
        String descriptionSdp = payload.description.sdp;
        if (descriptionSdp != null && Objects.equals(lastAnswerSdp.get(), descriptionSdp)) {
            AgentLogger.log(LogCategory.INFO,
                    "Ignoring duplicate remote answer for monitor " + infoRef.get().id());
            return;
        }
        RTCSessionDescription currentRemoteDescription = peerConnection.getRemoteDescription();
        if (currentRemoteDescription != null
                && Objects.equals(currentRemoteDescription.sdp, descriptionSdp)
                && Objects.equals(currentRemoteDescription.sdpType, payload.description.sdpType)) {
            lastAnswerSdp.compareAndSet(null, descriptionSdp);
            AgentLogger.log(LogCategory.INFO,
                    "Remote answer already applied for monitor " + infoRef.get().id() + ", skipping.");
            return;
        }
        RTCSessionDescription localDescription = peerConnection.getLocalDescription();
        if (localDescription == null || !Objects.equals(localDescription.sdpType, RTCSdpType.OFFER)) {
            AgentLogger.log(LogCategory.WARNING,
                    "Received remote answer for monitor " + infoRef.get().id()
                            + " but no local offer is pending (state=" + peerConnection.getSignalingState() + ")");
            return;
        }
        RTCSignalingState signalingState = peerConnection.getSignalingState();
        if (signalingState != RTCSignalingState.HAVE_LOCAL_OFFER) {
            if (signalingState == RTCSignalingState.STABLE && currentRemoteDescription != null
                    && Objects.equals(currentRemoteDescription.sdp, descriptionSdp)) {
                lastAnswerSdp.compareAndSet(null, descriptionSdp);
                AgentLogger.log(LogCategory.INFO,
                        "Remote answer already active for monitor " + infoRef.get().id() + ", ignoring duplicate.");
            } else {
                AgentLogger.log(LogCategory.WARNING,
                        "Received remote answer for monitor " + infoRef.get().id()
                                + " in signaling state " + signalingState + ", ignoring.");
            }
            return;
        }
        setRemoteDescription(payload.description)
                .whenComplete((ignored, error) -> {
                    if (error != null) {
                        AgentLogger.log(LogCategory.ERROR,
                                "Failed to set remote description for monitor " + infoRef.get().id()
                                        + ": " + error.getMessage(), error);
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
            AgentLogger.log(LogCategory.WARNING,
                    "Failed to add ICE candidate immediately for monitor " + infoRef.get().id() + ": " + e.getMessage());
        }
    }

    private Map<String, Object> createMonitorDescriptor(MonitorInfo info) {
        Map<String, Object> descriptor = new LinkedHashMap<>();
        descriptor.put("label", info.label());
        descriptor.put("source_id", info.id());
        descriptor.put("device_id", info.deviceId());
        descriptor.put("primary", info.primary());
        descriptor.put("width", info.width());
        descriptor.put("height", info.height());
        descriptor.put("refresh_hz", info.refreshRate());
        descriptor.put("fps", config.targetFps());
        descriptor.put("target_fps", config.targetFps());
        descriptor.put("issued_at", Instant.now().toString());
        descriptor.put("webrtc", WebRtcLibraryInfo.descriptor());

        RTCConfiguration configuration = peerConnection != null ? peerConnection.getConfiguration() : null;
        if (configuration != null) {
            if (configuration.iceTransportPolicy != null) {
                descriptor.put("ice_transport_policy",
                        configuration.iceTransportPolicy.name().toLowerCase(Locale.ROOT));
            }
            List<Map<String, Object>> iceServers = encodeIceServers(configuration.iceServers);
            if (!iceServers.isEmpty()) {
                descriptor.put("ice_servers", iceServers);
            }
        }

        return descriptor;
    }

    private List<Map<String, Object>> encodeIceServers(List<RTCIceServer> iceServers) {
        if (iceServers == null || iceServers.isEmpty()) {
            return List.of();
        }
        List<Map<String, Object>> result = new ArrayList<>();
        for (RTCIceServer server : iceServers) {
            if (server == null || server.urls == null || server.urls.isEmpty()) {
                continue;
            }
            List<String> urls = new ArrayList<>();
            for (String url : server.urls) {
                if (url == null) {
                    continue;
                }
                String trimmed = url.trim();
                if (!trimmed.isEmpty()) {
                    urls.add(trimmed);
                }
            }
            if (urls.isEmpty()) {
                continue;
            }
            Map<String, Object> map = new LinkedHashMap<>();
            map.put("urls", List.copyOf(urls));
            if (server.username != null && !server.username.isBlank()) {
                map.put("username", server.username);
            }
            if (server.password != null && !server.password.isBlank()) {
                map.put("credential", server.password);
            }
            if (server.hostname != null && !server.hostname.isBlank()) {
                map.put("hostname", server.hostname);
            }
            if (server.tlsAlpnProtocols != null && !server.tlsAlpnProtocols.isEmpty()) {
                List<String> alpn = new ArrayList<>();
                for (String protocol : server.tlsAlpnProtocols) {
                    if (protocol == null) {
                        continue;
                    }
                    String trimmed = protocol.trim();
                    if (!trimmed.isEmpty()) {
                        alpn.add(trimmed);
                    }
                }
                if (!alpn.isEmpty()) {
                    map.put("tls_alpn_protocols", List.copyOf(alpn));
                }
            }
            if (server.tlsEllipticCurves != null && !server.tlsEllipticCurves.isEmpty()) {
                List<String> curves = new ArrayList<>();
                for (String curve : server.tlsEllipticCurves) {
                    if (curve == null) {
                        continue;
                    }
                    String trimmed = curve.trim();
                    if (!trimmed.isEmpty()) {
                        curves.add(trimmed);
                    }
                }
                if (!curves.isEmpty()) {
                    map.put("tls_elliptic_curves", List.copyOf(curves));
                }
            }
            if (server.tlsCertPolicy != null) {
                map.put("tls_cert_policy", server.tlsCertPolicy.name().toLowerCase(Locale.ROOT));
            }
            result.add(Map.copyOf(map));
        }
        return result.isEmpty() ? List.of() : List.copyOf(result);
    }

    private void scheduleRetry() {
        if (!Boolean.TRUE.equals(runningSupplier.get())) {
            return;
        }
        executor.schedule(() -> {
            if (Boolean.TRUE.equals(runningSupplier.get())) {
                negotiate(true);
            }
        }, config.offerRetryInterval().toMillis(), TimeUnit.MILLISECONDS);
    }

    private void submitLocalIceCandidate(IceSession session, RTCIceCandidate candidate) {
        if (!session.isOfferPublished() || currentOfferId == null) {
            return;
        }
        MonitorInfo info = infoRef.get();
        signalingClient.submitIceCandidates(info.id(), session.offerId(), List.of(candidate), "agent")
                .whenComplete((ignored, error) -> {
                    if (error != null) {
                        AgentLogger.log(LogCategory.WARNING,
                                "Failed to submit ICE candidate for monitor " + info.id() + ": " + error.getMessage(), error);
                    }
                });
    }

    @Override
    public void onSignalingChange(RTCSignalingState state) {
        AgentLogger.log(LogCategory.INFO,
                "Monitor " + infoRef.get().id() + " signaling state " + state);
    }

    @Override
    public void onConnectionChange(RTCPeerConnectionState state) {
        connectionState.set(state);
        AgentLogger.log(LogCategory.INFO,
                "Monitor " + infoRef.get().id() + " connection state " + state);
        if (state == RTCPeerConnectionState.FAILED || state == RTCPeerConnectionState.DISCONNECTED) {
            negotiate(true);
        }
    }

    @Override
    public void onIceCandidate(RTCIceCandidate candidate) {
        IceSession session = iceSessionRef.get();
        if (session == null) {
            return;
        }
        if (candidate == null) {
            session.markComplete();
            return;
        }
        session.addCandidate(candidate, executor, config);
        submitLocalIceCandidate(session, candidate);
    }

    @Override
    public void onIceGatheringChange(RTCIceGatheringState state) {
        if (state == RTCIceGatheringState.COMPLETE) {
            IceSession session = iceSessionRef.get();
            if (session != null) {
                session.markComplete();
            }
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

    private final class IceSession {
        private final String monitorId;
        private final String offerId;
        private final CopyOnWriteArrayList<RTCIceCandidate> localCandidates = new CopyOnWriteArrayList<>();
        private final CompletableFuture<Void> completion = new CompletableFuture<>();
        private final AtomicBoolean offerPublished = new AtomicBoolean(false);
        private final AtomicBoolean cancelled = new AtomicBoolean(false);
        private volatile ScheduledFuture<?> gatherTimeoutFuture;
        private volatile ScheduledFuture<?> silenceFuture;

        private IceSession(String monitorId) {
            this.monitorId = monitorId;
            this.offerId = UUID.randomUUID().toString();
        }

        String offerId() {
            return offerId;
        }

        List<RTCIceCandidate> localCandidates() {
            return localCandidates;
        }

        boolean isOfferPublished() {
            return offerPublished.get();
        }

        void markOfferPublished() {
            offerPublished.set(true);
        }

        void addCandidate(RTCIceCandidate candidate, ScheduledThreadPoolExecutor executor,
                          ScreenStreamerConfig config) {
            if (cancelled.get() || completion.isDone()) {
                return;
            }
            localCandidates.add(candidate);
            scheduleSilenceCheck(executor, config);
        }

        void markComplete() {
            if (cancelled.get() || completion.isDone()) {
                return;
            }
            completion.complete(null);
            cancelTimers();
        }

        CompletableFuture<Void> awaitCompletion(ScheduledThreadPoolExecutor executor,
                                                ScreenStreamerConfig config) {
            scheduleTimeout(executor, config);
            scheduleSilenceCheck(executor, config);
            return completion;
        }

        void cancel() {
            cancelled.set(true);
            completion.cancel(false);
            cancelTimers();
        }

        private void scheduleTimeout(ScheduledThreadPoolExecutor executor, ScreenStreamerConfig config) {
            cancelTimeout();
            gatherTimeoutFuture = executor.schedule(() -> {
                if (cancelled.get() || completion.isDone()) {
                    return;
                }
                if (localCandidates.isEmpty()) {
                    completion.completeExceptionally(
                            new IllegalStateException("No ICE candidates gathered"));
                } else {
                    AgentLogger.log(LogCategory.INFO,
                            String.format(Locale.ROOT,
                                    "ICE gathering completed for monitor %s with %d candidate(s) after timeout.",
                                    monitorId, localCandidates.size()));
                    completion.complete(null);
                }
                cancelTimers();
            }, config.iceGatherTimeout().toMillis(), TimeUnit.MILLISECONDS);
        }

        private void scheduleSilenceCheck(ScheduledThreadPoolExecutor executor, ScreenStreamerConfig config) {
            cancelSilence();
            silenceFuture = executor.schedule(() -> {
                if (cancelled.get() || completion.isDone()) {
                    return;
                }
                if (localCandidates.isEmpty()) {
                    scheduleSilenceCheck(executor, config);
                    return;
                }
                completion.complete(null);
                cancelTimers();
            }, config.iceSilenceTimeout().toMillis(), TimeUnit.MILLISECONDS);
        }

        private void cancelTimers() {
            cancelTimeout();
            cancelSilence();
        }

        private void cancelTimeout() {
            ScheduledFuture<?> future = gatherTimeoutFuture;
            if (future != null) {
                future.cancel(true);
                gatherTimeoutFuture = null;
            }
        }

        private void cancelSilence() {
            ScheduledFuture<?> future = silenceFuture;
            if (future != null) {
                future.cancel(true);
                silenceFuture = null;
            }
        }
    }
}

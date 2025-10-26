(function () {
    const ready = (fn) => {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        } else {
            fn();
        }
    };

    const parseMonitorIndex = (value) => {
        if (value === null || typeof value === 'undefined') {
            return null;
        }
        if (typeof value === 'number' && Number.isFinite(value)) {
            return Math.round(value);
        }
        const text = String(value).trim();
        if (!text) {
            return null;
        }
        const direct = Number.parseInt(text, 10);
        if (!Number.isNaN(direct)) {
            return direct;
        }
        const match = text.match(/(\d+)/);
        if (match) {
            const parsed = Number.parseInt(match[1], 10);
            return Number.isNaN(parsed) ? null : parsed;
        }
        return null;
    };

    const startClock = (element) => {
        if (!element) {
            return;
        }
        const pad = (value) => String(value).padStart(2, '0');
        const update = () => {
            const now = new Date();
            const formatted = `${pad(now.getDate())}.${pad(now.getMonth() + 1)}.${now.getFullYear()} ${pad(now.getHours())}:${pad(
                now.getMinutes()
            )}:${pad(now.getSeconds())}`;
            element.textContent = formatted;
        };
        update();
        window.setInterval(update, 1000);
    };

    const formatLatency = (ms) => {
        if (typeof ms !== 'number' || !Number.isFinite(ms) || ms < 0) {
            return null;
        }
        if (ms < 1000) {
            return `${Math.max(0, Math.round(ms))} ms`;
        }
        const seconds = ms / 1000;
        if (seconds >= 10) {
            return `${seconds.toFixed(0)} s`;
        }
        return `${seconds.toFixed(1)} s`;
    };

    const createEmptyPreference = () => ({
        resolution: null,
        width: null,
        height: null,
        fps: null,
        bitrate: null,
    });

    const normalizePreference = (input) => {
        const preference = createEmptyPreference();
        if (!input || typeof input !== 'object') {
            return preference;
        }
        const numericWidth = Number.isFinite(Number(input.width)) ? Number(input.width) : null;
        const numericHeight = Number.isFinite(Number(input.height)) ? Number(input.height) : null;
        const numericFps = Number.isFinite(Number(input.fps)) ? Number(input.fps) : null;
        const width = numericWidth && numericWidth > 0 ? numericWidth : null;
        const height = numericHeight && numericHeight > 0 ? numericHeight : null;
        const fps = numericFps && numericFps > 0 ? numericFps : null;
        const resolution = typeof input.resolution === 'string' && input.resolution.trim() !== ''
            ? input.resolution.trim()
            : width && height
            ? `${width}x${height}`
            : null;
        const bitrate = typeof input.bitrate === 'string' && input.bitrate.trim() !== ''
            ? input.bitrate.trim()
            : null;

        preference.resolution = resolution;
        preference.width = width;
        preference.height = height;
        preference.fps = fps;
        preference.bitrate = bitrate;

        return preference;
    };

    const ensureLivePlayback = (videoEl) => {
        if (!videoEl || videoEl.dataset.liveGuard === 'true') {
            return;
        }

        const resumePlayback = () => {
            if (videoEl.paused && !videoEl.ended) {
                videoEl.play().catch(() => {});
            }
        };

        const seekToLiveEdge = () => {
            const seekable = videoEl.seekable;
            if (!seekable || seekable.length === 0) {
                return;
            }
            const liveEdge = seekable.end(seekable.length - 1);
            if (!Number.isFinite(liveEdge)) {
                return;
            }
            const diff = liveEdge - videoEl.currentTime;
            if (!Number.isFinite(diff)) {
                return;
            }
            if (diff > 0.9) {
                videoEl.currentTime = liveEdge - 0.25;
            }
        };

        const handleSeeking = () => {
            seekToLiveEdge();
            resumePlayback();
        };

        const guardPlayback = () => {
            const seekable = videoEl.seekable;
            if (seekable && seekable.length > 0) {
                const liveEdge = seekable.end(seekable.length - 1);
                if (Number.isFinite(liveEdge) && liveEdge - videoEl.currentTime > 1.25) {
                    videoEl.currentTime = liveEdge - 0.2;
                }
            }
            resumePlayback();
        };

        videoEl.controls = false;
        videoEl.removeAttribute('controls');
        videoEl.setAttribute('controlsList', 'nodownload noplaybackrate noremoteplayback');
        videoEl.setAttribute('disablePictureInPicture', 'true');
        videoEl.dataset.liveGuard = 'true';

        videoEl.addEventListener('pause', resumePlayback);
        videoEl.addEventListener('waiting', guardPlayback);
        videoEl.addEventListener('stalled', guardPlayback);
        videoEl.addEventListener('loadedmetadata', handleSeeking);
        videoEl.addEventListener('timeupdate', guardPlayback);
        videoEl.addEventListener('seeking', handleSeeking);
    };

    const attachHlsListeners = (hlsInstance, handleFatal) => {
        if (!hlsInstance || !window.Hls || !window.Hls.Events) {
            return;
        }
        hlsInstance.on(window.Hls.Events.ERROR, (event, data) => {
            if (!data || !data.fatal) {
                return;
            }
            const errorTypes = window.Hls.ErrorTypes || {};
            if (data.type === errorTypes.NETWORK_ERROR) {
                try {
                    hlsInstance.startLoad();
                } catch (error) {
                    if (typeof handleFatal === 'function') {
                        handleFatal(error);
                    }
                }
            } else if (data.type === errorTypes.MEDIA_ERROR) {
                try {
                    hlsInstance.recoverMediaError();
                } catch (error) {
                    if (typeof handleFatal === 'function') {
                        handleFatal(error);
                    }
                }
            } else if (typeof handleFatal === 'function') {
                handleFatal(data);
            }
        });
    };

    const computePlaybackLatency = (videoEl, hlsInstance) => {
        if (hlsInstance && typeof hlsInstance.latency === 'number' && Number.isFinite(hlsInstance.latency)) {
            return Math.max(0, hlsInstance.latency * 1000);
        }
        if (!videoEl) {
            return null;
        }
        const seekable = videoEl.seekable;
        if (seekable && seekable.length > 0) {
            const liveEdge = seekable.end(seekable.length - 1);
            if (Number.isFinite(liveEdge) && Number.isFinite(videoEl.currentTime)) {
                const diff = (liveEdge - videoEl.currentTime) * 1000;
                if (Number.isFinite(diff) && diff >= 0) {
                    return diff;
                }
            }
        }
        if (videoEl.buffered && videoEl.buffered.length > 0) {
            const end = videoEl.buffered.end(videoEl.buffered.length - 1);
            if (Number.isFinite(end) && Number.isFinite(videoEl.currentTime)) {
                const diff = (end - videoEl.currentTime) * 1000;
                if (Number.isFinite(diff) && diff >= 0) {
                    return diff;
                }
            }
        }
        return null;
    };

    const combineLatencies = (playback, transmission, agent) => {
        const playbackMs = typeof playback === 'number' && Number.isFinite(playback) && playback >= 0 ? playback : null;
        const transmissionMs = typeof transmission === 'number' && Number.isFinite(transmission) && transmission >= 0
            ? transmission
            : null;
        const agentMs = typeof agent === 'number' && Number.isFinite(agent) && agent >= 0 ? agent : null;
        if (playbackMs === null && transmissionMs === null && agentMs === null) {
            return null;
        }
        return {
            playback: playbackMs,
            transmission: transmissionMs,
            agent: agentMs,
            total: (playbackMs || 0) + (transmissionMs || 0) + (agentMs || 0),
        };
    };

    const formatLatencyComponents = (components) => {
        if (!components) {
            return null;
        }
        const formattedTotal = formatLatency(components.total);
        if (!formattedTotal) {
            return null;
        }
        const detailParts = [];
        if (components.playback !== null) {
            detailParts.push(`odtwarzanie ${formatLatency(components.playback)}`);
        }
        if (components.transmission !== null) {
            detailParts.push(`transmisja ${formatLatency(components.transmission)}`);
        }
        if (components.agent !== null) {
            detailParts.push(`agent ${formatLatency(components.agent)}`);
        }
        if (!detailParts.length) {
            return formattedTotal;
        }
        return `${formattedTotal} (${detailParts.join(' + ')})`;
    };

    ready(() => {
        const script = document.currentScript || document.querySelector('script[data-monitors-url]');
        const root = document.querySelector('[data-screen-root]');
        if (!script || !root) {
            return;
        }

        const monitorsUrl = script.dataset.monitorsUrl || '';
        if (!monitorsUrl) {
            return;
        }

        const applicationId = script.dataset.applicationId || '';
        const refreshInterval = Number.parseInt(script.dataset.refreshInterval || '5000', 10) || 5000;

        const monitorsEndpoint = new URL(monitorsUrl, window.location.origin);
        const mediaStreamEndpoint = new URL('media_stream.php', monitorsEndpoint);

        const video = root.querySelector('[data-screen-video]');
        const stage = root.querySelector('[data-screen-stage]');
        const overlay = root.querySelector('[data-screen-overlay]');
        const overlayMessage = overlay ? overlay.querySelector('[data-screen-message]') : null;
        const overlayStatus = overlay ? overlay.querySelector('[data-screen-status]') : null;
        const offlineBanner = overlay ? overlay.querySelector('[data-screen-offline-banner]') : null;
        const offlineTitle = overlay ? overlay.querySelector('[data-screen-offline-title]') : null;
        const offlineSubtitle = overlay ? overlay.querySelector('[data-screen-offline-subtitle]') : null;
        const spinner = overlay ? overlay.querySelector('[data-screen-spinner]') : null;

        const emptyEl = root.querySelector('[data-screen-empty]');
        const monitorLabel = root.querySelector('[data-monitor-label]');
        const prevButton = root.querySelector('[data-monitor-prev]');
        const nextButton = root.querySelector('[data-monitor-next]');
        const controls = root.querySelector('[data-screen-controls]');
        const multiContainer = root.querySelector('[data-screen-multi]');
        if (multiContainer) {
            multiContainer.hidden = true;
            multiContainer.setAttribute('aria-hidden', 'true');
        }
        const fullscreenButton = root.querySelector('[data-screen-fullscreen]');
        const viewToggle = root.querySelector('[data-view-toggle]');
        const viewButtons = viewToggle ? Array.from(viewToggle.querySelectorAll('[data-view-mode]')) : [];
        const settingsPanel = root.querySelector('[data-screen-settings]');
        const resolutionSelect = settingsPanel ? settingsPanel.querySelector('[data-screen-resolution]') : null;
        const fpsSelect = settingsPanel ? settingsPanel.querySelector('[data-screen-fps]') : null;
        const qualityLabel = settingsPanel ? settingsPanel.querySelector('[data-screen-quality-label]') : null;
        const latencyIndicator = settingsPanel ? settingsPanel.querySelector('[data-screen-latency-indicator]') : null;

        const isPage = (script.dataset.viewMode || '') === 'page';
        const initialAgentStateAttr = (script.dataset.agentState || '').toLowerCase();
        const initialAgentOfflineReasonAttr = (script.dataset.agentOfflineReason || '').trim();
        const initialAgentLastHeartbeatLabelAttr = (script.dataset.agentLastHeartbeatLabel || '').trim();

        if (settingsPanel && !isPage) {
            settingsPanel.hidden = true;
            settingsPanel.setAttribute('aria-hidden', 'true');
        }

        const clockEl = document.querySelector('[data-screen-clock]');
        startClock(clockEl);

        const state = {
            monitors: [],
            selectedId: null,
            hls: null,
            currentSource: null,
            agentState: 'unknown',
            agentOfflineReason: null,
            agentLastHeartbeatLabel: null,
            viewMode: 'single',
            multiPlayers: new Map(),
            allowedResolutions: [],
            allowedFps: [],
            defaultPreferences: createEmptyPreference(),
            appliedPreferences: new Map(),
            userPreferences: new Map(),
            fullscreenSupported: false,
        };

        if (initialAgentStateAttr === 'online' || initialAgentStateAttr === 'offline' || initialAgentStateAttr === 'unknown') {
            state.agentState = initialAgentStateAttr;
        }
        if (initialAgentOfflineReasonAttr !== '') {
            state.agentOfflineReason = initialAgentOfflineReasonAttr;
        }
        if (initialAgentLastHeartbeatLabelAttr !== '') {
            state.agentLastHeartbeatLabel = initialAgentLastHeartbeatLabelAttr;
        }

        ensureLivePlayback(video);

        const detectFullscreenSupport = () => {
            if (!stage) {
                return false;
            }
            return Boolean(
                stage.requestFullscreen ||
                    stage.webkitRequestFullscreen ||
                    stage.mozRequestFullScreen ||
                    stage.msRequestFullscreen ||
                    (video && (video.requestFullscreen || video.webkitEnterFullscreen))
            );
        };

        state.fullscreenSupported = detectFullscreenSupport();

        const getMonitorKey = (id) => (id === null || typeof id === 'undefined' ? '' : String(id));

        const ingestConfiguration = (configuration) => {
            if (!configuration || typeof configuration !== 'object') {
                state.defaultPreferences = createEmptyPreference();
                state.appliedPreferences = new Map();
                return;
            }
            state.defaultPreferences = normalizePreference(configuration);
            const applied = new Map();
            if (configuration.monitors && typeof configuration.monitors === 'object') {
                Object.entries(configuration.monitors).forEach(([key, value]) => {
                    applied.set(String(key), normalizePreference(value));
                });
            }
            state.appliedPreferences = applied;
        };

        const applyUserPreferences = (preferences) => {
            const mapped = new Map();
            if (preferences && typeof preferences === 'object') {
                Object.entries(preferences).forEach(([key, value]) => {
                    mapped.set(String(key), normalizePreference(value));
                });
            }
            state.userPreferences = mapped;
        };

        const getPreferenceForMonitor = (monitorId) => {
            const key = getMonitorKey(monitorId);
            if (state.userPreferences.has(key)) {
                return state.userPreferences.get(key);
            }
            if (state.appliedPreferences.has(key)) {
                return state.appliedPreferences.get(key);
            }
            return state.defaultPreferences;
        };

        const setUserPreference = (monitorId, preference) => {
            const key = getMonitorKey(monitorId);
            const next = new Map(state.userPreferences);
            next.set(key, normalizePreference(preference));
            state.userPreferences = next;
        };

        const setAppliedPreference = (monitorId, preference) => {
            const key = getMonitorKey(monitorId);
            const next = new Map(state.appliedPreferences);
            next.set(key, normalizePreference(preference));
            state.appliedPreferences = next;
        };

        let latencyTimer = null;

        const isAgentOffline = () => state.agentState === 'offline';

        const hasOnlineMonitor = () => state.monitors.some((entry) => entry.status === 'online');

        const computeTransmissionLatencyMs = (monitor) => {
            if (!monitor || typeof monitor.lastSeen !== 'number' || monitor.lastSeen <= 0) {
                return null;
            }
            const diff = Date.now() - monitor.lastSeen * 1000;
            if (!Number.isFinite(diff) || diff < 0) {
                return null;
            }
            return diff;
        };

        const getAgentLatencyMs = (monitor) => {
            if (!monitor) {
                return null;
            }
            const value = monitor.agentLatencyMs ?? monitor.agentLatency ?? null;
            if (typeof value !== 'number') {
                return null;
            }
            if (!Number.isFinite(value) || value < 0) {
                return null;
            }
            return value;
        };

        const updateLatencyIndicator = () => {
            if (!latencyIndicator) {
                return;
            }
            let combinedComponents = null;
            if (state.viewMode === 'combined') {
                state.monitors.forEach((monitor) => {
                    if (monitor.status !== 'online') {
                        return;
                    }
                    const player = state.multiPlayers.get(String(monitor.id));
                    const playbackLatency = player ? computePlaybackLatency(player.video, player.hls) : null;
                    const transmissionLatency = computeTransmissionLatencyMs(monitor);
                    const agentLatency = getAgentLatencyMs(monitor);
                    const components = combineLatencies(playbackLatency, transmissionLatency, agentLatency);
                    if (!components) {
                        return;
                    }
                    if (!combinedComponents || components.total > combinedComponents.total) {
                        combinedComponents = components;
                    }
                });
            } else {
                const monitor = state.monitors.find((entry) => Number(entry.id) === state.selectedId);
                const playbackLatency = computePlaybackLatency(video, state.hls);
                const transmissionLatency = computeTransmissionLatencyMs(monitor || null);
                const agentLatency = getAgentLatencyMs(monitor || null);
                combinedComponents = combineLatencies(playbackLatency, transmissionLatency, agentLatency);
            }
            const formatted = formatLatencyComponents(combinedComponents);
            latencyIndicator.textContent = formatted
                ? `Opóźnienie strumienia: ${formatted}`
                : 'Opóźnienie strumienia: --';
        };

        const startLatencyTimer = () => {
            if (latencyTimer) {
                window.clearInterval(latencyTimer);
            }
            latencyTimer = window.setInterval(updateLatencyIndicator, 1000);
        };
        startLatencyTimer();
        updateLatencyIndicator();

        const destroyPlayer = () => {
            if (state.hls) {
                try {
                    state.hls.destroy();
                } catch (error) {
                    console.warn('[RemoteAccesor] Nie udało się zniszczyć instancji HLS:', error);
                }
                state.hls = null;
            }
            if (video) {
                video.pause();
                video.removeAttribute('src');
                video.load();
            }
            state.currentSource = null;
        };

        const destroyMultiPlayer = (player) => {
            if (!player) {
                return;
            }
            if (player.hls) {
                try {
                    player.hls.destroy();
                } catch (error) {
                    console.warn('[RemoteAccesor] Nie udało się zniszczyć mozaikowego odtwarzacza HLS:', error);
                }
                player.hls = null;
            }
            if (player.video) {
                player.video.pause();
                player.video.removeAttribute('src');
                player.video.load();
            }
            player.currentSource = null;
        };

        const destroyAllMultiPlayers = () => {
            state.multiPlayers.forEach((player) => {
                destroyMultiPlayer(player);
                if (player.tile && player.tile.parentNode) {
                    player.tile.parentNode.removeChild(player.tile);
                }
            });
            state.multiPlayers.clear();
        };

        const setOverlayState = ({ visible, message, offline, subtitle }) => {
            if (!overlay) {
                return;
            }
            overlay.dataset.visible = visible ? 'true' : 'false';
            overlay.classList.toggle('is-visible', !!visible);
            if (overlayStatus) {
                overlayStatus.hidden = !!offline;
                overlayStatus.setAttribute('aria-hidden', offline ? 'true' : 'false');
            }
            if (offlineBanner) {
                offlineBanner.hidden = !offline;
                offlineBanner.setAttribute('aria-hidden', offline ? 'false' : 'true');
            }
            if (spinner) {
                const showSpinner = !!visible && !offline;
                spinner.hidden = !showSpinner;
                spinner.setAttribute('aria-hidden', showSpinner ? 'false' : 'true');
            }
            if (!offline && overlayMessage && typeof message === 'string') {
                overlayMessage.textContent = message;
            }
            if (offline && offlineTitle) {
                offlineTitle.textContent = 'Agent jest offline';
            }
            if (offline && offlineSubtitle && typeof subtitle === 'string') {
                offlineSubtitle.textContent = subtitle;
            }
        };

        const hideOverlay = () => setOverlayState({ visible: false });

        const showWaitingOverlay = (message) => {
            if (isAgentOffline()) {
                showOfflineOverlay();
                return;
            }
            setOverlayState({ visible: true, message: message || 'Oczekiwanie na dane obrazu…', offline: false });
        };

        const showOfflineOverlay = () => {
            let subtitle = 'Oczekiwanie na ponowne połączenie…';
            const reason = String(state.agentOfflineReason || '').toLowerCase();
            if (reason === 'heartbeat') {
                subtitle = 'Brak odpowiedzi agenta – sprawdź połączenie sieciowe.';
            } else if (reason === 'reported') {
                subtitle = 'Agent zgłosił rozłączenie. Czekamy na wznowienie strumienia.';
            }
            if (state.agentLastHeartbeatLabel) {
                subtitle += ` Ostatni heartbeat: ${state.agentLastHeartbeatLabel}.`;
            }
            setOverlayState({ visible: true, offline: true, subtitle });
        };

        const updateEmptyState = () => {
            if (!emptyEl) {
                return;
            }
            emptyEl.hidden = state.monitors.length > 0;
        };

        const updateViewToggle = () => {
            if (!viewToggle) {
                return;
            }
            const canCombine = isPage && state.monitors.length > 1;
            viewToggle.hidden = !canCombine;
            viewToggle.setAttribute('aria-hidden', canCombine ? 'false' : 'true');
            viewButtons.forEach((button) => {
                const mode = button.dataset.viewMode || 'single';
                const isActive = mode === state.viewMode;
                button.classList.toggle('is-active', isActive);
                button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });
        };

        const updateControls = (monitor) => {
            const activeMonitor =
                monitor || state.monitors.find((entry) => Number(entry.id) === state.selectedId) || state.monitors[0] || null;
            const hasAnyMonitors = state.monitors.length > 0;
            const hasOnline = hasOnlineMonitor();

            if (monitorLabel) {
                if (activeMonitor) {
                    monitorLabel.textContent = activeMonitor.label;
                } else if (hasAnyMonitors) {
                    monitorLabel.textContent = state.monitors[0].label;
                } else {
                    monitorLabel.textContent = 'Brak monitorów';
                }
            }

            if (controls) {
                const hideControls = !hasAnyMonitors || !hasOnline || state.viewMode === 'combined';
                controls.hidden = hideControls;
                controls.setAttribute('aria-hidden', hideControls ? 'true' : 'false');
            }

            const disableNavigation = state.monitors.length <= 1 || !hasOnline || state.viewMode === 'combined';
            if (prevButton) {
                prevButton.disabled = disableNavigation;
                prevButton.hidden = state.viewMode === 'combined' || !hasOnline;
            }
            if (nextButton) {
                nextButton.disabled = disableNavigation;
                nextButton.hidden = state.viewMode === 'combined' || !hasOnline;
            }
        };

        const setVideoSource = (source) => {
            if (!video) {
                return;
            }
            if (!source) {
                destroyPlayer();
                return;
            }
            const absolute = new URL(source, window.location.origin).toString();
            if (state.currentSource === absolute) {
                return;
            }
            destroyPlayer();
            if (window.Hls && window.Hls.isSupported()) {
                const hls = new Hls({ lowLatencyMode: true, backBufferLength: 45 });
                hls.loadSource(absolute);
                hls.attachMedia(video);
                attachHlsListeners(hls, () => {
                    console.warn('[RemoteAccesor] Krytyczny błąd HLS – ponowne przeładowanie źródła.');
                    window.setTimeout(() => selectMonitor(state.selectedId), 250);
                });
                state.hls = hls;
            } else if (video.canPlayType('application/vnd.apple.mpegURL')) {
                video.src = absolute;
            } else {
                video.src = absolute;
            }
            state.currentSource = absolute;
            video.autoplay = true;
            video.muted = true;
            video.play().catch(() => {});
        };

        const ensureMultiPlayer = (monitor) => {
            if (!multiContainer) {
                return null;
            }
            const id = String(monitor.id);
            if (state.multiPlayers.has(id)) {
                return state.multiPlayers.get(id);
            }
            const tile = document.createElement('div');
            tile.className = 'screen-mosaic__item';
            tile.dataset.monitorId = id;

            const header = document.createElement('header');
            header.className = 'screen-mosaic__header';

            const labelEl = document.createElement('span');
            labelEl.className = 'screen-mosaic__label';
            header.appendChild(labelEl);

            const metaEl = document.createElement('span');
            metaEl.className = 'screen-mosaic__meta';
            header.appendChild(metaEl);

            const stage = document.createElement('div');
            stage.className = 'screen-mosaic__stage';

            const videoEl = document.createElement('video');
            videoEl.className = 'screen-mosaic__video';
            videoEl.autoplay = true;
            videoEl.muted = true;
            videoEl.playsInline = true;
            videoEl.controls = false;

            ensureLivePlayback(videoEl);

            const overlayEl = document.createElement('div');
            overlayEl.className = 'screen-mosaic__overlay';
            const overlayMessage = document.createElement('div');
            overlayMessage.className = 'screen-mosaic__message';
            overlayEl.appendChild(overlayMessage);

            stage.appendChild(videoEl);
            stage.appendChild(overlayEl);

            tile.appendChild(header);
            tile.appendChild(stage);
            multiContainer.appendChild(tile);

            const player = {
                id,
                tile,
                video: videoEl,
                labelEl,
                metaEl,
                overlay: overlayEl,
                overlayMessage,
                hls: null,
                currentSource: null,
            };
            state.multiPlayers.set(id, player);
            return player;
        };

        const setMultiPlayerSource = (player, source) => {
            if (!player) {
                return;
            }
            if (!source) {
                destroyMultiPlayer(player);
                return;
            }
            const absolute = new URL(source, window.location.origin).toString();
            if (player.currentSource === absolute) {
                return;
            }
            destroyMultiPlayer(player);
            const { video: videoEl } = player;
            if (!videoEl) {
                return;
            }
            if (window.Hls && window.Hls.isSupported()) {
                const hls = new Hls({ lowLatencyMode: true, backBufferLength: 45 });
                hls.loadSource(absolute);
                hls.attachMedia(videoEl);
                attachHlsListeners(hls, () => {
                    console.warn('[RemoteAccesor] Krytyczny błąd HLS w trybie mozaiki – odświeżanie kafelka.');
                    window.setTimeout(() => setMultiPlayerSource(player, source), 250);
                });
                player.hls = hls;
            } else if (videoEl.canPlayType('application/vnd.apple.mpegURL')) {
                videoEl.src = absolute;
            } else {
                videoEl.src = absolute;
            }
            player.currentSource = absolute;
            videoEl.autoplay = true;
            videoEl.muted = true;
            videoEl.play().catch(() => {});
        };

        const renderMultiView = () => {
            if (!multiContainer) {
                return;
            }
            const seen = new Set();
            state.monitors.forEach((monitor) => {
                const player = ensureMultiPlayer(monitor);
                if (!player) {
                    return;
                }
                seen.add(player.id);
                player.labelEl.textContent = monitor.label;
                const metaParts = [];
                if (monitor.resolution) {
                    metaParts.push(monitor.resolution);
                } else if (monitor.width && monitor.height) {
                    metaParts.push(`${monitor.width}x${monitor.height}`);
                }
                if (monitor.fps) {
                    metaParts.push(`${monitor.fps} FPS`);
                }
                const latencyComponents = combineLatencies(
                    computePlaybackLatency(player.video, player.hls),
                    computeTransmissionLatencyMs(monitor),
                    getAgentLatencyMs(monitor)
                );
                const latencyLabel = formatLatencyComponents(latencyComponents);
                if (latencyLabel) {
                    metaParts.push(`Opóźnienie: ${latencyLabel}`);
                }
                player.metaEl.textContent = metaParts.join(' • ') || 'Brak danych';

                if (monitor.playlist && monitor.status === 'online' && !isAgentOffline()) {
                    setMultiPlayerSource(player, monitor.playlist);
                    player.overlay.classList.remove('is-visible');
                } else {
                    setMultiPlayerSource(player, null);
                    player.overlay.classList.add('is-visible');
                    player.overlayMessage.textContent = isAgentOffline()
                        ? 'Agent offline – strumień niedostępny.'
                        : `Brak aktywnego strumienia dla „${monitor.label}”.`;
                }
            });

            state.multiPlayers.forEach((player, id) => {
                if (seen.has(id)) {
                    return;
                }
                destroyMultiPlayer(player);
                if (player.tile && player.tile.parentNode) {
                    player.tile.parentNode.removeChild(player.tile);
                }
                state.multiPlayers.delete(id);
            });
        };

        const updateQualityLabel = () => {
            if (!qualityLabel) {
                return;
            }
            if (state.viewMode === 'combined') {
                qualityLabel.textContent = 'Podgląd wieloekranowy – szczegóły jakości widoczne na kafelkach.';
                return;
            }
            const monitor = state.monitors.find((entry) => Number(entry.id) === state.selectedId) || null;
            const actualParts = [];
            if (monitor && Number.isFinite(Number(monitor.width)) && Number(monitor.width) > 0 && Number.isFinite(Number(monitor.height)) && Number(monitor.height) > 0) {
                actualParts.push(`${Number(monitor.width)}x${Number(monitor.height)}`);
            }
            if (monitor && Number.isFinite(Number(monitor.fps)) && Number(monitor.fps) > 0) {
                actualParts.push(`${Number(monitor.fps)} FPS`);
            }
            const preference = getPreferenceForMonitor(monitor ? monitor.id : state.selectedId);
            const preferenceParts = [];
            if (preference) {
                if (preference.resolution) {
                    preferenceParts.push(preference.resolution);
                } else if (preference.width && preference.height) {
                    preferenceParts.push(`${preference.width}x${preference.height}`);
                }
                if (preference.fps) {
                    preferenceParts.push(`${preference.fps} FPS`);
                }
                if (preference.bitrate) {
                    preferenceParts.push(`Bitrate: ${preference.bitrate}`);
                }
            }
            const sections = [];
            if (actualParts.length) {
                sections.push(`Aktualnie: ${actualParts.join(' • ')}`);
            }
            if (preferenceParts.length) {
                sections.push(`Preferencje: ${preferenceParts.join(' • ')}`);
            }
            qualityLabel.textContent = sections.length ? sections.join(' | ') : 'Brak danych jakości';
        };

        const populateQualityOptions = () => {
            if (!settingsPanel || !isPage) {
                return;
            }
            const resolutions = Array.isArray(state.allowedResolutions) ? state.allowedResolutions : [];
            const fpsList = Array.isArray(state.allowedFps) ? state.allowedFps : [];
            const shouldShow = resolutions.length > 0 && fpsList.length > 0;
            settingsPanel.hidden = !shouldShow;
            settingsPanel.setAttribute('aria-hidden', shouldShow ? 'false' : 'true');
            if (!shouldShow) {
                return;
            }
            const preference = getPreferenceForMonitor(state.selectedId);
            if (resolutionSelect) {
                const currentValue = preference && preference.resolution ? preference.resolution : '';
                resolutionSelect.innerHTML = '';
                resolutions.forEach((entry) => {
                    const option = document.createElement('option');
                    option.value = entry.key;
                    option.textContent = entry.label || entry.key;
                    resolutionSelect.appendChild(option);
                });
                if (currentValue && resolutions.some((entry) => entry.key === currentValue)) {
                    resolutionSelect.value = currentValue;
                }
            }
            if (fpsSelect) {
                const currentFps = preference && preference.fps ? preference.fps : 0;
                fpsSelect.innerHTML = '';
                fpsList.forEach((value) => {
                    const numeric = Number(value);
                    if (!Number.isFinite(numeric)) {
                        return;
                    }
                    const option = document.createElement('option');
                    option.value = String(numeric);
                    option.textContent = `${numeric} FPS`;
                    fpsSelect.appendChild(option);
                });
                if (currentFps && fpsList.some((value) => Number(value) === Number(currentFps))) {
                    fpsSelect.value = String(currentFps);
                }
            }
            updateQualityLabel();
        };

        const requestPreferenceUpdate = async (resolutionValue, fpsValue) => {
            if (!isPage || !applicationId || !resolutionValue || !fpsValue) {
                return;
            }
            const targetMonitorId = state.selectedId !== null && state.selectedId !== undefined
                ? Number(state.selectedId)
                : state.monitors.length
                ? Number(state.monitors[0].id)
                : 0;
            try {
                if (resolutionSelect) {
                    resolutionSelect.disabled = true;
                }
                if (fpsSelect) {
                    fpsSelect.disabled = true;
                }
                const response = await fetch(mediaStreamEndpoint.toString(), {
                    method: 'POST',
                    credentials: 'include',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                    },
                    body: JSON.stringify({
                        action: 'set_preferences',
                        application_id: applicationId,
                        resolution: resolutionValue,
                        fps: Number(fpsValue),
                        monitor: Number.isFinite(targetMonitorId) ? targetMonitorId : 0,
                    }),
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (payload && payload.success) {
                    if (payload.configuration) {
                        ingestConfiguration(payload.configuration);
                    }
                    const selectedMonitor = Number.isFinite(targetMonitorId) ? targetMonitorId : 0;
                    const resolutionDefinition = (state.allowedResolutions || []).find(
                        (entry) => entry.key === resolutionValue
                    );
                    const fallbackPreference = normalizePreference({
                        resolution: resolutionValue,
                        width: resolutionDefinition ? Number(resolutionDefinition.width) : null,
                        height: resolutionDefinition ? Number(resolutionDefinition.height) : null,
                        fps: Number(fpsValue),
                    });
                    const monitorPreference = payload.monitor_configuration
                        ? normalizePreference(payload.monitor_configuration)
                        : fallbackPreference;
                    setAppliedPreference(payload.monitor ?? selectedMonitor, monitorPreference);
                    setUserPreference(selectedMonitor, {
                        resolution: resolutionValue,
                        width: fallbackPreference.width,
                        height: fallbackPreference.height,
                        fps: Number(fpsValue),
                        bitrate: fallbackPreference.bitrate,
                    });
                    populateQualityOptions();
                }
            } catch (error) {
                console.warn('[RemoteAccesor] Nie udało się zapisać ustawień strumienia:', error);
            } finally {
                if (resolutionSelect) {
                    resolutionSelect.disabled = false;
                }
                if (fpsSelect) {
                    fpsSelect.disabled = false;
                }
            }
        };

        if (resolutionSelect && fpsSelect && isPage) {
            resolutionSelect.addEventListener('change', () => {
                const resolutionValue = resolutionSelect.value;
                const fpsValue = fpsSelect ? fpsSelect.value : '';
                if (resolutionValue && fpsValue) {
                    requestPreferenceUpdate(resolutionValue, fpsValue);
                }
            });
            fpsSelect.addEventListener('change', () => {
                const preference = getPreferenceForMonitor(state.selectedId);
                const resolutionValue = resolutionSelect ? resolutionSelect.value : preference.resolution;
                const fpsValue = fpsSelect.value;
                if (resolutionValue && fpsValue) {
                    requestPreferenceUpdate(resolutionValue, fpsValue);
                }
            });
        }

        const selectMonitor = (monitorId) => {
            if (state.viewMode === 'combined') {
                renderMultiView();
                updateControls(null);
                updateLatencyIndicator();
                return;
            }
            if (!state.monitors.length) {
                destroyPlayer();
                if (isAgentOffline()) {
                    showOfflineOverlay();
                } else {
                    showWaitingOverlay('Brak danych o monitorach.');
                }
                updateControls(null);
                updateLatencyIndicator();
                return;
            }
            const targetId = monitorId !== null && monitorId !== undefined ? Number(monitorId) : state.selectedId;
            const monitor =
                state.monitors.find((entry) => Number(entry.id) === targetId) ||
                state.monitors.find((entry) => entry.status === 'online') ||
                state.monitors[0];
            if (!monitor) {
                return;
            }
            state.selectedId = Number(monitor.id);
            populateQualityOptions();
            updateQualityLabel();
            updateControls(monitor);
            if (monitor.playlist && monitor.status === 'online' && !isAgentOffline()) {
                setVideoSource(monitor.playlist);
                hideOverlay();
            } else if (isAgentOffline()) {
                destroyPlayer();
                showOfflineOverlay();
            } else if (monitor.status === 'online') {
                setVideoSource(monitor.playlist);
                showWaitingOverlay('Łączenie ze strumieniem…');
            } else {
                destroyPlayer();
                showWaitingOverlay(`Brak aktywnego strumienia dla „${monitor.label}”.`);
            }
            updateLatencyIndicator();
        };

        const cycleMonitor = (step) => {
            if (!state.monitors.length) {
                return;
            }
            const currentIndex = state.monitors.findIndex((monitor) => Number(monitor.id) === state.selectedId);
            const safeIndex = currentIndex >= 0 ? currentIndex : 0;
            const nextIndex = (safeIndex + step + state.monitors.length) % state.monitors.length;
            const nextMonitor = state.monitors[nextIndex];
            selectMonitor(nextMonitor.id);
        };

        const normalizeMonitor = (monitor, index) => {
            const rawId = monitor && monitor.id !== undefined ? Number(monitor.id) : index;
            const id = Number.isNaN(rawId) ? index : rawId;

            let displayNumber = parseMonitorIndex(monitor && monitor.display_number);
            if (displayNumber === null) {
                displayNumber = parseMonitorIndex(monitor && monitor.number);
            }
            if (displayNumber === null) {
                displayNumber = parseMonitorIndex(monitor && monitor.index);
            }
            if (displayNumber === null) {
                displayNumber = parseMonitorIndex(monitor && monitor.label);
            }
            if (displayNumber === null) {
                displayNumber = parseMonitorIndex(monitor && monitor.name);
            }
            if (displayNumber === null) {
                displayNumber = index;
            }

            const numericDisplay = Number.isFinite(Number(displayNumber))
                ? Math.round(Number(displayNumber))
                : index;
            const providedLabel = monitor && monitor.label ? String(monitor.label).trim() : '';
            const screenLabel = providedLabel !== '' ? providedLabel : `Ekran ${numericDisplay}`;
            const originalLabel = monitor && monitor.original_label ? String(monitor.original_label).trim() : '';
            const status = monitor && monitor.status ? String(monitor.status).toLowerCase() : 'offline';
            const playlist = monitor && monitor.playlist ? String(monitor.playlist).trim() : '';
            const fps = Number.isFinite(Number(monitor && monitor.fps)) ? Number(monitor.fps) : null;
            const width = Number.isFinite(Number(monitor && monitor.width)) ? Number(monitor.width) : null;
            const height = Number.isFinite(Number(monitor && monitor.height)) ? Number(monitor.height) : null;
            const lastSeen = Number.isFinite(Number(monitor && monitor.last_seen)) ? Number(monitor.last_seen) : null;
            let agentLatencyMs = null;
            if (monitor && typeof monitor.agent_latency_ms !== 'undefined') {
                const parsed = Number(monitor.agent_latency_ms);
                if (Number.isFinite(parsed) && parsed >= 0) {
                    agentLatencyMs = parsed;
                }
            } else if (monitor && typeof monitor.agent_latency !== 'undefined') {
                const parsed = Number(monitor.agent_latency);
                if (Number.isFinite(parsed) && parsed >= 0) {
                    agentLatencyMs = parsed;
                }
            } else if (monitor && typeof monitor.agentLatencyMs !== 'undefined') {
                const parsed = Number(monitor.agentLatencyMs);
                if (Number.isFinite(parsed) && parsed >= 0) {
                    agentLatencyMs = parsed;
                }
            }
            const resolutionText =
                monitor && monitor.resolution
                    ? String(monitor.resolution).trim()
                    : width && height
                    ? `${width}x${height}`
                    : null;

            return {
                id,
                displayNumber: numericDisplay,
                label: screenLabel,
                originalLabel,
                status: status === 'online' ? 'online' : 'offline',
                playlist,
                fps,
                width,
                height,
                resolution: resolutionText,
                lastSeen,
                agentLatencyMs,
            };
        };

        const refreshMonitors = async () => {
            try {
                const response = await fetch(monitorsEndpoint.toString(), {
                    credentials: 'include',
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (!payload || payload.success !== true || !Array.isArray(payload.monitors)) {
                    throw new Error('Invalid payload');
                }
                const normalized = payload.monitors.map(normalizeMonitor);
                normalized.sort((a, b) => a.displayNumber - b.displayNumber || a.id - b.id);
                state.monitors = normalized;
                state.agentState =
                    typeof payload.agent_state === 'string' ? String(payload.agent_state).toLowerCase() : 'unknown';
                state.agentOfflineReason = payload.agent_offline_reason || null;
                state.agentLastHeartbeatLabel =
                    typeof payload.agent_last_heartbeat_label === 'string'
                        ? payload.agent_last_heartbeat_label
                        : null;
                state.allowedResolutions = Array.isArray(payload.allowed_resolutions) ? payload.allowed_resolutions : [];
                state.allowedFps = Array.isArray(payload.allowed_fps)
                    ? payload.allowed_fps.map((value) => Number(value)).filter((value) => Number.isFinite(value))
                    : [];
                ingestConfiguration(payload.stream_preferences || {});
                applyUserPreferences(payload.user_stream_preferences || {});

                root.dataset.monitorCount = String(state.monitors.length);
                populateQualityOptions();
                updateQualityLabel();
                updateEmptyState();

                if (state.viewMode === 'combined' && state.monitors.length <= 1) {
                    state.viewMode = 'single';
                    root.dataset.playerView = 'single';
                    destroyAllMultiPlayers();
                    if (multiContainer) {
                        multiContainer.hidden = true;
                        multiContainer.setAttribute('aria-hidden', 'true');
                    }
                }

                updateViewToggle();
                updateFullscreenButton();

                if (!state.monitors.length) {
                    destroyPlayer();
                    if (state.viewMode === 'combined') {
                        destroyAllMultiPlayers();
                    }
                    if (isAgentOffline()) {
                        showOfflineOverlay();
                    } else {
                        showWaitingOverlay('Brak danych o monitorach.');
                    }
                    updateControls(null);
                    updateLatencyIndicator();
                    return;
                }

                if (state.selectedId === null || !state.monitors.some((monitor) => Number(monitor.id) === state.selectedId)) {
                    const preferred = state.monitors.find((monitor) => monitor.status === 'online') || state.monitors[0];
                    state.selectedId = Number(preferred.id);
                }

                if (state.viewMode === 'combined') {
                    if (multiContainer) {
                        multiContainer.hidden = false;
                        multiContainer.setAttribute('aria-hidden', 'false');
                    }
                    hideOverlay();
                    renderMultiView();
                    updateControls(null);
                    updateLatencyIndicator();
                    return;
                }

                if (multiContainer) {
                    multiContainer.hidden = true;
                    multiContainer.setAttribute('aria-hidden', 'true');
                    destroyAllMultiPlayers();
                }

                selectMonitor(state.selectedId);
            } catch (error) {
                console.warn('[RemoteAccesor] Nie udało się pobrać listy monitorów:', error);
            }
        };

        const fullscreenElement = () =>
            document.fullscreenElement ||
            document.webkitFullscreenElement ||
            document.mozFullScreenElement ||
            document.msFullscreenElement ||
            null;

        const isFullscreenActive = () => Boolean(stage) && fullscreenElement() === stage;

        const updateFullscreenDataset = (active) => {
            root.dataset.fullscreen = active ? 'true' : 'false';
        };

        const updateFullscreenState = () => {
            const active = isFullscreenActive();
            updateFullscreenDataset(active);
            if (!fullscreenButton) {
                return;
            }
            fullscreenButton.setAttribute('aria-pressed', active ? 'true' : 'false');
            fullscreenButton.setAttribute('aria-label', active ? 'Zakończ pełny ekran' : 'Przełącz pełny ekran');
            fullscreenButton.textContent = active ? '⤡' : '⤢';
        };

        const requestFullscreen = () => {
            if (!state.fullscreenSupported || !stage) {
                return;
            }
            const request =
                stage.requestFullscreen ||
                stage.webkitRequestFullscreen ||
                stage.mozRequestFullScreen ||
                stage.msRequestFullscreen ||
                null;
            if (request) {
                try {
                    request.call(stage);
                } catch (error) {
                    console.warn('[RemoteAccesor] Nie udało się przełączyć w tryb pełnoekranowy:', error);
                }
            }
        };

        const exitFullscreen = () => {
            const exit =
                document.exitFullscreen ||
                document.webkitExitFullscreen ||
                document.mozCancelFullScreen ||
                document.msExitFullscreen ||
                null;
            if (exit) {
                try {
                    exit.call(document);
                } catch (error) {
                    console.warn('[RemoteAccesor] Nie udało się wyjść z trybu pełnoekranowego:', error);
                }
            }
        };

        const updateFullscreenButton = () => {
            if (!fullscreenButton) {
                return;
            }
            const available = state.fullscreenSupported && state.viewMode === 'single';
            fullscreenButton.hidden = !available;
            fullscreenButton.setAttribute('aria-hidden', available ? 'false' : 'true');
        };

        if (fullscreenButton) {
            if (!state.fullscreenSupported) {
                fullscreenButton.hidden = true;
                fullscreenButton.setAttribute('aria-hidden', 'true');
            } else {
                fullscreenButton.addEventListener('click', () => {
                    if (isFullscreenActive()) {
                        exitFullscreen();
                    } else {
                        requestFullscreen();
                    }
                });
                document.addEventListener('fullscreenchange', updateFullscreenState);
                document.addEventListener('webkitfullscreenchange', updateFullscreenState);
                document.addEventListener('mozfullscreenchange', updateFullscreenState);
                document.addEventListener('MSFullscreenChange', updateFullscreenState);
            }
        }

        const switchView = (requestedMode) => {
            if (!isPage) {
                return;
            }
            const normalized = requestedMode === 'combined' && state.monitors.length > 1 ? 'combined' : 'single';
            if (state.viewMode === normalized) {
                return;
            }
            state.viewMode = normalized;
            root.dataset.playerView = normalized;
            if (state.viewMode === 'combined') {
                if (document.fullscreenElement || document.webkitFullscreenElement) {
                    exitFullscreen();
                }
                destroyPlayer();
                if (multiContainer) {
                    multiContainer.hidden = false;
                    multiContainer.setAttribute('aria-hidden', 'false');
                }
                hideOverlay();
                renderMultiView();
            } else {
                if (multiContainer) {
                    multiContainer.hidden = true;
                    multiContainer.setAttribute('aria-hidden', 'true');
                }
                destroyAllMultiPlayers();
                selectMonitor(state.selectedId);
            }
            updateViewToggle();
            updateControls(null);
            updateLatencyIndicator();
            updateQualityLabel();
            updateFullscreenButton();
        };

        if (viewButtons.length && isPage) {
            viewButtons.forEach((button) => {
                button.addEventListener('click', () => {
                    const mode = button.dataset.viewMode || 'single';
                    switchView(mode);
                });
            });
        }

        if (video) {
            const hideIfOnline = () => {
                if (!isAgentOffline()) {
                    hideOverlay();
                }
            };
            const showBuffering = (label) => {
                if (isAgentOffline()) {
                    showOfflineOverlay();
                } else {
                    showWaitingOverlay(label || 'Oczekiwanie na dane obrazu…');
                }
            };
            video.addEventListener('playing', hideIfOnline);
            video.addEventListener('loadeddata', hideIfOnline);
            video.addEventListener('loadedmetadata', hideIfOnline);
            video.addEventListener('waiting', () => showBuffering('Buforowanie strumienia…'));
            video.addEventListener('stalled', () => showBuffering('Oczekiwanie na dane obrazu…'));
            video.addEventListener('emptied', () => showBuffering('Oczekiwanie na dane obrazu…'));
            video.addEventListener('error', () => showBuffering('Ponowne łączenie ze strumieniem…'));
        }

        updateControls(null);
        root.dataset.playerView = state.viewMode;
        if (isAgentOffline()) {
            showOfflineOverlay();
        } else {
            showWaitingOverlay('Oczekiwanie na dane o monitorach…');
        }
        updateFullscreenButton();
        updateFullscreenState();

        if (prevButton) {
            prevButton.addEventListener('click', () => cycleMonitor(-1));
        }

        if (nextButton) {
            nextButton.addEventListener('click', () => cycleMonitor(1));
        }

        refreshMonitors();
        window.setInterval(refreshMonitors, refreshInterval);
    });
})();

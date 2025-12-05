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
        latencyMs: 0,
    });

    const normalizePreference = (input) => {
        const preference = createEmptyPreference();
        if (!input || typeof input !== 'object') {
            return preference;
        }
        const numericWidth = Number.isFinite(Number(input.width)) ? Number(input.width) : null;
        const numericHeight = Number.isFinite(Number(input.height)) ? Number(input.height) : null;
        const numericFps = Number.isFinite(Number(input.fps)) ? Number(input.fps) : null;
        const numericLatency = (() => {
            if (Number.isFinite(Number(input.latency_ms))) {
                return Number(input.latency_ms);
            }
            if (Number.isFinite(Number(input.latencyMs))) {
                return Number(input.latencyMs);
            }
            if (Number.isFinite(Number(input.latency))) {
                return Number(input.latency);
            }
            return null;
        })();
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
        const latencyMs = numericLatency !== null && Number.isFinite(numericLatency) && numericLatency >= 0 ? numericLatency : 0;

        preference.resolution = resolution;
        preference.width = width;
        preference.height = height;
        preference.fps = fps;
        preference.bitrate = bitrate;
        preference.latencyMs = latencyMs;

        return preference;
    };

    const describeLatencySetting = (latencyMs) => {
        if (!Number.isFinite(latencyMs) || latencyMs <= 0) {
            return 'Opóźnienie: najmniejsze';
        }
        return `Opóźnienie: ${formatLatency(latencyMs)}`;
    };

    const formatLatencyOptionLabel = (latencyMs, customLabel) => {
        if (typeof customLabel === 'string' && customLabel.trim() !== '') {
            return customLabel.trim();
        }
        if (!Number.isFinite(latencyMs) || latencyMs <= 0) {
            return 'Najmniejsze opóźnienie';
        }
        return formatLatency(latencyMs);
    };

    const parseHeartbeatTimestamp = (value) => {
        if (typeof value !== 'string' || value.trim() === '') {
            return null;
        }
        const timestamp = Date.parse(value);
        if (Number.isNaN(timestamp)) {
            return null;
        }
        return timestamp;
    };

    const ensureLivePlayback = (videoEl) => {
        if (!videoEl || videoEl.dataset.liveGuard === 'true') {
            return;
        }

        const readTargetLatencyMs = () => {
            const raw = Number(videoEl.dataset.latencyTargetMs);
            if (Number.isFinite(raw) && raw >= 0) {
                return raw;
            }
            return 0;
        };

        const desiredLatencySeconds = () => {
            const targetMs = readTargetLatencyMs();
            if (!Number.isFinite(targetMs) || targetMs <= 0) {
                return 0.2;
            }
            return Math.max(targetMs / 1000, 0.2);
        };

        const resumePlayback = () => {
            if (videoEl.paused && !videoEl.ended) {
                videoEl.play().catch(() => {});
            }
        };

        const adjustToTargetLatency = () => {
            const seekable = videoEl.seekable;
            if (!seekable || seekable.length === 0) {
                return;
            }
            const liveEdge = seekable.end(seekable.length - 1);
            if (!Number.isFinite(liveEdge) || !Number.isFinite(videoEl.currentTime)) {
                return;
            }
            const latencySeconds = desiredLatencySeconds();
            const targetTime = Math.max(0, liveEdge - latencySeconds);
            if (Math.abs(videoEl.currentTime - targetTime) > 0.3) {
                videoEl.currentTime = targetTime;
            }
        };

        const handleSeeking = () => {
            adjustToTargetLatency();
            resumePlayback();
        };

        const guardPlayback = () => {
            const seekable = videoEl.seekable;
            if (seekable && seekable.length > 0) {
                const liveEdge = seekable.end(seekable.length - 1);
                if (Number.isFinite(liveEdge) && Number.isFinite(videoEl.currentTime)) {
                    const currentLatency = liveEdge - videoEl.currentTime;
                    const latencySeconds = desiredLatencySeconds();
                    const tolerance = Math.max(0.3, latencySeconds * 0.5);
                    if (
                        !Number.isFinite(currentLatency) ||
                        currentLatency < latencySeconds - tolerance ||
                        currentLatency > latencySeconds + Math.max(0.6, tolerance)
                    ) {
                        videoEl.currentTime = Math.max(0, liveEdge - latencySeconds);
                    }
                }
            }
            resumePlayback();
        };

        videoEl.controls = false;
        videoEl.removeAttribute('controls');
        videoEl.setAttribute('controlsList', 'nodownload noplaybackrate noremoteplayback');
        videoEl.setAttribute('disablePictureInPicture', 'true');
        videoEl.dataset.liveGuard = 'true';
        videoEl._remoteAccesorAdjustLatency = adjustToTargetLatency;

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
        const recordingLimitMs = 15 * 60 * 1000;

        const video = root.querySelector('[data-screen-video]');
        const stage = root.querySelector('[data-screen-stage]');
        const overlay = root.querySelector('[data-screen-overlay]');
        const overlayMessage = overlay ? overlay.querySelector('[data-screen-message]') : null;
        const overlayStatus = overlay ? overlay.querySelector('[data-screen-status]') : null;
        const offlineBanner = overlay ? overlay.querySelector('[data-screen-offline-banner]') : null;
        const offlineTitle = overlay ? overlay.querySelector('[data-screen-offline-title]') : null;
        const offlineSubtitle = overlay ? overlay.querySelector('[data-screen-offline-subtitle]') : null;
        const offlineReason = overlay ? overlay.querySelector('[data-screen-offline-reason]') : null;
        const offlineHeartbeat = overlay ? overlay.querySelector('[data-screen-offline-heartbeat]') : null;
        const spinner = overlay ? overlay.querySelector('[data-screen-spinner]') : null;
        const offlineNotice = root.querySelector('[data-screen-offline]');
        const offlineNoticeTextEl = offlineNotice ? offlineNotice.querySelector('[data-screen-offline-text]') : null;
        const recordButton = root.querySelector('[data-screen-record]');
        const recordStatus = root.querySelector('[data-record-status]');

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
        const latencySelect = settingsPanel ? settingsPanel.querySelector('[data-screen-latency]') : null;
        const qualityLabel = settingsPanel ? settingsPanel.querySelector('[data-screen-quality-label]') : null;
        const latencyIndicator = settingsPanel ? settingsPanel.querySelector('[data-screen-latency-indicator]') : null;

        const isPage = (script.dataset.viewMode || '') === 'page';
        const initialAgentStateAttr = (script.dataset.agentState || '').toLowerCase();
        const initialAgentOfflineReasonAttr = (script.dataset.agentOfflineReason || '').trim();
        const initialAgentLastHeartbeatLabelAttr = (script.dataset.agentLastHeartbeatLabel || '').trim();
        const initialAgentLastHeartbeatAttr = (script.dataset.agentLastHeartbeat || '').trim();
        const initialAgentHeartbeatThresholdAttr = Number.parseInt(
            script.dataset.agentHeartbeatThreshold || '',
            10
        );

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
            agentLastHeartbeatAt: null,
            agentHeartbeatThresholdMs: null,
            viewMode: 'single',
            multiPlayers: new Map(),
            allowedResolutions: [],
            allowedFps: [],
            allowedLatencies: [],
            defaultPreferences: createEmptyPreference(),
            appliedPreferences: new Map(),
            userPreferences: new Map(),
            fullscreenSupported: false,
        };

        if (initialAgentStateAttr === 'online' || initialAgentStateAttr === 'offline' || initialAgentStateAttr === 'unknown') {
            state.agentState = initialAgentStateAttr;
        }
        if (root) {
            root.dataset.offline = state.agentState === 'offline' ? 'true' : 'false';
        }
        if (initialAgentOfflineReasonAttr !== '') {
            state.agentOfflineReason = initialAgentOfflineReasonAttr;
        }
        if (initialAgentLastHeartbeatLabelAttr !== '') {
            state.agentLastHeartbeatLabel = initialAgentLastHeartbeatLabelAttr;
        }
        const initialHeartbeatTimestamp = parseHeartbeatTimestamp(initialAgentLastHeartbeatAttr);
        if (initialHeartbeatTimestamp !== null) {
            state.agentLastHeartbeatAt = initialHeartbeatTimestamp;
        }
        if (Number.isFinite(initialAgentHeartbeatThresholdAttr) && initialAgentHeartbeatThresholdAttr > 0) {
            state.agentHeartbeatThresholdMs = initialAgentHeartbeatThresholdAttr * 1000;
        }

        const describeOfflineReason = () => {
            const reason = (state.agentOfflineReason || '').toLowerCase();
            switch (reason) {
                case 'heartbeat':
                    return 'Brak odpowiedzi agenta';
                case 'reported':
                    return 'Agent zatrzymał strumień';
                case 'lockdown':
                    return 'Agent w trybie blokady';
                case 'shutdown':
                case 'power_off':
                    return 'Agent został wyłączony';
                case 'manual':
                    return 'Połączenie rozłączone ręcznie';
                case 'network':
                    return 'Utrata łączności sieciowej';
                case 'sleep':
                    return 'Komputer w trybie uśpienia';
                case 'restarting':
                case 'restart':
                    return 'Agent ponownie uruchamia połączenie';
                default:
                    return 'Oczekiwanie na ponowne połączenie';
            }
        };

        const updateOfflineMeta = () => {
            if (offlineReason) {
                offlineReason.textContent = describeOfflineReason();
            }
            if (offlineHeartbeat) {
                const label =
                    typeof state.agentLastHeartbeatLabel === 'string' && state.agentLastHeartbeatLabel.trim() !== ''
                        ? state.agentLastHeartbeatLabel.trim()
                        : null;
                if (label) {
                    offlineHeartbeat.textContent = label;
                    offlineHeartbeat.classList.remove('is-empty');
                    const timestamp = Number(state.agentLastHeartbeatAt);
                    if (Number.isFinite(timestamp)) {
                        offlineHeartbeat.setAttribute('datetime', new Date(timestamp).toISOString());
                    } else {
                        offlineHeartbeat.removeAttribute('datetime');
                    }
                } else {
                    offlineHeartbeat.textContent = 'Brak danych';
                    offlineHeartbeat.classList.add('is-empty');
                    offlineHeartbeat.removeAttribute('datetime');
                }
            }
        };

        updateOfflineMeta();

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

        const adjustVideoLatency = (videoEl) => {
            if (!videoEl) {
                return;
            }
            if (typeof videoEl._remoteAccesorAdjustLatency === 'function') {
                try {
                    videoEl._remoteAccesorAdjustLatency();
                } catch (error) {
                    // Ignore adjustment errors – playback guard will recover.
                }
            }
        };

        const updateVideoLatencyTarget = (videoEl, latencyMs) => {
            if (!videoEl) {
                return;
            }
            if (Number.isFinite(latencyMs) && latencyMs >= 0) {
                videoEl.dataset.latencyTargetMs = String(latencyMs);
            } else {
                delete videoEl.dataset.latencyTargetMs;
            }
            adjustVideoLatency(videoEl);
        };

        const configureHlsLatency = (hlsInstance, latencyMs) => {
            if (!hlsInstance) {
                return;
            }
            const config = {};
            if (Number.isFinite(latencyMs) && latencyMs >= 1000) {
                const seconds = Math.max(1, latencyMs / 1000);
                config.lowLatencyMode = false;
                config.liveSyncDuration = seconds;
                config.liveMaxLatencyDuration = Math.max(seconds + 2, seconds * 1.5);
                config.maxLiveSyncPlaybackRate = 1;
            } else {
                config.lowLatencyMode = true;
                config.maxLiveSyncPlaybackRate = 1.5;
                config.liveSyncDuration = undefined;
                config.liveMaxLatencyDuration = undefined;
            }
            if (typeof hlsInstance.configure === 'function') {
                hlsInstance.configure(config);
                if (config.liveSyncDuration === undefined && hlsInstance.config) {
                    delete hlsInstance.config.liveSyncDuration;
                }
                if (config.liveMaxLatencyDuration === undefined && hlsInstance.config) {
                    delete hlsInstance.config.liveMaxLatencyDuration;
                }
            } else if (hlsInstance.config && typeof hlsInstance.config === 'object') {
                if (config.lowLatencyMode !== undefined) {
                    hlsInstance.config.lowLatencyMode = config.lowLatencyMode;
                }
                if (config.maxLiveSyncPlaybackRate !== undefined) {
                    hlsInstance.config.maxLiveSyncPlaybackRate = config.maxLiveSyncPlaybackRate;
                }
                if (config.liveSyncDuration === undefined) {
                    delete hlsInstance.config.liveSyncDuration;
                } else if (config.liveSyncDuration !== undefined) {
                    hlsInstance.config.liveSyncDuration = config.liveSyncDuration;
                }
                if (config.liveMaxLatencyDuration === undefined) {
                    delete hlsInstance.config.liveMaxLatencyDuration;
                } else if (config.liveMaxLatencyDuration !== undefined) {
                    hlsInstance.config.liveMaxLatencyDuration = config.liveMaxLatencyDuration;
                }
            }
        };

        const buildHlsConfig = (latencyMs) => {
            const config = { lowLatencyMode: true, backBufferLength: 45, maxLiveSyncPlaybackRate: 1.5 };
            if (Number.isFinite(latencyMs) && latencyMs >= 1000) {
                const seconds = Math.max(1, latencyMs / 1000);
                config.lowLatencyMode = false;
                config.liveSyncDuration = seconds;
                config.liveMaxLatencyDuration = Math.max(seconds + 2, seconds * 1.5);
                config.maxLiveSyncPlaybackRate = 1;
            }
            return config;
        };

        const getLatencyPreferenceMs = (monitorId) => {
            const preference = getPreferenceForMonitor(monitorId);
            if (preference && Number.isFinite(Number(preference.latencyMs))) {
                const latency = Number(preference.latencyMs);
                if (latency >= 0) {
                    return latency;
                }
            }
            if (state.defaultPreferences && Number.isFinite(Number(state.defaultPreferences.latencyMs))) {
                const fallback = Number(state.defaultPreferences.latencyMs);
                if (fallback >= 0) {
                    return fallback;
                }
            }
            return 0;
        };

        let latencyTimer = null;
        let streamRecoveryTimer = null;
        let bufferingOverlayTimer = null;
        let recordingTimer = null;
        let recordingEndAt = null;
        let recordingSession = null;
        let refreshPromise = null;
        let pendingRefresh = false;

        const isAgentOffline = () => {
            if (state.agentState === 'offline') {
                return true;
            }
            const reason = (state.agentOfflineReason || '').toLowerCase();
            return reason === 'heartbeat' || reason === 'no_response';
        };

        const isAgentStateOffline = () => state.agentState === 'offline';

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

        const clearStreamRecovery = () => {
            if (streamRecoveryTimer) {
                window.clearTimeout(streamRecoveryTimer);
                streamRecoveryTimer = null;
            }
        };

        const scheduleStreamRecovery = (delayMs = 2200) => {
            if (streamRecoveryTimer || state.viewMode !== 'single') {
                return;
            }
            streamRecoveryTimer = window.setTimeout(() => {
                streamRecoveryTimer = null;
                selectMonitor(state.selectedId);
            }, Math.max(250, delayMs));
        };

        const destroyPlayer = () => {
            clearStreamRecovery();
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

        const setOverlayState = ({ visible, message, offline, subtitle, offlineTitleText, offlineNoticeMessage }) => {
            if (!overlay) {
                return;
            }
            if (root) {
                root.dataset.offline = offline ? 'true' : 'false';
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
            if (overlayMessage) {
                if (!offline && typeof message === 'string') {
                    overlayMessage.textContent = message;
                } else if (offline) {
                    overlayMessage.textContent = '';
                }
            }
            if (offlineTitle) {
                if (offline) {
                    const titleText =
                        typeof offlineTitleText === 'string' && offlineTitleText.trim() !== ''
                            ? offlineTitleText
                            : 'Agent jest Offline';
                    offlineTitle.textContent = titleText;
                } else if (typeof offlineTitleText === 'string' && offlineTitleText.trim() !== '') {
                    offlineTitle.textContent = offlineTitleText;
                }
            }
            if (offlineSubtitle) {
                if (offline && typeof subtitle === 'string') {
                    offlineSubtitle.textContent = subtitle;
                } else if (!offline) {
                    offlineSubtitle.textContent = '';
                }
            }
            if (offline) {
                updateOfflineMeta();
            }
            if (offlineNotice) {
                offlineNotice.hidden = !offline;
                offlineNotice.setAttribute('aria-hidden', offline ? 'false' : 'true');
                if (offline && offlineNoticeTextEl) {
                    const noticeText =
                        typeof offlineNoticeMessage === 'string' && offlineNoticeMessage.trim() !== ''
                            ? offlineNoticeMessage
                            : offlineTitle && typeof offlineTitle.textContent === 'string'
                            ? offlineTitle.textContent
                            : 'Strumień niedostępny.';
                    offlineNoticeTextEl.textContent = noticeText;
                } else if (!offline && offlineNoticeTextEl) {
                    offlineNoticeTextEl.textContent = '';
                }
            }
        };

        const clearBufferingOverlayTimer = () => {
            if (bufferingOverlayTimer) {
                window.clearTimeout(bufferingOverlayTimer);
                bufferingOverlayTimer = null;
            }
        };

        const hideOverlay = () => {
            clearBufferingOverlayTimer();
            setOverlayState({ visible: false });
        };

        const showBufferingOverlay = (message, forceImmediate = false) => {
            const normalizedMessage =
                typeof message === 'string' && message.trim() !== ''
                    ? message
                    : 'Buforowanie strumienia…';
            const displayOverlay = () => {
                bufferingOverlayTimer = null;
                setOverlayState({ visible: true, message: normalizedMessage, offline: false });
            };

            clearBufferingOverlayTimer();
            if (forceImmediate) {
                displayOverlay();
                return;
            }
            const latencyMs = getLatencyPreferenceMs(state.selectedId);
            const delayMs = Math.max(1200, Math.min(4000, latencyMs + 1400));
            bufferingOverlayTimer = window.setTimeout(displayOverlay, delayMs);
        };

        const showWaitingOverlay = (message) => {
            if (isAgentOffline()) {
                showOfflineOverlay();
                return;
            }
            const normalizedMessage =
                typeof message === 'string' && message.trim() !== '' ? message.trim() : 'Buforowanie strumienia…';
            showBufferingOverlay(normalizedMessage);
        };

        const showOfflineOverlay = () => {
            if (!isAgentOffline()) {
                showBufferingOverlay('Buforowanie strumienia…', true);
                return;
            }
            const noticeMessage =
                'AGENT JEST OFFLINE – strumień zostanie wznowiony, gdy agent ponownie będzie online.';
            setOverlayState({
                visible: true,
                offline: true,
                subtitle: '',
                offlineTitleText: 'Agent jest Offline',
                offlineNoticeMessage: noticeMessage,
            });
        };

        const stopRecordingTimer = () => {
            if (recordingTimer) {
                window.clearInterval(recordingTimer);
                recordingTimer = null;
            }
        };

        const updateRecordingUi = (message = null) => {
            const now = Date.now();
            const active = recordingEndAt !== null && recordingEndAt > now;
            if (recordButton) {
                const shouldDisable = active || isAgentOffline();
                recordButton.disabled = shouldDisable;
                recordButton.classList.toggle('is-disabled', shouldDisable);
            }
            if (!recordStatus) {
                return;
            }
            if (typeof message === 'string' && message.trim() !== '') {
                recordStatus.textContent = message.trim();
                recordStatus.hidden = false;
                return;
            }
            if (active) {
                const remainingMs = recordingEndAt - now;
                const remainingMinutes = Math.max(1, Math.ceil(remainingMs / 60000));
                recordStatus.textContent = `Nagrywanie… pozostało ok. ${remainingMinutes} min`;
                recordStatus.hidden = false;
            } else if (recordingSession) {
                recordStatus.textContent = 'Nagranie zakończone. Znajdziesz je w historii ekranu.';
                recordStatus.hidden = false;
            } else {
                recordStatus.textContent = '';
                recordStatus.hidden = true;
            }
        };

        const refreshRecordingCountdown = (message = null) => {
            const now = Date.now();
            if (recordingEndAt !== null && recordingEndAt <= now) {
                recordingEndAt = null;
                stopRecordingTimer();
                updateRecordingUi('Nagranie zakończone. Zapis w toku…');
                return;
            }
            updateRecordingUi(message);
        };

        const startRecording = async () => {
            if (!recordButton) {
                return;
            }
            recordButton.disabled = true;
            updateRecordingUi('Uruchamianie nagrywania…');
            try {
                const response = await fetch(mediaStreamEndpoint.toString(), {
                    method: 'POST',
                    credentials: 'include',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                    },
                    body: JSON.stringify({
                        action: 'start_recording',
                        application_id: applicationId,
                        monitor: state.selectedId,
                    }),
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (!payload || payload.success !== true) {
                    throw new Error(payload && payload.message ? payload.message : 'Nie udało się rozpocząć nagrywania.');
                }
                recordingSession = payload.session || null;
                const durationMs = Number(payload.duration_ms);
                const effectiveDuration = Number.isFinite(durationMs) && durationMs > 0 ? durationMs : recordingLimitMs;
                recordingEndAt = Date.now() + effectiveDuration;
                stopRecordingTimer();
                recordingTimer = window.setInterval(() => refreshRecordingCountdown(), 1000);
                refreshRecordingCountdown(payload.message || 'Nagrywanie włączone.');
            } catch (error) {
                recordingEndAt = null;
                recordingSession = null;
                stopRecordingTimer();
                updateRecordingUi('Nie udało się rozpocząć nagrywania. Spróbuj ponownie.');
            }
        };

        const updateEmptyState = () => {
            if (!emptyEl) {
                return;
            }
            const agentOffline = isAgentStateOffline();
            emptyEl.hidden = agentOffline || state.monitors.length > 0;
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
            const agentStatusOffline = isAgentStateOffline();
            const hasOnline = hasOnlineMonitor() && !agentStatusOffline;

            updateRecordingUi();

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
                const hideControls =
                    !hasAnyMonitors || !hasOnline || state.viewMode === 'combined' || agentStatusOffline;
                controls.hidden = hideControls;
                controls.setAttribute('aria-hidden', hideControls ? 'true' : 'false');
            }

            const disableNavigation =
                state.monitors.length <= 1 || !hasOnline || state.viewMode === 'combined' || agentStatusOffline;
            if (prevButton) {
                prevButton.disabled = disableNavigation;
                prevButton.hidden = state.viewMode === 'combined' || !hasOnline || agentStatusOffline;
            }
            if (nextButton) {
                nextButton.disabled = disableNavigation;
                nextButton.hidden = state.viewMode === 'combined' || !hasOnline || agentStatusOffline;
            }
        };

        const setVideoSource = (source) => {
            if (!video) {
                return;
            }
            clearStreamRecovery();
            const latencyMs = getLatencyPreferenceMs(state.selectedId);
            updateVideoLatencyTarget(video, latencyMs);
            if (!source) {
                destroyPlayer();
                return;
            }
            const absolute = new URL(source, window.location.origin).toString();
            if (state.currentSource === absolute) {
                configureHlsLatency(state.hls, latencyMs);
                adjustVideoLatency(video);
                return;
            }
            destroyPlayer();
            if (window.Hls && window.Hls.isSupported()) {
                const hlsConfig = buildHlsConfig(latencyMs);
                const hls = new Hls(hlsConfig);
                hls.loadSource(absolute);
                hls.attachMedia(video);
                attachHlsListeners(hls, () => {
                    console.warn('[RemoteAccesor] Krytyczny błąd HLS – ponowne przeładowanie źródła.');
                    window.setTimeout(() => selectMonitor(state.selectedId), 250);
                });
                configureHlsLatency(hls, latencyMs);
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
            adjustVideoLatency(video);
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
                updateVideoLatencyTarget(player.video, getLatencyPreferenceMs(player.id));
                configureHlsLatency(player.hls, getLatencyPreferenceMs(player.id));
                adjustVideoLatency(player.video);
                return;
            }
            destroyMultiPlayer(player);
            const { video: videoEl } = player;
            if (!videoEl) {
                return;
            }
            const latencyMs = getLatencyPreferenceMs(player.id);
            updateVideoLatencyTarget(videoEl, latencyMs);
            if (window.Hls && window.Hls.isSupported()) {
                const hlsConfig = buildHlsConfig(latencyMs);
                const hls = new Hls(hlsConfig);
                hls.loadSource(absolute);
                hls.attachMedia(videoEl);
                attachHlsListeners(hls, () => {
                    console.warn('[RemoteAccesor] Krytyczny błąd HLS w trybie mozaiki – odświeżanie kafelka.');
                    window.setTimeout(() => setMultiPlayerSource(player, source), 250);
                });
                configureHlsLatency(hls, latencyMs);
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
            adjustVideoLatency(videoEl);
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
                const preferredLatency = getLatencyPreferenceMs(monitor.id);
                const latencyComponents = combineLatencies(
                    computePlaybackLatency(player.video, player.hls),
                    computeTransmissionLatencyMs(monitor),
                    getAgentLatencyMs(monitor)
                );
                const latencyLabel = formatLatencyComponents(latencyComponents);
                if (latencyLabel) {
                    metaParts.push(`Opóźnienie: ${latencyLabel}`);
                }
                if (Number.isFinite(preferredLatency)) {
                    metaParts.push(describeLatencySetting(preferredLatency));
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
                        : 'Strumień chwilowo niedostępny – trwa próba ponownego połączenia.';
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

        const applyLatencyPreferenceToCurrentMonitor = () => {
            if (state.viewMode === 'combined') {
                renderMultiView();
                return;
            }
            const latencyMs = getLatencyPreferenceMs(state.selectedId);
            updateVideoLatencyTarget(video, latencyMs);
            if (state.hls) {
                configureHlsLatency(state.hls, latencyMs);
            }
            adjustVideoLatency(video);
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
                if (Number.isFinite(Number(preference.latencyMs))) {
                    preferenceParts.push(describeLatencySetting(Number(preference.latencyMs)));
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
            const latencyOptions = Array.isArray(state.allowedLatencies) && state.allowedLatencies.length
                ? state.allowedLatencies
                : [{ latencyMs: 0, label: 'Najmniejsze opóźnienie' }];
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
            if (latencySelect) {
                const currentLatency = preference && Number.isFinite(Number(preference.latencyMs))
                    ? Number(preference.latencyMs)
                    : 0;
                latencySelect.innerHTML = '';
                latencyOptions.forEach((entry) => {
                    const latencyValue = Number(
                        entry && typeof entry.latencyMs !== 'undefined'
                            ? entry.latencyMs
                            : entry && typeof entry.value !== 'undefined'
                            ? entry.value
                            : entry
                    );
                    if (!Number.isFinite(latencyValue) || latencyValue < 0) {
                        return;
                    }
                    const option = document.createElement('option');
                    option.value = String(latencyValue);
                    option.textContent = formatLatencyOptionLabel(latencyValue, entry && entry.label);
                    latencySelect.appendChild(option);
                });
                const hasMatch = latencyOptions.some((entry) => {
                    const value = Number(
                        entry && typeof entry.latencyMs !== 'undefined'
                            ? entry.latencyMs
                            : entry && typeof entry.value !== 'undefined'
                            ? entry.value
                            : entry
                    );
                    return Number.isFinite(value) && value === Number(currentLatency);
                });
                if (hasMatch) {
                    latencySelect.value = String(currentLatency);
                } else if (latencySelect.options.length > 0) {
                    latencySelect.value = latencySelect.options[0].value;
                }
            }
            updateQualityLabel();
        };

        const requestPreferenceUpdate = async (resolutionValue, fpsValue, latencyValue) => {
            if (!isPage || !applicationId || !resolutionValue || !fpsValue) {
                return;
            }
            const targetMonitorId = state.selectedId !== null && state.selectedId !== undefined
                ? Number(state.selectedId)
                : state.monitors.length
                ? Number(state.monitors[0].id)
                : 0;
            const parsedLatency = Number.parseInt(latencyValue ?? '', 10);
            const latencyMs = Number.isFinite(parsedLatency) && parsedLatency >= 0
                ? parsedLatency
                : getLatencyPreferenceMs(targetMonitorId);
            try {
                if (resolutionSelect) {
                    resolutionSelect.disabled = true;
                }
                if (fpsSelect) {
                    fpsSelect.disabled = true;
                }
                if (latencySelect) {
                    latencySelect.disabled = true;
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
                        latency_ms: latencyMs,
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
                        latency: latencyMs,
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
                        latency_ms: latencyMs,
                    });
                    populateQualityOptions();
                    applyLatencyPreferenceToCurrentMonitor();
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
                if (latencySelect) {
                    latencySelect.disabled = false;
                }
            }
        };

        if (resolutionSelect && fpsSelect && isPage) {
            resolutionSelect.addEventListener('change', () => {
                const resolutionValue = resolutionSelect.value;
                const fpsValue = fpsSelect ? fpsSelect.value : '';
                const latencyValue = latencySelect ? latencySelect.value : '';
                if (resolutionValue && fpsValue) {
                    requestPreferenceUpdate(resolutionValue, fpsValue, latencyValue);
                }
            });
            fpsSelect.addEventListener('change', () => {
                const preference = getPreferenceForMonitor(state.selectedId);
                const resolutionValue = resolutionSelect ? resolutionSelect.value : preference.resolution;
                const fpsValue = fpsSelect.value;
                const latencyValue = latencySelect ? latencySelect.value : '';
                if (resolutionValue && fpsValue) {
                    requestPreferenceUpdate(resolutionValue, fpsValue, latencyValue);
                }
            });
            if (latencySelect) {
                latencySelect.addEventListener('change', () => {
                    const preference = getPreferenceForMonitor(state.selectedId);
                    const resolutionValue = resolutionSelect ? resolutionSelect.value : preference.resolution;
                    const fpsValue = fpsSelect ? fpsSelect.value : preference.fps;
                    const latencyValue = latencySelect.value;
                    if (resolutionValue && fpsValue) {
                        requestPreferenceUpdate(resolutionValue, fpsValue, latencyValue);
                    }
                });
            }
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
                    showWaitingOverlay();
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
                showWaitingOverlay();
            } else {
                destroyPlayer();
                showWaitingOverlay(`Brak aktywnego strumienia dla „${monitor.label}”.`);
            }
            applyLatencyPreferenceToCurrentMonitor();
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
            if (refreshPromise) {
                pendingRefresh = true;
                return refreshPromise;
            }

            refreshPromise = (async () => {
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
                    const heartbeatTimestamp = parseHeartbeatTimestamp(payload.agent_last_heartbeat || '');
                    state.agentLastHeartbeatAt = heartbeatTimestamp;
                    const heartbeatThresholdSeconds = Number(payload.agent_heartbeat_threshold_seconds);
                    if (Number.isFinite(heartbeatThresholdSeconds) && heartbeatThresholdSeconds > 0) {
                        state.agentHeartbeatThresholdMs = heartbeatThresholdSeconds * 1000;
                    }
                    updateOfflineMeta();
                    state.allowedResolutions = Array.isArray(payload.allowed_resolutions) ? payload.allowed_resolutions : [];
                    state.allowedFps = Array.isArray(payload.allowed_fps)
                        ? payload.allowed_fps.map((value) => Number(value)).filter((value) => Number.isFinite(value))
                        : [];
                    state.allowedLatencies = Array.isArray(payload.allowed_latencies)
                        ? payload.allowed_latencies
                              .map((entry) => {
                                  const latencyValue = Number(
                                      entry && typeof entry.latency_ms !== 'undefined'
                                          ? entry.latency_ms
                                          : entry && typeof entry.value !== 'undefined'
                                          ? entry.value
                                          : entry
                                  );
                                  if (!Number.isFinite(latencyValue) || latencyValue < 0) {
                                      return null;
                                  }
                                  return {
                                      latencyMs: latencyValue,
                                      label:
                                          entry && typeof entry.label === 'string' && entry.label.trim() !== ''
                                              ? entry.label
                                              : undefined,
                                  };
                              })
                              .filter((entry) => entry !== null)
                              .sort((a, b) => (a.latencyMs ?? 0) - (b.latencyMs ?? 0))
                        : [];
                    if (!state.allowedLatencies.length) {
                        state.allowedLatencies = [{ latencyMs: 0, label: 'Najmniejsze opóźnienie' }];
                    }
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
                            showWaitingOverlay();
                        }
                        updateControls(null);
                        updateLatencyIndicator();
                        return;
                    }

                    if (
                        state.selectedId === null || !state.monitors.some((monitor) => Number(monitor.id) === state.selectedId)
                    ) {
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
                } finally {
                    refreshPromise = null;
                    if (pendingRefresh) {
                        pendingRefresh = false;
                        refreshMonitors();
                    }
                }
            })();

            return refreshPromise;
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
                clearStreamRecovery();
                if (!isAgentOffline()) {
                    hideOverlay();
                }
            };
            const showBuffering = (label) => {
                if (isAgentOffline()) {
                    showOfflineOverlay();
                } else {
                    showWaitingOverlay(label);
                }
                scheduleStreamRecovery();
            };
            video.addEventListener('playing', hideIfOnline);
            video.addEventListener('loadeddata', hideIfOnline);
            video.addEventListener('loadedmetadata', hideIfOnline);
            video.addEventListener('waiting', () => showBuffering());
            video.addEventListener('stalled', () => showBuffering());
            video.addEventListener('emptied', () => showBuffering());
            video.addEventListener('error', () => showBuffering('Ponowne łączenie ze strumieniem…'));
        }

        if (recordButton) {
            recordButton.addEventListener('click', () => startRecording());
        }

        updateRecordingUi();

        updateControls(null);
        root.dataset.playerView = state.viewMode;
        if (isAgentOffline()) {
            showOfflineOverlay();
        } else {
            showWaitingOverlay();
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

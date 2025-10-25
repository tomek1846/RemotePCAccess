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
        const overlay = root.querySelector('[data-screen-overlay]');
        const overlayMessage = overlay ? overlay.querySelector('[data-screen-message]') : null;
        const overlayStatus = overlay ? overlay.querySelector('[data-screen-status]') : null;
        const offlineBanner = overlay ? overlay.querySelector('[data-screen-offline-banner]') : null;
        const offlineTitle = overlay ? overlay.querySelector('[data-screen-offline-title]') : null;
        const offlineSubtitle = overlay ? overlay.querySelector('[data-screen-offline-subtitle]') : null;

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
        const viewToggle = root.querySelector('[data-view-toggle]');
        const viewButtons = viewToggle ? Array.from(viewToggle.querySelectorAll('[data-view-mode]')) : [];
        const settingsPanel = root.querySelector('[data-screen-settings]');
        const resolutionSelect = settingsPanel ? settingsPanel.querySelector('[data-screen-resolution]') : null;
        const fpsSelect = settingsPanel ? settingsPanel.querySelector('[data-screen-fps]') : null;
        const qualityLabel = settingsPanel ? settingsPanel.querySelector('[data-screen-quality-label]') : null;
        const latencyIndicator = settingsPanel ? settingsPanel.querySelector('[data-screen-latency-indicator]') : null;

        const isPage = (script.dataset.viewMode || '') === 'page';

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
            preferences: {
                resolution: null,
                width: null,
                height: null,
                fps: null,
                bitrate: null,
            },
        };

        let latencyTimer = null;

        const isAgentOffline = () => state.agentState === 'offline';

        const hasOnlineMonitor = () => state.monitors.some((entry) => entry.status === 'online');

        const computeLatencyMs = (monitor) => {
            if (!monitor || typeof monitor.lastSeen !== 'number' || monitor.lastSeen <= 0) {
                return null;
            }
            const diff = Date.now() - monitor.lastSeen * 1000;
            if (!Number.isFinite(diff) || diff < 0) {
                return null;
            }
            return diff;
        };

        const updateLatencyIndicator = () => {
            if (!latencyIndicator) {
                return;
            }
            let latencyMs = null;
            if (state.viewMode === 'combined') {
                state.monitors.forEach((monitor) => {
                    if (monitor.status !== 'online') {
                        return;
                    }
                    const value = computeLatencyMs(monitor);
                    if (value === null) {
                        return;
                    }
                    latencyMs = latencyMs === null ? value : Math.max(latencyMs, value);
                });
            } else {
                const monitor = state.monitors.find((entry) => Number(entry.id) === state.selectedId);
                latencyMs = computeLatencyMs(monitor || null);
            }
            const formatted = latencyMs === null ? null : formatLatency(latencyMs);
            if (formatted) {
                latencyIndicator.textContent = `Opóźnienie strumienia: ${formatted}`;
            } else {
                latencyIndicator.textContent = 'Opóźnienie strumienia: --';
            }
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
                state.hls.destroy();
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
                player.hls.destroy();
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

        const showWaitingOverlay = (message) =>
            setOverlayState({ visible: true, message: message || 'Oczekiwanie na dane o monitorach…', offline: false });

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
                const latencyMs = computeLatencyMs(monitor);
                const latencyLabel = latencyMs !== null ? formatLatency(latencyMs) : null;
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
            const parts = [];
            if (state.preferences.resolution) {
                parts.push(state.preferences.resolution);
            } else if (state.preferences.width && state.preferences.height) {
                parts.push(`${state.preferences.width}x${state.preferences.height}`);
            }
            if (state.preferences.fps) {
                parts.push(`${state.preferences.fps} FPS`);
            }
            if (state.preferences.bitrate) {
                parts.push(`Bitrate: ${state.preferences.bitrate}`);
            }
            qualityLabel.textContent = parts.length ? parts.join(' • ') : 'Brak danych jakości';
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
            if (resolutionSelect) {
                const currentValue = state.preferences.resolution || '';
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
                const currentFps = state.preferences.fps || 0;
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
                    }),
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (payload && payload.success && payload.configuration) {
                    const configuration = payload.configuration || {};
                    state.preferences = {
                        resolution: resolutionValue,
                        width: Number.isFinite(Number(configuration.width)) ? Number(configuration.width) : state.preferences.width,
                        height: Number.isFinite(Number(configuration.height)) ? Number(configuration.height) : state.preferences.height,
                        fps: Number.isFinite(Number(configuration.fps)) ? Number(configuration.fps) : Number(fpsValue),
                        bitrate: configuration.bitrate || state.preferences.bitrate,
                    };
                    updateQualityLabel();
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
                const resolutionValue = resolutionSelect ? resolutionSelect.value : state.preferences.resolution;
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
                const prefs = payload.stream_preferences || {};
                state.preferences = {
                    resolution: prefs && typeof prefs.resolution === 'string' && prefs.resolution !== '' ? prefs.resolution : null,
                    width: Number.isFinite(Number(prefs.width)) ? Number(prefs.width) : null,
                    height: Number.isFinite(Number(prefs.height)) ? Number(prefs.height) : null,
                    fps: Number.isFinite(Number(prefs.fps)) ? Number(prefs.fps) : null,
                    bitrate: prefs && typeof prefs.bitrate === 'string' && prefs.bitrate !== '' ? prefs.bitrate : null,
                };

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
        };

        if (viewButtons.length && isPage) {
            viewButtons.forEach((button) => {
                button.addEventListener('click', () => {
                    const mode = button.dataset.viewMode || 'single';
                    switchView(mode);
                });
            });
        }

        updateControls(null);
        root.dataset.playerView = state.viewMode;
        showWaitingOverlay('Oczekiwanie na dane o monitorach…');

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

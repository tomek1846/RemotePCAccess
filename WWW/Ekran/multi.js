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

        const numericDisplay = Number.isFinite(Number(displayNumber)) ? Math.round(Number(displayNumber)) : index;
        const providedLabel = monitor && monitor.label ? String(monitor.label).trim() : '';
        const label = providedLabel !== '' ? providedLabel : `Ekran ${numericDisplay}`;
        const status = monitor && monitor.status ? String(monitor.status).toLowerCase() : 'offline';
        const playlist = monitor && monitor.playlist ? String(monitor.playlist).trim() : '';
        const fps = Number.isFinite(Number(monitor && monitor.fps)) ? Number(monitor.fps) : null;
        const width = Number.isFinite(Number(monitor && monitor.width)) ? Number(monitor.width) : null;
        const height = Number.isFinite(Number(monitor && monitor.height)) ? Number(monitor.height) : null;
        const lastSeen = Number.isFinite(Number(monitor && monitor.last_seen)) ? Number(monitor.last_seen) : null;
        const resolution =
            monitor && monitor.resolution
                ? String(monitor.resolution).trim()
                : width && height
                ? `${width}x${height}`
                : null;

        return {
            id,
            label,
            status: status === 'online' ? 'online' : 'offline',
            playlist,
            fps,
            width,
            height,
            resolution,
            lastSeen,
        };
    };

    const setupBoard = (article) => {
        const monitorsUrl = article.dataset.monitorsUrl || '';
        const streamAvailable = article.dataset.streamAvailable === 'true';
        const container = article.querySelector('[data-mosaic]');
        const emptyEl = article.querySelector('[data-board-empty]');
        const badge = article.querySelector('.multi-board__actions .badge');
        const refreshInterval = 5000;

        if (!container) {
            return;
        }

        if (!streamAvailable) {
            if (emptyEl) {
                emptyEl.textContent = 'Strefa multimediów jest zablokowana dla tego komputera.';
                emptyEl.hidden = false;
            }
            return;
        }

        const state = {
            monitors: [],
            players: new Map(),
            agentState: 'unknown',
            agentOfflineReason: null,
            agentLastHeartbeatLabel: null,
            agentLastHeartbeatAt: null,
            agentHeartbeatThresholdMs: null,
        };

        const heartbeatThresholdMs = () => {
            const value = Number(state.agentHeartbeatThresholdMs);
            if (Number.isFinite(value) && value > 0) {
                return value;
            }
            return 60000;
        };

        const hasRecentHeartbeat = () => {
            const timestamp = Number(state.agentLastHeartbeatAt);
            if (!Number.isFinite(timestamp)) {
                return false;
            }
            const diff = Date.now() - timestamp;
            if (!Number.isFinite(diff) || diff < 0) {
                return false;
            }
            return diff <= heartbeatThresholdMs();
        };

        const isAgentStateOffline = () => state.agentState === 'offline';

        const isAgentOffline = () => {
            if (!isAgentStateOffline()) {
                return false;
            }
            if (hasRecentHeartbeat()) {
                return false;
            }
            return true;
        };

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

        const ensurePlayer = (monitor) => {
            const id = String(monitor.id);
            if (state.players.has(id)) {
                return state.players.get(id);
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

            const video = document.createElement('video');
            video.className = 'screen-mosaic__video';
            video.autoplay = true;
            video.muted = true;
            video.playsInline = true;
            video.controls = false;

            const overlay = document.createElement('div');
            overlay.className = 'screen-mosaic__overlay';
            const overlayMessage = document.createElement('div');
            overlayMessage.className = 'screen-mosaic__message';
            overlay.appendChild(overlayMessage);

            stage.appendChild(video);
            stage.appendChild(overlay);

            tile.appendChild(header);
            tile.appendChild(stage);
            container.appendChild(tile);

            const player = {
                id,
                tile,
                video,
                labelEl,
                metaEl,
                overlay,
                overlayMessage,
                hls: null,
                currentSource: null,
            };
            state.players.set(id, player);
            return player;
        };

        const destroyPlayer = (player) => {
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

        const setPlayerSource = (player, source) => {
            if (!player) {
                return;
            }
            if (!source) {
                destroyPlayer(player);
                return;
            }
            const absolute = new URL(source, window.location.origin).toString();
            if (player.currentSource === absolute) {
                return;
            }
            destroyPlayer(player);
            const { video } = player;
            if (!video) {
                return;
            }
            if (window.Hls && window.Hls.isSupported()) {
                const hls = new Hls({
                    lowLatencyMode: true,
                    backBufferLength: 45,
                    liveSyncDurationCount: 1,
                    maxLiveSyncPlaybackRate: 1.5,
                });
                hls.loadSource(absolute);
                hls.attachMedia(video);
                player.hls = hls;
            } else if (video.canPlayType('application/vnd.apple.mpegURL')) {
                video.src = absolute;
            } else {
                video.src = absolute;
            }
            player.currentSource = absolute;
            video.autoplay = true;
            video.muted = true;
            video.play().catch(() => {});
        };

        const updateEmptyState = () => {
            if (!emptyEl) {
                return;
            }
            emptyEl.hidden = state.monitors.length > 0;
            if (!emptyEl.hidden) {
                const agentReportedOffline = isAgentStateOffline();
                if (isAgentOffline()) {
                    let subtitle = 'Agent zgłosił rozłączenie. Czekamy na wznowienie strumienia.';
                    if (state.agentLastHeartbeatLabel) {
                        subtitle += ` Ostatni heartbeat: ${state.agentLastHeartbeatLabel}.`;
                    }
                    emptyEl.textContent = subtitle;
                } else if (agentReportedOffline) {
                    let subtitle = 'Agent działa, ale strumień wideo jest chwilowo niedostępny. Trwa ponowna próba połączenia.';
                    if (state.agentLastHeartbeatLabel) {
                        subtitle += ` Ostatni heartbeat: ${state.agentLastHeartbeatLabel}.`;
                    }
                    emptyEl.textContent = subtitle;
                } else {
                    emptyEl.textContent = 'Brak danych o monitorach.';
                }
            }
        };

        const renderMonitors = () => {
            const seen = new Set();
            state.monitors.forEach((monitor) => {
                const player = ensurePlayer(monitor);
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
                    setPlayerSource(player, monitor.playlist);
                    player.overlay.classList.remove('is-visible');
                } else {
                    setPlayerSource(player, null);
                    player.overlay.classList.add('is-visible');
                    if (isAgentOffline()) {
                        let offlineMessage = 'Agent zgłosił rozłączenie. Czekamy na wznowienie strumienia.';
                        if (state.agentLastHeartbeatLabel) {
                            offlineMessage += ` Ostatni heartbeat: ${state.agentLastHeartbeatLabel}.`;
                        }
                        player.overlayMessage.textContent = offlineMessage;
                    } else if (isAgentStateOffline()) {
                        let disruptedMessage =
                            'Agent działa, ale strumień wideo jest chwilowo niedostępny. Trwa ponowna próba połączenia.';
                        if (state.agentLastHeartbeatLabel) {
                            disruptedMessage += ` Ostatni heartbeat: ${state.agentLastHeartbeatLabel}.`;
                        }
                        player.overlayMessage.textContent = disruptedMessage;
                    } else {
                        player.overlayMessage.textContent = `Brak aktywnego strumienia dla „${monitor.label}”.`;
                    }
                }
            });

            state.players.forEach((player, id) => {
                if (seen.has(id)) {
                    return;
                }
                destroyPlayer(player);
                if (player.tile && player.tile.parentNode) {
                    player.tile.parentNode.removeChild(player.tile);
                }
                state.players.delete(id);
            });
        };

        const refreshMonitors = async () => {
            if (!monitorsUrl) {
                return;
            }
            try {
                const response = await fetch(monitorsUrl, {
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
                normalized.sort((a, b) => a.label.localeCompare(b.label, 'pl'));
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

                if (badge) {
                    const offline = isAgentOffline();
                    const reportedOffline = isAgentStateOffline();
                    badge.classList.toggle('badge--warning', offline || reportedOffline);
                    badge.classList.toggle('badge--success', !offline && !reportedOffline);
                    badge.textContent = offline
                        ? 'Agent offline'
                        : reportedOffline
                        ? 'Strumień zakłócony'
                        : 'Strumień aktywny';
                }

                renderMonitors();
                updateEmptyState();
            } catch (error) {
                console.warn('[RemoteAccessor] Nie udało się pobrać listy monitorów dla', monitorsUrl, error);
                if (emptyEl) {
                    emptyEl.textContent = 'Nie udało się pobrać danych monitora.';
                    emptyEl.hidden = false;
                }
            }
        };

        refreshMonitors();
        window.setInterval(refreshMonitors, refreshInterval);
    };

    ready(() => {
        const boards = Array.from(document.querySelectorAll('.multi-board'));
        boards.forEach(setupBoard);
    });
})();

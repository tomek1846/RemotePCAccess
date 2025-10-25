(function () {
    const ready = (callback) => {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', callback, { once: true });
        } else {
            callback();
        }
    };

    const formatResolution = (resolution) => {
        if (!resolution || typeof resolution !== 'string') {
            return 'Rozdzielczość: —';
        }
        return `Rozdzielczość: ${resolution}`;
    };

    const formatFps = (fps) => {
        const value = Number(fps);
        if (!Number.isFinite(value) || value <= 0) {
            return 'FPS strumienia: —';
        }
        return `FPS strumienia: ${value}`;
    };

    const formatLastSeen = (timestamp) => {
        const numeric = Number(timestamp);
        if (!Number.isFinite(numeric) || numeric <= 0) {
            return 'Ostatnia aktualizacja: —';
        }
        const millis = numeric > 9_999_999_999 ? numeric : numeric * 1000;
        const date = new Date(millis);
        return `Ostatnia aktualizacja: ${date.toLocaleString()}`;
    };

    ready(() => {
        const script = document.currentScript || document.querySelector('script[data-monitors-url]');
        if (!script) {
            return;
        }

        const grid = document.querySelector('[data-monitor-grid]');
        const template = document.getElementById('monitor-card');
        const emptyState = grid ? grid.querySelector('[data-empty-state]') : null;
        const fpsControl = document.querySelector('[data-fps-control]');
        const fpsLabel = document.querySelector('[data-fps-label]');

        if (!grid || !template || !fpsControl || !fpsLabel) {
            return;
        }

        const monitorsUrl = script.dataset.monitorsUrl || '';
        const fpsMin = Number.parseInt(script.dataset.fpsMin || '15', 10) || 15;
        const fpsMax = Number.parseInt(script.dataset.fpsMax || '60', 10) || 60;
        const fpsDefault = Number.parseInt(script.dataset.fpsDefault || '30', 10) || 30;
        const fpsRange = { min: Math.max(1, fpsMin), max: Math.max(fpsMin, fpsMax), defaultValue: Math.max(fpsMin, Math.min(fpsMax, fpsDefault)) };

        fpsControl.min = String(fpsRange.min);
        fpsControl.max = String(fpsRange.max);
        fpsControl.value = String(fpsRange.defaultValue);
        fpsControl.step = '5';

        const monitors = new Map();

        const updateFpsLabel = (value) => {
            fpsLabel.textContent = `${value} FPS`;
        };

        const updatePlaybackRate = (value) => {
            const desired = Number(value);
            if (!Number.isFinite(desired) || desired <= 0) {
                return;
            }
            monitors.forEach((entry) => {
                entry.video.playbackRate = desired / fpsRange.defaultValue;
            });
        };

        fpsControl.addEventListener('input', (event) => {
            const value = Number(event.target.value);
            updateFpsLabel(value);
        });
        fpsControl.addEventListener('change', (event) => {
            const value = Number(event.target.value);
            updatePlaybackRate(value);
        });
        updateFpsLabel(fpsControl.value);
        updatePlaybackRate(fpsControl.value);

        const destroyPlayer = (entry) => {
            if (entry.hls) {
                entry.hls.destroy();
                entry.hls = null;
            }
            entry.video.pause();
            entry.video.removeAttribute('src');
            entry.video.load();
            entry.currentSource = null;
        };

        const attachStream = (entry, source) => {
            const absolute = new URL(source, window.location.origin).toString();
            if (entry.currentSource === absolute) {
                return;
            }
            destroyPlayer(entry);
            if (window.Hls && window.Hls.isSupported()) {
                const hls = new Hls({
                    lowLatencyMode: true,
                    backBufferLength: 30,
                });
                hls.loadSource(absolute);
                hls.attachMedia(entry.video);
                entry.hls = hls;
            } else {
                entry.video.src = absolute;
            }
            entry.video.playbackRate = Number(fpsControl.value) / fpsRange.defaultValue;
            entry.video.muted = true;
            entry.video.autoplay = true;
            entry.currentSource = absolute;
            entry.video.play().catch(() => {});
        };

        const toggleOverlay = (entry, visible, message) => {
            entry.overlay.dataset.visible = visible ? 'true' : 'false';
            entry.overlay.textContent = message || '';
        };

        const upsertMonitor = (data) => {
            const id = Number(data.id);
            if (!Number.isFinite(id)) {
                return;
            }
            let entry = monitors.get(id);
            if (!entry) {
                const fragment = template.content.cloneNode(true);
                const element = fragment.querySelector('[data-monitor]');
                const video = fragment.querySelector('video');
                const overlay = fragment.querySelector('[data-overlay]');
                const statusEl = fragment.querySelector('[data-monitor-status]');
                const resolutionEl = fragment.querySelector('[data-resolution]');
                const fpsEl = fragment.querySelector('[data-fps]');
                const lastSeenEl = fragment.querySelector('[data-last-seen]');
                const indexEl = fragment.querySelector('[data-monitor-index]');
                indexEl.textContent = id.toString();
                video.controls = true;
                video.playsInline = true;
                video.autoplay = true;
                video.muted = true;
                video.preload = 'auto';
                grid.appendChild(fragment);
                entry = {
                    id,
                    element,
                    video,
                    overlay,
                    statusEl,
                    resolutionEl,
                    fpsEl,
                    lastSeenEl,
                    currentSource: null,
                    hls: null,
                };
                monitors.set(id, entry);
            }

            const status = String(data.status || '').toLowerCase() === 'online' ? 'online' : 'offline';
            entry.statusEl.textContent = status;
            entry.statusEl.dataset.state = status;
            entry.resolutionEl.textContent = formatResolution(data.resolution || '');
            entry.fpsEl.textContent = formatFps(data.fps);
            entry.lastSeenEl.textContent = formatLastSeen(data.last_seen);

            const playlist = data.playlist ? String(data.playlist) : '';
            if (playlist) {
                attachStream(entry, playlist);
                const overlayMessage = status === 'online' ? '' : `Brak obrazu z monitora ${id}`;
                toggleOverlay(entry, status !== 'online', overlayMessage);
            } else {
                toggleOverlay(entry, true, `Brak obrazu z monitora ${id}`);
                destroyPlayer(entry);
            }
        };

        const refreshEmptyState = () => {
            if (!emptyState) {
                return;
            }
            emptyState.style.display = monitors.size === 0 ? 'block' : 'none';
        };

        const synchronize = (items) => {
            const seen = new Set();
            items.forEach((item) => {
                upsertMonitor(item);
                if (item && item.id !== undefined) {
                    seen.add(Number(item.id));
                }
            });
            Array.from(monitors.keys()).forEach((id) => {
                if (!seen.has(id)) {
                    const entry = monitors.get(id);
                    if (entry) {
                        destroyPlayer(entry);
                        entry.element.remove();
                    }
                    monitors.delete(id);
                }
            });
            refreshEmptyState();
        };

        const fetchMonitors = async () => {
            if (!monitorsUrl) {
                return;
            }
            try {
                const response = await fetch(monitorsUrl, {
                    credentials: 'include',
                    headers: {
                        'Accept': 'application/json',
                    },
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (!payload || payload.success !== true || !Array.isArray(payload.monitors)) {
                    throw new Error('Invalid response');
                }
                synchronize(payload.monitors);
            } catch (error) {
                console.warn('[RemoteAccesor] Nie udało się odświeżyć listy monitorów:', error);
            }
        };

        refreshEmptyState();
        fetchMonitors();
        setInterval(fetchMonitors, 5000);
    });
})();

(function () {
    const ready = (fn) => {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        } else {
            fn();
        }
    };

    const formatResolution = (value) => {
        if (!value) {
            return 'Rozdzielczość: —';
        }
        const text = String(value).trim();
        if (!text) {
            return 'Rozdzielczość: —';
        }
        const normalized = text.replace(/[×x]/, '×');
        const match = normalized.match(/(\d+)\s*[×x]\s*(\d+)/);
        if (match) {
            return `Rozdzielczość: ${match[1]} × ${match[2]} px`;
        }
        return `Rozdzielczość: ${normalized}`;
    };

    const formatStatus = (status) => {
        const normalized = String(status || '').toLowerCase();
        if (normalized === 'online') {
            return 'Status: Online';
        }
        if (normalized === 'offline') {
            return 'Status: Offline';
        }
        return 'Status: —';
    };

    const formatFps = (fps) => {
        const numeric = Number(fps);
        if (!Number.isFinite(numeric) || numeric <= 0) {
            return 'FPS strumienia: —';
        }
        return `FPS strumienia: ${numeric}`;
    };

    const formatTimestamp = (timestamp) => {
        const numeric = Number(timestamp);
        if (!Number.isFinite(numeric) || numeric <= 0) {
            return 'Ostatnia aktualizacja: —';
        }
        const millis = numeric > 9_999_999_999 ? numeric : numeric * 1000;
        const date = new Date(millis);
        if (Number.isNaN(date.getTime())) {
            return 'Ostatnia aktualizacja: —';
        }
        return `Ostatnia aktualizacja: ${date.toLocaleString('pl-PL')}`;
    };

    const parseFpsOptions = (raw) => {
        if (!raw) {
            return [60, 50, 40, 30];
        }
        const parts = String(raw)
            .split(',')
            .map((value) => Number.parseInt(value.trim(), 10))
            .filter((value) => Number.isFinite(value) && value > 0);
        if (!parts.length) {
            return [60, 50, 40, 30];
        }
        const unique = Array.from(new Set(parts));
        unique.sort((a, b) => b - a);
        return unique;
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

        const mode = root.dataset.screenMode || script.dataset.viewMode || 'page';
        const fpsOptions = parseFpsOptions(script.dataset.fpsOptions || '');
        const refreshInterval = Number.parseInt(script.dataset.refreshInterval || '5000', 10) || 5000;
        const defaultFps = fpsOptions.length ? fpsOptions[0] : 60;

        const video = root.querySelector('[data-screen-video]');
        const overlay = root.querySelector('[data-screen-overlay]');
        const overlayMessage = overlay ? overlay.querySelector('[data-screen-message]') : null;
        const monitorSelect = root.querySelector('[data-monitor-select]');
        const fpsSelect = root.querySelector('[data-fps-select]');
        const resolutionEl = root.querySelector('[data-screen-resolution]');
        const statusEl = root.querySelector('[data-screen-status]');
        const fpsInfoEl = root.querySelector('[data-screen-fps]');
        const updatedEl = root.querySelector('[data-screen-updated]');
        const emptyEl = root.querySelector('[data-screen-empty]');
        const monitorLabel = root.querySelector('[data-monitor-label]');
        const prevButton = root.querySelector('[data-monitor-prev]');
        const nextButton = root.querySelector('[data-monitor-next]');

        const clockEl = document.querySelector('[data-screen-clock]');
        startClock(clockEl);

        const state = {
            monitors: [],
            selectedId: null,
            hls: null,
            currentSource: null,
            playbackBase: defaultFps,
        };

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

        const applyPlaybackRate = () => {
            if (!video) {
                return;
            }
            const desired = fpsSelect ? Number.parseInt(fpsSelect.value, 10) || defaultFps : defaultFps;
            const base = state.playbackBase > 0 ? state.playbackBase : defaultFps;
            const rate = desired > 0 && base > 0 ? desired / base : 1;
            video.playbackRate = rate;
        };

        const setOverlay = (visible, message) => {
            if (!overlay) {
                return;
            }
            overlay.dataset.visible = visible ? 'true' : 'false';
            overlay.classList.toggle('is-visible', !!visible);
            if (overlayMessage && typeof message === 'string') {
                overlayMessage.textContent = message;
            }
        };

        const updateMeta = (monitor) => {
            if (resolutionEl) {
                resolutionEl.textContent = formatResolution(monitor?.resolution);
            }
            if (statusEl) {
                statusEl.textContent = formatStatus(monitor?.status);
            }
            if (fpsInfoEl) {
                fpsInfoEl.textContent = formatFps(monitor?.fps);
            }
            if (updatedEl) {
                updatedEl.textContent = formatTimestamp(monitor?.last_seen);
            }
            state.playbackBase = monitor && Number.isFinite(Number(monitor.fps)) && Number(monitor.fps) > 0
                ? Number(monitor.fps)
                : defaultFps;
            applyPlaybackRate();
        };

        const updateEmptyState = () => {
            if (!emptyEl) {
                return;
            }
            emptyEl.hidden = state.monitors.length > 0;
        };

        const updateEmbedControls = (monitor) => {
            if (monitorLabel) {
                if (monitor) {
                    const resolution = monitor.resolution ? monitor.resolution.replace(/[x]/gi, '×') : '';
                    monitorLabel.textContent = resolution ? `${monitor.label} • ${resolution}` : monitor.label;
                } else {
                    monitorLabel.textContent = 'Brak monitorów';
                }
            }
            const disabled = state.monitors.length <= 1;
            if (prevButton) {
                prevButton.disabled = disabled;
            }
            if (nextButton) {
                nextButton.disabled = disabled;
            }
        };

        const ensureFpsOptions = () => {
            if (!fpsSelect) {
                return;
            }
            fpsSelect.innerHTML = '';
            fpsOptions.forEach((fps) => {
                const option = document.createElement('option');
                option.value = String(fps);
                option.textContent = `${fps} FPS`;
                fpsSelect.appendChild(option);
            });
            fpsSelect.value = String(fpsOptions[0]);
        };

        const updateMonitorSelect = () => {
            if (!monitorSelect) {
                return;
            }
            const currentValue = monitorSelect.value;
            monitorSelect.innerHTML = '';
            state.monitors.forEach((monitor) => {
                const option = document.createElement('option');
                option.value = String(monitor.id);
                option.textContent = monitor.label;
                monitorSelect.appendChild(option);
            });
            const desiredValue = state.selectedId !== null ? String(state.selectedId) : currentValue;
            if (desiredValue) {
                monitorSelect.value = desiredValue;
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
            applyPlaybackRate();
        };

        const selectMonitor = (monitorId) => {
            if (!state.monitors.length) {
                destroyPlayer();
                setOverlay(true, 'Brak danych o monitorach.');
                updateMeta(null);
                updateEmbedControls(null);
                return;
            }
            const targetId = monitorId !== null && monitorId !== undefined ? Number(monitorId) : state.selectedId;
            const monitor = state.monitors.find((entry) => Number(entry.id) === targetId)
                || state.monitors[0];
            state.selectedId = Number(monitor.id);
            updateMonitorSelect();
            updateEmbedControls(monitor);

            if (monitor.playlist && monitor.status === 'online') {
                setVideoSource(monitor.playlist);
                setOverlay(false);
            } else {
                destroyPlayer();
                setOverlay(true, `Brak aktywnego strumienia dla „${monitor.label}”.`);
            }
            updateMeta(monitor);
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
            const id = monitor && monitor.id !== undefined ? Number(monitor.id) : index;
            const displayNumber = monitor && monitor.display_number ? Number(monitor.display_number) : index + 1;
            const label = monitor && monitor.label ? String(monitor.label).trim() : `Monitor ${displayNumber}`;
            const resolution = monitor && monitor.resolution ? String(monitor.resolution).trim() : '';
            const status = monitor && monitor.status ? String(monitor.status).toLowerCase() : 'offline';
            const playlist = monitor && monitor.playlist ? String(monitor.playlist).trim() : '';
            const fps = monitor && monitor.fps !== undefined ? Number(monitor.fps) : 0;
            const lastSeen = monitor && monitor.last_seen !== undefined ? Number(monitor.last_seen) : 0;
            return {
                id,
                displayNumber,
                label,
                resolution,
                status: status === 'online' ? 'online' : 'offline',
                playlist,
                fps,
                last_seen: lastSeen,
            };
        };

        const refreshMonitors = async () => {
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
                normalized.sort((a, b) => a.displayNumber - b.displayNumber || a.id - b.id);
                state.monitors = normalized;
                updateEmptyState();
                updateMonitorSelect();

                if (!state.monitors.length) {
                    destroyPlayer();
                    setOverlay(true, 'Brak danych o monitorach.');
                    updateMeta(null);
                    updateEmbedControls(null);
                    return;
                }

                if (state.selectedId === null || !state.monitors.some((monitor) => Number(monitor.id) === state.selectedId)) {
                    const preferred = state.monitors.find((monitor) => monitor.status === 'online') || state.monitors[0];
                    state.selectedId = Number(preferred.id);
                }

                selectMonitor(state.selectedId);
            } catch (error) {
                console.warn('[RemoteAccesor] Nie udało się pobrać listy monitorów:', error);
            }
        };

        ensureFpsOptions();
        applyPlaybackRate();
        updateMonitorSelect();
        updateEmbedControls(null);
        setOverlay(true, 'Oczekiwanie na dane o monitorach…');

        if (monitorSelect) {
            monitorSelect.addEventListener('change', (event) => {
                const value = Number.parseInt(event.target.value, 10);
                selectMonitor(Number.isNaN(value) ? null : value);
            });
        }

        if (fpsSelect) {
            fpsSelect.addEventListener('change', applyPlaybackRate);
        }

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

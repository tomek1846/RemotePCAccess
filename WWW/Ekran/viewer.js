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

        const refreshInterval = Number.parseInt(script.dataset.refreshInterval || '5000', 10) || 5000;

        const video = root.querySelector('[data-screen-video]');
        const overlay = root.querySelector('[data-screen-overlay]');
        const overlayMessage = overlay ? overlay.querySelector('[data-screen-message]') : null;
        const offlineNotice = root.querySelector('[data-screen-offline]');
        const offlineText = offlineNotice ? offlineNotice.querySelector('[data-screen-offline-text]') : null;
        const emptyEl = root.querySelector('[data-screen-empty]');
        const monitorLabel = root.querySelector('[data-monitor-label]');
        const prevButton = root.querySelector('[data-monitor-prev]');
        const nextButton = root.querySelector('[data-monitor-next]');
        const controls = root.querySelector('[data-screen-controls]');

        const clockEl = document.querySelector('[data-screen-clock]');
        startClock(clockEl);

        const state = {
            monitors: [],
            selectedId: null,
            hls: null,
            currentSource: null,
        };

        const hasOnlineMonitor = () => state.monitors.some((entry) => entry.status === 'online');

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

        const setOfflineNotice = (visible, message) => {
            if (!offlineNotice) {
                return;
            }
            offlineNotice.hidden = !visible;
            offlineNotice.setAttribute('aria-hidden', visible ? 'false' : 'true');
            if (offlineText && typeof message === 'string') {
                offlineText.textContent = message;
            }
        };

        const updateEmptyState = () => {
            if (!emptyEl) {
                return;
            }
            emptyEl.hidden = state.monitors.length > 0;
        };

        const updateControls = (monitor) => {
            const activeMonitor = monitor
                || state.monitors.find((entry) => Number(entry.id) === state.selectedId)
                || state.monitors[0]
                || null;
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
                const hideControls = !hasAnyMonitors || !hasOnline;
                controls.hidden = hideControls;
                controls.setAttribute('aria-hidden', hideControls ? 'true' : 'false');
            }

            const disableNavigation = state.monitors.length <= 1 || !hasOnline;
            if (prevButton) {
                prevButton.disabled = disableNavigation;
                prevButton.hidden = !hasOnline;
            }
            if (nextButton) {
                nextButton.disabled = disableNavigation;
                nextButton.hidden = !hasOnline;
            }

            if (!hasOnline) {
                const message = hasAnyMonitors
                    ? '🛑 Agent jest offline – podgląd ekranów jest chwilowo niedostępny.'
                    : 'ℹ️ Nie otrzymano jeszcze danych o monitorach.';
                setOfflineNotice(true, message);
            } else {
                setOfflineNotice(false);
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

        const selectMonitor = (monitorId) => {
            if (!state.monitors.length) {
                destroyPlayer();
                setOverlay(true, 'Brak danych o monitorach.');
                updateControls(null);
                return;
            }
            const targetId = monitorId !== null && monitorId !== undefined ? Number(monitorId) : state.selectedId;
            const monitor = state.monitors.find((entry) => Number(entry.id) === targetId)
                || state.monitors[0];
            state.selectedId = Number(monitor.id);
            updateControls(monitor);

            if (monitor.playlist && monitor.status === 'online') {
                setVideoSource(monitor.playlist);
                setOverlay(false);
            } else {
                destroyPlayer();
                const overlayMessage = hasOnlineMonitor()
                    ? `Brak aktywnego strumienia dla „${monitor.label}”.`
                    : '🛑 Agent jest offline – podgląd ekranów jest chwilowo niedostępny.';
                setOverlay(true, overlayMessage);
            }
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
            return {
                id,
                displayNumber: numericDisplay,
                label: screenLabel,
                screenLabel,
                originalLabel,
                status: status === 'online' ? 'online' : 'offline',
                playlist,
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
                updateControls(null);

                if (!state.monitors.length) {
                    destroyPlayer();
                    setOverlay(true, 'Brak danych o monitorach.');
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

        updateControls(null);
        setOverlay(true, 'Oczekiwanie na dane o monitorach…');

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

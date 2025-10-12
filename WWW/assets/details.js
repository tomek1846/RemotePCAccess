(function () {
    const REFRESH_INTERVAL = 10_000;
    const ADMIN_OFFLINE_MESSAGE = 'Agent jest niepołączony lub komputer jest wyłączony. Polecenia będą dostępne dopiero, gdy urządzenie wróci online.';
    const ADMIN_ALREADY_MESSAGE = 'Agent pracuje już z największymi uprawnieniami.';
    const ADMIN_SUCCESS_MESSAGE = 'Polecenie podniesienia uprawnień zostało wysłane do agenta.';
    const ADMIN_ERROR_MESSAGE = 'Nie udało się wysłać polecenia podniesienia uprawnień.';
    const ADMIN_REQUIRED_MESSAGE_DEFAULT = 'Aby wykonać tę akcję, agent musi działać z uprawnieniami administratora.';

    let adminButton = null;
    let adminActionState = 'ready';
    let adminButtonOriginalLabel = '';
    let adminButtonLocked = false;
    let lastKnownAdminValue = null;
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const pad = (value) => value.toString().padStart(2, '0');

    const formatDateTime = (isoString) => {
        if (!isoString) {
            return null;
        }

        const date = new Date(isoString);
        if (Number.isNaN(date.getTime())) {
            return null;
        }

        return `${pad(date.getDate())}.${pad(date.getMonth() + 1)}.${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
    };

    const diffForHumans = (isoString) => {
        if (!isoString) {
            return null;
        }

        const target = new Date(isoString);
        if (Number.isNaN(target.getTime())) {
            return null;
        }

        let seconds = Math.max(0, Math.floor((Date.now() - target.getTime()) / 1000));
        const units = [
            { size: 86400, suffix: 'd' },
            { size: 3600, suffix: 'h' },
            { size: 60, suffix: 'm' },
        ];

        const parts = [];
        for (const unit of units) {
            if (seconds >= unit.size) {
                const value = Math.floor(seconds / unit.size);
                parts.push(`${value}${unit.suffix}`);
                seconds -= value * unit.size;
            }
        }

        if (parts.length < 3 && seconds > 0) {
            parts.push(`${seconds}s`);
        }

        if (parts.length === 0) {
            parts.push('0s');
        }

        return parts.slice(0, 3).join(' ');
    };

    const formatRam = (ramMb) => {
        if (ramMb === null || typeof ramMb === 'undefined') {
            return null;
        }

        const numeric = Number(ramMb);
        if (!Number.isFinite(numeric) || numeric <= 0) {
            return null;
        }

        const gb = numeric / 1024;
        if (gb >= 1) {
            const fractionDigits = gb >= 100 ? 0 : 1;
            return `${new Intl.NumberFormat('pl-PL', {
                minimumFractionDigits: fractionDigits,
                maximumFractionDigits: fractionDigits,
            }).format(gb)} GB`;
        }

        return `${new Intl.NumberFormat('pl-PL', { maximumFractionDigits: 0 }).format(numeric)} MB`;
    };

    const normalizeHardwareValue = (value) => {
        if (value === null || typeof value === 'undefined') {
            return null;
        }
        const stringValue = String(value).trim();
        if (!stringValue) {
            return null;
        }
        const lowered = stringValue.toLowerCase();
        if (['unknown', 'nieznany', 'nieokreślono', 'brak danych', 'n/a', 'null'].includes(lowered)) {
            return 'Nieokreślono';
        }
        return stringValue;
    };

    const formatMonitorCount = (count) => {
        const numeric = Number(count);
        if (!Number.isFinite(numeric) || numeric < 0) {
            return null;
        }
        const rounded = Math.max(0, Math.round(numeric));
        if (rounded === 1) {
            return '1 monitor';
        }
        const lastTwo = rounded % 100;
        const last = rounded % 10;
        if (lastTwo >= 12 && lastTwo <= 14) {
            return `${rounded} monitorów`;
        }
        if ([2, 3, 4].includes(last)) {
            return `${rounded} monitory`;
        }
        return `${rounded} monitorów`;
    };

    const normalizeMonitors = (value) => {
        if (!value) {
            return [];
        }
        let monitors = value;
        if (typeof monitors === 'string') {
            try {
                const parsed = JSON.parse(monitors);
                if (Array.isArray(parsed)) {
                    monitors = parsed;
                } else {
                    return [];
                }
            } catch (error) {
                return [];
            }
        }
        if (!Array.isArray(monitors)) {
            return [];
        }
        return monitors
            .map((monitor) => {
                if (monitor && typeof monitor === 'object') {
                    const label = String(monitor.label || monitor.name || '').trim();
                    if (!label) {
                        return null;
                    }
                    const normalized = { label };
                    if (monitor.resolution) {
                        const resolution = String(monitor.resolution).trim();
                        if (resolution) {
                            normalized.resolution = resolution;
                        }
                    }
                    if (monitor.size) {
                        const size = String(monitor.size).trim();
                        if (size) {
                            normalized.size = size;
                        }
                    }
                    if (monitor.serial) {
                        const serial = String(monitor.serial).trim();
                        if (serial) {
                            normalized.serial = serial;
                        }
                    }
                    return normalized;
                }

                if (typeof monitor === 'string') {
                    const label = monitor.trim();
                    if (label) {
                        return { label };
                    }
                }

                return null;
            })
            .filter(Boolean);
    };

    const formatMonitorDetails = (monitors) => {
        if (!Array.isArray(monitors) || !monitors.length) {
            return null;
        }
        const parts = monitors
            .map((monitor) => {
                const label = monitor.label ? String(monitor.label).trim() : '';
                if (!label) {
                    return null;
                }
                const meta = [];
                if (monitor.resolution) {
                    meta.push(String(monitor.resolution).trim());
                }
                if (monitor.size) {
                    meta.push(String(monitor.size).trim());
                }
                const suffix = meta.length ? ` (${meta.join(', ')})` : '';
                return `${label}${suffix}`;
            })
            .filter(Boolean);

        return parts.length ? parts.join('; ') : null;
    };

    const buildUrl = (base, params = {}) => {
        try {
            const url = new URL(base, window.location.href);
            Object.entries(params).forEach(([key, value]) => {
                if (value === null || typeof value === 'undefined') {
                    return;
                }
                url.searchParams.set(key, value);
            });
            return url.toString();
        } catch (error) {
            const query = Object.entries(params)
                .filter(([, value]) => value !== null && typeof value !== 'undefined')
                .map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(value)}`)
                .join('&');
            if (!query) {
                return base;
            }
            const separator = base.includes('?') ? '&' : '?';
            return `${base}${separator}${query}`;
        }
    };

    const escapeHtml = (value) => {
        const stringValue = String(value);
        const map = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;',
        };
        return stringValue.replace(/[&<>"']/g, (char) => map[char] || char);
    };

    const arraysEqual = (a = [], b = []) => {
        if (a === b) {
            return true;
        }
        if (!Array.isArray(a) || !Array.isArray(b) || a.length !== b.length) {
            return false;
        }
        return a.every((value, index) => value === b[index]);
    };

    const initMediaStream = () => {
        const container = document.querySelector('[data-media-stream]');
        if (!container) {
            return null;
        }

        const baseAttr = (container.getAttribute('data-media-stream-base') || '').trim();
        if (!baseAttr) {
            return null;
        }

        const viewerElement = container.querySelector('[data-media-stream-viewer]');
        const frameElement = container.querySelector('[data-media-stream-frame]');
        const statusElement = container.querySelector('[data-media-stream-status]');
        const monitorsContainer = container.querySelector('[data-media-stream-monitors]');
        const resolutionElement = container.querySelector('[data-media-stream-resolution]');
        const fpsElement = container.querySelector('[data-media-stream-fps]');
        const lastFrameElement = container.querySelector('[data-media-stream-last-frame]');
        const overlay = container.querySelector('[data-media-stream-overlay]');
        const overlayFrame = container.querySelector('[data-media-stream-overlay-frame]');
        const overlayCloseButtons = container.querySelectorAll('[data-media-stream-overlay-close]');
        const expandButton = container.querySelector('[data-media-stream-expand]');

        const state = {
            baseUrl: baseAttr,
            monitors: [],
            knownMonitors: {},
            currentMonitor: null,
            preferredMonitor: null,
            hasUserSelection: false,
            metadataTimer: null,
            metadataInFlight: false,
            frameTimer: null,
            frameFailureCount: 0,
            isStreaming: false,
            pendingFrameUrl: null,
            lastFrameUrl: null,
            restoringFrame: false,
            lastStatusLines: [],
            lastStatusTone: 'info',
            lastStatusState: '',
        };

        const FRAME_INTERVAL = 18;
        const RETRY_INTERVAL = 600;
        const METADATA_INTERVAL = 5000;

        const normalizeStatusLines = (message) => {
            if (!message) {
                return [];
            }
            const lines = Array.isArray(message) ? message : [message];
            return lines
                .map((line) => {
                    if (line === null || typeof line === 'undefined') {
                        return '';
                    }
                    return String(line).trim();
                })
                .filter((line) => line.length > 0);
        };

        const setViewerEmpty = (empty) => {
            const isEmpty = Boolean(empty);
            if (viewerElement) {
                viewerElement.classList.toggle('media-stream__viewer--empty', isEmpty);
            }
            if (frameElement) {
                const hasFrame = Boolean(state.lastFrameUrl) || Boolean(frameElement.getAttribute('src'));
                const shouldHide = !hasFrame;
                frameElement.classList.toggle('is-hidden', shouldHide);
            }
        };

        const getMonitorMeta = (monitorId) => {
            if (!monitorId) {
                return null;
            }
            const id = String(monitorId);
            return state.monitors.find((item) => item && item.id === id)
                || state.knownMonitors[id]
                || null;
        };

        const getMonitorLabel = (monitorId) => {
            if (!monitorId) {
                return '';
            }
            const monitor = getMonitorMeta(monitorId);
            if (monitor && monitor.label) {
                return String(monitor.label).trim();
            }
            return monitorId;
        };

        setViewerEmpty(true);

        const clearTimer = (timerId) => {
            if (timerId) {
                window.clearTimeout(timerId);
            }
        };

        const setStatus = (message, { tone = 'info', state: statusState = '' } = {}) => {
            if (!statusElement) {
                return;
            }
            const normalizedTone = tone === 'error' ? 'error' : tone === 'warning' ? 'warning' : 'info';
            const lines = normalizeStatusLines(message);
            const hasLines = lines.length > 0;

            statusElement.classList.remove('media-stream__status--error', 'media-stream__status--warning');

            if (!hasLines) {
                statusElement.classList.add('is-hidden');
                statusElement.innerHTML = '';
                statusElement.removeAttribute('data-status');
                state.lastStatusLines = [];
                state.lastStatusTone = 'info';
                state.lastStatusState = '';
                return;
            }

            if (normalizedTone === 'error') {
                statusElement.classList.add('media-stream__status--error');
            } else if (normalizedTone === 'warning') {
                statusElement.classList.add('media-stream__status--warning');
            }

            statusElement.classList.remove('is-hidden');
            if (statusState) {
                statusElement.setAttribute('data-status', statusState);
            } else {
                statusElement.removeAttribute('data-status');
            }

            if (!arraysEqual(lines, state.lastStatusLines)
                || normalizedTone !== state.lastStatusTone
                || statusState !== state.lastStatusState) {
                statusElement.innerHTML = lines
                    .map((line) => `<span class="media-stream__status-line">${escapeHtml(line)}</span>`)
                    .join('');
                state.lastStatusLines = lines.slice();
            }

            state.lastStatusTone = normalizedTone;
            state.lastStatusState = statusState;
        };

        const scheduleMetadata = ({ delay = METADATA_INTERVAL } = {}) => {
            clearTimer(state.metadataTimer);
            if (delay <= 0) {
                state.metadataTimer = window.setTimeout(fetchMetadata, 0);
                return;
            }
            state.metadataTimer = window.setTimeout(fetchMetadata, delay);
        };

        const updateMonitorActiveState = () => {
            if (!monitorsContainer) {
                return;
            }
            const buttons = monitorsContainer.querySelectorAll('.media-stream__monitor-button');
            buttons.forEach((button) => {
                const id = button.getAttribute('data-monitor-id');
                const isActive = id === state.currentMonitor;
                button.classList.toggle('is-active', isActive);
                button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });
        };

        const updateLastFrameLabel = (isoString) => {
            if (!lastFrameElement) {
                return;
            }
            if (!isoString) {
                lastFrameElement.textContent = '';
                return;
            }
            const diff = diffForHumans(isoString);
            lastFrameElement.textContent = diff ? `Ostatnia klatka: ${diff} temu` : '';
        };

        const updateMonitorMeta = (monitorId) => {
            if (!monitorId) {
                if (resolutionElement) {
                    resolutionElement.textContent = '';
                }
                if (fpsElement) {
                    fpsElement.textContent = '';
                }
                updateLastFrameLabel(null);
                return;
            }
            const monitor = getMonitorMeta(monitorId);
            if (!monitor) {
                if (resolutionElement) {
                    resolutionElement.textContent = '';
                }
                if (fpsElement) {
                    fpsElement.textContent = '';
                }
                updateLastFrameLabel(null);
                return;
            }
            if (resolutionElement) {
                const hasResolution = Number.isFinite(Number(monitor.width)) && Number.isFinite(Number(monitor.height));
                resolutionElement.textContent = hasResolution
                    ? `${monitor.width} × ${monitor.height}`
                    : '';
            }
            if (fpsElement) {
                const parts = [];
                if (typeof monitor.target_fps !== 'undefined' && monitor.target_fps !== null) {
                    const numericFps = Number(monitor.target_fps);
                    if (Number.isFinite(numericFps) && numericFps > 0) {
                        const decimals = numericFps >= 15 ? 0 : 1;
                        parts.push(`${numericFps.toFixed(decimals)} FPS`);
                    }
                }
                if (typeof monitor.quality !== 'undefined' && monitor.quality !== null) {
                    const numericQuality = Number(monitor.quality);
                    if (Number.isFinite(numericQuality) && numericQuality > 0) {
                        parts.push(`Q${Math.round(numericQuality * 100)}`);
                    }
                }
                fpsElement.textContent = parts.join(' • ');
            }
            updateLastFrameLabel(monitor.last_frame_at || null);
        };

        const stopFrameLoop = () => {
            clearTimer(state.frameTimer);
            state.frameTimer = null;
            state.pendingFrameUrl = null;
        };

        const scheduleNextFrame = (delay = FRAME_INTERVAL) => {
            stopFrameLoop();
            if (!frameElement || !state.currentMonitor || !state.isStreaming || document.hidden) {
                return;
            }
            state.frameTimer = window.setTimeout(() => {
                if (!frameElement || !state.currentMonitor || !state.isStreaming || document.hidden) {
                    return;
                }
                const nextUrl = buildUrl(state.baseUrl, {
                    monitor: state.currentMonitor,
                    frame: '1',
                    _: Date.now().toString(),
                });
                state.pendingFrameUrl = nextUrl;
                frameElement.src = nextUrl;
            }, delay);
        };

        const ensureOverlayListeners = () => {
            if (!overlay) {
                return;
            }
            overlay.addEventListener('click', (event) => {
                if (event.target === overlay) {
                    closeOverlay();
                }
            });
        };

        const handleOverlayKeydown = (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                closeOverlay();
            }
        };

        const openOverlay = () => {
            if (!overlay || !overlayFrame) {
                return;
            }
            overlay.classList.add('is-active');
            overlay.setAttribute('aria-hidden', 'false');
            overlayFrame.src = frameElement?.currentSrc || frameElement?.src || '';
            document.addEventListener('keydown', handleOverlayKeydown);
        };

        const closeOverlay = () => {
            if (!overlay) {
                return;
            }
            overlay.classList.remove('is-active');
            overlay.setAttribute('aria-hidden', 'true');
            document.removeEventListener('keydown', handleOverlayKeydown);
        };

        const selectMonitor = (monitorId, { force = false, source = 'auto' } = {}) => {
            const normalizedId = monitorId ? String(monitorId) : '';
            if (!normalizedId) {
                if (!force && state.currentMonitor === null) {
                    return;
                }
                state.currentMonitor = null;
                if (source === 'user') {
                    state.hasUserSelection = false;
                    state.preferredMonitor = null;
                }
                stopFrameLoop();
                updateMonitorActiveState();
                updateMonitorMeta(null);
                if (overlayFrame) {
                    overlayFrame.alt = 'Powiększony podgląd monitora';
                }
                return;
            }
            if (!force && normalizedId === state.currentMonitor) {
                if (state.isStreaming && !document.hidden) {
                    scheduleNextFrame();
                }
                return;
            }

            const previousMonitor = state.currentMonitor;
            state.currentMonitor = normalizedId;
            if (source === 'user') {
                state.hasUserSelection = true;
                state.preferredMonitor = normalizedId;
            } else if (!state.hasUserSelection && !state.preferredMonitor) {
                state.preferredMonitor = normalizedId;
            }

            if (previousMonitor !== normalizedId) {
                state.lastFrameUrl = null;
                state.pendingFrameUrl = null;
                if (frameElement) {
                    frameElement.removeAttribute('src');
                }
                setViewerEmpty(true);
            }

            updateMonitorActiveState();
            updateMonitorMeta(normalizedId);

            if (overlayFrame) {
                const label = getMonitorLabel(normalizedId) || normalizedId;
                overlayFrame.alt = `Powiększony podgląd monitora ${label}`;
            }

            if (state.isStreaming && !document.hidden) {
                scheduleNextFrame(0);
            }
        };

        const renderMonitorButtons = () => {
            if (!monitorsContainer) {
                return;
            }
            monitorsContainer.innerHTML = '';
            if (!state.monitors.length) {
                const placeholder = document.createElement('span');
                placeholder.className = 'muted';
                placeholder.textContent = 'Brak danych o monitorach';
                monitorsContainer.appendChild(placeholder);
                return;
            }
            state.monitors.forEach((monitor) => {
                if (!monitor || typeof monitor !== 'object') {
                    return;
                }
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'media-stream__monitor-button';
                button.textContent = monitor.label || monitor.id || 'Monitor';
                button.setAttribute('data-monitor-id', monitor.id);
                if (monitor.label) {
                    button.setAttribute('title', monitor.label);
                }
                button.addEventListener('click', () => {
                    selectMonitor(monitor.id, { force: true, source: 'user' });
                });
                monitorsContainer.appendChild(button);
            });
            updateMonitorActiveState();
        };

        const ensureMonitorSelection = (preferredId) => {
            const ids = state.monitors.map((monitor) => monitor && monitor.id).filter(Boolean);
            if (!ids.length) {
                if (state.currentMonitor) {
                    updateMonitorMeta(state.currentMonitor);
                }
                return;
            }

            let nextId = null;
            if (state.preferredMonitor && ids.includes(state.preferredMonitor)) {
                nextId = state.preferredMonitor;
            } else if (!state.hasUserSelection && preferredId && ids.includes(preferredId)) {
                nextId = preferredId;
            } else if (state.currentMonitor && ids.includes(state.currentMonitor)) {
                nextId = state.currentMonitor;
            } else if (!state.hasUserSelection && ids.length) {
                nextId = ids[0];
            }

            if (nextId) {
                selectMonitor(nextId, { force: true, source: 'auto' });
            } else if (state.currentMonitor) {
                updateMonitorMeta(state.currentMonitor);
            }
        };

        const fetchMetadata = async () => {
            if (state.metadataInFlight) {
                return;
            }
            state.metadataInFlight = true;
            try {
                const response = await fetch(buildUrl(state.baseUrl, { _: Date.now().toString() }), {
                    headers: {
                        Accept: 'application/json',
                    },
                    cache: 'no-store',
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (!payload || payload.success === false) {
                    throw new Error(payload?.message || 'Brak danych strumienia');
                }

                const monitorsRaw = Array.isArray(payload.monitors) ? payload.monitors : [];
                const monitors = monitorsRaw
                    .map((monitor) => {
                        if (!monitor || typeof monitor !== 'object' || !monitor.id) {
                            return null;
                        }
                        const id = String(monitor.id);
                        return { ...monitor, id };
                    })
                    .filter(Boolean);

                state.monitors = monitors;
                monitors.forEach((monitor) => {
                    const id = monitor.id;
                    state.knownMonitors[id] = {
                        ...(state.knownMonitors[id] || {}),
                        ...monitor,
                        id,
                    };
                });
                state.isStreaming = Boolean(payload.streaming);

                renderMonitorButtons();
                const defaultMonitor = payload.default_monitor ? String(payload.default_monitor) : null;
                ensureMonitorSelection(defaultMonitor);
                if (state.currentMonitor) {
                    updateMonitorMeta(state.currentMonitor);
                }

                if (!state.monitors.length || !state.isStreaming) {
                    setStatus([
                        'Agent offline',
                        'Do strumieniowania obrazu agent musi być uruchomiony.',
                    ], { tone: 'error', state: 'offline' });
                    setViewerEmpty(!state.lastFrameUrl);
                    stopFrameLoop();
                } else {
                    setStatus(null);
                    setViewerEmpty(!state.lastFrameUrl);
                    if (state.currentMonitor && !document.hidden) {
                        scheduleNextFrame();
                    }
                }
            } catch (error) {
                console.warn('Nie można pobrać metadanych podglądu:', error);
                setStatus([
                    'Utracono połączenie z podglądem',
                    'Próbujemy odzyskać połączenie z agentem.',
                ], { tone: 'warning', state: 'reconnecting' });
                setViewerEmpty(!state.lastFrameUrl);
                scheduleMetadata({ delay: RETRY_INTERVAL * 2 });
                return;
            } finally {
                state.metadataInFlight = false;
            }
            scheduleMetadata();
        };

        ensureOverlayListeners();
        if (expandButton) {
            expandButton.addEventListener('click', () => {
                if (!frameElement || !frameElement.src) {
                    return;
                }
                openOverlay();
            });
        }
        overlayCloseButtons.forEach((button) => {
            button.addEventListener('click', () => {
                closeOverlay();
            });
        });

        if (frameElement) {
            frameElement.addEventListener('load', () => {
                if (state.restoringFrame) {
                    state.restoringFrame = false;
                    setViewerEmpty(!state.lastFrameUrl);
                    return;
                }
                state.frameFailureCount = 0;
                state.pendingFrameUrl = null;
                state.lastFrameUrl = frameElement.currentSrc || frameElement.src || state.lastFrameUrl;
                if (state.lastFrameUrl) {
                    setViewerEmpty(false);
                }
                setStatus(null);
                const nowIso = new Date().toISOString();
                if (state.currentMonitor) {
                    const existing = state.knownMonitors[state.currentMonitor] || {};
                    state.knownMonitors[state.currentMonitor] = {
                        ...existing,
                        last_frame_at: nowIso,
                    };
                    updateLastFrameLabel(nowIso);
                } else {
                    updateLastFrameLabel(nowIso);
                }
                if (overlay && overlay.classList.contains('is-active') && overlayFrame) {
                    overlayFrame.src = frameElement.currentSrc || frameElement.src;
                }
                scheduleNextFrame();
            });
            frameElement.addEventListener('error', () => {
                state.frameFailureCount += 1;
                state.pendingFrameUrl = null;
                setStatus([
                    'Utracono połączenie z podglądem',
                    'Próbujemy odzyskać połączenie z agentem.',
                ], { tone: 'warning', state: 'reconnecting' });
                const lastFrame = state.lastFrameUrl;
                if (lastFrame && frameElement.src !== lastFrame) {
                    state.restoringFrame = true;
                    frameElement.src = lastFrame;
                }
                setViewerEmpty(!lastFrame);
                const retryDelay = Math.min(RETRY_INTERVAL * state.frameFailureCount, 4000);
                scheduleNextFrame(retryDelay);
            });
        }

        setStatus('Nawiązywanie połączenia…', { state: 'connecting' });
        fetchMetadata();

        return {
            pause: () => {
                stopFrameLoop();
                clearTimer(state.metadataTimer);
                state.metadataTimer = null;
            },
            resume: () => {
                if (!state.metadataInFlight) {
                    fetchMetadata();
                }
                if (state.isStreaming && state.currentMonitor && !document.hidden) {
                    scheduleNextFrame();
                }
            },
            refresh: () => {
                if (!state.metadataInFlight) {
                    fetchMetadata();
                }
            },
        };
    };

    const updateClockElements = () => {
        const now = new Date();
        const formatted = `${pad(now.getDate())}.${pad(now.getMonth() + 1)}.${now.getFullYear()} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;
        document.querySelectorAll('[data-live-clock]').forEach((node) => {
            node.textContent = formatted;
            node.setAttribute('data-live-clock-iso', now.toISOString());
        });
    };

    const startLiveClock = () => {
        updateClockElements();
        window.setInterval(updateClockElements, 1000);
    };

    const ensureDataElement = (parent, dataAttr, options = {}) => {
        if (!parent) {
            return null;
        }

        const selector = `[${dataAttr}]`;
        let element = parent.querySelector(selector);
        if (!element) {
            element = document.createElement(options.tagName || 'span');
            element.setAttribute(dataAttr, '');
            if (options.className) {
                element.className = options.className;
            }
            if (options.prepend) {
                parent.prepend(element);
            } else {
                parent.appendChild(element);
            }
        }

        return element;
    };

    const setVisible = (element, visible) => {
        if (!element) {
            return;
        }
        element.classList.toggle('is-hidden', !visible);
    };

    const setText = (element, text) => {
        if (element) {
            element.textContent = text || '';
        }
    };

    const setBadgeState = (element, value, { trueLabel, falseLabel }) => {
        if (!element) {
            return;
        }
        let label = 'Nieznane';
        let modifier = 'badge--muted';
        if (value === true) {
            label = trueLabel;
            modifier = 'badge--success';
        } else if (value === false) {
            label = falseLabel;
            modifier = 'badge--warning';
        }
        element.className = `badge ${modifier}`;
        element.textContent = label;
    };

    const showFlashMessage = (type, message) => {
        if (!message) {
            return;
        }
        const main = document.querySelector('main.details');
        if (!main) {
            return;
        }
        let container = main.querySelector('[data-dynamic-alert]');
        if (!container) {
            container = document.createElement('div');
            container.setAttribute('data-dynamic-alert', '');
            const reference = main.firstElementChild;
            if (reference) {
                main.insertBefore(container, reference);
            } else {
                main.appendChild(container);
            }
        }
        container.className = `alert alert--${type}`;
        container.textContent = message;
        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    const setAdminButtonState = (state, { force = false } = {}) => {
        if (!adminButton) {
            return;
        }
        if (!force && adminButtonLocked && state !== 'pending') {
            return;
        }
        if (!force && adminActionState === state) {
            return;
        }
        adminActionState = state;
        adminButton.dataset.agentAdminState = state;
        if (!adminButtonOriginalLabel) {
            adminButtonOriginalLabel = adminButton.textContent.trim();
        }
        const disableInteraction = state !== 'ready';
        adminButton.classList.toggle('is-disabled', disableInteraction);
        adminButton.setAttribute('aria-disabled', disableInteraction ? 'true' : 'false');
        adminButton.type = state === 'ready' ? 'submit' : 'button';
        if (state === 'pending') {
            adminButton.textContent = 'Wysyłanie...';
        } else if (adminButtonOriginalLabel) {
            adminButton.textContent = adminButtonOriginalLabel;
        }
        if (state === 'offline') {
            adminButton.title = 'Agent jest offline.';
        } else if (state === 'already-admin') {
            adminButton.title = 'Agent działa z uprawnieniami administratora.';
        } else {
            adminButton.removeAttribute('title');
        }
        adminButtonLocked = state === 'pending';
    };

    const updateAdminControlState = ({ force = false } = {}) => {
        if (!adminButton) {
            return;
        }
        if (!force && adminButtonLocked) {
            return;
        }
        const isOffline = currentStatusState === 'offline';
        if (isOffline) {
            const badge = document.querySelector('[data-agent-admin-badge]');
            setBadgeState(badge, null, {
                trueLabel: 'Uruchomiony jako administrator',
                falseLabel: 'Brak uprawnień administratora',
            });
            setAdminButtonState('offline', { force });
            updateAdminRestrictedButtons({ force: true });
            return;
        }
        if (lastKnownAdminValue === true) {
            setAdminButtonState('already-admin', { force });
        } else {
            setAdminButtonState('ready', { force });
        }
        updateAdminRestrictedButtons({ force });
    };

    const setRelative = (element, isoString, { prefix = '', suffix = '' } = {}) => {
        if (!element) {
            return;
        }

        if (prefix) {
            element.setAttribute('data-relative-prefix', prefix);
        } else {
            element.removeAttribute('data-relative-prefix');
        }

        if (suffix) {
            element.setAttribute('data-relative-suffix', suffix);
        } else {
            element.removeAttribute('data-relative-suffix');
        }

        if (isoString) {
            element.setAttribute('data-relative', isoString);
            const diff = diffForHumans(isoString);
            if (diff) {
                element.textContent = `${prefix}${diff}${suffix}`;
                element.classList.remove('is-hidden');
                return;
            }
        } else {
            element.removeAttribute('data-relative');
        }

        element.textContent = '';
        element.classList.add('is-hidden');
    };

    const formatCoordinates = (latitude, longitude) => {
        if (latitude === null || typeof latitude === 'undefined' || longitude === null || typeof longitude === 'undefined') {
            return null;
        }
        const lat = String(latitude).trim();
        const lng = String(longitude).trim();
        if (!lat || !lng) {
            return null;
        }
        return `${lat}, ${lng}`;
    };

    const formatAccuracyMeters = (value) => {
        if (value === null || typeof value === 'undefined') {
            return null;
        }
        const numeric = Number(value);
        if (Number.isNaN(numeric) || numeric <= 0) {
            return null;
        }
        const absValue = Math.abs(numeric);
        const precision = absValue >= 100 ? 0 : (absValue >= 10 ? 0 : 1);
        return `±${absValue.toFixed(precision)} m`;
    };

    const updateRelativeElements = () => {
        document.querySelectorAll('[data-relative]').forEach((element) => {
            const iso = element.getAttribute('data-relative');
            if (!iso) {
                return;
            }
            const diff = diffForHumans(iso);
            if (!diff) {
                return;
            }
            const prefix = element.getAttribute('data-relative-prefix') || '';
            const suffix = element.getAttribute('data-relative-suffix') || '';
            element.textContent = `${prefix}${diff}${suffix}`;
        });
    };

    const updateTopbar = (computer) => {
        const displayNameEl = document.querySelector('[data-display-name]');
        if (displayNameEl && computer.display_name) {
            displayNameEl.textContent = computer.display_name;
        }

        const aliasEl = document.querySelector('[data-system-name]');
        if (aliasEl) {
            if (computer.custom_display_name && computer.base_name) {
                aliasEl.textContent = `Nazwa systemowa: ${computer.base_name}`;
                aliasEl.classList.remove('is-hidden');
            } else {
                aliasEl.textContent = '';
                aliasEl.classList.add('is-hidden');
            }
        }
    };

    const updateStatusCard = (status) => {
        const mergedStatus = {
            ...(lastKnownStatus || {}),
            ...(status || {}),
        };
        const card = document.querySelector('[data-status-card]');
        if (!card) {
            return;
        }

        const state = (mergedStatus.state || 'unknown').toLowerCase();
        const chip = card.querySelector('[data-status-chip]');
        if (chip) {
            chip.textContent = mergedStatus.label || 'Brak danych';
            chip.className = `status-chip status-chip--${state}`;
        }

        const baseline = card.querySelector('[data-status-last]');
        if (baseline) {
            const valueEl = ensureDataElement(baseline, 'data-status-last-value');
            setText(valueEl, mergedStatus.last_status || 'nieznany');
        }

        const heartbeatWrapper = card.querySelector('[data-status-heartbeat]');
        if (heartbeatWrapper) {
            const heartbeatLocal = mergedStatus.last_heartbeat_local || formatDateTime(mergedStatus.last_heartbeat);

            const valueEl = ensureDataElement(heartbeatWrapper, 'data-status-heartbeat-value');
            const diffEl = ensureDataElement(heartbeatWrapper, 'data-status-heartbeat-diff', { className: 'muted' });
            const emptyEl = ensureDataElement(heartbeatWrapper, 'data-status-heartbeat-empty', { className: 'muted' });

            if (heartbeatLocal) {
                setText(valueEl, heartbeatLocal);
                setVisible(valueEl, true);
                setRelative(diffEl, mergedStatus.last_heartbeat, { prefix: ' ', suffix: ' temu' });
                setVisible(emptyEl, false);
            } else {
                setVisible(valueEl, false);
                setRelative(diffEl, null, { prefix: ' ', suffix: ' temu' });
                setVisible(emptyEl, true);
            }
        }

        const changedWrapper = card.querySelector('[data-status-changed]');
        if (changedWrapper) {
            const changedText = formatDateTime(mergedStatus.status_changed_at);
            const valueEl = ensureDataElement(changedWrapper, 'data-status-changed-value');
            const emptyEl = ensureDataElement(changedWrapper, 'data-status-changed-empty', { className: 'muted' });

            if (changedText) {
                setText(valueEl, changedText);
                setVisible(valueEl, true);
                setVisible(emptyEl, false);
            } else {
                setVisible(valueEl, false);
                setVisible(emptyEl, true);
            }
        }

        lastKnownStatus = { ...mergedStatus, state };
        lastKnownStatus.offline_reason = mergedStatus.offline_reason ?? null;
        setStatusState(state);
    };

    const updateLocation = (computer) => {
        const location = computer.location || {};
        const sources = location.sources || {};
        const timezone = location.timezone
            || computer.timezone
            || computer.display_timezone
            || null;

        const ipSource = sources.ip || {};
        const ipData = {
            label: ipSource.label || location.label || null,
            timezone: ipSource.timezone || timezone || null,
            latitude: ipSource.latitude || location.latitude || null,
            longitude: ipSource.longitude || location.longitude || null,
            ip: ipSource.ip || location.ip || computer.ip || computer.ip_address || null,
            map_url: ipSource.map_url || location.map_url || computer.map_url || null,
        };

        const updateField = (source, field, value) => {
            document
                .querySelectorAll(`[data-location-field="${field}"][data-location-source="${source}"]`)
                .forEach((wrapper) => {
                    if (!wrapper) {
                        return;
                    }
                    const valueEl = wrapper.querySelector('[data-location-value]');
                    const emptyEl = wrapper.querySelector('[data-location-empty]');
                    const hasValue = value !== null && typeof value !== 'undefined' && value !== '';
                    if (valueEl) {
                        setText(valueEl, hasValue ? String(value) : '');
                        setVisible(valueEl, hasValue);
                    }
                    if (emptyEl) {
                        emptyEl.classList.toggle('is-hidden', hasValue);
                    }
                });
        };

        updateField('ip', 'label', ipData.label);
        updateField('ip', 'timezone', ipData.timezone);
        updateField('ip', 'coordinates', formatCoordinates(ipData.latitude, ipData.longitude));
        updateField('ip', 'ip', ipData.ip);

        updateMap(computer, { allowFrameUpdate: false });
    };

    const makeMapSignature = (mapUrl, meta = {}) => {
        if (!mapUrl) {
            return null;
        }
        const parts = [mapUrl];
        if (meta.ip) {
            parts.push(`ip:${meta.ip}`);
        }
        return parts.join('||');
    };

    let lastMapSignature = null;

    const ensureMapStructure = (mapContainer) => {
        let frame = mapContainer.querySelector('[data-map-frame]');
        if (frame) {
            return frame;
        }

        const placeholder = mapContainer.querySelector('.panel__map-placeholder');
        if (placeholder) {
            placeholder.remove();
        }

        const frameWrapper = document.createElement('div');
        frameWrapper.className = 'panel__map-frame';
        frame = document.createElement('iframe');
        frame.setAttribute('data-map-frame', '');
        frame.loading = 'lazy';
        frame.allowFullscreen = true;
        frame.referrerPolicy = 'no-referrer-when-downgrade';
        frameWrapper.appendChild(frame);
        mapContainer.prepend(frameWrapper);

        const footer = document.createElement('div');
        footer.className = 'panel__map-footer';

        const description = document.createElement('p');
        description.setAttribute('data-map-description', '');
        const title = document.createElement('strong');
        title.setAttribute('data-map-title', '');
        description.appendChild(title);
        const context = document.createElement('span');
        context.setAttribute('data-map-context', '');
        const contextIp = document.createElement('span');
        contextIp.setAttribute('data-map-context-ip', '');
        contextIp.className = 'is-hidden';
        const contextIpLabel = document.createTextNode(' na podstawie adresu IP ');
        const contextIpValue = document.createElement('span');
        contextIpValue.setAttribute('data-map-ip', '');
        contextIp.appendChild(contextIpLabel);
        contextIp.appendChild(contextIpValue);
        context.appendChild(contextIp);
        description.appendChild(context);
        description.appendChild(document.createTextNode('.'));
        footer.appendChild(description);

        const link = document.createElement('a');
        link.className = 'btn btn--ghost btn--small';
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = 'Otwórz w Mapach Google';
        link.setAttribute('data-map-link', '');
        footer.appendChild(link);

        mapContainer.appendChild(footer);

        return frame;
    };

    const updateMap = (computer, { allowFrameUpdate = true } = {}) => {
        const mapContainer = document.querySelector('[data-map]');
        if (!mapContainer) {
            return;
        }

        const location = computer.location || {};
        const sources = location.sources || {};
        const ipLocation = sources.ip || {};
        const mapUrl = ipLocation.map_url || location.map_url || computer.map_url || null;

        if (mapUrl) {
            mapContainer.setAttribute('data-map-ip-url', mapUrl);
        } else {
            mapContainer.removeAttribute('data-map-ip-url');
        }

        activeLocationSource = 'ip';
        mapContainer.setAttribute('data-map-active-source', activeLocationSource);

        const signature = makeMapSignature(mapUrl, {
            ip: ipLocation.ip || null,
        });

        if (!mapUrl) {
            lastMapSignature = null;
            return;
        }

        const frame = ensureMapStructure(mapContainer);

        const nextSrc = `${mapUrl}&output=embed`;
        const shouldSkipFrameUpdate = !allowFrameUpdate
            && signature !== null
            && signature === lastMapSignature;

        if (!shouldSkipFrameUpdate && frame.getAttribute('data-map-src') !== nextSrc) {
            frame.src = nextSrc;
        }
        frame.setAttribute('data-map-src', nextSrc);

        const linkEl = mapContainer.querySelector('[data-map-link]');
        if (linkEl && linkEl.getAttribute('href') !== mapUrl) {
            linkEl.href = mapUrl;
        }

        const titleEl = mapContainer.querySelector('[data-map-title]');
        if (titleEl) {
            titleEl.textContent = 'Przybliżona lokalizacja';
        }

        const contextIpWrapper = mapContainer.querySelector('[data-map-context-ip]');
        const ipSpan = mapContainer.querySelector('[data-map-ip]');
        const hasIp = Boolean(ipLocation.ip);
        if (contextIpWrapper) {
            contextIpWrapper.classList.toggle('is-hidden', !hasIp);
        }
        if (ipSpan) {
            ipSpan.textContent = hasIp ? ipLocation.ip : '';
        }

        lastMapSignature = signature;
    };

    const updateAgentInfo = (computer) => {
        const agent = computer.agent || {};
        const versionWrapper = document.querySelector('[data-agent-version]');
        if (versionWrapper) {
            const versionValue = versionWrapper.querySelector('[data-agent-version-value]');
            const versionEmpty = versionWrapper.querySelector('[data-agent-version-empty]');
            const version = normalizeHardwareValue(agent.version || computer.agent_version || null);
            if (version && versionValue && versionEmpty) {
                versionValue.textContent = version;
                versionValue.classList.remove('is-hidden');
                versionEmpty.classList.add('is-hidden');
            } else if (versionValue && versionEmpty) {
                versionValue.textContent = '';
                versionValue.classList.add('is-hidden');
                versionEmpty.classList.remove('is-hidden');
            }
        }

        const installedWrapper = document.querySelector('[data-agent-installed]');
        if (installedWrapper) {
            const valueEl = installedWrapper.querySelector('[data-agent-installed-value]');
            const emptyEl = installedWrapper.querySelector('[data-agent-installed-empty]');
            const iso = agent.installed_at || installedWrapper.getAttribute('data-agent-installed-iso') || null;
            const label = agent.installed_at_local || formatDateTime(iso);
            if (iso) {
                installedWrapper.setAttribute('data-agent-installed-iso', iso);
            } else {
                installedWrapper.removeAttribute('data-agent-installed-iso');
            }
            if (label && valueEl && emptyEl) {
                valueEl.textContent = label;
                valueEl.classList.remove('is-hidden');
                emptyEl.classList.add('is-hidden');
            } else if (valueEl && emptyEl) {
                valueEl.textContent = '';
                valueEl.classList.add('is-hidden');
                emptyEl.classList.remove('is-hidden');
            }
        }

        const adminBadge = document.querySelector('[data-agent-admin-badge]');
        const adminValue = typeof agent.is_admin === 'boolean'
            ? agent.is_admin
            : (typeof computer.agent_is_admin !== 'undefined' ? Boolean(computer.agent_is_admin) : null);
        lastKnownAdminValue = adminValue;
        const displayAdminValue = currentStatusState === 'offline' ? null : adminValue;
        setBadgeState(adminBadge, displayAdminValue, {
            trueLabel: 'Uruchomiony jako administrator',
            falseLabel: 'Brak uprawnień administratora',
        });
        updateAdminControlState({ force: true });
        updateAdminRestrictedButtons({ force: true });

        const autostartBadge = document.querySelector('[data-agent-autostart-badge]');
        const autostartValue = typeof agent.autostart_enabled === 'boolean'
            ? agent.autostart_enabled
            : (typeof computer.agent_autostart_enabled !== 'undefined' ? Boolean(computer.agent_autostart_enabled) : null);
        setBadgeState(autostartBadge, autostartValue, {
            trueLabel: 'Autostart włączony',
            falseLabel: 'Autostart wyłączony',
        });
    };

    const updateHardware = (computer) => {
        const container = document.querySelector('[data-hardware-body]');
        const empty = document.querySelector('[data-hardware-empty]');
        if (!container) {
            return;
        }

        const hardware = computer.hardware || {};
        const fallback = {
            cpu: computer.cpu_name || computer.cpu || null,
            gpu: computer.gpu_name || computer.gpu || null,
            ram_mb: (typeof computer.ram_mb !== 'undefined' && computer.ram_mb !== null) ? computer.ram_mb : null,
            os_name: computer.os_name || null,
            os_version: computer.os_version || null,
            monitor_count: (typeof computer.monitor_count !== 'undefined') ? computer.monitor_count : null,
            monitors: normalizeMonitors(computer.monitors || null),
        };
        const rows = [];

        const cpuValue = normalizeHardwareValue(hardware.cpu || fallback.cpu);
        if (cpuValue) {
            rows.push(['Procesor', cpuValue]);
        }
        const gpuValue = normalizeHardwareValue(hardware.gpu || fallback.gpu);
        if (gpuValue) {
            rows.push(['Grafika', gpuValue]);
        }
        let ramValue = hardware.ram || formatRam(hardware.ram_mb ?? fallback.ram_mb);
        if (!ramValue && (hardware.ram_mb ?? fallback.ram_mb) == null) {
            ramValue = 'Nieokreślono';
        }
        ramValue = normalizeHardwareValue(ramValue);
        if (ramValue) {
            rows.push(['RAM', ramValue]);
        }
        const osLabel = normalizeHardwareValue(
            hardware.os || [hardware.os_name, hardware.os_version].filter(Boolean).join(' ') ||
            [fallback.os_name, fallback.os_version].filter(Boolean).join(' ')
        );
        if (osLabel) {
            rows.push(['System operacyjny', osLabel]);
        }

        const monitors = normalizeMonitors(hardware.monitors || fallback.monitors);
        let monitorCount = hardware.monitor_count ?? fallback.monitor_count;
        if ((monitorCount === null || typeof monitorCount === 'undefined') && monitors.length) {
            monitorCount = monitors.length;
        }
        const monitorLabel = monitorCount != null ? formatMonitorCount(monitorCount) : null;
        if (monitorLabel) {
            const details = formatMonitorDetails(monitors);
            rows.push(['Monitory', details ? `${monitorLabel}: ${details}` : monitorLabel]);
        }

        container.innerHTML = '';

        if (rows.length) {
            rows.forEach(([label, value]) => {
                const wrapper = document.createElement('div');
                wrapper.setAttribute('data-hardware-item', '');

                const labelEl = document.createElement('span');
                labelEl.className = 'panel__label';
                labelEl.setAttribute('data-hardware-item-label', '');
                labelEl.textContent = label;

                const valueEl = document.createElement('p');
                valueEl.className = 'panel__value';
                valueEl.setAttribute('data-hardware-item-value', '');
                valueEl.textContent = value;

                wrapper.appendChild(labelEl);
                wrapper.appendChild(valueEl);
                container.appendChild(wrapper);
            });

            container.classList.remove('is-empty');
            if (empty) {
                empty.classList.add('is-hidden');
            }
        } else {
            container.classList.add('is-empty');
            if (empty) {
                empty.classList.remove('is-hidden');
            }
        }
    };

    const updateTimestamp = (generatedAt) => {
        const target = document.querySelector('[data-live-clock]');
        if (target && generatedAt) {
            target.setAttribute('data-live-updated-iso', generatedAt);
        }
    };

    const fetchAndUpdate = async ({ allowMapUpdate = false, markOfflineOnFailure = false } = {}) => {
        const body = document.body;
        const refreshUrl = body.getAttribute('data-refresh-url');
        if (!refreshUrl) {
            return false;
        }

        try {
            const response = await fetch(`${refreshUrl}&_=${Date.now()}`, {
                headers: {
                    'Accept': 'application/json',
                },
                cache: 'no-store',
            });
            if (!response.ok) {
                if (markOfflineOnFailure) {
                    markAgentOffline();
                }
                return false;
            }

            const payload = await response.json();
            if (!payload || payload.success === false) {
                if (markOfflineOnFailure) {
                    markAgentOffline();
                }
                return false;
            }

            const computer = payload.computer || {};
            lastKnownComputer = computer;
            const status = payload.status || computer.status || {};

            updateTopbar(computer);
            updateStatusCard(status);
            updateLocation(computer);
            updateMap(computer, { allowFrameUpdate: allowMapUpdate });
            updateAgentInfo(computer);
            updateHardware(computer);
            updateTimestamp(payload.generated_at);
            updateRelativeElements();
            return true;
        } catch (error) {
            console.warn('Nie można odświeżyć danych komputera:', error);
            if (markOfflineOnFailure) {
                markAgentOffline();
            }
            return false;
        }
    };

    const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    const DEFAULT_REMOTE_DISABLED_MESSAGE =
        'Agent jest niepołączony lub komputer jest wyłączony. Polecenia będą dostępne dopiero, gdy urządzenie wróci online.';

    let alertStackElement = null;

    const showInlineAlert = (type, message, options = {}) => {
        if (!message) {
            return;
        }

        const normalizedType = typeof type === 'string' && type.trim() ? type.trim() : 'info';
        const { dedupeKey = null, duration = 6000 } = options;
        const stack = alertStackElement || document.querySelector('[data-alert-stack]');

        if (!stack) {
            window.alert(message);
            return;
        }

        if (dedupeKey) {
            const existing = stack.querySelector(`[data-alert-key="${dedupeKey}"]`);
            if (existing) {
                existing.remove();
            }
        }

        const alert = document.createElement('div');
        alert.className = `alert alert--${normalizedType}`;
        if (dedupeKey) {
            alert.setAttribute('data-alert-key', dedupeKey);
        }
        alert.setAttribute('data-alert-origin', 'runtime');
        alert.textContent = message;
        stack.appendChild(alert);

        const scrollTop = () => {
            const currentScroll = typeof window.scrollY === 'number'
                ? window.scrollY
                : (typeof window.pageYOffset === 'number' ? window.pageYOffset : 0);
            const headerHeight = document.querySelector('header')?.offsetHeight ?? 0;
            const topOffset = Math.max(0, stack.getBoundingClientRect().top + currentScroll - headerHeight - 40);
            if (document.documentElement && 'scrollBehavior' in document.documentElement.style) {
                window.scrollTo({ top: topOffset, behavior: 'smooth' });
            } else {
                window.scrollTo(0, topOffset);
            }
        };

        if (typeof window.requestAnimationFrame === 'function') {
            window.requestAnimationFrame(scrollTop);
        } else {
            scrollTop();
        }

        if (duration > 0) {
            window.setTimeout(() => {
                if (alert.parentElement) {
                    alert.parentElement.removeChild(alert);
                }
            }, duration);
        }
    };

    const requestAgentRefresh = async (kind) => {
        const appId = document.body.getAttribute('data-application-id');
        if (!appId) {
            return false;
        }

        try {
            console.log('Wymuszam odświeżenie sekcji agenta:', kind, 'dla', appId);
            const response = await fetch('API/agent_refresh.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    application_id: appId,
                    kind,
                }),
            });

            if (!response.ok) {
                return false;
            }

            const payload = await response.json();
            return payload && payload.success !== false;
        } catch (error) {
            console.warn('Nie udało się wysłać żądania odświeżenia:', error);
            return false;
        }
    };

    const requestAdminPrivileges = async () => {
        const body = document.body;
        const appId = body.getAttribute('data-application-id');
        if (!appId) {
            return {
                success: false,
                error: 'missing_application_id',
                message: 'Brak identyfikatora agenta.',
            };
        }

        const endpoint = body.getAttribute('data-admin-request-url') || 'API/request_admin_privileges.php';

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    application_id: appId,
                }),
            });

            let payload;
            try {
                payload = await response.json();
            } catch (parseError) {
                payload = null;
            }

            if (!response.ok) {
                return {
                    success: false,
                    error: payload && payload.error ? payload.error : 'request_failed',
                    message: payload && payload.message ? payload.message : null,
                };
            }

            if (payload && payload.success) {
                return { success: true };
            }

            return {
                success: false,
                error: payload && payload.error ? payload.error : 'request_failed',
                message: payload && payload.message ? payload.message : null,
            };
        } catch (error) {
            console.warn('Nie udało się wysłać żądania podniesienia uprawnień:', error);
            return {
                success: false,
                error: 'network_error',
                message: 'Nie udało się nawiązać połączenia z serwerem.',
            };
        }
    };

    let currentStatusState = 'unknown';
    let isStatusRefreshing = false;
    let lastKnownStatus = null;
    let lastKnownComputer = null;
    let activeLocationSource = 'ip';

    const otherRefreshButtons = [];
    const remoteActionButtons = [];
    const remoteActionOverlays = [];
    const adminRestrictedButtons = new Map();
    let remoteActionsDisabled = false;

    const applyAdminRestriction = (button, meta) => {
        if (!button || !meta || meta.locked) {
            return;
        }

        const message = meta.message || ADMIN_REQUIRED_MESSAGE_DEFAULT;
        const dedupeKey = meta.dedupeKey || 'admin-required';
        const handleClick = (event) => {
            if (event) {
                event.preventDefault();
                event.stopPropagation();
            }
            showInlineAlert('error', message, { dedupeKey });
        };
        const handleKeyDown = (event) => {
            if (!event) {
                return;
            }
            if (event.key === 'Enter' || event.key === ' ') {
                handleClick(event);
            }
        };

        meta.locked = true;
        meta.clickHandler = handleClick;
        meta.keyHandler = handleKeyDown;
        meta.addedTitle = meta.addedTitle || !button.hasAttribute('title');
        button.type = 'button';
        button.classList.add('remote-action--admin-locked');
        button.setAttribute('aria-disabled', 'true');
        button.setAttribute('data-admin-lock-active', 'true');
        if (meta.addedTitle) {
            button.setAttribute('title', message);
        }
        button.addEventListener('click', handleClick);
        button.addEventListener('keydown', handleKeyDown);
    };

    const releaseAdminRestriction = (button, meta) => {
        if (!button || !meta || !meta.locked) {
            return;
        }
        if (meta.clickHandler) {
            button.removeEventListener('click', meta.clickHandler);
        }
        if (meta.keyHandler) {
            button.removeEventListener('keydown', meta.keyHandler);
        }
        button.type = 'submit';
        button.classList.remove('remote-action--admin-locked');
        button.removeAttribute('aria-disabled');
        button.removeAttribute('data-admin-lock-active');
        if (meta.addedTitle) {
            button.removeAttribute('title');
        }
        meta.locked = false;
        meta.clickHandler = null;
        meta.keyHandler = null;
    };

    const updateAdminRestrictedButtons = ({ force = false } = {}) => {
        const hasAdminPrivileges = lastKnownAdminValue === true;
        const shouldKeepLocked = remoteActionsDisabled || currentStatusState === 'offline';
        adminRestrictedButtons.forEach((meta, button) => {
            if (!button) {
                return;
            }
            if (!hasAdminPrivileges && !shouldKeepLocked) {
                applyAdminRestriction(button, meta);
            } else if (force || meta.locked) {
                releaseAdminRestriction(button, meta);
            }
        });
    };


    const setButtonsDisabled = (buttons, disabled) => {
        buttons.forEach((button) => {
            if (!button) {
                return;
            }
            button.disabled = disabled;
        });
    };

    const updateRefreshLocks = () => {
        const shouldLockRefresh = isStatusRefreshing;
        setButtonsDisabled(otherRefreshButtons, shouldLockRefresh);
        const shouldDisableRemoteActions = currentStatusState !== 'online';
        remoteActionsDisabled = shouldDisableRemoteActions;
        setButtonsDisabled(remoteActionButtons, shouldDisableRemoteActions);
        updateAdminControlState();
        updateAdminRestrictedButtons();
        remoteActionOverlays.forEach((entry) => {
            if (!entry || !entry.element) {
                return;
            }

            if (shouldDisableRemoteActions) {
                entry.element.classList.add('is-active');
                entry.element.setAttribute('aria-hidden', 'false');
                entry.element.tabIndex = 0;
            } else {
                entry.element.classList.remove('is-active');
                entry.element.setAttribute('aria-hidden', 'true');
                entry.element.tabIndex = -1;
            }
        });
    };

    const setStatusState = (state) => {
        if (!state) {
            return;
        }
        const normalized = String(state).toLowerCase();
        if (normalized === currentStatusState) {
            updateRefreshLocks();
            return;
        }
        currentStatusState = normalized;
        updateRefreshLocks();
    };

    const markAgentOffline = () => {
        const fallback = lastKnownStatus || {};
        updateStatusCard({
            ...fallback,
            state: 'offline',
            label: 'Offline (Brak odpowiedzi)',
            last_status: fallback.last_status || 'OFFLINE',
            offline_reason: 'no_response',
        });
    };

    ready(() => {
        const bodyState = (document.body.getAttribute('data-status-state') || '').toLowerCase();
        if (bodyState) {
            currentStatusState = bodyState;
        }

        startLiveClock();
        alertStackElement = document.querySelector('[data-alert-stack]');
        const statusChip = document.querySelector('[data-status-chip]');
        if (statusChip) {
            const match = statusChip.className.match(/status-chip--(\w+)/);
            currentStatusState = match ? match[1].toLowerCase() : currentStatusState;
        }

        const mediaStreamControls = initMediaStream();

        document.querySelectorAll('[data-refresh-location]').forEach((button) => otherRefreshButtons.push(button));
        document.querySelectorAll('[data-refresh-hardware]').forEach((button) => otherRefreshButtons.push(button));
        document.querySelectorAll('[data-refresh-now]').forEach((button) => otherRefreshButtons.push(button));
        document.querySelectorAll('[data-remote-actions] button').forEach((button) => remoteActionButtons.push(button));
        document.querySelectorAll('[data-requires-admin]').forEach((button) => {
            const messageAttr = (button.getAttribute('data-admin-message') || '').trim();
            const message = messageAttr || ADMIN_REQUIRED_MESSAGE_DEFAULT;
            const dedupeSource = (button.getAttribute('value') || button.textContent || '').trim().toLowerCase();
            const dedupeKey = dedupeSource ? `admin-required-${dedupeSource}` : 'admin-required';
            adminRestrictedButtons.set(button, {
                message,
                dedupeKey,
                locked: false,
                clickHandler: null,
                keyHandler: null,
                addedTitle: !button.hasAttribute('title'),
            });
        });
        adminButton = document.querySelector('[data-agent-request-admin]');
        if (adminButton) {
            const initialValueAttr = (adminButton.getAttribute('data-agent-initial-is-admin') || '').toLowerCase();
            if (initialValueAttr === 'true') {
                lastKnownAdminValue = true;
            } else if (initialValueAttr === 'false') {
                lastKnownAdminValue = false;
            } else {
                lastKnownAdminValue = null;
            }
            const initialState = (adminButton.getAttribute('data-agent-admin-state') || 'ready').toLowerCase();
            setAdminButtonState(initialState, { force: true });
        }

        const adminForm = document.querySelector('[data-agent-admin-form]');
        if (adminButton) {
            adminButton.addEventListener('click', (event) => {
                if (adminActionState === 'offline') {
                    event.preventDefault();
                    showFlashMessage('error', ADMIN_OFFLINE_MESSAGE);
                } else if (adminActionState === 'already-admin') {
                    event.preventDefault();
                    showFlashMessage('info', ADMIN_ALREADY_MESSAGE);
                } else if (adminActionState === 'pending') {
                    event.preventDefault();
                }
            });
        }

        if (adminForm) {
            adminForm.addEventListener('submit', async (event) => {
                if (adminActionState === 'offline') {
                    event.preventDefault();
                    showFlashMessage('error', ADMIN_OFFLINE_MESSAGE);
                    return;
                }
                if (adminActionState === 'already-admin') {
                    event.preventDefault();
                    showFlashMessage('info', ADMIN_ALREADY_MESSAGE);
                    return;
                }
                if (adminActionState !== 'ready') {
                    event.preventDefault();
                    return;
                }

                event.preventDefault();
                setAdminButtonState('pending', { force: true });

                try {
                    const result = await requestAdminPrivileges();
                    if (result.success) {
                        showFlashMessage('success', ADMIN_SUCCESS_MESSAGE);
                        await delay(1500);
                        await requestAgentRefresh('status');
                        await fetchAndUpdate({ allowMapUpdate: false, markOfflineOnFailure: true });
                    } else {
                        showFlashMessage('error', result.message || ADMIN_ERROR_MESSAGE);
                    }
                } finally {
                    setAdminButtonState('ready', { force: true });
                    updateAdminControlState({ force: true });
                }
            });
        }

        updateAdminControlState({ force: true });

        const accordion = document.querySelector('[data-info-accordion]');
        if (accordion) {
            const sections = accordion.querySelectorAll('details[data-info-section]');
            sections.forEach((section) => {
                section.classList.toggle('is-open', section.open);
                section.addEventListener('toggle', () => {
                    if (section.open) {
                        sections.forEach((other) => {
                            if (other !== section && other.open) {
                                other.open = false;
                            }
                        });
                        section.classList.add('is-open');
                    } else {
                        section.classList.remove('is-open');
                    }
                });
            });
        }

        document.querySelectorAll('[data-remote-actions]').forEach((form) => {
            const actions = form.querySelector('.form__actions');
            if (!actions || actions.querySelector('.remote-actions__overlay')) {
                return;
            }

            const disabledMessage = form.getAttribute('data-disabled-message')
                || DEFAULT_REMOTE_DISABLED_MESSAGE;

            const overlay = document.createElement('div');
            overlay.className = 'remote-actions__overlay';
            overlay.setAttribute('aria-hidden', 'true');
            overlay.setAttribute('role', 'button');
            overlay.tabIndex = -1;
            overlay.setAttribute('aria-label', disabledMessage);
            const srText = document.createElement('span');
            srText.className = 'sr-only';
            srText.textContent = disabledMessage;
            overlay.appendChild(srText);

            const showDisabledNotice = (event) => {
                if (!overlay.classList.contains('is-active')) {
                    return;
                }
                if (event) {
                    event.preventDefault();
                    event.stopPropagation();
                }
                showInlineAlert('error', disabledMessage, { dedupeKey: 'remote-offline' });
            };

            overlay.addEventListener('click', showDisabledNotice);
            overlay.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    showDisabledNotice(event);
                }
            });

            actions.appendChild(overlay);
            remoteActionOverlays.push({ element: overlay, message: disabledMessage });
        });

        const initialMapLink = document.querySelector('[data-map-link]');
        const initialMapIp = document.querySelector('[data-map-ip]');
        lastMapSignature = makeMapSignature(
            initialMapLink ? initialMapLink.getAttribute('href') : null,
            initialMapIp ? initialMapIp.textContent.trim() : null,
        );

        updateRefreshLocks();
        updateAdminRestrictedButtons({ force: true });
        document.querySelectorAll('[data-copy-text]').forEach((button) => {
            button.addEventListener('click', async () => {
                const text = button.getAttribute('data-copy-text') || '';
                if (!text) {
                    return;
                }
                try {
                    await navigator.clipboard.writeText(text);
                    button.classList.add('is-success');
                    button.textContent = 'Skopiowano!';
                    setTimeout(() => {
                        button.classList.remove('is-success');
                        button.textContent = 'Skopiuj';
                    }, 2000);
                } catch (error) {
                    button.textContent = 'Błąd kopiowania';
                    button.classList.add('is-error');
                    setTimeout(() => {
                        button.classList.remove('is-error');
                        button.textContent = 'Skopiuj';
                    }, 2500);
                }
            });
        });

        document.querySelectorAll('[data-credential-toggle]').forEach((button) => {
            button.addEventListener('click', () => {
                const container = button.closest('[data-credential]');
                if (!container) {
                    return;
                }

                const masked = container.querySelector('[data-credential-mask]');
                const value = container.querySelector('[data-credential-value]');
                if (!value || !masked) {
                    return;
                }

                const isHidden = value.classList.contains('is-hidden');
                if (isHidden) {
                    value.classList.remove('is-hidden');
                    masked.classList.add('is-hidden');
                    button.textContent = 'Ukryj';
                    button.setAttribute('aria-expanded', 'true');
                } else {
                    value.classList.add('is-hidden');
                    masked.classList.remove('is-hidden');
                    button.textContent = 'Pokaż';
                    button.setAttribute('aria-expanded', 'false');
                }
            });
        });

        document.querySelectorAll('button[data-confirm]').forEach((button) => {
            button.addEventListener('click', (event) => {
                if (button.disabled || button.getAttribute('aria-disabled') === 'true') {
                    event.preventDefault();
                    event.stopPropagation();
                    return;
                }
                const message = button.getAttribute('data-confirm');
                if (!message) {
                    return;
                }
                if (!window.confirm(message)) {
                    event.preventDefault();
                    event.stopPropagation();
                }
            });
        });

        const RELATIVE_UPDATE_INTERVAL = 1_000;
        let relativeTimerId = null;
        const startRelativeClock = () => {
            if (relativeTimerId) {
                window.clearTimeout(relativeTimerId);
            }
            const tick = () => {
                updateRelativeElements();
                relativeTimerId = window.setTimeout(() => {
                    if (!document.hidden) {
                        tick();
                    } else {
                        relativeTimerId = null;
                    }
                }, RELATIVE_UPDATE_INTERVAL);
            };
            tick();
        };
        const stopRelativeClock = () => {
            if (relativeTimerId) {
                window.clearTimeout(relativeTimerId);
                relativeTimerId = null;
            }
        };

        updateRelativeElements();
        startRelativeClock();

        let refreshTimerId = null;
        const scheduleRefresh = () => {
            if (refreshTimerId) {
                window.clearTimeout(refreshTimerId);
            }
            const run = async () => {
                await fetchAndUpdate({ allowMapUpdate: false, markOfflineOnFailure: true });
                if (!document.hidden) {
                    refreshTimerId = window.setTimeout(run, REFRESH_INTERVAL);
                } else {
                    refreshTimerId = null;
                }
            };
            run();
        };
        const stopRefresh = () => {
            if (refreshTimerId) {
                window.clearTimeout(refreshTimerId);
                refreshTimerId = null;
            }
        };

        scheduleRefresh();

        const manualRefresh = async () => {
            stopRefresh();
            await fetchAndUpdate({ allowMapUpdate: true, markOfflineOnFailure: true });
            scheduleRefresh();
            mediaStreamControls?.refresh?.();
        };

        document.querySelectorAll('[data-refresh-now]').forEach((button) => {
            button.addEventListener('click', () => {
                manualRefresh();
            });
        });

        const bindSectionRefresh = (selector, kind) => {
            document.querySelectorAll(selector).forEach((button) => {
                button.addEventListener('click', async () => {
                    if (button.disabled) {
                        return;
                    }
                    const originalText = button.textContent;
                    const isStatusButton = kind === 'status';
                    button.disabled = true;
                    button.textContent = 'Odświeżanie...';
                    if (isStatusButton) {
                        isStatusRefreshing = true;
                        updateRefreshLocks();
                    }
                    const queued = await requestAgentRefresh(kind);
                    if (!queued) {
                        markAgentOffline();
                    }
                    await delay(1200);
                    const success = await fetchAndUpdate({
                        allowMapUpdate: kind === 'location',
                        markOfflineOnFailure: true,
                    });
                    if (!success) {
                        markAgentOffline();
                    }
                    mediaStreamControls?.refresh?.();
                    button.textContent = originalText;
                    button.disabled = false;
                    if (isStatusButton) {
                        isStatusRefreshing = false;
                        updateRefreshLocks();
                    }
                });
            });
        };

        bindSectionRefresh('[data-refresh-status]', 'status');
        bindSectionRefresh('[data-refresh-location]', 'location');
        bindSectionRefresh('[data-refresh-hardware]', 'hardware');

        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                stopRelativeClock();
                stopRefresh();
                mediaStreamControls?.pause?.();
            } else {
                updateRelativeElements();
                if (!relativeTimerId) {
                    startRelativeClock();
                }
                if (!refreshTimerId) {
                    scheduleRefresh();
                }
                mediaStreamControls?.resume?.();
            }
        });
    });
})();

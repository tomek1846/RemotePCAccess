(function () {
    const REFRESH_INTERVAL = 10_000;
    const DEFAULT_ICE_SERVERS = [{ urls: ['stun:stun.l.google.com:19302'] }];
    const ADMIN_OFFLINE_MESSAGE = 'Agent jest niepołączony lub komputer jest wyłączony. Polecenia będą dostępne dopiero, gdy urządzenie wróci online.';
    const ADMIN_ALREADY_MESSAGE = 'Agent pracuje już z największymi uprawnieniami.';
    const ADMIN_SUCCESS_MESSAGE = 'Polecenie podniesienia uprawnień zostało wysłane do agenta.';
    const ADMIN_ERROR_MESSAGE = 'Nie udało się wysłać polecenia podniesienia uprawnień.';
    const ADMIN_REQUIRED_MESSAGE_DEFAULT = 'Aby wykonać tę akcję, agent musi działać z uprawnieniami administratora.';
    const AUTOSTART_ADMIN_REQUIRED_MESSAGE =
        'Wymagane są uprawnienia administratora, aby włączyć autostart w tym trybie. Okno zostało zamknięte.';
    const AUTOSTART_ADMIN_UNAVAILABLE_MESSAGE =
        'Autostart z uprawnieniami administratora będzie dostępny w przyszłości. Okno zostało zamknięte.';

    let adminButton = null;
    let adminActionState = 'ready';
    let adminButtonOriginalLabel = '';
    let adminButtonLocked = false;
    let lastKnownAdminValue = null;
    let mediaStreamControls = null;
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const DEFAULT_WOL_NO_SOURCES_MESSAGE = 'W sieci agentów brak komputera, który mógłby wysłać sygnał Wake-on-LAN.';
    const DEFAULT_WOL_ONLINE_MESSAGE = 'Wake-on-LAN jest dostępne tylko, gdy komputer jest offline.';
    const DEFAULT_WOL_GENERIC_MESSAGE = 'Sygnał Wake-on-LAN jest obecnie niedostępny.';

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

    const safeParseJson = (text, fallback = null) => {
        if (!text || typeof text !== 'string') {
            return fallback;
        }
        try {
            return JSON.parse(text);
        } catch (error) {
            return fallback;
        }
    };

    const normalizeUpdateEntry = (entry) => {
        if (!entry || typeof entry !== 'object') {
            return null;
        }
        const changelog = Array.isArray(entry.changelog)
            ? entry.changelog.map((line) => String(line)).filter((line) => line.trim() !== '')
            : [];
        const releasedAt = entry.released_at ? String(entry.released_at) : null;
        let releasedLabel = entry.released_label ? String(entry.released_label) : null;
        if (!releasedLabel && releasedAt) {
            const formatted = formatDateTime(releasedAt);
            if (formatted) {
                releasedLabel = formatted;
            }
        }
        return {
            id: typeof entry.id === 'number' ? entry.id : (entry.id ? Number(entry.id) : null),
            version: entry.version ? String(entry.version) : null,
            released_at: releasedAt,
            released_label: releasedLabel,
            changelog,
        };
    };

    const normalizeUpdatePayload = (payload) => {
        if (!payload || typeof payload !== 'object') {
            return {
                is_latest: true,
                requires_attention: false,
                latest: null,
                recommended: null,
                pending: [],
            };
        }

        const pending = Array.isArray(payload.pending)
            ? payload.pending.map(normalizeUpdateEntry).filter(Boolean)
            : [];

        return {
            is_latest: Boolean(payload.is_latest),
            requires_attention: Boolean(payload.requires_attention),
            latest: normalizeUpdateEntry(payload.latest),
            recommended: normalizeUpdateEntry(payload.recommended),
            pending,
        };
    };

    const rootBody = document.body;
    let currentUpdateInfo = normalizeUpdatePayload(safeParseJson(rootBody?.getAttribute('data-update-info'), null));
    const updateStatusButton = document.querySelector('[data-version-status]');
    const updateStatusLabel = updateStatusButton?.querySelector('[data-version-status-label]');
    const updateLatestLabel = document.querySelector('[data-agent-version-latest]');
    const updateModal = document.querySelector('[data-update-modal]');
    const updateModalStatusMessage = updateModal?.querySelector('[data-update-modal-status-message]');
    const updateModalRecommendedSection = updateModal?.querySelector('[data-update-modal-recommended]');
    const updateModalRecommendedText = updateModal?.querySelector('[data-update-modal-recommended-text]');
    const updateModalRecommendedList = updateModal?.querySelector('[data-update-modal-recommended-list]');
    const updateModalList = updateModal?.querySelector('[data-update-modal-list]');
    const updateModalEmpty = updateModal?.querySelector('[data-update-modal-empty]');
    const updateModalCloseButtons = updateModal ? updateModal.querySelectorAll('[data-update-modal-close]') : [];
    const UPDATE_TRIGGER_LABEL = 'Zaktualizuj do najnowszej wersji';
    const UPDATE_TRIGGER_PENDING_LABEL = 'Wysyłanie polecenia...';
    const updateCard = document.querySelector('[data-agent-update-card]');
    const updateCurrentValue = updateCard?.querySelector('[data-agent-update-current]');
    const updateTargetRow = updateCard?.querySelector('[data-agent-update-target-row]');
    const updateTargetValue = updateCard?.querySelector('[data-agent-update-target]');
    const updateTargetDate = updateCard?.querySelector('[data-agent-update-target-date]');
    const updateMessageEl = updateCard?.querySelector('[data-agent-update-message]');
    const updateOpenButton = updateCard?.querySelector('[data-agent-update-open]');
    const updateTriggerButton = updateCard?.querySelector('[data-agent-update-trigger]');
    let updateActionPending = false;

    const getCurrentAgentVersion = () => {
        const element = document.querySelector('[data-agent-version-value]');
        const text = element?.textContent?.trim();
        return text || null;
    };

    const renderUpdateModalList = (entries) => {
        if (!updateModalList || !updateModalEmpty) {
            return;
        }
        updateModalList.innerHTML = '';
        if (!entries || !entries.length) {
            updateModalList.hidden = true;
            updateModalEmpty.hidden = false;
            return;
        }
        updateModalList.hidden = false;
        updateModalEmpty.hidden = true;
        entries.forEach((entry) => {
            const card = document.createElement('article');
            card.className = 'modal-update-card';

            const header = document.createElement('header');
            header.className = 'modal-update-card__header';

            const title = document.createElement('h4');
            title.className = 'modal-update-card__title';
            title.textContent = entry.version ? `Wersja ${entry.version}` : 'Wersja —';
            header.appendChild(title);

            if (entry.released_label) {
                const meta = document.createElement('time');
                meta.className = 'modal-update-card__meta';
                if (entry.released_at) {
                    meta.setAttribute('datetime', entry.released_at);
                }
                meta.textContent = entry.released_label;
                header.appendChild(meta);
            }

            card.appendChild(header);

            if (entry.changelog && entry.changelog.length) {
                const list = document.createElement('ul');
                list.className = 'modal-update-card__list';
                entry.changelog.forEach((line) => {
                    const li = document.createElement('li');
                    li.textContent = line;
                    list.appendChild(li);
                });
                card.appendChild(list);
            } else {
                const paragraph = document.createElement('p');
                paragraph.className = 'muted';
                paragraph.textContent = 'Brak szczegółów zmian.';
                card.appendChild(paragraph);
            }

            updateModalList.appendChild(card);
        });
    };

    const renderUpdateInfo = (rawInfo) => {
        currentUpdateInfo = normalizeUpdatePayload(rawInfo);
        if (rootBody) {
            try {
                rootBody.setAttribute(
                    'data-update-info',
                    JSON.stringify(currentUpdateInfo, null, 0)
                );
            } catch (error) {
                /* ignore */
            }
            rootBody.setAttribute('data-agent-update-required', currentUpdateInfo.requires_attention ? 'true' : 'false');
        }

        const statusLabel = currentUpdateInfo.requires_attention
            ? 'Dostępna jest nowsza wersja agenta.'
            : 'Agent posiada najnowszą wersję.';
        const statusShortLabel = currentUpdateInfo.requires_attention
            ? 'Wymaga aktualizacji'
            : 'Wersja aktualna';
        const hasVersion = Boolean(document.querySelector('[data-agent-version-value]')?.textContent?.trim());

        if (updateStatusButton) {
            updateStatusButton.classList.remove('agent-version-status-button--ok', 'agent-version-status-button--outdated');
            updateStatusButton.classList.add(
                currentUpdateInfo.requires_attention
                    ? 'agent-version-status-button--outdated'
                    : 'agent-version-status-button--ok'
            );
            updateStatusButton.setAttribute('title', statusLabel);
            updateStatusButton.setAttribute('aria-label', statusLabel);
            updateStatusButton.disabled = !hasVersion;
            updateStatusButton.classList.toggle('is-disabled', !hasVersion);
        }
        if (updateStatusLabel) {
            updateStatusLabel.textContent = statusShortLabel;
        }

        if (updateLatestLabel) {
            if (currentUpdateInfo.latest && currentUpdateInfo.latest.version && !currentUpdateInfo.is_latest) {
                updateLatestLabel.textContent = `Najnowsza: ${currentUpdateInfo.latest.version}`;
                updateLatestLabel.classList.remove('is-hidden');
            } else {
                updateLatestLabel.textContent = '';
                updateLatestLabel.classList.add('is-hidden');
            }
        }

        if (updateModal) {
            updateModal.setAttribute('data-update-required', currentUpdateInfo.requires_attention ? 'true' : 'false');
        }

        if (updateModalStatusMessage) {
            updateModalStatusMessage.textContent = statusLabel;
            updateModalStatusMessage.classList.toggle('modal__feedback--warning', currentUpdateInfo.requires_attention);
            updateModalStatusMessage.classList.toggle('modal__feedback--success', !currentUpdateInfo.requires_attention);
        }

        if (updateModalRecommendedSection && updateModalRecommendedText && updateModalRecommendedList) {
            if (currentUpdateInfo.recommended && currentUpdateInfo.recommended.version && currentUpdateInfo.requires_attention) {
                updateModalRecommendedSection.hidden = false;
                const releasedLabel = currentUpdateInfo.recommended.released_label
                    ? ` (wydana ${currentUpdateInfo.recommended.released_label})`
                    : '';
                updateModalRecommendedText.textContent = `Wersja ${currentUpdateInfo.recommended.version}${releasedLabel} została oznaczona jako wymagana przez administratora.`;
                updateModalRecommendedList.innerHTML = '';
                if (currentUpdateInfo.recommended.changelog.length) {
                    currentUpdateInfo.recommended.changelog.forEach((line) => {
                        const li = document.createElement('li');
                        li.textContent = line;
                        updateModalRecommendedList.appendChild(li);
                    });
                    updateModalRecommendedList.hidden = false;
                } else {
                    updateModalRecommendedList.hidden = true;
                }
            } else {
                updateModalRecommendedSection.hidden = true;
                updateModalRecommendedText.textContent = 'Brak wymuszonej aktualizacji.';
                updateModalRecommendedList.innerHTML = '';
                updateModalRecommendedList.hidden = true;
            }
        }

        updateAgentVersionCard();
        renderUpdateModalList(currentUpdateInfo.pending);
    };

    const openUpdateModal = () => {
        if (!updateModal) {
            return;
        }
        updateModal.hidden = false;
        window.requestAnimationFrame(() => {
            updateModal.classList.add('is-open');
        });
    };

    const closeUpdateModal = () => {
        if (!updateModal) {
            return;
        }
        updateModal.classList.remove('is-open');
        window.setTimeout(() => {
            if (!updateModal.classList.contains('is-open')) {
                updateModal.hidden = true;
            }
        }, 200);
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

    const initMediaStream = () => {
        const container = document.querySelector('[data-media-stream]');
        if (!container) {
            return null;
        }

        const baseAttr = (container.getAttribute('data-media-stream-base') || '').trim();
        const signalingAttr = (container.getAttribute('data-media-stream-signaling') || '').trim();
        if (!baseAttr || !signalingAttr) {
            return null;
        }

        const tokenAttr = (container.getAttribute('data-media-stream-token') || '').trim();
        const offlineAttr = (container.getAttribute('data-media-stream-offline') || '').trim().toLowerCase();

        const videoElement = container.querySelector('[data-media-stream-video]');
        const statusElement = container.querySelector('[data-media-stream-status]');
        const monitorsContainer = container.querySelector('[data-media-stream-monitors]');
        const resolutionElement = container.querySelector('[data-media-stream-resolution]');
        const fpsElement = container.querySelector('[data-media-stream-fps]');
        const lastFrameElement = container.querySelector('[data-media-stream-last-frame]');
        const overlay = container.querySelector('[data-media-stream-overlay]');
        const overlayVideo = container.querySelector('[data-media-stream-overlay-video]');
        const overlayCloseButtons = container.querySelectorAll('[data-media-stream-overlay-close]');
        const expandButton = container.querySelector('[data-media-stream-expand]');
        const offlineIndicator = container.querySelector('[data-media-stream-offline-indicator]');

        const PREFERRED_MONITOR_KEY = 'media-stream-preferred-monitor';
        const METADATA_INTERVAL = 5000;
        const RECONNECT_DELAY = 2500;
        const ICE_POLL_INTERVAL = 4000;
        const OFFER_MISMATCH_ERROR = 'offer_mismatch';
        const OFFLINE_STATUS_MESSAGE = 'Komputer jest offline. Podgląd zostanie wznowiony automatycznie po ponownym połączeniu.';

        const parseBooleanAttr = (value) => {
            if (typeof value !== 'string') {
                return false;
            }
            const normalized = value.trim().toLowerCase();
            return ['1', 'true', 'yes', 'tak', 'on', 'offline'].includes(normalized);
        };

        const readPreferredMonitor = () => {
            try {
                return sessionStorage.getItem(PREFERRED_MONITOR_KEY);
            } catch (error) {
                return null;
            }
        };

        const storePreferredMonitor = (value) => {
            try {
                if (value) {
                    sessionStorage.setItem(PREFERRED_MONITOR_KEY, value);
                } else {
                    sessionStorage.removeItem(PREFERRED_MONITOR_KEY);
                }
            } catch (error) {
                /* Ignore storage errors. */
            }
        };

        const state = {
            baseUrl: baseAttr,
            signalingUrl: signalingAttr,
            token: tokenAttr || null,
            monitors: [],
            currentMonitor: null,
            metadataTimer: null,
            metadataInFlight: false,
            preferredMonitor: readPreferredMonitor(),
            isStreaming: false,
            isComputerOffline: parseBooleanAttr(offlineAttr),
            peerConnection: null,
            peerConnectionConfig: null,
            icePollTimer: null,
            offerId: null,
            reconnectTimer: null,
            localCandidates: [],
            sentCandidateKeys: new Set(),
            currentDescriptor: null,
        };

        let monitorKeyboardHandlerAttached = false;
        let handleOfferMismatch = () => {};

        updateOfflineIndicator(state.isComputerOffline);

        const clearTimer = (timerId) => {
            if (timerId) {
                window.clearTimeout(timerId);
            }
        };

        const clearIntervalSafe = (intervalId) => {
            if (intervalId) {
                window.clearInterval(intervalId);
            }
        };

        const setStatus = (message, { tone = 'info' } = {}) => {
            if (!statusElement) {
                return;
            }
            statusElement.classList.remove('media-stream__status--error', 'media-stream__status--warning');
            if (!message) {
                statusElement.classList.add('is-hidden');
                statusElement.textContent = '';
                return;
            }
            if (tone === 'error') {
                statusElement.classList.add('media-stream__status--error');
            } else if (tone === 'warning') {
                statusElement.classList.add('media-stream__status--warning');
            }
            statusElement.classList.remove('is-hidden');
            statusElement.textContent = message;
        };

        function updateOfflineIndicator(offline) {
            const isOffline = Boolean(offline);
            if (offlineIndicator) {
                offlineIndicator.classList.toggle('is-hidden', !isOffline);
                offlineIndicator.setAttribute('aria-hidden', isOffline ? 'false' : 'true');
            }
            container.classList.toggle('media-stream--offline', isOffline);
            if (expandButton) {
                expandButton.disabled = isOffline;
                expandButton.setAttribute('aria-hidden', isOffline ? 'true' : 'false');
                expandButton.tabIndex = isOffline ? -1 : 0;
            }
        }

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
                button.setAttribute('aria-selected', isActive ? 'true' : 'false');
                button.tabIndex = isActive ? 0 : -1;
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
            lastFrameElement.textContent = diff ? `Ostatnia aktywność: ${diff} temu` : '';
        };

        const updateMonitorMeta = (monitor) => {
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
                if (typeof monitor.refresh_hz !== 'undefined' && monitor.refresh_hz) {
                    const hzValue = Number(monitor.refresh_hz);
                    if (Number.isFinite(hzValue) && hzValue > 0) {
                        parts.push(`${hzValue.toFixed(0)} Hz`);
                    }
                }
                fpsElement.textContent = parts.join(' • ');
            }
        };

        const parseMonitorIndex = (value) => {
            if (value === null || typeof value === 'undefined') {
                return null;
            }
            if (typeof value === 'number' && Number.isFinite(value)) {
                return Math.round(value);
            }
            if (typeof value === 'string') {
                const trimmed = value.trim();
                if (trimmed === '') {
                    return null;
                }
                if (!Number.isNaN(Number(trimmed))) {
                    return Math.round(Number(trimmed));
                }
                const match = trimmed.match(/(\d+)/);
                if (match) {
                    const parsed = Number.parseInt(match[1], 10);
                    if (!Number.isNaN(parsed)) {
                        return parsed;
                    }
                }
            }
            return null;
        };

        const resolveMonitorIndex = (monitor, fallback) => {
            if (!monitor || typeof monitor !== 'object') {
                return fallback;
            }
            const candidates = [
                monitor.display_number,
                monitor.number,
                monitor.index,
                monitor.display,
                monitor.label,
                monitor.name,
            ];
            for (const candidate of candidates) {
                const parsed = parseMonitorIndex(candidate);
                if (parsed !== null) {
                    return parsed;
                }
            }
            return fallback;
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
            state.monitors.forEach((monitor, index) => {
                if (!monitor || typeof monitor !== 'object') {
                    return;
                }
                if (!monitor.id) {
                    monitor.id = String(index + 1);
                }
                const monitorId = String(monitor.id);
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'media-stream__monitor-button';
                const screenIndex = resolveMonitorIndex(monitor, index);
                const buttonLabel = `Ekran ${screenIndex}`;
                button.textContent = buttonLabel;
                button.setAttribute('data-monitor-id', monitorId);
                button.setAttribute('role', 'tab');
                button.setAttribute('aria-selected', 'false');
                button.setAttribute('aria-label', buttonLabel);
                button.tabIndex = -1;
                button.setAttribute('title', buttonLabel);
                if (monitor.primary) {
                    button.setAttribute('data-monitor-primary', 'true');
                }
                button.addEventListener('click', () => {
                    selectMonitor(monitorId, { force: true });
                });
                monitorsContainer.appendChild(button);
            });
            updateMonitorActiveState();
            ensureMonitorKeyboardNavigation();
        };

        const ensureMonitorKeyboardNavigation = () => {
            if (!monitorsContainer || monitorKeyboardHandlerAttached) {
                return;
            }
            monitorsContainer.addEventListener('keydown', (event) => {
                const { key } = event;
                const navigationalKeys = ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'];
                if (!navigationalKeys.includes(key)) {
                    return;
                }
                const buttons = Array.from(monitorsContainer.querySelectorAll('.media-stream__monitor-button'));
                if (!buttons.length) {
                    return;
                }
                const targetButton = event.target instanceof HTMLElement
                    ? event.target.closest('.media-stream__monitor-button')
                    : null;
                let index = targetButton ? buttons.indexOf(targetButton) : -1;
                if (index < 0) {
                    index = 0;
                }

                if (key === 'Home') {
                    index = 0;
                } else if (key === 'End') {
                    index = buttons.length - 1;
                } else if (key === 'ArrowLeft' || key === 'ArrowUp') {
                    index = (index - 1 + buttons.length) % buttons.length;
                } else if (key === 'ArrowRight' || key === 'ArrowDown') {
                    index = (index + 1) % buttons.length;
                }

                const nextButton = buttons[index];
                if (!nextButton) {
                    return;
                }

                event.preventDefault();
                nextButton.focus();
                if (nextButton.getAttribute('data-monitor-id') !== state.currentMonitor) {
                    nextButton.click();
                }
            });
            monitorKeyboardHandlerAttached = true;
        };

        const selectMonitor = (monitorId, { force = false, resetPreference = false } = {}) => {
            if (!monitorId) {
                state.currentMonitor = null;
                if (resetPreference) {
                    state.preferredMonitor = null;
                    storePreferredMonitor(null);
                }
                destroyPeerConnection();
                updateMonitorActiveState();
                updateMonitorMeta(null);
                updateLastFrameLabel(null);
                return;
            }
            if (!force && monitorId === state.currentMonitor && state.peerConnection) {
                return;
            }
            const monitor = state.monitors.find((item) => item && item.id === monitorId);
            if (!monitor) {
                return;
            }
            state.currentMonitor = monitorId;
            state.preferredMonitor = monitorId;
            storePreferredMonitor(monitorId);
            updateMonitorActiveState();
            updateMonitorMeta(monitor);
            if (monitor.last_frame_at) {
                updateLastFrameLabel(monitor.last_frame_at);
            }
            connectToMonitor(monitorId, { force });
        };

        const ensureMonitorSelection = (preferredId) => {
            const ids = state.monitors.map((monitor) => monitor && monitor.id).filter(Boolean);
            let nextId = null;
            if (preferredId && ids.includes(preferredId)) {
                nextId = preferredId;
            } else if (state.preferredMonitor && ids.includes(state.preferredMonitor)) {
                nextId = state.preferredMonitor;
            } else if (state.currentMonitor && ids.includes(state.currentMonitor)) {
                nextId = state.currentMonitor;
            } else if (ids.length) {
                nextId = ids[0];
            }
            if (nextId) {
                selectMonitor(nextId, { force: nextId !== state.currentMonitor });
            } else {
                selectMonitor(null, { force: true });
            }
        };

        const serializeCandidate = (candidate) => {
            if (!candidate) {
                return null;
            }
            const serialized = {
                candidate: candidate.candidate,
                sdp_mid: typeof candidate.sdpMid === 'string' ? candidate.sdpMid : null,
                sdp_mline_index: Number.isFinite(candidate.sdpMLineIndex) ? candidate.sdpMLineIndex : null,
            };
            const serverUrl = typeof candidate.serverUrl === 'string'
                ? candidate.serverUrl.trim()
                : typeof candidate.url === 'string'
                    ? candidate.url.trim()
                    : '';
            if (serverUrl) {
                serialized.server_url = serverUrl;
            }
            return serialized;
        };

        const candidateKey = (candidate) => `${candidate.sdp_mid || ''}|${candidate.sdp_mline_index ?? ''}|${candidate.candidate}|${candidate.server_url || ''}`;

        const normalizeIceServers = (descriptor) => {
            if (!descriptor || !descriptor.ice_servers) {
                return [];
            }
            const servers = Array.isArray(descriptor.ice_servers) ? descriptor.ice_servers : [];
            return servers
                .map((entry) => {
                    if (!entry || typeof entry !== 'object') {
                        return null;
                    }
                    const urlsRaw = entry.urls;
                    const urls = Array.isArray(urlsRaw)
                        ? urlsRaw
                        : typeof urlsRaw === 'string'
                            ? [urlsRaw]
                            : [];
                    const normalizedUrls = urls
                        .map((url) => (typeof url === 'string' ? url.trim() : ''))
                        .filter((url) => url);
                    if (!normalizedUrls.length) {
                        return null;
                    }
                    const server = { urls: normalizedUrls };
                    if (typeof entry.username === 'string' && entry.username.trim()) {
                        server.username = entry.username.trim();
                    }
                    const credential = typeof entry.credential === 'string' && entry.credential.trim()
                        ? entry.credential.trim()
                        : typeof entry.password === 'string' && entry.password.trim()
                            ? entry.password.trim()
                            : '';
                    if (credential) {
                        server.credential = credential;
                    }
                    if (typeof entry.credentialType === 'string' && entry.credentialType.trim()) {
                        server.credentialType = entry.credentialType.trim();
                    }
                    return server;
                })
                .filter(Boolean);
        };

        const buildPeerConnectionConfig = (descriptor) => {
            const config = {};
            const iceServers = normalizeIceServers(descriptor || {});
            if (iceServers.length) {
                config.iceServers = iceServers;
            }
            const policy = descriptor && typeof descriptor.ice_transport_policy === 'string'
                ? descriptor.ice_transport_policy.trim().toLowerCase()
                : '';
            if (['all', 'public', 'relay'].includes(policy)) {
                config.iceTransportPolicy = policy;
            }
            if (!config.iceServers || !config.iceServers.length) {
                config.iceServers = DEFAULT_ICE_SERVERS.map((server) => ({ ...server }));
            }
            return config;
        };

        const destroyPeerConnection = () => {
            clearIntervalSafe(state.icePollTimer);
            state.icePollTimer = null;
            clearTimer(state.reconnectTimer);
            state.reconnectTimer = null;
            state.offerId = null;
            state.localCandidates = [];
            state.sentCandidateKeys.clear();
            state.peerConnectionConfig = null;
            state.currentDescriptor = null;
            if (state.peerConnection) {
                try {
                    state.peerConnection.ontrack = null;
                    state.peerConnection.onicecandidate = null;
                    state.peerConnection.close();
                } catch (error) {
                    console.warn('Błąd podczas zamykania połączenia WebRTC:', error);
                }
                state.peerConnection = null;
            }
            const stopStream = (element) => {
                if (element && element.srcObject instanceof MediaStream) {
                    element.srcObject.getTracks().forEach((track) => {
                        try {
                            track.stop();
                        } catch (error) {
                            /* Ignore missing chunk. */
                        }
                    });
                    element.srcObject = null;
                    element.removeAttribute('src');
                    if (typeof element.load === 'function') {
                        element.load();
                    }
                }
            };
            stopStream(videoElement);
            stopStream(overlayVideo);
        };

        const applyStream = (stream) => {
            if (videoElement) {
                videoElement.srcObject = stream;
                videoElement.play().catch(() => {});
            }
            if (overlayVideo) {
                overlayVideo.srcObject = stream;
                overlayVideo.play().catch(() => {});
            }
            const monitor = state.monitors.find((item) => item && item.id === state.currentMonitor);
            if (monitor) {
                monitor.last_frame_at = new Date().toISOString();
                updateLastFrameLabel(monitor.last_frame_at);
            }
            setStatus('');
        };

        const scheduleMetadata = ({ delay = METADATA_INTERVAL } = {}) => {
            clearTimer(state.metadataTimer);
            if (delay <= 0) {
                state.metadataTimer = window.setTimeout(fetchMetadata, 0);
                return;
            }
            state.metadataTimer = window.setTimeout(fetchMetadata, delay);
        };

        const waitForIceGathering = (pc) => new Promise((resolve) => {
            if (!pc) {
                resolve();
                return;
            }
            if (pc.iceGatheringState === 'complete') {
                resolve();
                return;
            }
            const timeout = window.setTimeout(() => {
                pc.removeEventListener('icegatheringstatechange', handleChange);
                resolve();
            }, 2500);
            const handleChange = () => {
                if (pc.iceGatheringState === 'complete') {
                    window.clearTimeout(timeout);
                    pc.removeEventListener('icegatheringstatechange', handleChange);
                    resolve();
                }
            };
            pc.addEventListener('icegatheringstatechange', handleChange);
        });

        const submitAnswer = async (monitorId, offerId, { description, candidates }) => {
            if (!description || !description.sdp || !description.type) {
                throw new Error('Brak opisu SDP odpowiedzi.');
            }
            const payload = {
                action: 'submit_answer',
                monitor: monitorId,
                offer_id: offerId,
                answer: {
                    type: description.type,
                    sdp: description.sdp,
                },
                candidates: Array.isArray(candidates) ? candidates : [],
            };
            if (state.token) {
                payload.token = state.token;
            }
            const response = await fetch(state.signalingUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                },
                body: JSON.stringify(payload),
            });
            if (response.status === 409) {
                throw createOfferMismatchError();
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const result = await response.json().catch(() => null);
            if (result && result.success === false) {
                if (isOfferMismatchResponse(result)) {
                    throw createOfferMismatchError(result.message);
                }
                throw new Error(result.message || 'Nie można przesłać odpowiedzi.');
            }
        };

        const submitIceCandidates = async (monitorId, offerId, candidates) => {
            if (!Array.isArray(candidates) || !candidates.length) {
                return;
            }
            const payload = {
                action: 'submit_ice',
                monitor: monitorId,
                offer_id: offerId,
                origin: 'viewer',
                candidates,
            };
            if (state.token) {
                payload.token = state.token;
            }
            try {
                const response = await fetch(state.signalingUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                    },
                    body: JSON.stringify(payload),
                });
                let result = null;
                try {
                    result = await response.json();
                } catch (parseError) {
                    result = null;
                }
                if (response.status === 409 || isOfferMismatchResponse(result)) {
                    throw createOfferMismatchError(result?.message);
                }
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
            } catch (error) {
                if (isOfferMismatchError(error)) {
                    console.info('Otrzymano zdalną informację o nieaktualnej ofercie podczas wysyłania ICE. Ponawianie połączenia…');
                    handleOfferMismatch(monitorId);
                } else {
                    console.warn('Nie można przesłać kandydatów ICE:', error);
                }
            }
        };

        const pollRemoteIce = async (monitorId, offerId, target) => {
            const url = buildUrl(state.signalingUrl, {
                action: 'poll_ice',
                monitor: monitorId,
                offer_id: offerId,
                target,
                token: state.token || undefined,
                _: Date.now().toString(),
            });
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (response.status === 409) {
                throw createOfferMismatchError();
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const payload = await response.json().catch(() => null);
            if (!payload || payload.success === false) {
                if (isOfferMismatchResponse(payload)) {
                    throw createOfferMismatchError(payload?.message);
                }
                return [];
            }
            return Array.isArray(payload.candidates) ? payload.candidates : [];
        };

        const startIcePolling = (monitorId, offerId) => {
            clearIntervalSafe(state.icePollTimer);
            state.icePollTimer = window.setInterval(async () => {
                if (!state.peerConnection) {
                    return;
                }
                try {
                    const candidates = await pollRemoteIce(monitorId, offerId, 'agent');
                    candidates.forEach((candidate) => {
                        try {
                            state.peerConnection.addIceCandidate(new RTCIceCandidate({
                                candidate: candidate.candidate,
                                sdpMid: candidate.sdp_mid ?? null,
                                sdpMLineIndex: typeof candidate.sdp_mline_index === 'number' ? candidate.sdp_mline_index : undefined,
                            }));
                        } catch (error) {
                            console.warn('Nie można dodać zdalnego ICE:', error);
                        }
                    });
                } catch (error) {
                    if (isOfferMismatchError(error)) {
                        console.info('Zdalny strumień zgłosił nową ofertę. Ponawianie połączenia…');
                        handleOfferMismatch(monitorId);
                    } else {
                        console.warn('Nie można pobrać kandydatów ICE:', error);
                    }
                }
            }, ICE_POLL_INTERVAL);
        };

        const scheduleReconnect = (monitorId) => {
            clearTimer(state.reconnectTimer);
            state.reconnectTimer = window.setTimeout(() => {
                state.reconnectTimer = null;
                if (state.isStreaming && state.currentMonitor === monitorId && !document.hidden) {
                    connectToMonitor(monitorId, { force: true });
                }
            }, RECONNECT_DELAY);
        };

        const createOfferMismatchError = (message) => {
            const error = new Error(message || OFFER_MISMATCH_ERROR);
            error.code = OFFER_MISMATCH_ERROR;
            return error;
        };

        const isOfferMismatchError = (error) => {
            if (!error) {
                return false;
            }
            if (typeof error === 'string') {
                return error === OFFER_MISMATCH_ERROR;
            }
            const code = typeof error.code === 'string' ? error.code.toLowerCase() : null;
            if (code === OFFER_MISMATCH_ERROR) {
                return true;
            }
            const reason = typeof error.reason === 'string' ? error.reason.toLowerCase() : null;
            if (reason === OFFER_MISMATCH_ERROR) {
                return true;
            }
            const err = typeof error.error === 'string' ? error.error.toLowerCase() : null;
            if (err === OFFER_MISMATCH_ERROR) {
                return true;
            }
            return typeof error.message === 'string' && error.message === OFFER_MISMATCH_ERROR;
        };

        const isOfferMismatchResponse = (payload) => {
            if (!payload) {
                return false;
            }
            if (typeof payload.error === 'string' && payload.error.toLowerCase() === OFFER_MISMATCH_ERROR) {
                return true;
            }
            if (typeof payload.reason === 'string' && payload.reason.toLowerCase() === OFFER_MISMATCH_ERROR) {
                return true;
            }
            return false;
        };

        const fetchOffer = async (monitorId) => {
            const url = buildUrl(state.signalingUrl, {
                action: 'consume_offer',
                monitor: monitorId,
                token: state.token || undefined,
                _: Date.now().toString(),
            });
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const payload = await response.json().catch(() => null);
            if (!payload || payload.success === false || !payload.offer_id) {
                throw new Error(payload?.message || 'Brak aktywnej oferty.');
            }
            return payload;
        };

        const connectToMonitor = async (monitorId, { force = false } = {}) => {
            if (!monitorId) {
                destroyPeerConnection();
                return;
            }
            if (!force && state.peerConnection && state.offerId && state.currentMonitor === monitorId) {
                return;
            }
            destroyPeerConnection();
            if (state.isComputerOffline) {
                state.isStreaming = false;
                setStatus('');
                return;
            }
            setStatus('Łączenie z podglądem…');
            try {
                const payload = await fetchOffer(monitorId);
                state.offerId = payload.offer_id;
                const monitor = state.monitors.find((item) => item && item.id === monitorId) || null;
                const descriptorSource = payload && payload.descriptor && typeof payload.descriptor === 'object'
                    ? payload.descriptor
                    : null;
                const descriptor = {};
                if (descriptorSource) {
                    Object.entries(descriptorSource).forEach(([key, value]) => {
                        descriptor[key] = value;
                    });
                }
                if (monitor && typeof monitor === 'object') {
                    if (descriptor.ice_servers === undefined && Array.isArray(monitor.ice_servers)) {
                        descriptor.ice_servers = monitor.ice_servers;
                    }
                    if (descriptor.ice_transport_policy === undefined && typeof monitor.ice_transport_policy === 'string') {
                        descriptor.ice_transport_policy = monitor.ice_transport_policy;
                    }
                    if (descriptor.webrtc === undefined && monitor.webrtc) {
                        descriptor.webrtc = monitor.webrtc;
                    }
                }
                state.currentDescriptor = Object.keys(descriptor).length ? descriptor : null;
                state.peerConnectionConfig = buildPeerConnectionConfig(descriptor || {});

                const peerConnection = new RTCPeerConnection(state.peerConnectionConfig);
                state.peerConnection = peerConnection;
                state.localCandidates = [];
                state.sentCandidateKeys.clear();

                peerConnection.addEventListener('icecandidate', (event) => {
                    if (!event.candidate) {
                        return;
                    }
                    const serialized = serializeCandidate(event.candidate);
                    if (!serialized) {
                        return;
                    }
                    const key = candidateKey(serialized);
                    if (state.sentCandidateKeys.has(key)) {
                        return;
                    }
                    state.localCandidates.push(serialized);
                    state.sentCandidateKeys.add(key);
                    if (state.offerId) {
                        submitIceCandidates(monitorId, state.offerId, [serialized]);
                    }
                });

                peerConnection.addEventListener('connectionstatechange', () => {
                    const { connectionState } = peerConnection;
                    if (connectionState === 'connected') {
                        setStatus('');
                    } else if (connectionState === 'connecting') {
                        setStatus('Trwa łączenie z monitorem…');
                    } else if (['disconnected', 'failed'].includes(connectionState)) {
                        setStatus('Połączenie utracone – ponawianie…', { tone: 'warning' });
                        scheduleReconnect(monitorId);
                    }
                });

                peerConnection.addEventListener('track', (event) => {
                    const playStream = () => {
                        const [firstStream] = event.streams || [];
                        const stream = firstStream || (event.track ? new MediaStream([event.track]) : null);
                        if (stream) {
                            applyStream(stream);
                        }
                    };

                    if (event.track && (event.track.muted || event.track.readyState !== 'live')) {
                        const handleUnmute = () => {
                            event.track.removeEventListener('unmute', handleUnmute);
                            playStream();
                        };
                        event.track.addEventListener('unmute', handleUnmute);
                        return;
                    }

                    playStream();
                });

                if (!payload.offer || !payload.offer.sdp || !payload.offer.type) {
                    throw new Error('Nieprawidłowa oferta.');
                }
                await peerConnection.setRemoteDescription(new RTCSessionDescription(payload.offer));

                const answer = await peerConnection.createAnswer();
                await peerConnection.setLocalDescription(answer);
                await waitForIceGathering(peerConnection);

                const initialCandidates = state.localCandidates.slice();
                state.localCandidates = [];

                await submitAnswer(monitorId, state.offerId, {
                    description: peerConnection.localDescription,
                    candidates: initialCandidates,
                });

                if (Array.isArray(payload.candidates)) {
                    payload.candidates.forEach((candidate) => {
                        try {
                            peerConnection.addIceCandidate(new RTCIceCandidate({
                                candidate: candidate.candidate,
                                sdpMid: candidate.sdp_mid ?? null,
                                sdpMLineIndex: typeof candidate.sdp_mline_index === 'number' ? candidate.sdp_mline_index : undefined,
                            }));
                        } catch (error) {
                            console.warn('Nie można dodać kandydata ICE z oferty:', error);
                        }
                    });
                }

                startIcePolling(monitorId, state.offerId);
                setStatus('');
            } catch (error) {
                if (isOfferMismatchError(error)) {
                    console.info('Oferta strumienia uległa zmianie podczas negocjacji. Ponawianie połączenia…');
                    handleOfferMismatch(monitorId);
                } else {
                    console.warn('Nie można zestawić połączenia WebRTC:', error);
                    destroyPeerConnection();
                    setStatus('Nie można nawiązać połączenia z podglądem.', { tone: 'error' });
                    scheduleMetadata({ delay: METADATA_INTERVAL * 2 });
                }
            }
        };

        handleOfferMismatch = (monitorId) => {
            if (!monitorId || monitorId !== state.currentMonitor) {
                return;
            }
            destroyPeerConnection();
            connectToMonitor(monitorId, { force: true });
        };

        const fetchMetadata = async () => {
            if (state.metadataInFlight) {
                return;
            }
            state.metadataInFlight = true;
            try {
                const response = await fetch(buildUrl(state.baseUrl, { _: Date.now().toString() }), {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (!payload || payload.success === false) {
                    throw new Error(payload?.message || 'Brak danych strumienia');
                }

                const monitors = Array.isArray(payload.monitors) ? payload.monitors : [];
                state.monitors = monitors;
                state.isStreaming = state.isComputerOffline ? false : Boolean(payload.streaming);

                renderMonitorButtons();
                ensureMonitorSelection(state.currentMonitor || state.preferredMonitor || payload.default_monitor);

                if (state.isComputerOffline) {
                    setStatus('');
                    destroyPeerConnection();
                } else if (!state.monitors.length) {
                    setStatus('Agent nie przesyła jeszcze obrazu.', { tone: 'warning' });
                    destroyPeerConnection();
                } else if (!state.isStreaming) {
                    setStatus('Podgląd zostanie uruchomiony po zgłoszeniu się agenta.', { tone: 'warning' });
                    destroyPeerConnection();
                } else if (state.currentMonitor && !document.hidden) {
                    connectToMonitor(state.currentMonitor);
                }
            } catch (error) {
                console.warn('Nie można pobrać metadanych podglądu:', error);
                setStatus('Nie można nawiązać połączenia z podglądem.', { tone: 'error' });
                destroyPeerConnection();
                scheduleMetadata({ delay: METADATA_INTERVAL * 2 });
                return;
            } finally {
                state.metadataInFlight = false;
            }
            scheduleMetadata();
        };

        const setOffline = (offline, { silent = false } = {}) => {
            const normalized = Boolean(offline);
            const previous = state.isComputerOffline;
            updateOfflineIndicator(normalized);
            if (normalized === previous) {
                if (!silent && normalized) {
                    setStatus('');
                }
                return;
            }
            state.isComputerOffline = normalized;
            if (normalized) {
                state.isStreaming = false;
                destroyPeerConnection();
                if (!silent) {
                    setStatus('');
                }
            } else {
                if (!silent) {
                    setStatus('Nawiązywanie połączenia…');
                }
                if (!state.metadataInFlight) {
                    fetchMetadata();
                }
            }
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
            if (!overlay) {
                return;
            }
            overlay.classList.add('is-active');
            overlay.setAttribute('aria-hidden', 'false');
            if (overlayVideo && videoElement && videoElement.srcObject) {
                overlayVideo.srcObject = videoElement.srcObject;
                overlayVideo.play().catch(() => {});
            }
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

        ensureOverlayListeners();
        if (expandButton) {
            expandButton.addEventListener('click', () => {
                if (!videoElement || !videoElement.srcObject) {
                    setStatus('Podgląd wideo jest niedostępny.', { tone: 'warning' });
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

        if (state.isComputerOffline) {
            setStatus('');
        } else {
            setStatus('Nawiązywanie połączenia…');
        }
        fetchMetadata();

        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                destroyPeerConnection();
            } else if (state.isStreaming && state.currentMonitor) {
                connectToMonitor(state.currentMonitor, { force: true });
            }
        });

        return {
            pause: () => {
                clearTimer(state.metadataTimer);
                state.metadataTimer = null;
                destroyPeerConnection();
            },
            resume: () => {
                if (!state.metadataInFlight) {
                    fetchMetadata();
                }
                if (state.isStreaming && state.currentMonitor && !document.hidden) {
                    connectToMonitor(state.currentMonitor, { force: true });
                }
            },
            refresh: () => {
                if (!state.metadataInFlight) {
                    fetchMetadata();
                }
            },
            setOffline,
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

    const FLASH_AUTO_DISMISS_MS = 5000;
    const FLASH_FADE_DURATION_MS = 280;
    const flashDismissTimers = new WeakMap();

    const clearFlashDismissTimers = (element) => {
        if (!element) {
            return;
        }
        const timers = flashDismissTimers.get(element);
        if (timers?.hide) {
            window.clearTimeout(timers.hide);
        }
        if (timers?.remove) {
            window.clearTimeout(timers.remove);
        }
        flashDismissTimers.delete(element);
    };

    const scheduleFlashDismiss = (element, delay = FLASH_AUTO_DISMISS_MS) => {
        if (!element) {
            return;
        }
        const attrDelay = Number.parseInt(element.getAttribute('data-auto-dismiss') || '', 10);
        const timeout = Number.isFinite(attrDelay)
            ? Math.max(attrDelay, 0)
            : (Number.isFinite(delay) ? Math.max(delay, 0) : FLASH_AUTO_DISMISS_MS);
        clearFlashDismissTimers(element);
        element.classList.remove('is-dismissed');
        const hide = window.setTimeout(() => {
            element.classList.add('is-dismissed');
            const remove = window.setTimeout(() => {
                if (element.parentElement) {
                    element.remove();
                }
                flashDismissTimers.delete(element);
            }, FLASH_FADE_DURATION_MS);
            flashDismissTimers.set(element, { hide, remove });
        }, timeout);
        flashDismissTimers.set(element, { hide, remove: null });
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
        container.setAttribute('role', 'status');
        container.setAttribute('aria-live', 'polite');
        container.setAttribute('data-auto-dismiss', String(FLASH_AUTO_DISMISS_MS));
        container.textContent = message;
        scheduleFlashDismiss(container, FLASH_AUTO_DISMISS_MS);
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

        const userWrapper = card.querySelector('[data-status-user]');
        if (userWrapper) {
            const valueEl = ensureDataElement(userWrapper, 'data-status-user-value');
            const userName = (mergedStatus.current_user || '').toString().trim();
            setText(valueEl, userName || 'Nieokreślone');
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

    const formatWakeSummary = (count) => {
        const context = lastKnownWakeContext || {};
        const sources = Array.isArray(context.sources) ? context.sources : [];
        const agentCount = Number.isFinite(count) ? count : sources.length;
        const hasPanelSource = Boolean(context.panel_source);
        const hasAgentSources = Boolean((context.agent_sources_available ?? (agentCount > 0 && sources.length > 0)) && agentCount > 0);

        if (hasPanelSource && hasAgentSources) {
            return wakeSummaryPanelAndAgentsMessage
                .replace('%d', String(agentCount))
                .replace('{count}', String(agentCount));
        }

        if (hasPanelSource) {
            return wakeSummaryPanelMessage;
        }

        if (!hasAgentSources || agentCount <= 0) {
            return wakeSummaryEmptyMessage;
        }

        if (agentCount === 1) {
            return wakeSummarySingleMessage;
        }

        return wakeSummaryMultiMessage
            .replace('%d', String(agentCount))
            .replace('{count}', String(agentCount));
    };

    const getWakeDisabledReason = () => {
        if (currentStatusState !== 'offline') {
            return wakeDisabledOnlineMessage || DEFAULT_WOL_ONLINE_MESSAGE;
        }
        const context = lastKnownWakeContext || {};
        const sources = Array.isArray(context.sources) ? context.sources : [];
        const sourceCount = Number.isFinite(context.source_count) ? Number(context.source_count) : sources.length;
        const hasPanelSource = Boolean(context.panel_source);
        const hasAgentSources = Boolean((context.agent_sources_available ?? (sourceCount > 0 && sources.length > 0)) && sourceCount > 0);
        if (!hasAgentSources && !hasPanelSource) {
            return wakeDisabledOfflineMessage || DEFAULT_WOL_NO_SOURCES_MESSAGE;
        }
        return wakeDisabledGenericMessage || DEFAULT_WOL_GENERIC_MESSAGE;
    };

    const showWakeDisabledNotice = (event) => {
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }
        showInlineAlert('error', getWakeDisabledReason(), { dedupeKey: 'wake-disabled' });
    };

    const updateWakeControls = (computer) => {
        if (!wakeForm || !wakeButton) {
            if (computer && computer.wake_on_lan) {
                lastKnownWakeContext = computer.wake_on_lan;
            }
            return;
        }

        if (computer && computer.wake_on_lan) {
            lastKnownWakeContext = computer.wake_on_lan;
        }

        const context = lastKnownWakeContext || {};
        const sources = Array.isArray(context.sources) ? context.sources : [];
        const sourceCount = Number.isFinite(context.source_count) ? Number(context.source_count) : sources.length;
        const hasAgentSources = Boolean((context.agent_sources_available ?? (sourceCount > 0 && sources.length > 0)) && sourceCount > 0 && sources.length > 0);
        const hasPanelSource = Boolean(context.panel_source);
        const canWake = currentStatusState === 'offline' && (hasAgentSources || hasPanelSource);

        wakeButton.classList.toggle('is-disabled', !canWake);
        if (canWake) {
            wakeButton.removeAttribute('aria-disabled');
        } else {
            wakeButton.setAttribute('aria-disabled', 'true');
        }

        const available = hasAgentSources || hasPanelSource;
        wakeForm.setAttribute('data-wol-available', available ? 'true' : 'false');
        wakeForm.setAttribute('data-wol-source-count', String(sourceCount));
        wakeForm.setAttribute('data-wol-panel-source', hasPanelSource ? 'true' : 'false');

        if (wakeSummaryEl) {
            wakeSummaryEl.textContent = formatWakeSummary(sourceCount);
        }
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

    const createLockComputerButton = () => {
        const wrapper = document.createElement('div');
        wrapper.className = 'lock-control';
        wrapper.setAttribute('data-lock-computer-form', '');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn--primary';
        button.textContent = 'Zablokuj komputer';
        button.setAttribute('data-lock-modal-open', '');
        button.disabled = !canManageLocks;
        button.addEventListener('click', () => {
            if (button.disabled || button.getAttribute('aria-disabled') === 'true') {
                return;
            }
            const modal = document.querySelector('[data-lock-modal]');
            if (modal && typeof modal.__lockModalOpen === 'function') {
                modal.__lockModalOpen();
            }
        });
        wrapper.appendChild(button);
        return wrapper;
    };

    const createUnlockComputerForm = () => {
        const form = document.createElement('form');
        form.method = 'post';
        form.className = 'lock-control';
        form.setAttribute('data-lock-computer-unlock', '');
        const actionInput = document.createElement('input');
        actionInput.type = 'hidden';
        actionInput.name = 'form_action';
        actionInput.value = 'unlock_computer_lock';
        form.appendChild(actionInput);
        const button = document.createElement('button');
        button.type = 'submit';
        button.className = 'btn btn--danger';
        button.textContent = 'Odblokuj komputer';
        button.disabled = !canManageLocks;
        form.appendChild(button);
        return form;
    };

    const updateToggleLockForm = (form, { locked, lockLabel, unlockLabel }) => {
        if (!form) {
            return;
        }
        const input = form.querySelector('input[name="target_state"]');
        if (input) {
            input.value = locked ? 'unlock' : 'lock';
        }
        const button = form.querySelector('button');
        if (button) {
            button.textContent = locked ? unlockLabel : lockLabel;
            button.disabled = !canManageLocks;
        }
    };

    const updateLockControls = (locks) => {
        if (!lockControlsContainer) {
            return;
        }
        const state = locks || {};
        const mouseLocked = Boolean(state.mouse_locked);
        const keyboardLocked = Boolean(state.keyboard_locked);
        const computerLocked = Boolean(state.computer_locked);

        const mouseForm = lockControlsContainer.querySelector('[data-lock-mouse-form]');
        const keyboardForm = lockControlsContainer.querySelector('[data-lock-keyboard-form]');
        updateToggleLockForm(mouseForm, {
            locked: mouseLocked,
            lockLabel: 'Zablokuj myszkę',
            unlockLabel: 'Odblokuj myszkę',
        });
        updateToggleLockForm(keyboardForm, {
            locked: keyboardLocked,
            lockLabel: 'Zablokuj klawiaturę',
            unlockLabel: 'Odblokuj klawiaturę',
        });

        let lockForm = lockControlsContainer.querySelector('[data-lock-computer-form]');
        let unlockForm = lockControlsContainer.querySelector('[data-lock-computer-unlock]');
        if (computerLocked) {
            if (!unlockForm) {
                const replacement = createUnlockComputerForm();
                if (lockForm && lockForm.parentElement === lockControlsContainer) {
                    lockControlsContainer.replaceChild(replacement, lockForm);
                } else {
                    lockControlsContainer.appendChild(replacement);
                }
                unlockForm = replacement;
                lockForm = null;
            }
            const button = unlockForm?.querySelector('button');
            if (button) {
                button.disabled = !canManageLocks;
            }
        } else {
            if (!lockForm) {
                const replacement = createLockComputerButton();
                if (unlockForm && unlockForm.parentElement === lockControlsContainer) {
                    lockControlsContainer.replaceChild(replacement, unlockForm);
                } else {
                    lockControlsContainer.appendChild(replacement);
                }
                lockForm = replacement;
                unlockForm = null;
            }
            const button = lockForm?.querySelector('button');
            if (button) {
                button.disabled = !canManageLocks;
            }
        }

        lastKnownLocks = {
            mouse_locked: mouseLocked,
            keyboard_locked: keyboardLocked,
            computer_locked: computerLocked,
            overlay: state.overlay ?? null,
            reported_at: state.reported_at ?? null,
        };

        const modalSubmit = document.querySelector('[data-lock-modal-form] button[type="submit"]');
        if (modalSubmit) {
            modalSubmit.disabled = !canManageLocks;
        }
    };

    const updateAgentInfo = (computer) => {
        if (computer && typeof computer === 'object') {
            const updatesPayload = computer.updates || (computer.agent && computer.agent.updates);
            if (updatesPayload && typeof updatesPayload === 'object') {
                renderUpdateInfo(updatesPayload);
            }
        }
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

        updateAgentVersionCard();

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
        applyAutostartState(autostartValue, adminValue);
    };

    function parseBooleanAttr(value) {
        if (value === null || typeof value === 'undefined' || value === '') {
            return null;
        }
        const normalized = String(value).trim().toLowerCase();
        if (normalized === 'true' || normalized === '1' || normalized === 'yes') {
            return true;
        }
        if (normalized === 'false' || normalized === '0' || normalized === 'no') {
            return false;
        }
        return null;
    }

    function determineAutostartDescriptor(enabled, isAdmin) {
        let state = 'unknown';
        let label = 'Brak danych o autostarcie.';
        let mode = null;

        if (enabled === true && isAdmin === true) {
            state = 'admin';
            label = 'Tryb „Autostart Admin” jest włączony – agent uruchomi się z uprawnieniami administratora.';
            mode = 'admin';
        } else if (enabled === true) {
            state = 'user';
            label = 'Tryb „Autostart Non-Admin” jest włączony – agent uruchomi się po zalogowaniu standardowego użytkownika.';
            mode = 'user';
        } else if (enabled === false) {
            state = 'disabled';
            label = 'Brak autostartu. Wybierz preferowany tryb i zapisz ustawienia.';
            mode = 'disabled';
        }

        return { state, label, mode };
    }

    function applyAutostartState(enabled, isAdmin) {
        if (typeof enabled !== 'boolean') {
            enabled = enabled === true ? true : (enabled === false ? false : null);
        }
        if (typeof isAdmin !== 'boolean') {
            isAdmin = isAdmin === true ? true : (isAdmin === false ? false : null);
        }

        lastKnownAutostartEnabled = enabled;
        lastKnownAutostartAdmin = isAdmin;

        if (isAdmin === true) {
            lastKnownAdminValue = true;
        } else if (isAdmin === false) {
            lastKnownAdminValue = false;
        }

        const descriptor = determineAutostartDescriptor(enabled, isAdmin);
        let inferredMode = descriptor.mode;
        if (!inferredMode) {
            inferredMode = descriptor.state === 'disabled' ? 'disabled' : 'user';
        }
        lastKnownAutostartMode = inferredMode;
        lastKnownAutostartState = descriptor.state || 'unknown';

        if (autostartModal) {
            autostartModal.setAttribute('data-autostart-enabled', enabled === null ? '' : (enabled ? 'true' : 'false'));
            autostartModal.setAttribute('data-autostart-admin', isAdmin === null ? '' : (isAdmin ? 'true' : 'false'));
            autostartModal.setAttribute('data-autostart-state', descriptor.state);
        }

        if (autostartStatusEl) {
            autostartStatusEl.textContent = descriptor.label;
            autostartStatusEl.setAttribute('data-autostart-status-state', descriptor.state);
            autostartStatusEl.classList.remove('modal__feedback--success', 'modal__feedback--error', 'modal__feedback--info');
            if (descriptor.state === 'admin' || descriptor.state === 'user') {
                autostartStatusEl.classList.add('modal__feedback--success');
            } else if (descriptor.state === 'disabled') {
                autostartStatusEl.classList.add('modal__feedback--error');
            } else {
                autostartStatusEl.classList.add('modal__feedback--info');
            }
        }

        updateAutostartAdminAvailability();
        syncAutostartRadios();
        updateAutostartCardsState(descriptor.state);
        updateAutostartControls();
    }

    function syncAutostartRadios() {
        if (!autostartForm) {
            return;
        }
        const inputs = autostartForm.querySelectorAll('input[name="autostart_mode"]');
        let mode = lastKnownAutostartMode;
        if (!mode) {
            mode = lastKnownAutostartState === 'disabled' ? 'disabled' : 'user';
        }
        if (mode === 'admin' && autostartAdminOption && autostartAdminOption.disabled) {
            mode = lastKnownAutostartState === 'disabled' ? 'disabled' : 'user';
        }

        let matched = false;
        inputs.forEach((input) => {
            const isMatch = input.value === mode;
            input.checked = isMatch;
            if (isMatch) {
                matched = true;
            }
        });

        if (!matched) {
            const preferred = lastKnownAutostartState === 'disabled' ? 'disabled' : 'user';
            const fallback = autostartForm.querySelector(`input[name="autostart_mode"][value="${preferred}"]`)
                || autostartForm.querySelector('input[name="autostart_mode"][value="user"]');
            if (fallback && !fallback.checked) {
                fallback.checked = true;
            }
        }
    }

    function updateAutostartCardsState(state) {
        if (!autostartCards || autostartCards.size === 0) {
            return;
        }

        const normalized = typeof state === 'string' ? state.toLowerCase() : 'unknown';
        const knownStates = ['admin', 'user', 'disabled'];
        const isKnown = knownStates.includes(normalized);

        autostartCards.forEach((card, key) => {
            const { element, chip } = card;
            if (!element) {
                return;
            }

            element.classList.remove('is-active', 'is-inactive', 'is-unknown');

            if (!isKnown) {
                element.classList.add('is-unknown');
                if (chip) {
                    chip.textContent = 'Brak danych';
                }
                return;
            }

            const isActive = key === normalized;
            element.classList.add(isActive ? 'is-active' : 'is-inactive');
            if (chip) {
                chip.textContent = isActive ? 'Aktywny' : 'Nieaktywny';
            }
        });
    }

    function updateAutostartAdminAvailability() {
        if (!autostartAdminOption || !autostartAdminOptionWrapper) {
            return;
        }

        const hasAdminPrivileges = lastKnownAdminValue === true;
        autostartAdminOption.disabled = !hasAdminPrivileges;
        autostartAdminOptionWrapper.classList.toggle('modal-option--disabled', !hasAdminPrivileges);

        if (!hasAdminPrivileges) {
            autostartAdminOptionWrapper.setAttribute('aria-disabled', 'true');
            autostartAdminOptionWrapper.tabIndex = 0;
            autostartAdminOption.checked = false;
            const alreadyChecked = autostartForm
                ? autostartForm.querySelector('input[name="autostart_mode"]:checked')
                : null;
            if (!alreadyChecked || alreadyChecked.value === 'admin') {
                const preferred = lastKnownAutostartState === 'disabled' ? 'disabled' : 'user';
                const preferredFallback = autostartForm
                    ? autostartForm.querySelector(`input[name="autostart_mode"][value="${preferred}"]`)
                    : null;
                const defaultFallback = autostartForm
                    ? autostartForm.querySelector('input[name="autostart_mode"][value="user"]')
                    : null;
                const target = preferredFallback || defaultFallback;
                if (target && !target.checked) {
                    target.checked = true;
                }
            }
        } else {
            autostartAdminOptionWrapper.removeAttribute('aria-disabled');
            autostartAdminOptionWrapper.removeAttribute('tabindex');
        }
    }

    function updateAutostartControls() {
        if (!autostartModal) {
            return;
        }
        if (!isAutostartSubmitting && autostartSubmitButton) {
            autostartSubmitButton.disabled = remoteActionsDisabled;
            autostartSubmitButton.textContent = AUTOSTART_SUBMIT_LABEL;
        }
        if (!isAutostartChecking && autostartCheckButton) {
            autostartCheckButton.disabled = currentStatusState === 'offline';
            autostartCheckButton.textContent = AUTOSTART_CHECK_LABEL;
        }
        updateAutostartAdminAvailability();
    }

    function setAutostartFeedback(type, message) {
        if (!autostartFeedbackEl) {
            return;
        }
        autostartFeedbackEl.classList.remove('modal__feedback--success', 'modal__feedback--error', 'modal__feedback--info', 'is-hidden');
        if (!message) {
            autostartFeedbackEl.textContent = '';
            autostartFeedbackEl.classList.add('is-hidden');
            return;
        }
        const normalizedType = type === 'error' ? 'error' : (type === 'success' ? 'success' : 'info');
        autostartFeedbackEl.classList.add(`modal__feedback--${normalizedType}`);
        autostartFeedbackEl.textContent = message;
    }

    function setAutostartSubmitting(pending) {
        isAutostartSubmitting = pending;
        if (autostartSubmitButton) {
            autostartSubmitButton.disabled = pending || remoteActionsDisabled;
            autostartSubmitButton.textContent = pending ? AUTOSTART_SUBMIT_PENDING_LABEL : AUTOSTART_SUBMIT_LABEL;
        }
        if (autostartForm) {
            autostartForm.querySelectorAll('input[name="autostart_mode"]').forEach((input) => {
                input.disabled = pending;
            });
        }
        if (!pending) {
            updateAutostartControls();
        }
    }

    function openAutostartModal() {
        if (!autostartModal) {
            return;
        }
        setAutostartFeedback(null, '');
        syncAutostartRadios();
        autostartModal.hidden = false;
        window.requestAnimationFrame(() => {
            autostartModal.classList.add('is-open');
        });
    }

    function closeAutostartModal() {
        if (!autostartModal) {
            return;
        }
        autostartModal.classList.remove('is-open');
        window.setTimeout(() => {
            if (!autostartModal.classList.contains('is-open')) {
                autostartModal.hidden = true;
            }
        }, 200);
    }

    async function configureAutostart() {
        if (!autostartForm) {
            return;
        }
        const body = document.body;
        const url = body.getAttribute('data-autostart-url');
        const applicationId = body.getAttribute('data-application-id');
        if (!url || !applicationId) {
            return;
        }

        const selected = autostartForm.querySelector('input[name="autostart_mode"]:checked');
        const mode = selected ? selected.value : 'user';

        if (mode === 'admin') {
            closeAutostartModal();
            if (lastKnownAdminValue === true) {
                showInlineAlert('info', AUTOSTART_ADMIN_UNAVAILABLE_MESSAGE, {
                    dedupeKey: 'autostart-admin-unavailable',
                });
            } else {
                showInlineAlert('error', AUTOSTART_ADMIN_REQUIRED_MESSAGE, {
                    dedupeKey: 'autostart-admin-required',
                });
            }
            return;
        }

        setAutostartFeedback('info', 'Wysyłam polecenie do agenta...');
        setAutostartSubmitting(true);

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    application_id: applicationId,
                    operation: 'configure',
                    mode,
                }),
            });

            let payload = null;
            try {
                payload = await response.json();
            } catch (error) {
                payload = null;
            }

            if (!response.ok) {
                const message = payload && payload.message ? payload.message : 'Nie udało się wysłać polecenia.';
                setAutostartFeedback('error', message);
                showInlineAlert('error', message, { dedupeKey: 'autostart-configure' });
                return;
            }

            const message = payload && payload.message ? payload.message : 'Polecenie zostało wysłane do agenta.';
            setAutostartFeedback('success', message);
            showInlineAlert('success', message, { dedupeKey: 'autostart-configure' });

            isStatusRefreshing = true;
            updateRefreshLocks();
            await delay(1500);
            await fetchAndUpdate({ allowMapUpdate: false, markOfflineOnFailure: true });
        } catch (error) {
            console.warn('Nie udało się wysłać polecenia autostartu:', error);
            setAutostartFeedback('error', 'Nie udało się wysłać polecenia. Spróbuj ponownie.');
            showInlineAlert('error', 'Nie udało się wysłać polecenia. Spróbuj ponownie.', { dedupeKey: 'autostart-configure' });
        } finally {
            isStatusRefreshing = false;
            updateRefreshLocks();
            setAutostartSubmitting(false);
        }
    }

    const triggerAgentUpdate = async () => {
        const body = document.body;
        if (!body || updateActionPending) {
            return;
        }
        const url = body.getAttribute('data-agent-update-url');
        const applicationId = body.getAttribute('data-application-id');
        if (!url || !applicationId) {
            return;
        }

        updateActionPending = true;
        updateAgentVersionCard();

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    application_id: applicationId,
                }),
            });

            let payload = null;
            try {
                payload = await response.json();
            } catch (error) {
                payload = null;
            }

            if (response.ok && payload && payload.success !== false) {
                const message = payload.message || 'Polecenie aktualizacji zostało wysłane do agenta.';
                showFlashMessage('success', message);
                await delay(1200);
                await requestAgentRefresh('status');
                await fetchAndUpdate({ allowMapUpdate: false, markOfflineOnFailure: true });
            } else {
                const message = payload && payload.message
                    ? payload.message
                    : 'Nie udało się wysłać polecenia aktualizacji.';
                showFlashMessage('error', message);
            }
        } catch (error) {
            console.warn('Nie udało się wysłać żądania aktualizacji agenta:', error);
            showFlashMessage('error', 'Nie udało się nawiązać połączenia z serwerem.');
        } finally {
            updateActionPending = false;
            updateAgentVersionCard();
        }
    };

    async function refreshAutostartStatus() {
        const body = document.body;
        const url = body.getAttribute('data-autostart-url');
        const applicationId = body.getAttribute('data-application-id');
        if (!url || !applicationId) {
            return;
        }

        if (currentStatusState === 'offline') {
            const message = 'Agent jest offline. Nie można pobrać statusu autostartu.';
            setAutostartFeedback('error', message);
            showInlineAlert('error', message, { dedupeKey: 'autostart-offline' });
            return;
        }

        if (autostartCheckButton) {
            autostartCheckButton.disabled = true;
            autostartCheckButton.textContent = AUTOSTART_CHECK_PENDING_LABEL;
        }
        isAutostartChecking = true;
        setAutostartFeedback('info', 'Weryfikuję status autostartu...');
        isStatusRefreshing = true;
        updateRefreshLocks();

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    application_id: applicationId,
                    operation: 'status',
                }),
            });

            let payload = null;
            try {
                payload = await response.json();
            } catch (error) {
                payload = null;
            }

            if (!response.ok) {
                const message = payload && payload.message ? payload.message : 'Nie udało się pobrać statusu autostartu.';
                setAutostartFeedback('error', message);
                showInlineAlert('error', message, { dedupeKey: 'autostart-status' });
            } else if (payload && payload.autostart) {
                const info = payload.autostart;
                const enabled = typeof info.enabled === 'boolean' ? info.enabled : null;
                const admin = typeof info.is_admin === 'boolean' ? info.is_admin : null;
                applyAutostartState(enabled, admin);
                if (info.label) {
                    setAutostartFeedback('success', info.label);
                } else {
                    setAutostartFeedback('success', 'Wysłano prośbę o aktualizację statusu.');
                }
            } else {
                setAutostartFeedback('info', 'Wysłano prośbę o aktualizację statusu.');
            }

            await delay(1500);
            const refreshed = await fetchAndUpdate({ allowMapUpdate: false, markOfflineOnFailure: true });
            if (!refreshed) {
                setAutostartFeedback('error', 'Nie udało się odświeżyć danych z agenta.');
            }
        } catch (error) {
            console.warn('Nie można pobrać statusu autostartu:', error);
            setAutostartFeedback('error', 'Nie udało się połączyć z serwerem.');
            showInlineAlert('error', 'Nie udało się połączyć z serwerem.', { dedupeKey: 'autostart-status' });
        } finally {
            isStatusRefreshing = false;
            isAutostartChecking = false;
            updateRefreshLocks();
            if (autostartCheckButton) {
                autostartCheckButton.disabled = currentStatusState === 'offline';
                autostartCheckButton.textContent = AUTOSTART_CHECK_LABEL;
            }
        }
    }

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
        const cpuValue = normalizeHardwareValue(hardware.cpu || fallback.cpu) || 'Brak danych';
        const gpuValue = normalizeHardwareValue(hardware.gpu || fallback.gpu) || 'Brak danych';
        let ramValue = hardware.ram || formatRam(hardware.ram_mb ?? fallback.ram_mb);
        if (!ramValue && (hardware.ram_mb ?? fallback.ram_mb) == null) {
            ramValue = 'Nieokreślono';
        }
        ramValue = normalizeHardwareValue(ramValue) || 'Brak danych';
        const osLabel = normalizeHardwareValue(
            hardware.os || [hardware.os_name, hardware.os_version].filter(Boolean).join(' ') ||
            [fallback.os_name, fallback.os_version].filter(Boolean).join(' ')
        ) || 'Brak danych';

        const monitors = normalizeMonitors(hardware.monitors || fallback.monitors);
        let monitorCount = hardware.monitor_count ?? fallback.monitor_count;
        if ((monitorCount === null || typeof monitorCount === 'undefined') && monitors.length) {
            monitorCount = monitors.length;
        }
        const monitorLabel = monitorCount != null ? formatMonitorCount(monitorCount) : null;
        const monitorValue = monitorLabel
            ? (() => {
                const details = formatMonitorDetails(monitors);
                return details ? `${monitorLabel}: ${details}` : monitorLabel;
            })()
            : 'Brak danych';

        const rows = [
            ['System operacyjny', osLabel],
            ['Procesor', cpuValue],
            ['Grafika', gpuValue],
            ['RAM', ramValue],
            ['Monitory', monitorValue],
        ];

        container.innerHTML = '';

        const filteredRows = rows.filter(([, value]) => typeof value === 'string' && value.trim() !== '');

        if (filteredRows.length) {
            filteredRows.forEach(([label, value]) => {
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
            lastKnownWakeContext = computer.wake_on_lan || null;
            updateLockControls(computer.locks || null);
            const status = payload.status || computer.status || {};

            updateTopbar(computer);
            updateStatusCard(status);
            updateLocation(computer);
            updateMap(computer, { allowFrameUpdate: allowMapUpdate });
            updateAgentInfo(computer);
            updateHardware(computer);
            updateWakeControls(computer);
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
                    persist: true,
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
    let lastKnownLocks = null;
    let activeLocationSource = 'ip';

    const otherRefreshButtons = [];
    const remoteActionButtons = [];
    const remoteActionOverlays = [];
    const adminRestrictedButtons = new Map();
    let remoteActionsDisabled = false;
    let wakeForm = null;
    let wakeButton = null;
    let wakeSummaryEl = null;
    let wakeDisabledOfflineMessage = DEFAULT_WOL_NO_SOURCES_MESSAGE;
    let wakeDisabledOnlineMessage = DEFAULT_WOL_ONLINE_MESSAGE;
    let wakeDisabledGenericMessage = DEFAULT_WOL_GENERIC_MESSAGE;
    let wakeSummaryEmptyMessage = DEFAULT_WOL_NO_SOURCES_MESSAGE;
    let wakeSummarySingleMessage = 'Dostępny 1 komputer w tej sieci może wysłać sygnał Wake-on-LAN.';
    let wakeSummaryMultiMessage = 'Dostępne komputery w tej sieci: {count}.';
    let wakeSummaryPanelMessage = 'Panel może wysłać sygnał Wake-on-LAN do tego komputera.';
    let wakeSummaryPanelAndAgentsMessage = 'Panel oraz dostępne komputery w tej sieci: {count}.';
    let lastKnownWakeContext = null;

    const getUpdateTargetEntry = () => {
        const recommended = currentUpdateInfo?.recommended;
        const latest = currentUpdateInfo?.latest;
        if (recommended && recommended.version) {
            if (currentUpdateInfo.requires_attention) {
                return recommended;
            }
            if (!latest || recommended.version !== latest.version) {
                return recommended;
            }
        }
        if (latest && latest.version) {
            return latest;
        }
        return null;
    };

    const updateAgentVersionCard = () => {
        if (!updateCard) {
            return;
        }

        const currentVersion = getCurrentAgentVersion();
        if (updateCurrentValue) {
            updateCurrentValue.textContent = currentVersion || 'brak danych';
        }

        const targetEntry = getUpdateTargetEntry();
        const updateAvailable = Boolean(
            targetEntry && targetEntry.version
            && (!currentUpdateInfo.is_latest || currentUpdateInfo.requires_attention)
        );

        if (updateTargetRow) {
            if (targetEntry && targetEntry.version) {
                updateTargetRow.hidden = false;
                if (updateTargetValue) {
                    updateTargetValue.textContent = targetEntry.version;
                }
                if (updateTargetDate) {
                    if (targetEntry.released_label) {
                        updateTargetDate.textContent = `Wydana ${targetEntry.released_label}`;
                        updateTargetDate.classList.remove('is-hidden');
                    } else {
                        updateTargetDate.textContent = '';
                        updateTargetDate.classList.add('is-hidden');
                    }
                }
            } else {
                updateTargetRow.hidden = true;
                if (updateTargetValue) {
                    updateTargetValue.textContent = '';
                }
                if (updateTargetDate) {
                    updateTargetDate.textContent = '';
                    updateTargetDate.classList.add('is-hidden');
                }
            }
        }

        if (updateMessageEl) {
            let message = 'Agent posiada najnowszą wersję.';
            if (currentUpdateInfo.requires_attention && currentUpdateInfo.recommended?.version) {
                message = `Aktualizacja do wersji ${currentUpdateInfo.recommended.version} została oznaczona jako wymagana.`;
            } else if (updateAvailable && targetEntry?.version) {
                message = `Dostępna jest aktualizacja do wersji ${targetEntry.version}.`;
            }
            updateMessageEl.textContent = message;
        }

        if (updateOpenButton) {
            const enableOpen = Boolean(targetEntry && targetEntry.version);
            updateOpenButton.hidden = !enableOpen;
            updateOpenButton.classList.toggle('is-disabled', !enableOpen);
            updateOpenButton.disabled = !enableOpen;
        }

        if (updateTriggerButton) {
            const shouldEnable = updateAvailable && !remoteActionsDisabled && !updateActionPending;
            updateTriggerButton.disabled = !shouldEnable;
            updateTriggerButton.classList.toggle('is-disabled', !shouldEnable);
            updateTriggerButton.textContent = updateActionPending ? UPDATE_TRIGGER_PENDING_LABEL : UPDATE_TRIGGER_LABEL;
        }
    };

    const canManageLocks = document.body?.getAttribute('data-can-manage') === 'true';
    const lockControlsContainer = document.querySelector('[data-lock-controls]');

    const AUTOSTART_SUBMIT_LABEL = 'Zapisz ustawienia';
    const AUTOSTART_SUBMIT_PENDING_LABEL = 'Zapisywanie...';
    const AUTOSTART_CHECK_LABEL = 'Sprawdź status';
    const AUTOSTART_CHECK_PENDING_LABEL = 'Sprawdzanie...';

    let autostartModal = null;
    let autostartForm = null;
    let autostartStatusEl = null;
    let autostartFeedbackEl = null;
    let autostartSubmitButton = null;
    let autostartCheckButton = null;
    let autostartAdminOption = null;
    let autostartAdminOptionWrapper = null;
    let autostartCards = new Map();
    let isAutostartSubmitting = false;
    let isAutostartChecking = false;
    let lastKnownAutostartEnabled = null;
    let lastKnownAutostartAdmin = null;
    let lastKnownAutostartMode = null;
    let lastKnownAutostartState = 'unknown';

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
        updateAutostartControls();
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

        updateLockControls(lastKnownLocks);
        updateAgentVersionCard();
        updateWakeControls(lastKnownComputer);
    };

    const setStatusState = (state) => {
        if (!state) {
            return;
        }
        const normalized = String(state).toLowerCase();
        const previous = currentStatusState;
        if (mediaStreamControls && typeof mediaStreamControls.setOffline === 'function') {
            const changed = normalized !== previous;
            mediaStreamControls.setOffline(normalized === 'offline', { silent: !changed });
        }
        if (normalized === previous) {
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
        updateWakeControls(lastKnownComputer);
    };

    ready(() => {
        const body = document.body;
        if (!body) {
            return;
        }

        wakeForm = document.querySelector('[data-wol-form]');
        if (wakeForm) {
            wakeButton = wakeForm.querySelector('[data-wol-trigger]');
            wakeSummaryEl = wakeForm.querySelector('[data-wol-summary]');
            const attrOffline = (wakeForm.getAttribute('data-wol-disabled-message-offline') || '').trim();
            const attrOnline = (wakeForm.getAttribute('data-wol-disabled-message-online') || '').trim();
            const attrGeneric = (wakeForm.getAttribute('data-wol-disabled-message-generic') || '').trim();
            const attrSummaryEmpty = (wakeForm.getAttribute('data-wol-summary-empty') || '').trim();
            const attrSummarySingle = (wakeForm.getAttribute('data-wol-summary-single') || '').trim();
            const attrSummaryMulti = (wakeForm.getAttribute('data-wol-summary-multi') || '').trim();
            const attrSummaryPanel = (wakeForm.getAttribute('data-wol-summary-panel') || '').trim();
            const attrSummaryPanelAgents = (wakeForm.getAttribute('data-wol-summary-panel-agents') || '').trim();
            if (attrOffline) { wakeDisabledOfflineMessage = attrOffline; }
            if (attrOnline) { wakeDisabledOnlineMessage = attrOnline; }
            if (attrGeneric) { wakeDisabledGenericMessage = attrGeneric; }
            if (attrSummaryEmpty) { wakeSummaryEmptyMessage = attrSummaryEmpty; }
            if (attrSummarySingle) { wakeSummarySingleMessage = attrSummarySingle; }
            if (attrSummaryMulti) { wakeSummaryMultiMessage = attrSummaryMulti; }
            if (attrSummaryPanel) { wakeSummaryPanelMessage = attrSummaryPanel; }
            if (attrSummaryPanelAgents) { wakeSummaryPanelAndAgentsMessage = attrSummaryPanelAgents; }

            if (wakeButton) {
                wakeButton.addEventListener('click', (event) => {
                    if (wakeButton.classList.contains('is-disabled')) {
                        showWakeDisabledNotice(event);
                    }
                });
            }

            wakeForm.addEventListener('submit', (event) => {
                if (wakeButton && wakeButton.classList.contains('is-disabled')) {
                    showWakeDisabledNotice(event);
                }
            });
        }

        const initialWakeAttr = body.getAttribute('data-wol');
        if (initialWakeAttr) {
            try {
                const parsedWake = JSON.parse(initialWakeAttr);
                if (parsedWake && typeof parsedWake === 'object') {
                    lastKnownWakeContext = parsedWake;
                }
            } catch (error) {
                lastKnownWakeContext = null;
            }
        }

        if (!lastKnownComputer) {
            lastKnownComputer = {};
        }
        if (lastKnownWakeContext) {
            lastKnownComputer.wake_on_lan = lastKnownWakeContext;
        }
        updateWakeControls(lastKnownComputer);

        updateAgentVersionCard();

        renderUpdateInfo(currentUpdateInfo);

        const updateModalTriggers = document.querySelectorAll('[data-update-modal-trigger]');
        const handleUpdateModalTrigger = (event) => {
            if (event) {
                event.preventDefault();
            }
            if (updateStatusButton && updateStatusButton.disabled) {
                return;
            }
            openUpdateModal();
        };
        updateModalTriggers.forEach((trigger) => {
            if (!(trigger instanceof HTMLElement)) {
                return;
            }
            trigger.addEventListener('click', (event) => {
                if (trigger.hasAttribute('disabled') || trigger.classList.contains('is-disabled')) {
                    return;
                }
                handleUpdateModalTrigger(event);
            });
        });

        if (updateOpenButton) {
            updateOpenButton.addEventListener('click', (event) => {
                event.preventDefault();
                openUpdateModal();
            });
        }

        if (updateTriggerButton) {
            updateTriggerButton.addEventListener('click', async (event) => {
                event.preventDefault();
                if (updateTriggerButton.disabled || updateActionPending) {
                    return;
                }
                await triggerAgentUpdate();
            });
            remoteActionButtons.push(updateTriggerButton);
        }

        if (updateModal) {
            updateModalCloseButtons.forEach((button) => {
                button.addEventListener('click', () => {
                    closeUpdateModal();
                });
            });
        }

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && updateModal && updateModal.classList.contains('is-open')) {
                closeUpdateModal();
            }
        });

        document.querySelectorAll('[data-auto-dismiss]').forEach((element) => {
            scheduleFlashDismiss(element);
        });

        autostartModal = document.querySelector('[data-autostart-modal]');
        if (autostartModal) {
            autostartForm = autostartModal.querySelector('[data-autostart-form]');
            autostartStatusEl = autostartModal.querySelector('[data-autostart-status]');
            autostartFeedbackEl = autostartModal.querySelector('[data-autostart-feedback]');
            autostartSubmitButton = autostartModal.querySelector('[data-autostart-submit]');
            autostartCheckButton = autostartModal.querySelector('[data-autostart-check]');
            if (autostartForm) {
                autostartAdminOption = autostartForm.querySelector('[data-autostart-admin-input]');
                autostartAdminOptionWrapper = autostartForm.querySelector('[data-autostart-admin-option]');
                if (autostartAdminOptionWrapper) {
                    const handleBlockedSelection = (event) => {
                        if (!autostartAdminOption || !autostartAdminOption.disabled) {
                            return;
                        }
                        if (event) {
                            event.preventDefault();
                            event.stopPropagation();
                        }
                        closeAutostartModal();
                        showInlineAlert('error', AUTOSTART_ADMIN_REQUIRED_MESSAGE, {
                            dedupeKey: 'autostart-admin-required',
                        });
                    };
                    autostartAdminOptionWrapper.addEventListener('click', handleBlockedSelection);
                    autostartAdminOptionWrapper.addEventListener('keydown', (event) => {
                        const key = event.key;
                        if (['Enter', ' ', 'Space', 'Spacebar'].includes(key)) {
                            handleBlockedSelection(event);
                        }
                    });
                }
            }
            autostartCards = new Map();
            autostartModal.querySelectorAll('[data-autostart-card]').forEach((element) => {
                const key = (element.getAttribute('data-autostart-card') || '').toLowerCase();
                if (!key) {
                    return;
                }
                const chip = element.querySelector('[data-autostart-card-status]');
                autostartCards.set(key, { element, chip });
            });
            autostartModal.querySelectorAll('[data-autostart-close]').forEach((element) => {
                element.addEventListener('click', () => {
                    closeAutostartModal();
                });
            });
            autostartModal.addEventListener('click', (event) => {
                if (event.target === autostartModal) {
                    closeAutostartModal();
                }
            });
            updateAutostartCardsState(lastKnownAutostartState);
        }

        const autostartToggle = document.querySelector('[data-agent-autostart-toggle]');
        if (autostartToggle && autostartModal) {
            autostartToggle.addEventListener('click', () => {
                if (autostartToggle.disabled || autostartToggle.classList.contains('is-disabled')) {
                    return;
                }
                openAutostartModal();
            });
        }

        if (autostartSubmitButton) {
            autostartSubmitButton.addEventListener('click', () => {
                if (!autostartSubmitButton.disabled) {
                    configureAutostart();
                }
            });
        }

        if (autostartCheckButton) {
            autostartCheckButton.addEventListener('click', () => {
                if (!autostartCheckButton.disabled) {
                    refreshAutostartStatus();
                }
            });
        }

        const initialAutostartEnabled = parseBooleanAttr(body.getAttribute('data-agent-autostart-enabled'));
        const initialAutostartAdmin = parseBooleanAttr(body.getAttribute('data-agent-autostart-admin'));
        applyAutostartState(initialAutostartEnabled, initialAutostartAdmin);

        const hasHomeAccessAttr = (body.getAttribute('data-home-access') || '').toLowerCase();
        const hasHomeAccess = hasHomeAccessAttr === 'true' || hasHomeAccessAttr === '';
        if (!hasHomeAccess) {
            return;
        }
        const bodyState = (body.getAttribute('data-status-state') || '').toLowerCase();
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

        mediaStreamControls = initMediaStream();
        if (mediaStreamControls && typeof mediaStreamControls.setOffline === 'function') {
            mediaStreamControls.setOffline(currentStatusState === 'offline', { silent: true });
        }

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

        const panelDrawers = document.querySelectorAll('[data-panel-drawer]');
        panelDrawers.forEach((drawer) => {
            if (!(drawer instanceof HTMLDetailsElement)) {
                return;
            }
            const detailsElement = drawer;
            const updateState = () => {
                detailsElement.classList.toggle('is-open', detailsElement.open);
            };
            updateState();
            detailsElement.addEventListener('toggle', updateState);
        });

        document.querySelectorAll('[data-stop-drawer-toggle]').forEach((element) => {
            ['click', 'keydown'].forEach((eventName) => {
                element.addEventListener(eventName, (event) => {
                    if (eventName === 'keydown') {
                        const key = event.key;
                        if (key !== 'Enter' && key !== ' ') {
                            return;
                        }
                    }
                    event.stopPropagation();
                });
            });
        });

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

        const setupLoginModal = () => {
            const modal = document.querySelector('[data-login-modal]');
            if (!modal) {
                return;
            }

            const form = modal.querySelector('[data-login-modal-form]');
            const submitButton = modal.querySelector('[data-login-modal-submit]');
            const usernameInput = form?.querySelector('input[name="login_username"]') ?? null;
            const userSelect = form?.querySelector('[data-login-user-select]') ?? null;
            const manualSection = form?.querySelector('[data-login-user-manual]') ?? null;
            const secretInput = form?.querySelector('input[name="login_secret"]') ?? null;
            const secretRadios = form ? Array.from(form.querySelectorAll('input[name="login_secret_type"]')) : [];
            const openers = document.querySelectorAll('[data-login-modal-open]');
            const closers = modal.querySelectorAll('[data-login-modal-close]');
            const overlay = modal.querySelector('.modal__overlay');
            let pending = false;

            const setPending = (value) => {
                pending = value;
                if (submitButton) {
                    submitButton.disabled = value;
                    submitButton.textContent = value ? 'Logowanie...' : 'Zaloguj użytkownika';
                }
            };

            const updateManualState = (focusManual = false) => {
                if (!usernameInput) {
                    return;
                }
                if (!userSelect) {
                    usernameInput.readOnly = false;
                    usernameInput.required = true;
                    if (manualSection) {
                        manualSection.classList.remove('is-hidden');
                    }
                    return;
                }

                const selection = userSelect.value;
                if (selection && selection !== '__manual__') {
                    usernameInput.value = selection;
                    usernameInput.readOnly = true;
                    usernameInput.required = false;
                    if (manualSection) {
                        manualSection.classList.add('is-hidden');
                    }
                } else if (selection === '__manual__') {
                    if (manualSection) {
                        manualSection.classList.remove('is-hidden');
                    }
                    usernameInput.readOnly = false;
                    usernameInput.required = true;
                    if (focusManual) {
                        requestAnimationFrame(() => usernameInput.focus());
                    }
                } else {
                    usernameInput.value = '';
                    usernameInput.readOnly = true;
                    usernameInput.required = false;
                    if (manualSection) {
                        manualSection.classList.add('is-hidden');
                    }
                }
            };

            const updateSecretState = () => {
                if (!secretInput) {
                    return;
                }
                const selected = secretRadios.find((radio) => radio.checked)?.value || 'password';
                const requiresSecret = selected !== 'none';
                secretInput.required = requiresSecret;
                secretInput.disabled = !requiresSecret;
                if (!requiresSecret) {
                    secretInput.value = '';
                }
            };

            const closeModal = () => {
                if (pending) {
                    return;
                }
                modal.hidden = true;
                modal.classList.remove('is-active');
                if (form) {
                    form.reset();
                }
                updateManualState();
                updateSecretState();
                setPending(false);
            };

            const openModal = () => {
                if (remoteActionsDisabled) {
                    showInlineAlert('error', DEFAULT_REMOTE_DISABLED_MESSAGE, { dedupeKey: 'remote-offline' });
                    return;
                }
                if (form) {
                    form.reset();
                }
                updateManualState();
                updateSecretState();
                modal.hidden = false;
                modal.classList.add('is-active');
                if (userSelect) {
                    userSelect.focus();
                } else if (usernameInput) {
                    usernameInput.focus();
                }
            };

            openers.forEach((opener) => {
                opener.addEventListener('click', (event) => {
                    event.preventDefault();
                    openModal();
                });
            });

            closers.forEach((closer) => {
                closer.addEventListener('click', (event) => {
                    event.preventDefault();
                    closeModal();
                });
            });

            if (overlay) {
                overlay.addEventListener('click', (event) => {
                    event.preventDefault();
                    closeModal();
                });
            }

            modal.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    closeModal();
                }
            });

            if (userSelect) {
                userSelect.addEventListener('change', () => {
                    updateManualState(userSelect.value === '__manual__');
                });
            } else if (usernameInput) {
                usernameInput.required = true;
            }

            if (secretRadios.length > 0) {
                secretRadios.forEach((radio) => {
                    radio.addEventListener('change', () => updateSecretState());
                });
            }

            if (form) {
                form.addEventListener('submit', () => {
                    if (pending) {
                        return;
                    }
                    if (userSelect && userSelect.value && userSelect.value !== '__manual__' && usernameInput) {
                        usernameInput.value = userSelect.value;
                    } else if (usernameInput && !usernameInput.readOnly) {
                        usernameInput.value = usernameInput.value.trim();
                    }
                    setPending(true);
                });
            }

            updateManualState();
            updateSecretState();
        };

        const setupLockModal = () => {
            const modal = document.querySelector('[data-lock-modal]');
            if (!modal) {
                return;
            }

            const form = modal.querySelector('[data-lock-modal-form]');
            const messageInput = form?.querySelector('#lock_message') ?? null;
            const linesContainer = form?.querySelector('[data-lock-lines]') ?? null;
            const addLineButton = form?.querySelector('[data-lock-add-line]') ?? null;
            const textColorInput = form?.querySelector('[data-lock-text-color]') ?? null;
            const messageFontSizeInput = form?.querySelector('[data-lock-message-font-size]') ?? null;
            const lineFontSizeInput = form?.querySelector('[data-lock-line-font-size]') ?? null;
            const backgroundModeSelect = form?.querySelector('[data-lock-background-mode]') ?? null;
            const backgroundColorInput = form?.querySelector('[data-lock-background-color]') ?? null;
            const solidColorWrapper = form?.querySelector('[data-lock-solid-color]') ?? null;
            const backgroundSettingElements = form
                ? Array.from(form.querySelectorAll('[data-lock-background-settings]'))
                : [];
            const backgroundDisabledHint = form?.querySelector('[data-lock-background-disabled]') ?? null;
            const gradientSection = form?.querySelector('[data-lock-gradient-section]') ?? null;
            const gradientTypeSelect = form?.querySelector('[data-lock-gradient-type]') ?? null;
            const gradientStartInput = form?.querySelector('[data-lock-gradient-start]') ?? null;
            const gradientEndInput = form?.querySelector('[data-lock-gradient-end]') ?? null;
            const gradientAngleInput = form?.querySelector('[data-lock-gradient-angle]') ?? null;
            const imageModeOptions = form ? Array.from(form.querySelectorAll('[data-lock-image-option]')) : [];
            const imageUploadWrapper = form?.querySelector('[data-lock-image-upload]') ?? null;
            const imageUrlWrapper = form?.querySelector('[data-lock-image-url]') ?? null;
            const imageFileInput = form?.querySelector('input[name="lock_image_file"]') ?? null;
            const imageUrlInput = imageUrlWrapper ? imageUrlWrapper.querySelector('input[name="lock_image_url"]') : null;

            const preview = modal.querySelector('[data-lock-preview-target]');
            const previewMessage = modal.querySelector('[data-lock-preview-message]');
            const previewLines = modal.querySelector('[data-lock-preview-lines]');
            const previewImage = modal.querySelector('[data-lock-preview-image]');
            const overlayLayer = modal.querySelector('[data-lock-preview-overlay]');

            const DEFAULT_IMAGE_OVERLAY_COLOR = '#0f172a';
            const DEFAULT_IMAGE_OVERLAY_OPACITY = 55;
            const DEFAULT_MESSAGE_FONT_SIZE = 42;
            const DEFAULT_LINE_FONT_SIZE = 24;
            const MESSAGE_FONT_MIN = 16;
            const MESSAGE_FONT_MAX = 120;
            const LINE_FONT_MIN = 10;
            const LINE_FONT_MAX = 72;

            if (!form || !linesContainer || !preview || !previewMessage || !previewLines) {
                return;
            }

            const openers = document.querySelectorAll('[data-lock-modal-open]');
            const closers = modal.querySelectorAll('[data-lock-modal-close]');
            const overlay = modal.querySelector('.modal__overlay');

            let uploadPreviewData = null;
            let initialBackgroundOpacity = null;
            let initialBackgroundColor = null;
            let initialBackgroundOpacityProvided = false;
            let initialBackgroundColorProvided = false;
            try {
                const initialOverlayAttr = modal.getAttribute('data-lock-initial-overlay');
                if (initialOverlayAttr) {
                    const parsed = JSON.parse(initialOverlayAttr);
                    if (parsed && typeof parsed === 'object') {
                        if (parsed.image && typeof parsed.image === 'object') {
                            if (parsed.image.mode === 'upload' && typeof parsed.image.data_uri === 'string') {
                                uploadPreviewData = parsed.image.data_uri;
                            }
                            if (
                                parsed.image.mode === 'url'
                                && typeof parsed.image.url === 'string'
                                && imageUrlInput
                                && !imageUrlInput.value
                            ) {
                                imageUrlInput.value = parsed.image.url;
                            }
                        }
                        if (parsed.background && typeof parsed.background === 'object') {
                            const bg = parsed.background;
                            if (typeof bg.opacity === 'number') {
                                initialBackgroundOpacity = bg.opacity;
                                initialBackgroundOpacityProvided = true;
                            }
                            if (typeof bg.color === 'string' && bg.color.trim() !== '') {
                                initialBackgroundColor = bg.color.trim();
                                initialBackgroundColorProvided = true;
                            }
                        }
                    }
                }
            } catch (error) {
                uploadPreviewData = null;
                initialBackgroundOpacity = null;
                initialBackgroundColor = null;
                initialBackgroundOpacityProvided = false;
                initialBackgroundColorProvided = false;
            }

            if (backgroundColorInput && !initialBackgroundColorProvided && !initialBackgroundColor) {
                initialBackgroundColor = backgroundColorInput.value;
            }

            const MAX_LINES = 6;

            const getLineInputs = () => Array.from(linesContainer.querySelectorAll('input[name="lock_extra_text[]"]'));

            const createLine = (value) => {
                const wrapper = document.createElement('div');
                wrapper.className = 'lock-modal__line';
                wrapper.setAttribute('data-lock-line', '');
                const input = document.createElement('input');
                input.type = 'text';
                input.name = 'lock_extra_text[]';
                input.maxLength = 200;
                input.value = value || '';
                input.placeholder = 'Dodaj dodatkowy komunikat';
                const removeButton = document.createElement('button');
                removeButton.type = 'button';
                removeButton.className = 'btn btn--ghost btn--small';
                removeButton.setAttribute('data-lock-remove-line', '');
                removeButton.setAttribute('aria-label', 'Usuń');
                removeButton.textContent = '×';
                wrapper.appendChild(input);
                wrapper.appendChild(removeButton);
                return wrapper;
            };

            const ensureAtLeastOneLine = () => {
                if (linesContainer.children.length === 0) {
                    const emptyLine = createLine('');
                    linesContainer.appendChild(emptyLine);
                }
            };

            let currentImageSource = null;

            const applyPreviewImage = () => {
                if (!previewImage) {
                    return;
                }
                if (currentImageSource) {
                    previewImage.hidden = false;
                    previewImage.style.backgroundImage = `url(${currentImageSource})`;
                } else {
                    previewImage.hidden = true;
                    previewImage.style.backgroundImage = '';
                }
            };

            const getActiveImageMode = () => imageModeOptions.find((radio) => radio.checked)?.value || 'none';

            const normalizeHexColor = (value, fallback = DEFAULT_IMAGE_OVERLAY_COLOR) => {
                const candidate = (value || '').toString().trim();
                if (!candidate) {
                    return fallback;
                }
                let normalized = candidate.startsWith('#') ? candidate.slice(1) : candidate;
                if (normalized.length === 3) {
                    normalized = normalized
                        .split('')
                        .map((char) => char + char)
                        .join('');
                }
                if (!/^[0-9a-fA-F]{6}$/.test(normalized)) {
                    return fallback;
                }
                return `#${normalized.toLowerCase()}`;
            };

            const hexToRgba = (hex, alpha) => {
                const normalized = normalizeHexColor(hex, DEFAULT_IMAGE_OVERLAY_COLOR).slice(1);
                const r = Number.parseInt(normalized.slice(0, 2), 16);
                const g = Number.parseInt(normalized.slice(2, 4), 16);
                const b = Number.parseInt(normalized.slice(4, 6), 16);
                const clampedAlpha = Math.min(Math.max(alpha, 0), 1);
                return `rgba(${r}, ${g}, ${b}, ${clampedAlpha.toFixed(2)})`;
            };

            const clampNumber = (value, min, max, fallback) => {
                if (!Number.isFinite(value)) {
                    return fallback;
                }
                if (value < min) {
                    return min;
                }
                if (value > max) {
                    return max;
                }
                return value;
            };

            const getMessageFontSize = () => {
                const raw = messageFontSizeInput ? Number.parseInt(messageFontSizeInput.value, 10) : Number.NaN;
                return clampNumber(raw, MESSAGE_FONT_MIN, MESSAGE_FONT_MAX, DEFAULT_MESSAGE_FONT_SIZE);
            };

            const getLineFontSize = () => {
                const raw = lineFontSizeInput ? Number.parseInt(lineFontSizeInput.value, 10) : Number.NaN;
                return clampNumber(raw, LINE_FONT_MIN, LINE_FONT_MAX, DEFAULT_LINE_FONT_SIZE);
            };

            const updateBackgroundVisibility = () => {
                const imageActive = getActiveImageMode() !== 'none';
                const mode = backgroundModeSelect?.value === 'gradient' ? 'gradient' : 'solid';
                backgroundSettingElements.forEach((element) => {
                    if (imageActive) {
                        element.setAttribute('hidden', '');
                    } else {
                        element.removeAttribute('hidden');
                    }
                });
                if (solidColorWrapper) {
                    if (imageActive || mode === 'gradient') {
                        solidColorWrapper.setAttribute('hidden', '');
                    } else {
                        solidColorWrapper.removeAttribute('hidden');
                    }
                }
                if (gradientSection) {
                    if (!imageActive && mode === 'gradient') {
                        gradientSection.removeAttribute('hidden');
                    } else {
                        gradientSection.setAttribute('hidden', '');
                    }
                }
                if (backgroundDisabledHint) {
                    backgroundDisabledHint.hidden = !imageActive;
                }
            };

            const updateOverlay = () => {
                if (!overlayLayer) {
                    return;
                }
                const imageActive = getActiveImageMode() !== 'none';
                overlayLayer.style.opacity = '1';
                if (imageActive) {
                    const colorCandidate = initialBackgroundColorProvided
                        ? initialBackgroundColor
                        : (initialBackgroundColor || backgroundColorInput?.value);
                    const baseColor = normalizeHexColor(colorCandidate, DEFAULT_IMAGE_OVERLAY_COLOR);
                    const opacityValue = Number.isFinite(Number(initialBackgroundOpacity))
                        ? Number(initialBackgroundOpacity)
                        : DEFAULT_IMAGE_OVERLAY_OPACITY;
                    const normalizedOpacity = Math.max(0, Math.min(opacityValue, 100)) / 100;
                    overlayLayer.style.background = hexToRgba(baseColor, normalizedOpacity);
                    return;
                }
                const mode = backgroundModeSelect?.value === 'gradient' ? 'gradient' : 'solid';
                if (mode === 'gradient') {
                    const type = gradientTypeSelect?.value === 'radial' ? 'radial' : 'linear';
                    const start = gradientStartInput?.value || '#ffffff';
                    const end = gradientEndInput?.value || start;
                    if (type === 'radial') {
                        overlayLayer.style.background = `radial-gradient(circle, ${start}, ${end})`;
                    } else {
                        const angleRaw = Number.parseInt(gradientAngleInput?.value, 10);
                        const angle = Number.isFinite(angleRaw) ? ((angleRaw % 360) + 360) % 360 : 0;
                        overlayLayer.style.background = `linear-gradient(${angle}deg, ${start}, ${end})`;
                    }
                } else {
                    const color = backgroundColorInput?.value || '#ffffff';
                    overlayLayer.style.background = color;
                }
            };

            const refreshPreview = () => {
                const message = messageInput ? messageInput.value.trim() : '';
                previewMessage.textContent = message || 'Komputer został zablokowany przez Administratora';
                previewLines.innerHTML = '';
                getLineInputs().forEach((input) => {
                    const value = input.value.trim();
                    if (value) {
                        const li = document.createElement('li');
                        li.textContent = value;
                        previewLines.appendChild(li);
                    }
                });
                const messageFontSize = getMessageFontSize();
                const lineFontSize = getLineFontSize();
                previewMessage.style.fontSize = `${messageFontSize}px`;
                previewLines.style.fontSize = `${lineFontSize}px`;
                preview.style.color = textColorInput?.value || '#111827';
                applyPreviewImage();
                updateOverlay();
            };

            const updateBackgroundMode = () => {
                updateBackgroundVisibility();
                refreshPreview();
            };

            const updateImagePreview = (mode) => {
                const active = mode || imageModeOptions.find((radio) => radio.checked)?.value || 'none';
                if (active === 'none') {
                    currentImageSource = null;
                    applyPreviewImage();
                    return;
                }
                if (active === 'url') {
                    const url = imageUrlInput?.value.trim();
                    currentImageSource = url || null;
                    applyPreviewImage();
                    return;
                }
                if (active === 'upload') {
                    const file = imageFileInput?.files?.[0] ?? null;
                    if (file) {
                        const reader = new FileReader();
                        reader.addEventListener('load', () => {
                            if (typeof reader.result === 'string') {
                                currentImageSource = reader.result;
                                applyPreviewImage();
                                refreshPreview();
                            }
                        });
                        reader.readAsDataURL(file);
                        return;
                    }
                    currentImageSource = uploadPreviewData || null;
                    applyPreviewImage();
                }
            };

            const updateImageModeUI = () => {
                const active = imageModeOptions.find((radio) => radio.checked)?.value || 'none';
                if (active !== 'none') {
                    if (!initialBackgroundOpacityProvided) {
                        initialBackgroundOpacity = DEFAULT_IMAGE_OVERLAY_OPACITY;
                    }
                    if (!initialBackgroundColorProvided) {
                        initialBackgroundColor = DEFAULT_IMAGE_OVERLAY_COLOR;
                    }
                }
                if (imageUploadWrapper) {
                    if (active === 'upload') {
                        imageUploadWrapper.removeAttribute('hidden');
                    } else {
                        imageUploadWrapper.setAttribute('hidden', '');
                    }
                }
                if (imageUrlWrapper) {
                    if (active === 'url') {
                        imageUrlWrapper.removeAttribute('hidden');
                    } else {
                        imageUrlWrapper.setAttribute('hidden', '');
                    }
                }
                updateBackgroundVisibility();
                updateImagePreview(active);
                refreshPreview();
            };

            const resetFormToDefaults = () => {
                if (!form) {
                    return;
                }
                form.reset();
                delete form.dataset.lockSubmitting;
                if (linesContainer) {
                    linesContainer.innerHTML = '';
                    ensureAtLeastOneLine();
                }
                if (imageFileInput) {
                    imageFileInput.value = '';
                }
                if (imageUrlInput) {
                    imageUrlInput.value = '';
                }
                uploadPreviewData = null;
                currentImageSource = null;
                initialBackgroundOpacity = null;
                initialBackgroundColor = null;
                initialBackgroundOpacityProvided = false;
                initialBackgroundColorProvided = false;
                updateImageModeUI();
            };

            const openModal = () => {
                resetFormToDefaults();
                modal.hidden = false;
                window.requestAnimationFrame(() => {
                    modal.classList.add('is-open');
                });
            };

            const closeModal = () => {
                modal.classList.remove('is-open');
                window.setTimeout(() => {
                    if (!modal.classList.contains('is-open')) {
                        modal.hidden = true;
                    }
                }, 200);
            };

            modal.__lockModalOpen = openModal;
            modal.__lockModalClose = closeModal;

            let lockSubmitButton = null;
            let lockSubmitLabel = 'Zastosuj blokadę';
            if (form) {
                lockSubmitButton = form.querySelector('button[type="submit"]');
                if (lockSubmitButton && lockSubmitButton.textContent) {
                    lockSubmitLabel = lockSubmitButton.textContent;
                }
                if (lockSubmitButton) {
                    lockSubmitButton.disabled = !canManageLocks || remoteActionsDisabled;
                }
                form.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    if (form.dataset.lockSubmitting === 'true') {
                        return;
                    }
                    form.dataset.lockSubmitting = 'true';
                    if (lockSubmitButton) {
                        lockSubmitButton.disabled = true;
                        lockSubmitButton.textContent = 'Wysyłanie...';
                    }
                    try {
                        const formData = new FormData(form);
                        formData.set('form_action', 'lock_computer_apply');
                        const response = await fetch(window.location.href, {
                            method: 'POST',
                            body: formData,
                            redirect: 'follow',
                        });
                        const finalUrl = response.url || '';
                        let notice = null;
                        let error = null;
                        try {
                            const parsedUrl = new URL(finalUrl, window.location.origin);
                            notice = parsedUrl.searchParams.get('notice');
                            error = parsedUrl.searchParams.get('error');
                        } catch (parseError) {
                            notice = null;
                            error = null;
                        }
                        if (!response.ok || error) {
                            let message = 'Nie udało się wysłać blokady komputera. Spróbuj ponownie.';
                            if (error === 'manage-locked') {
                                message = 'Zarządzanie tym komputerem jest zablokowane.';
                            } else if (error === 'lock-config-invalid') {
                                message = 'Konfiguracja ekranu blokady jest nieprawidłowa. Sprawdź wprowadzone dane.';
                            }
                            showFlashMessage('error', message);
                            return;
                        }
                        if (!notice || notice === 'computer-lock-queued') {
                            showFlashMessage('success', 'Konfiguracja blokady komputera została wysłana do agenta.');
                        }
                        if (typeof modal.__lockModalClose === 'function') {
                            modal.__lockModalClose();
                        }
                        await fetchAndUpdate({ allowMapUpdate: false, markOfflineOnFailure: true });
                    } catch (error) {
                        console.error('Nie udało się wysłać blokady komputera:', error);
                        showFlashMessage('error', 'Nie udało się wysłać blokady komputera. Spróbuj ponownie.');
                    } finally {
                        if (lockSubmitButton) {
                            lockSubmitButton.disabled = !canManageLocks || remoteActionsDisabled;
                            lockSubmitButton.textContent = lockSubmitLabel;
                        }
                        delete form.dataset.lockSubmitting;
                    }
                });
            }

            resetFormToDefaults();

            openers.forEach((button) => {
                button.addEventListener('click', () => {
                    if (button.disabled || button.getAttribute('aria-disabled') === 'true') {
                        return;
                    }
                    openModal();
                });
            });

            closers.forEach((button) => {
                button.addEventListener('click', () => {
                    closeModal();
                });
            });

            if (overlay) {
                overlay.addEventListener('click', () => {
                    closeModal();
                });
            }

            modal.addEventListener('click', (event) => {
                if (event.target === modal) {
                    closeModal();
                }
            });

            if (messageInput) {
                messageInput.addEventListener('input', refreshPreview);
            }
            if (textColorInput) {
                textColorInput.addEventListener('input', refreshPreview);
            }
            if (messageFontSizeInput) {
                messageFontSizeInput.addEventListener('input', refreshPreview);
            }
            if (lineFontSizeInput) {
                lineFontSizeInput.addEventListener('input', refreshPreview);
            }
            if (backgroundModeSelect) {
                backgroundModeSelect.addEventListener('change', updateBackgroundMode);
            }
            if (backgroundColorInput) {
                backgroundColorInput.addEventListener('input', refreshPreview);
            }
            if (gradientTypeSelect) {
                gradientTypeSelect.addEventListener('change', refreshPreview);
            }
            if (gradientStartInput) {
                gradientStartInput.addEventListener('input', refreshPreview);
            }
            if (gradientEndInput) {
                gradientEndInput.addEventListener('input', refreshPreview);
            }
            if (gradientAngleInput) {
                gradientAngleInput.addEventListener('input', refreshPreview);
            }

            imageModeOptions.forEach((radio) => {
                radio.addEventListener('change', updateImageModeUI);
            });

            if (imageFileInput) {
                imageFileInput.addEventListener('change', () => {
                    uploadPreviewData = null;
                    updateImagePreview();
                    refreshPreview();
                });
            }
            if (imageUrlInput) {
                imageUrlInput.addEventListener('input', () => {
                    updateImagePreview();
                    refreshPreview();
                });
            }

            linesContainer.addEventListener('input', (event) => {
                if (event.target && event.target.matches('input[name="lock_extra_text[]"]')) {
                    refreshPreview();
                }
            });

            linesContainer.addEventListener('click', (event) => {
                const removeButton = event.target?.closest('[data-lock-remove-line]');
                if (!removeButton) {
                    return;
                }
                const line = removeButton.closest('[data-lock-line]');
                if (!line) {
                    return;
                }
                if (linesContainer.children.length <= 1) {
                    const input = line.querySelector('input[name="lock_extra_text[]"]');
                    if (input) {
                        input.value = '';
                        refreshPreview();
                    }
                    return;
                }
                line.remove();
                refreshPreview();
            });

            if (addLineButton) {
                addLineButton.addEventListener('click', () => {
                    if (linesContainer.children.length >= MAX_LINES) {
                        return;
                    }
                    const line = createLine('');
                    linesContainer.appendChild(line);
                    const input = line.querySelector('input');
                    if (input) {
                        input.focus();
                    }
                    refreshPreview();
                });
            }
        };

        setupLoginModal();
        setupLockModal();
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

(function () {
    const REFRESH_INTERVAL = 10_000;

    const rawBasePath = document.body?.dataset?.baseUrl || '';
    const basePath = (() => {
        if (!rawBasePath || rawBasePath === '/') {
            return '';
        }
        return rawBasePath.replace(/\/+$/, '');
    })();

    const toAbsoluteUrl = (path = '') => {
        if (!path) {
            return basePath || '/';
        }
        if (/^[a-z]+:/i.test(path) || path.startsWith('//')) {
            return path;
        }
        const normalized = path.replace(/^\/+/, '');
        if (!normalized) {
            return basePath || '/';
        }
        if (!basePath) {
            return `/${normalized}`;
        }
        return `${basePath}/${normalized}`;
    };

    const bindCardNavigation = (card) => {
        if (!card || !(card instanceof HTMLElement)) {
            return;
        }
        const detailUrl = card.getAttribute('data-detail-url');
        if (!detailUrl) {
            return;
        }
        if (card.dataset.detailNavBound === 'true') {
            return;
        }
        card.dataset.detailNavBound = 'true';
        card.addEventListener('click', (event) => {
            if (!document.body.classList.contains('layout--preview')) {
                return;
            }
            if (event.defaultPrevented) {
                return;
            }
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            const target = event.target instanceof Element ? event.target.closest('a, button') : null;
            if (target) {
                return;
            }
            event.preventDefault();
            window.location.href = toAbsoluteUrl(detailUrl);
        });
    };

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

        if (!parts.length) {
            parts.push('0s');
        }

        return parts.slice(0, 3).join(' ');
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
        if (element) {
            element.classList.toggle('is-hidden', !visible);
        }
    };

    const setText = (element, text) => {
        if (element) {
            element.textContent = text || '';
        }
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

    ready(() => {
        startLiveClock();
        let currentCsrf = document.body.getAttribute('data-csrf') || '';
        const updateCsrfToken = (value) => {
            if (typeof value === 'string' && value) {
                currentCsrf = value;
                document.body.setAttribute('data-csrf', value);
            }
        };

        const viewPreferenceEndpoint = document.body.getAttribute('data-view-preference-url') || '';
        let currentViewMode = (document.body.getAttribute('data-view-mode') || 'list').toLowerCase();
        if (currentViewMode !== 'preview') {
            currentViewMode = 'list';
        }
        document.body.setAttribute('data-view-mode', currentViewMode);
        document.body.classList.toggle('layout--preview', currentViewMode === 'preview');

        const viewToggleButtons = document.querySelectorAll('[data-view-mode]');

        const updateViewToggleButtons = () => {
            viewToggleButtons.forEach((button) => {
                const mode = (button.getAttribute('data-view-mode') || '').toLowerCase();
                const isActive = mode === currentViewMode;
                button.classList.toggle('is-active', isActive);
                button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });
        };

        const persistViewMode = async (mode) => {
            if (!viewPreferenceEndpoint) {
                return;
            }
            try {
                const response = await fetch(toAbsoluteUrl(viewPreferenceEndpoint), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                    },
                    body: JSON.stringify({
                        view_mode: mode,
                        csrf: currentCsrf,
                    }),
                });
                if (response.status === 401) {
                    window.location.href = toAbsoluteUrl('login.php');
                    return;
                }
                let payload = null;
                try {
                    payload = await response.json();
                } catch (error) {
                    payload = null;
                }
                if (payload && payload.csrf) {
                    updateCsrfToken(payload.csrf);
                }
                if (!response.ok || payload?.success === false) {
                    throw new Error(payload?.message || 'Nie udało się zapisać preferencji.');
                }
            } catch (error) {
                console.warn('Nie można zapisać trybu wyświetlania:', error);
            }
        };

        const isElementVisible = (element) => {
            if (!element || !(element instanceof HTMLElement)) {
                return false;
            }
            if (!document.body.contains(element)) {
                return false;
            }
            if (element.offsetParent === null) {
                return false;
            }
            return element.style.display !== 'none';
        };

        const createPreviewManager = () => {
            const controllers = new Map();
            const REFRESH_INTERVAL = 10_000;
            let active = false;

            const ensureElements = (card) => {
                const container = card.querySelector('[data-preview]');
                const player = container ? container.querySelector('[data-preview-player]') : null;
                const video = container ? container.querySelector('[data-preview-video]') : null;
                const overlay = container ? container.querySelector('[data-preview-overlay]') : null;
                const message = overlay ? overlay.querySelector('[data-preview-message]') : null;
                if (!container || !player || !video || !overlay || !message) {
                    return null;
                }
                video.muted = true;
                video.playsInline = true;
                video.autoplay = true;
                video.setAttribute('muted', '');
                video.setAttribute('playsinline', '');
                video.setAttribute('autoplay', '');
                return { container, player, video, overlay, message };
            };

            const destroyHls = (controller) => {
                if (controller.hls && typeof controller.hls.destroy === 'function') {
                    try {
                        controller.hls.destroy();
                    } catch (error) {
                        console.warn('Nie można zwolnić zasobów HLS:', error);
                    }
                }
                controller.hls = null;
            };

            const clearPlayer = (controller) => {
                destroyHls(controller);
                controller.currentPlaylist = null;
                const video = controller.video;
                if (!video) {
                    return;
                }
                try {
                    video.pause();
                } catch (error) {
                    // ignore
                }
                video.removeAttribute('src');
                video.load();
            };

            const applyOverlay = (controller) => {
                const overlay = controller.overlay;
                const messageEl = controller.message;
                if (!overlay || !messageEl) {
                    return;
                }
                const agentMessage = controller.agentMessage || '';
                const streamMessage = controller.streamMessage || '';
                const tone = controller.agentMessage ? controller.agentTone : controller.streamTone;
                const message = agentMessage || streamMessage;
                const isOffline = controller.agentOffline === true;
                overlay.classList.remove('is-active', 'is-warning', 'is-error', 'is-info');
                overlay.classList.toggle('is-offline', isOffline);
                if (message) {
                    overlay.classList.add('is-active');
                    if (tone === 'warning' || tone === 'error' || tone === 'info') {
                        overlay.classList.add(`is-${tone}`);
                    }
                    messageEl.textContent = message;
                } else {
                    messageEl.textContent = '';
                }
            };

            const setStreamMessage = (controller, message, tone = 'info') => {
                controller.streamMessage = message || '';
                controller.streamTone = tone || 'info';
                applyOverlay(controller);
            };

            const setAgentMessage = (controller, message, tone = 'info') => {
                controller.agentMessage = message || '';
                controller.agentTone = tone || 'info';
                applyOverlay(controller);
            };

            const setPlayerSource = (controller, playlist) => {
                const normalized = playlist || null;
                if (controller.currentPlaylist === normalized) {
                    return;
                }
                clearPlayer(controller);
                controller.currentPlaylist = normalized;
                if (!normalized) {
                    return;
                }
                const video = controller.video;
                if (!video) {
                    return;
                }
                const source = toAbsoluteUrl(normalized);
                if (window.Hls && window.Hls.isSupported()) {
                    const hls = new window.Hls({ maxBufferLength: 10, backBufferLength: 30 });
                    controller.hls = hls;
                    hls.attachMedia(video);
                    hls.on(window.Hls.Events.MEDIA_ATTACHED, () => {
                        hls.loadSource(source);
                    });
                    hls.on(window.Hls.Events.ERROR, (event, data) => {
                        if (data && data.fatal) {
                            setStreamMessage(controller, 'Nie udało się wczytać strumienia.', 'error');
                            clearPlayer(controller);
                        }
                    });
                } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
                    video.src = source;
                    video.load();
                } else {
                    video.src = source;
                    video.load();
                }
                video.play().catch(() => {});
            };

            const computeVisibility = (controller) => {
                if (controller.filteredOut) {
                    return false;
                }
                return isElementVisible(controller.card);
            };

            const fetchMonitors = async (controller) => {
                const endpoint = `API/get_monitors.php?application_id=${encodeURIComponent(controller.appId)}`;
                const response = await fetch(toAbsoluteUrl(endpoint), {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                });
                if (response.status === 401) {
                    window.location.href = toAbsoluteUrl('login.php');
                    return null;
                }
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (!payload || payload.success !== true) {
                    throw new Error('Nieprawidłowe dane podglądu.');
                }
                return payload;
            };

            const handleMonitorsPayload = (controller, payload) => {
                const monitors = Array.isArray(payload?.monitors) ? payload.monitors : [];
                const withPlaylist = monitors.find((monitor) => monitor && monitor.playlist);
                if (withPlaylist && withPlaylist.playlist) {
                    setPlayerSource(controller, withPlaylist.playlist);
                    setStreamMessage(controller, '');
                } else {
                    setPlayerSource(controller, null);
                    if (monitors.length) {
                        setStreamMessage(controller, 'Brak aktywnego strumienia.', 'info');
                    } else {
                        setStreamMessage(controller, 'Brak danych o monitorach.', 'info');
                    }
                }

                const agentState = typeof payload?.agent_state === 'string' ? payload.agent_state.toLowerCase() : 'unknown';
                const heartbeatLabel = typeof payload?.agent_last_heartbeat_label === 'string'
                    ? payload.agent_last_heartbeat_label
                    : '';
                if (agentState === 'offline') {
                    controller.agentOffline = true;
                    let message = 'AGENT JEST OFFLINE – strumień zostanie wznowiony, gdy urządzenie będzie online.';
                    if (heartbeatLabel) {
                        message += ` Ostatni heartbeat: ${heartbeatLabel}.`;
                    }
                    setAgentMessage(controller, message, 'warning');
                    clearPlayer(controller);
                } else if (agentState === 'unknown') {
                    controller.agentOffline = false;
                    setAgentMessage(controller, 'Trwa oczekiwanie na status agenta.', 'info');
                } else {
                    controller.agentOffline = false;
                    setAgentMessage(controller, '');
                }
            };

            const scheduleRefresh = (controller, delay = REFRESH_INTERVAL) => {
                if (controller.refreshTimeout) {
                    window.clearTimeout(controller.refreshTimeout);
                }
                controller.refreshTimeout = window.setTimeout(async () => {
                    controller.refreshTimeout = null;
                    if (!controller.enabled) {
                        return;
                    }
                    if (!computeVisibility(controller)) {
                        clearPlayer(controller);
                        setStreamMessage(controller, '');
                        scheduleRefresh(controller, REFRESH_INTERVAL);
                        return;
                    }
                    setStreamMessage(controller, 'Ładowanie podglądu…', 'info');
                    try {
                        const payload = await fetchMonitors(controller);
                        if (payload) {
                            handleMonitorsPayload(controller, payload);
                        }
                    } catch (error) {
                        console.warn('Nie udało się odświeżyć podglądu:', error);
                        setStreamMessage(controller, 'Nie udało się wczytać danych podglądu.', 'error');
                        clearPlayer(controller);
                    }
                    scheduleRefresh(controller, REFRESH_INTERVAL);
                }, delay);
            };

            const startController = (controller) => {
                if (controller.enabled) {
                    return;
                }
                controller.enabled = true;
                controller.container.hidden = false;
                scheduleRefresh(controller, 0);
            };

            const stopController = (controller) => {
                if (!controller.enabled) {
                    return;
                }
                controller.enabled = false;
                if (controller.refreshTimeout) {
                    window.clearTimeout(controller.refreshTimeout);
                    controller.refreshTimeout = null;
                }
                clearPlayer(controller);
                setStreamMessage(controller, '');
                controller.container.hidden = true;
            };

            const registerCard = (card) => {
                if (!card) {
                    return;
                }
                bindCardNavigation(card);
                const appId = card.getAttribute('data-app-id');
                if (!appId) {
                    return;
                }
                if (controllers.has(appId)) {
                    const existing = controllers.get(appId);
                    existing.card = card;
                    return;
                }
                const elements = ensureElements(card);
                if (!elements) {
                    return;
                }
                const initialState = (card.getAttribute('data-status') || '').toLowerCase();

                const controller = {
                    appId,
                    card,
                    container: elements.container,
                    video: elements.video,
                    overlay: elements.overlay,
                    message: elements.message,
                    hls: null,
                    currentPlaylist: null,
                    refreshTimeout: null,
                    filteredOut: false,
                    enabled: false,
                    agentMessage: '',
                    agentTone: 'info',
                    streamMessage: '',
                    streamTone: 'info',
                    agentOffline: initialState === 'offline',
                };
                elements.container.hidden = true;
                controller.video.addEventListener('error', () => {
                    if (!controller.enabled) {
                        return;
                    }
                    setStreamMessage(controller, 'Nie można odtworzyć strumienia.', 'error');
                    clearPlayer(controller);
                });
                controllers.set(appId, controller);
                if (initialState === 'offline') {
                    setAgentMessage(
                        controller,
                        'AGENT JEST OFFLINE – strumień zostanie wznowiony, gdy urządzenie będzie online.',
                        'warning'
                    );
                } else if (initialState === 'unknown') {
                    setAgentMessage(controller, 'Status agenta nieznany.', 'info');
                }
                if (active) {
                    startController(controller);
                }
            };

            const onCardUpdated = (card, computer) => {
                if (!card || !computer) {
                    return;
                }
                const appId = card.getAttribute('data-app-id');
                const controller = appId ? controllers.get(appId) : null;
                if (!controller) {
                    return;
                }
                const status = (computer.status?.state || '').toLowerCase();
                const heartbeatLabel = computer.status?.last_heartbeat_local || '';
                if (status === 'offline') {
                    controller.agentOffline = true;
                    let message = 'AGENT JEST OFFLINE – strumień zostanie wznowiony, gdy urządzenie będzie online.';
                    if (heartbeatLabel) {
                        message += ` Ostatni heartbeat: ${heartbeatLabel}.`;
                    }
                    setAgentMessage(controller, message, 'warning');
                    clearPlayer(controller);
                } else if (status === 'unknown') {
                    controller.agentOffline = false;
                    setAgentMessage(controller, 'Status agenta nieznany.', 'info');
                } else {
                    controller.agentOffline = false;
                    setAgentMessage(controller, '');
                }
            };

            const onCardVisibilityChange = (card, visible) => {
                if (!card) {
                    return;
                }
                const appId = card.getAttribute('data-app-id');
                const controller = appId ? controllers.get(appId) : null;
                if (!controller) {
                    return;
                }
                controller.filteredOut = !visible;
                if (!controller.enabled) {
                    return;
                }
                if (!visible) {
                    clearPlayer(controller);
                    setStreamMessage(controller, '');
                } else {
                    controller.container.hidden = false;
                    scheduleRefresh(controller, 0);
                }
            };

            const setActive = (value) => {
                if (active === value) {
                    return;
                }
                active = value;
                controllers.forEach((controller) => {
                    if (value) {
                        startController(controller);
                    } else {
                        stopController(controller);
                    }
                });
            };

            const bootstrap = (value) => {
                active = value;
                controllers.forEach((controller) => {
                    if (value) {
                        startController(controller);
                    } else {
                        stopController(controller);
                    }
                });
            };

            const refreshAll = () => {
                controllers.forEach((controller) => {
                    if (controller.enabled) {
                        scheduleRefresh(controller, 0);
                    }
                });
            };

            return { registerCard, onCardUpdated, onCardVisibilityChange, setActive, bootstrap, refreshAll };
        };

        let previewManager = createPreviewManager();
        updateViewToggleButtons();

        let closeAccountMenu = null;
        const account = document.querySelector('[data-account]');
        if (account) {
            const toggle = account.querySelector('[data-account-toggle]');
            const menu = account.querySelector('[data-account-menu]');
            if (toggle && menu) {
                let menuOpen = false;
                closeAccountMenu = () => {
                    menu.classList.remove('is-open');
                    toggle.setAttribute('aria-expanded', 'false');
                    menuOpen = false;
                };
                const openAccountMenu = () => {
                    menu.classList.add('is-open');
                    toggle.setAttribute('aria-expanded', 'true');
                    menuOpen = true;
                };

                toggle.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    if (menuOpen) {
                        closeAccountMenu();
                    } else {
                        openAccountMenu();
                    }
                });

                document.addEventListener('click', (event) => {
                    if (!menuOpen) {
                        return;
                    }
                    if (!account.contains(event.target)) {
                        closeAccountMenu();
                    }
                });

                document.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape' && menuOpen) {
                        closeAccountMenu();
                        toggle.focus();
                    }
                });
            }
        }

        const categoriesEndpoint = toAbsoluteUrl('API/categories.php');

        const postCategoryAction = async (action, payload = {}) => {
            let response;
            try {
                response = await fetch(categoriesEndpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        action,
                        csrf: currentCsrf,
                        ...payload,
                    }),
                });
            } catch (error) {
                throw new Error('Nie udało się połączyć z serwerem.');
            }

            if (response.status === 401) {
                window.location.href = toAbsoluteUrl('login.php');
                throw new Error('Brak autoryzacji.');
            }

            let data = null;
            try {
                data = await response.json();
            } catch (error) {
                data = null;
            }

            if (data && data.csrf) {
                updateCsrfToken(data.csrf);
            }

            if (!response.ok || !data || data.success === false) {
                const errorMessage = data?.message || 'Nie udało się wykonać operacji.';
                const error = new Error(errorMessage);
                error.payload = data;
                throw error;
            }

            return data;
        };

        const boardGrid = document.querySelector('[data-grid]');
        const UNCATEGORIZED_KEY = 'uncategorized';
        const groupMap = new Map();
        const groupStateMap = new Map();

        const sanitizeGroupKeyForId = (key) => {
            const normalized = (key ?? '').toString().toLowerCase();
            const replaced = normalized.replace(/[^a-z0-9_-]+/g, '-');
            const trimmed = replaced.replace(/^-+|-+$/g, '');
            return trimmed || 'uncategorized';
        };

        const getGroupBodyId = (key) => `group-body-${sanitizeGroupKeyForId(key)}`;

        const updateGroupMetadata = (group) => {
            if (!group) {
                return;
            }
            const cards = group.cards ? Array.from(group.cards.querySelectorAll('.computer-card')) : [];
            if (group.count) {
                group.count.textContent = String(cards.length);
            }
            if (group.empty) {
                group.empty.classList.toggle('is-hidden', cards.length > 0);
            }
            group.element.classList.toggle('computer-group--has-cards', cards.length > 0);
        };

        const persistGroupState = (key, expanded) => {
            postCategoryAction('state', {
                category_key: key,
                expanded: !!expanded,
            }).catch((error) => {
                console.warn('Nie można zapisać stanu sekcji kategorii:', error);
            });
        };

        const setGroupExpanded = (group, expanded, { persist = true } = {}) => {
            if (!group) {
                return;
            }
            const normalized = !!expanded;
            if (group.expanded === normalized) {
                return;
            }
            group.expanded = normalized;
            groupStateMap.set(group.key, normalized);
            if (group.body) {
                group.body.hidden = !normalized;
                group.body.setAttribute('aria-hidden', normalized ? 'false' : 'true');
            }
            if (group.toggle) {
                group.toggle.setAttribute('aria-expanded', normalized ? 'true' : 'false');
            }
            if (group.element) {
                group.element.setAttribute('data-group-expanded', normalized ? 'true' : 'false');
                group.element.classList.toggle('computer-group--collapsed', !normalized);
            }
            if (persist) {
                persistGroupState(group.key, normalized);
            }
            if (previewManager && group.cards) {
                const cards = Array.from(group.cards.querySelectorAll('.computer-card'));
                cards.forEach((card) => {
                    const isVisible = normalized && card.style.display !== 'none';
                    previewManager.onCardVisibilityChange(card, isVisible);
                });
            }
        };

        const toggleGroup = (key) => {
            const group = groupMap.get(key);
            if (!group) {
                return;
            }
            setGroupExpanded(group, !group.expanded);
        };

        const createGroupElement = (category, expanded = true) => {
            const element = document.createElement('section');
            element.className = 'computer-group';
            element.setAttribute('data-group', '');
            element.setAttribute('data-group-key', category.key);
            element.setAttribute('data-group-name', category.name || 'Bez kategorii');
            element.setAttribute('data-group-expanded', expanded ? 'true' : 'false');
            if (typeof category.sort_order === 'number') {
                element.setAttribute('data-group-sort', String(category.sort_order));
            }
            if (category.id) {
                element.setAttribute('data-group-id', String(category.id));
            }

            const header = document.createElement('header');
            header.className = 'computer-group__header';
            header.setAttribute('data-group-header', '');

            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'computer-group__toggle';
            toggle.setAttribute('data-group-toggle', '');
            toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');

            const title = document.createElement('span');
            title.className = 'computer-group__title';
            title.setAttribute('data-group-title', '');
            title.textContent = category.name || 'Bez kategorii';

            const label = document.createElement('span');
            label.className = 'computer-group__label';

            const chevron = document.createElement('span');
            chevron.className = 'computer-group__chevron';
            chevron.setAttribute('aria-hidden', 'true');

            label.appendChild(chevron);
            label.appendChild(title);

            const count = document.createElement('span');
            count.className = 'computer-group__count';
            count.setAttribute('data-group-count', '');
            count.textContent = '0';

            toggle.appendChild(label);
            toggle.appendChild(count);
            header.appendChild(toggle);
            element.appendChild(header);

            const body = document.createElement('div');
            body.className = 'computer-group__body';
            body.setAttribute('data-group-body', '');
            const bodyId = getGroupBodyId(category.key);
            body.id = bodyId;
            body.setAttribute('aria-hidden', expanded ? 'false' : 'true');
            toggle.setAttribute('aria-controls', bodyId);
            if (!expanded) {
                body.hidden = true;
                element.classList.add('computer-group--collapsed');
            }

            const cards = document.createElement('div');
            cards.className = 'computer-group__cards';
            cards.setAttribute('data-group-cards', '');

            const empty = document.createElement('p');
            empty.className = 'computer-group__empty is-hidden';
            empty.setAttribute('data-group-empty', '');
            empty.textContent = 'Brak komputerów w tej kategorii.';

            body.appendChild(cards);
            body.appendChild(empty);
            element.appendChild(body);

            return element;
        };

        const registerGroupElement = (element) => {
            if (!element) {
                return null;
            }
            const key = element.getAttribute('data-group-key');
            if (!key) {
                return null;
            }
            const toggleElement = element.querySelector('[data-group-toggle]');
            const body = element.querySelector('[data-group-body]');
            const headerElement = element.querySelector('[data-group-header]');
            const cards = element.querySelector('[data-group-cards]');
            const count = element.querySelector('[data-group-count]');
            const empty = element.querySelector('[data-group-empty]');
            const title = element.querySelector('[data-group-title]');
            const idAttr = element.getAttribute('data-group-id');
            const sortAttr = element.getAttribute('data-group-sort');
            const expandedAttr = element.getAttribute('data-group-expanded');
            const expanded = expandedAttr !== 'false';

            const group = {
                key,
                element,
                toggle: toggleElement,
                body,
                cards,
                count,
                empty,
                nameEl: title,
                id: idAttr ? Number.parseInt(idAttr, 10) || null : null,
                sort: sortAttr ? Number.parseInt(sortAttr, 10) || 0 : 0,
                expanded,
            };

            groupMap.set(key, group);
            groupStateMap.set(key, expanded);

            if (body) {
                const targetId = body.id || getGroupBodyId(key);
                body.id = targetId;
                body.hidden = !expanded;
                body.setAttribute('aria-hidden', expanded ? 'false' : 'true');
                if (toggleElement && !toggleElement.getAttribute('aria-controls')) {
                    toggleElement.setAttribute('aria-controls', targetId);
                }
            }
            if (toggleElement) {
                toggleElement.setAttribute('aria-expanded', expanded ? 'true' : 'false');
                toggleElement.addEventListener('click', () => {
                    toggleGroup(key);
                });
            }
            if (headerElement) {
                headerElement.addEventListener('click', (event) => {
                    if (event.target.closest('[data-group-toggle]')) {
                        return;
                    }
                    toggleGroup(key);
                });
            }

            if (group.element) {
                group.element.classList.toggle('computer-group--collapsed', !expanded);
            }

            updateGroupMetadata(group);

            return group;
        };

        document.querySelectorAll('[data-group]').forEach((element) => {
            registerGroupElement(element);
        });

        const gatherCategoryItems = () => {
            const items = [];
            document.querySelectorAll('[data-group]').forEach((group) => {
                const key = group.getAttribute('data-group-key') || '';
                if (!key || key === UNCATEGORIZED_KEY) {
                    return;
                }
                const idAttr = group.getAttribute('data-group-id');
                const id = idAttr ? Number.parseInt(idAttr, 10) : null;
                if (!id) {
                    return;
                }
                const name = group.getAttribute('data-group-name') || group.querySelector('[data-group-title]')?.textContent?.trim() || '';
                const sortAttr = group.getAttribute('data-group-sort');
                const sortOrder = sortAttr ? Number.parseInt(sortAttr, 10) : 0;
                items.push({ id, key, name, sort_order: sortOrder });
            });
            items.sort((a, b) => {
                const order = (a.sort_order ?? 0) - (b.sort_order ?? 0);
                if (order !== 0) {
                    return order;
                }
                return a.name.localeCompare(b.name, 'pl', { sensitivity: 'base' });
            });
            return items;
        };

        let categoryItems = gatherCategoryItems();

        const ensureGroupForCategory = (category, { expanded = true } = {}) => {
            if (!category) {
                return null;
            }
            const key = category.key || (category.id ? `cat:${category.id}` : UNCATEGORIZED_KEY);
            const savedExpanded = groupStateMap.has(key) ? groupStateMap.get(key) : expanded;
            let group = groupMap.get(key);
            if (!group) {
                const element = createGroupElement({
                    id: category.id ?? null,
                    key,
                    name: category.name || 'Bez kategorii',
                    sort_order: category.sort_order ?? 0,
                }, savedExpanded);
                if (boardGrid) {
                    const uncategorizedElement = groupMap.get(UNCATEGORIZED_KEY)?.element;
                    if (uncategorizedElement && uncategorizedElement.parentElement === boardGrid) {
                        boardGrid.insertBefore(element, uncategorizedElement);
                    } else {
                        boardGrid.appendChild(element);
                    }
                }
                group = registerGroupElement(element);
            } else {
                if (typeof category.id === 'number' && category.id > 0) {
                    group.id = category.id;
                    group.element.setAttribute('data-group-id', String(category.id));
                }
                if (typeof category.sort_order === 'number') {
                    group.sort = category.sort_order;
                    group.element.setAttribute('data-group-sort', String(category.sort_order));
                }
                if (category.name) {
                    group.element.setAttribute('data-group-name', category.name);
                    if (group.nameEl) {
                        group.nameEl.textContent = category.name;
                    }
                }
                if (expanded) {
                    setGroupExpanded(group, true, { persist: false });
                }
            }

            updateGroupMetadata(group);
            categoryItems = gatherCategoryItems();

            return group;
        };

        const cardMap = new Map();
        document.querySelectorAll('.computer-card').forEach((card) => {
            bindCardNavigation(card);
            const appId = card.getAttribute('data-app-id');
            if (appId) {
                cardMap.set(appId, card);
                previewManager.registerCard(card);
            }
        });

        previewManager.bootstrap(currentViewMode === 'preview');
        if (currentViewMode === 'preview') {
            previewManager.refreshAll();
        }

        const moveCardToGroup = (card, key) => {
            if (!card) {
                return;
            }
            const targetKey = key || UNCATEGORIZED_KEY;
            const currentKey = card.getAttribute('data-category-key') || UNCATEGORIZED_KEY;
            if (currentKey === targetKey) {
                return;
            }
            const currentGroup = groupMap.get(currentKey);
            let targetGroup = groupMap.get(targetKey);
            if (!targetGroup) {
                targetGroup = ensureGroupForCategory({ key: targetKey }, { expanded: true });
            }
            if (!targetGroup || !targetGroup.cards) {
                return;
            }
            if (currentGroup && currentGroup.cards && currentGroup.cards.contains(card)) {
                currentGroup.cards.removeChild(card);
                updateGroupMetadata(currentGroup);
                if (currentGroup.key === UNCATEGORIZED_KEY) {
                    const remaining = currentGroup.cards
                        ? currentGroup.cards.querySelectorAll('.computer-card').length
                        : 0;
                    if (remaining === 0) {
                        if (currentGroup.element && currentGroup.element.parentElement) {
                            currentGroup.element.parentElement.removeChild(currentGroup.element);
                        }
                        groupMap.delete(currentKey);
                        categoryItems = gatherCategoryItems();
                        if (categoryModalOpen) {
                            refreshCategoryViews();
                        }
                    }
                }
            }
            targetGroup.cards.appendChild(card);
            updateGroupMetadata(targetGroup);
            card.setAttribute('data-category-key', targetKey);
            if (targetGroup.id) {
                card.setAttribute('data-category-id', String(targetGroup.id));
            } else {
                card.removeAttribute('data-category-id');
            }
        };

        groupMap.forEach((group) => {
            updateGroupMetadata(group);
        });

        const searchInput = document.querySelector('[data-search-input]');
        const filterButtons = document.querySelectorAll('[data-filter]');

        const applyFilters = () => {
            const cards = Array.from(cardMap.values());
            const query = (searchInput?.value || '').toLowerCase().trim();
            const activeButton = document.querySelector('[data-filter].is-active');
            const activeFilter = activeButton ? activeButton.getAttribute('data-filter') : 'all';

            let visibleCount = 0;
            const visiblePerGroup = new Map();

            cards.forEach((card) => {
                const haystack = card.getAttribute('data-search') || '';
                const matchesSearch = !query || haystack.includes(query);
                const status = card.getAttribute('data-status');
                const matchesFilter = activeFilter === 'all' || status === activeFilter;
                const shouldShow = matchesSearch && matchesFilter;
                card.style.display = shouldShow ? '' : 'none';
                if (previewManager) {
                    previewManager.onCardVisibilityChange(card, shouldShow);
                }
                if (shouldShow) {
                    visibleCount += 1;
                    const key = card.getAttribute('data-category-key') || UNCATEGORIZED_KEY;
                    visiblePerGroup.set(key, (visiblePerGroup.get(key) || 0) + 1);
                }
            });

            groupMap.forEach((group, key) => {
                const visibleInGroup = visiblePerGroup.get(key) || 0;
                group.element.classList.toggle('computer-group--filter-empty', visibleInGroup === 0);
                if (group.body) {
                    group.body.classList.toggle('is-filter-empty', visibleInGroup === 0);
                }
            });

            document.documentElement.style.setProperty('--visible-computers', String(visibleCount));
        };

        filterButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                filterButtons.forEach((other) => other.classList.remove('is-active'));
                btn.classList.add('is-active');
                applyFilters();
            });
        });

        searchInput?.addEventListener('input', () => {
            window.requestAnimationFrame(applyFilters);
        });

        applyFilters();

        viewToggleButtons.forEach((button) => {
            button.addEventListener('click', () => {
                const mode = (button.getAttribute('data-view-mode') || '').toLowerCase() === 'preview' ? 'preview' : 'list';
                if (mode === currentViewMode) {
                    return;
                }
                currentViewMode = mode;
                document.body.setAttribute('data-view-mode', currentViewMode);
                document.body.classList.toggle('layout--preview', currentViewMode === 'preview');
                updateViewToggleButtons();
                if (previewManager) {
                    previewManager.setActive(currentViewMode === 'preview');
                    if (currentViewMode === 'preview') {
                        previewManager.refreshAll();
                    }
                }
                persistViewMode(currentViewMode);
                window.requestAnimationFrame(() => {
                    applyFilters();
                });
            });
        });

        const categoryModal = document.querySelector('[data-category-modal]');
        const categoryList = categoryModal?.querySelector('[data-category-list]');
        const categoryAssignments = categoryModal?.querySelector('[data-category-assignments]');
        const categoryStatus = categoryModal?.querySelector('[data-category-status]');
        const categoryCreateForm = categoryModal?.querySelector('[data-category-create]');
        const categoryCreateInput = categoryModal?.querySelector('[data-category-create-name]');
        let categoryModalOpen = false;

        const showCategoryStatus = (message, type = 'info') => {
            if (!categoryStatus) {
                return;
            }
            categoryStatus.textContent = message || '';
            categoryStatus.classList.remove('is-success', 'is-error', 'is-info');
            if (!message) {
                categoryStatus.classList.add('is-hidden');
                return;
            }
            categoryStatus.classList.remove('is-hidden');
            if (type === 'success') {
                categoryStatus.classList.add('is-success');
            } else if (type === 'error') {
                categoryStatus.classList.add('is-error');
            } else {
                categoryStatus.classList.add('is-info');
            }
        };

        const populateCategorySelect = (select, selectedId = null) => {
            if (!select) {
                return;
            }
            while (select.firstChild) {
                select.removeChild(select.firstChild);
            }
            const noneOption = document.createElement('option');
            noneOption.value = '';
            noneOption.textContent = 'Bez kategorii';
            select.appendChild(noneOption);
            categoryItems.forEach((category) => {
                const option = document.createElement('option');
                option.value = String(category.id);
                option.textContent = category.name;
                if (category.id === selectedId) {
                    option.selected = true;
                }
                select.appendChild(option);
            });
            if (selectedId === null || !categoryItems.some((item) => item.id === selectedId)) {
                noneOption.selected = true;
            }
        };

        const renderCategoriesList = () => {
            if (!categoryList) {
                return;
            }
            categoryList.innerHTML = '';
            if (!categoryItems.length) {
                const empty = document.createElement('p');
                empty.className = 'category-empty';
                empty.textContent = 'Brak kategorii. Dodaj pierwszą kategorię powyżej.';
                categoryList.appendChild(empty);
                return;
            }
            categoryItems.forEach((category) => {
                const form = document.createElement('form');
                form.className = 'category-edit';
                form.setAttribute('data-category-edit', '');
                form.dataset.categoryId = String(category.id);

                const input = document.createElement('input');
                input.type = 'text';
                input.className = 'category-edit__input';
                input.setAttribute('data-category-edit-input', '');
                input.value = category.name;
                input.maxLength = 180;
                input.required = true;
                input.setAttribute('aria-label', 'Nazwa kategorii');

                const actions = document.createElement('div');
                actions.className = 'category-edit__actions';

                const saveButton = document.createElement('button');
                saveButton.type = 'submit';
                saveButton.className = 'btn btn--small';
                saveButton.textContent = 'Zapisz';

                const deleteButton = document.createElement('button');
                deleteButton.type = 'button';
                deleteButton.className = 'btn btn--small btn--danger';
                deleteButton.setAttribute('data-category-delete', '');
                deleteButton.textContent = 'Usuń';

                actions.appendChild(saveButton);
                actions.appendChild(deleteButton);
                form.appendChild(input);
                form.appendChild(actions);
                categoryList.appendChild(form);
            });
        };

        const renderAssignmentsList = () => {
            if (!categoryAssignments) {
                return;
            }
            const computers = [];
            cardMap.forEach((card, appId) => {
                const name = (card.querySelector('[data-display-name]')?.textContent || appId).trim() || appId;
                const categoryIdAttr = card.getAttribute('data-category-id');
                const categoryId = categoryIdAttr ? Number.parseInt(categoryIdAttr, 10) : null;
                computers.push({
                    appId,
                    name,
                    categoryId,
                });
            });
            computers.sort((a, b) => a.name.localeCompare(b.name, 'pl', { sensitivity: 'base' }));

            categoryAssignments.innerHTML = '';
            if (!computers.length) {
                const empty = document.createElement('p');
                empty.className = 'category-empty';
                empty.textContent = 'Brak komputerów do przypisania.';
                categoryAssignments.appendChild(empty);
                return;
            }

            computers.forEach((computer) => {
                const row = document.createElement('div');
                row.className = 'category-assignment';

                const label = document.createElement('span');
                label.className = 'category-assignment__label';
                label.textContent = computer.name;

                const select = document.createElement('select');
                select.className = 'category-assignment__select';
                select.setAttribute('data-category-select', '');
                select.setAttribute('data-app-id', computer.appId);
                populateCategorySelect(select, computer.categoryId);
                select.setAttribute('data-prev-value', select.value);

                row.appendChild(label);
                row.appendChild(select);
                categoryAssignments.appendChild(row);
            });
        };

        const refreshCategoryViews = () => {
            categoryItems = gatherCategoryItems();
            renderCategoriesList();
            renderAssignmentsList();
        };

        if (categoryCreateForm) {
            categoryCreateForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                const value = (categoryCreateInput?.value || '').trim();
                if (!value) {
                    showCategoryStatus('Podaj nazwę kategorii.', 'error');
                    return;
                }
                try {
                    categoryCreateForm.classList.add('is-busy');
                    const response = await postCategoryAction('create', { name: value });
                    const category = response?.category;
                    if (category) {
                        ensureGroupForCategory(category, { expanded: true });
                    }
                    categoryCreateInput.value = '';
                    refreshCategoryViews();
                    showCategoryStatus('Dodano kategorię.', 'success');
                    applyFilters();
                } catch (error) {
                    showCategoryStatus(error?.message || 'Nie udało się dodać kategorii.', 'error');
                } finally {
                    categoryCreateForm.classList.remove('is-busy');
                }
            });
        }

        categoryList?.addEventListener('submit', async (event) => {
            const form = event.target.closest('[data-category-edit]');
            if (!form) {
                return;
            }
            event.preventDefault();
            const categoryId = Number.parseInt(form.dataset.categoryId || '', 10);
            const input = form.querySelector('[data-category-edit-input]');
            const name = (input?.value || '').trim();
            if (!name) {
                showCategoryStatus('Podaj nazwę kategorii.', 'error');
                return;
            }
            try {
                form.classList.add('is-busy');
                const response = await postCategoryAction('rename', {
                    category_id: categoryId,
                    name,
                });
                const category = response?.category;
                if (category) {
                    ensureGroupForCategory(category, { expanded: true });
                }
                refreshCategoryViews();
                showCategoryStatus('Zmieniono nazwę kategorii.', 'success');
                applyFilters();
            } catch (error) {
                showCategoryStatus(error?.message || 'Nie udało się zapisać kategorii.', 'error');
            } finally {
                form.classList.remove('is-busy');
            }
        });

        categoryList?.addEventListener('click', async (event) => {
            const button = event.target.closest('[data-category-delete]');
            if (!button) {
                return;
            }
            event.preventDefault();
            const form = button.closest('[data-category-edit]');
            if (!form || form.classList.contains('is-busy')) {
                return;
            }
            const categoryId = Number.parseInt(form.dataset.categoryId || '', 10);
            if (!categoryId) {
                showCategoryStatus('Nie można usunąć tej kategorii.', 'error');
                return;
            }
            const confirmed = window.confirm('Czy na pewno chcesz usunąć tę kategorię? Wszystkie komputery przypisane do tej kategorii zostaną przeniesione do "Bez kategorii".');
            if (!confirmed) {
                return;
            }
            try {
                form.classList.add('is-busy');
                button.disabled = true;
                const response = await postCategoryAction('delete', {
                    category_id: categoryId,
                });
                const deleted = response?.category;
                if (deleted) {
                    const key = deleted.key || (deleted.id ? `cat:${deleted.id}` : null);
                    if (key) {
                        const group = groupMap.get(key);
                        if (group && group.cards) {
                            const cards = Array.from(group.cards.querySelectorAll('.computer-card'));
                            cards.forEach((card) => {
                                moveCardToGroup(card, UNCATEGORIZED_KEY);
                            });
                        }
                        if (group?.element && group.element.parentElement) {
                            group.element.parentElement.removeChild(group.element);
                        }
                        groupMap.delete(key);
                        groupStateMap.delete(key);
                    }
                }
                categoryItems = gatherCategoryItems();
                refreshCategoryViews();
                applyFilters();
                showCategoryStatus('Usunięto kategorię.', 'success');
            } catch (error) {
                console.error('Nie można usunąć kategorii:', error);
                showCategoryStatus(error?.message || 'Nie udało się usunąć kategorii.', 'error');
            } finally {
                button.disabled = false;
                form.classList.remove('is-busy');
            }
        });

        categoryAssignments?.addEventListener('change', async (event) => {
            const select = event.target.closest('[data-category-select]');
            if (!select) {
                return;
            }
            const applicationId = select.getAttribute('data-app-id') || '';
            if (!applicationId) {
                return;
            }
            const previousValue = select.getAttribute('data-prev-value') || '';
            const value = select.value;
            const categoryId = value ? Number.parseInt(value, 10) : null;

            try {
                select.disabled = true;
                const response = await postCategoryAction('assign', {
                    application_id: applicationId,
                    category_id: categoryId,
                });
                const assignment = response?.assignment || {};
                if (assignment.category) {
                    ensureGroupForCategory(assignment.category, { expanded: true });
                } else if (assignment.category_id && assignment.category_name) {
                    ensureGroupForCategory({
                        id: assignment.category_id,
                        key: assignment.category_key || (assignment.category_id ? `cat:${assignment.category_id}` : UNCATEGORIZED_KEY),
                        name: assignment.category_name,
                        sort_order: assignment.category_sort_order ?? 0,
                    }, { expanded: true });
                }
                const targetKey = assignment.category_key || (categoryId ? `cat:${categoryId}` : UNCATEGORIZED_KEY);
                const card = cardMap.get(applicationId);
                if (card) {
                    moveCardToGroup(card, targetKey);
                }
                refreshCategoryViews();
                showCategoryStatus('Zapisano przypisanie komputera.', 'success');
                applyFilters();
            } catch (error) {
                console.error('Nie można zapisać przypisania kategorii:', error);
                showCategoryStatus(error?.message || 'Nie udało się zapisać przypisania.', 'error');
                select.value = previousValue;
            } finally {
                select.disabled = false;
            }
        });

        const setCategoryModalState = (open) => {
            if (!categoryModal) {
                return;
            }
            categoryModalOpen = open;
            if (open) {
                categoryModal.hidden = false;
                requestAnimationFrame(() => {
                    categoryModal.classList.add('is-open');
                });
                refreshCategoryViews();
                showCategoryStatus('', 'info');
            } else {
                categoryModal.classList.remove('is-open');
                window.setTimeout(() => {
                    if (!categoryModalOpen) {
                        categoryModal.hidden = true;
                    }
                }, 200);
            }
        };

        const openCategoryModal = () => {
            if (!categoryModal) {
                return;
            }
            setCategoryModalState(true);
            closeAccountMenu?.();
            const focusTarget = categoryCreateInput || categoryModal.querySelector('[data-category-edit-input]');
            if (focusTarget) {
                window.setTimeout(() => {
                    focusTarget.focus();
                }, 150);
            }
        };

        const closeCategoryModal = () => {
            setCategoryModalState(false);
        };

        if (categoryModal) {
            categoryModal.querySelectorAll('[data-category-modal-close]').forEach((element) => {
                element.addEventListener('click', (event) => {
                    event.preventDefault();
                    closeCategoryModal();
                });
            });
            categoryModal.addEventListener('click', (event) => {
                if (event.target === categoryModal) {
                    closeCategoryModal();
                }
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && categoryModalOpen) {
                    closeCategoryModal();
                }
            });
        }

        document.querySelectorAll('[data-category-modal-open]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                openCategoryModal();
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

        const updateSummary = (summary) => {
            if (!summary) {
                return;
            }
            document.querySelectorAll('[data-summary]').forEach((node) => {
                const key = node.getAttribute('data-summary');
                if (key && typeof summary[key] !== 'undefined') {
                    node.textContent = summary[key];
                }
            });
        };

        const updateCard = (card, computer) => {
            const status = computer.status || {};
            const location = computer.location || {};

            card.setAttribute('data-search', (computer.search_index || '').toLowerCase());

            const state = (status.state || 'unknown').toLowerCase();
            card.setAttribute('data-status', state);
            card.classList.remove('computer-card--online', 'computer-card--offline', 'computer-card--unknown');
            card.classList.add(`computer-card--${state}`);

            const dot = card.querySelector('[data-status-dot]');
            if (dot) {
                dot.className = `status-dot status-dot--${state}`;
            }

            const statusLabel = card.querySelector('[data-status-label]');
            if (statusLabel) {
                statusLabel.textContent = status.label || 'Brak danych';
            }

            const heartbeatWrap = card.querySelector('[data-heartbeat]');
            if (heartbeatWrap) {
                const heartbeatLocal = status.last_heartbeat_local || formatDateTime(status.last_heartbeat);
                const valueEl = ensureDataElement(heartbeatWrap, 'data-heartbeat-value');
                const diffEl = ensureDataElement(heartbeatWrap, 'data-heartbeat-diff', { className: 'muted' });
                const emptyEl = ensureDataElement(heartbeatWrap, 'data-heartbeat-empty', { className: 'muted' });

                if (heartbeatLocal) {
                    setText(valueEl, heartbeatLocal);
                    setVisible(valueEl, true);
                    setRelative(diffEl, status.last_heartbeat, { prefix: ' ', suffix: ' temu' });
                    setVisible(emptyEl, false);
                } else {
                    setVisible(valueEl, false);
                    setRelative(diffEl, null, { prefix: ' ', suffix: ' temu' });
                    setVisible(emptyEl, true);
                }
            }

            const displayName = card.querySelector('[data-display-name]');
            if (displayName && computer.display_name) {
                displayName.textContent = computer.display_name;
            }

            const hostname = card.querySelector('[data-hostname]');
            if (hostname) {
                if (computer.hostname) {
                    hostname.textContent = computer.hostname;
                    hostname.classList.remove('is-hidden');
                } else {
                    hostname.textContent = '';
                    hostname.classList.add('is-hidden');
                }
            }

            const locationWrap = card.querySelector('[data-location]');
            if (locationWrap) {
                const valueEl = ensureDataElement(locationWrap, 'data-location-value');
                const emptyEl = ensureDataElement(locationWrap, 'data-location-empty', { className: 'muted' });
                const coordsEl = ensureDataElement(locationWrap, 'data-location-coords', { className: 'muted' });

                if (location.label) {
                    setText(valueEl, location.label);
                    setVisible(valueEl, true);
                    setVisible(emptyEl, false);
                } else {
                    setVisible(valueEl, false);
                    setVisible(emptyEl, true);
                }

                if (location.latitude && location.longitude) {
                    setText(coordsEl, `${location.latitude}, ${location.longitude}`);
                    setVisible(coordsEl, true);
                } else {
                    setVisible(coordsEl, false);
                }
            }

            const updateMetaItem = (key, value) => {
                const wrapper = card.querySelector(`[data-meta-${key}]`);
                if (!wrapper) {
                    return;
                }
                const valueEl = wrapper.querySelector(`[data-meta-${key}-value]`);
                if (value) {
                    if (valueEl) {
                        setText(valueEl, value);
                    }
                    wrapper.classList.remove('is-hidden');
                } else {
                    if (valueEl) {
                        setText(valueEl, '');
                    }
                    wrapper.classList.add('is-hidden');
                }
            };

            const hardware = computer.hardware || {};
            const cpuValue = normalizeHardwareValue(hardware.cpu || computer.cpu_name || computer.cpu || null);
            const gpuValue = normalizeHardwareValue(hardware.gpu || computer.gpu_name || computer.gpu || null);
            updateMetaItem('cpu', cpuValue);
            updateMetaItem('gpu', gpuValue);

            if (Object.prototype.hasOwnProperty.call(computer, 'category_key') || Object.prototype.hasOwnProperty.call(computer, 'category_id')) {
                const categoryId = typeof computer.category_id === 'number' ? computer.category_id : null;
                const categoryKey = computer.category_key || (categoryId ? `cat:${categoryId}` : UNCATEGORIZED_KEY);
                const categoryName = computer.category_name || null;
                if (categoryId && categoryName) {
                    ensureGroupForCategory({
                        id: categoryId,
                        key: categoryKey,
                        name: categoryName,
                        sort_order: computer.category_sort_order ?? 0,
                    }, { expanded: true });
                }
                moveCardToGroup(card, categoryKey);
            }
            if (previewManager) {
                previewManager.onCardUpdated(card, computer);
            }
        };

        const updateTimestamp = (generatedAt) => {
            const target = document.querySelector('[data-live-updated-at]');
            if (!target) {
                return;
            }
            const formatted = formatDateTime(generatedAt) || formatDateTime(new Date().toISOString());
            if (formatted) {
                target.textContent = formatted;
            }
            if (generatedAt) {
                target.setAttribute('data-live-updated-iso', generatedAt);
            } else {
                target.removeAttribute('data-live-updated-iso');
            }
        };

        const refreshDashboard = async () => {
            const refreshUrl = document.body.getAttribute('data-refresh-url');
            if (!refreshUrl) {
                return;
            }

            const refreshEndpoint = toAbsoluteUrl(refreshUrl);

            try {
                const separator = refreshEndpoint.includes('?') ? '&' : '?';
                const response = await fetch(`${refreshEndpoint}${separator}_=${Date.now()}`, {
                    headers: {
                        'Accept': 'application/json',
                    },
                    cache: 'no-store',
                    credentials: 'same-origin',
                });
                if (response.status === 401) {
                    window.location.href = toAbsoluteUrl('login.php');
                    return;
                }
                if (!response.ok) {
                    return;
                }

                const payload = await response.json();
                if (!payload || payload.success === false) {
                    return;
                }

                updateSummary(payload.summary);
                const computers = payload.computers || [];
                computers.forEach((computer) => {
                    const card = cardMap.get(computer.application_id);
                    if (card) {
                        updateCard(card, computer);
                    }
                });
                updateTimestamp(payload.generated_at);
                applyFilters();
                updateRelativeElements();
            } catch (error) {
                console.warn('Nie można odświeżyć listy komputerów:', error);
            }
        };

        let refreshTimerId = null;
        const scheduleRefresh = () => {
            if (refreshTimerId) {
                window.clearTimeout(refreshTimerId);
            }
            const run = async () => {
                await refreshDashboard();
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
            await refreshDashboard();
            scheduleRefresh();
        };

        document.querySelectorAll('[data-refresh-now]').forEach((button) => {
            button.addEventListener('click', () => {
                manualRefresh();
            });
        });

        const tokenModal = document.querySelector('[data-token-modal]');
        const tokenModalOpenButtons = document.querySelectorAll('[data-token-modal-open]');
        let tokenModalOpen = false;
        let resetTokenStatus = null;
        let focusTokenInput = null;

        const setTokenModalState = (open) => {
            if (!tokenModal) {
                return;
            }
            tokenModalOpen = open;
            if (open) {
                tokenModal.hidden = false;
                document.body.classList.add('has-modal-open');
                window.requestAnimationFrame(() => {
                    tokenModal.classList.add('is-open');
                });
                resetTokenStatus?.();
                focusTokenInput?.();
            } else {
                tokenModal.classList.remove('is-open');
                document.body.classList.remove('has-modal-open');
                window.setTimeout(() => {
                    if (!tokenModalOpen) {
                        tokenModal.hidden = true;
                    }
                }, 200);
            }
        };

        const openTokenModal = () => {
            if (!tokenModal) {
                return;
            }
            setTokenModalState(true);
            closeAccountMenu?.();
        };

        const closeTokenModal = () => {
            setTokenModalState(false);
        };

        if (tokenModal) {
            tokenModal.querySelectorAll('[data-token-modal-close]').forEach((element) => {
                element.addEventListener('click', (event) => {
                    event.preventDefault();
                    closeTokenModal();
                });
            });
            tokenModal.addEventListener('click', (event) => {
                if (event.target === tokenModal) {
                    closeTokenModal();
                }
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && tokenModalOpen) {
                    closeTokenModal();
                }
            });
        }

        tokenModalOpenButtons.forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                openTokenModal();
            });
        });

        const tokenManager = tokenModal?.querySelector('[data-token-manager]');
        const addTokenUrl = document.body.getAttribute('data-add-token-url');
        if (tokenManager && addTokenUrl) {
            const addTokenEndpoint = toAbsoluteUrl(addTokenUrl);
            const form = tokenManager.querySelector('[data-token-form]');
            const input = tokenManager.querySelector('[data-token-input]');
            const status = tokenManager.querySelector('[data-token-status]');
            const setStatus = (message, type = 'info') => {
                if (!status) {
                    return;
                }
                status.textContent = message || '';
                status.classList.remove('is-success', 'is-error', 'is-info');
                status.classList.add(`is-${type}`);
                status.classList.toggle('is-hidden', !message);
            };

            resetTokenStatus = () => {
                setStatus('', 'info');
            };

            focusTokenInput = () => {
                window.setTimeout(() => {
                    input?.focus();
                }, 150);
            };

            const submitToken = async () => {
                const value = (input?.value || '').trim();
                if (!value) {
                    setStatus('Podaj token komputera.', 'error');
                    return;
                }

                try {
                    setStatus('Dodawanie tokenu...', 'info');
                    const response = await fetch(addTokenEndpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({
                            token: value,
                            csrf: currentCsrf,
                        }),
                    });

                    if (response.status === 401) {
                        window.location.href = toAbsoluteUrl('login.php');
                        return;
                    }

                    const payload = await response.json();
                    if (!response.ok || payload.success === false) {
                        const errorMessage = payload?.message || 'Nie udało się dodać tokenu.';
                        setStatus(errorMessage, 'error');
                        if (payload?.csrf) {
                            updateCsrfToken(payload.csrf);
                        }
                        return;
                    }

                    input.value = '';
                    updateCsrfToken(payload.csrf || '');
                    if (payload.granted) {
                        setStatus('Token dodany. Lista komputerów została zaktualizowana.', 'success');
                    } else {
                        setStatus('Token był już przypisany do Twojego konta.', 'info');
                    }
                    await manualRefresh();
                    closeTokenModal();
                } catch (error) {
                    console.error('Nie można dodać tokenu:', error);
                    setStatus('Wystąpił błąd podczas dodawania tokenu.', 'error');
                }
            };

            form?.addEventListener('submit', (event) => {
                event.preventDefault();
                submitToken();
            });

            const submitButton = tokenManager.querySelector('[data-token-submit]');
            submitButton?.addEventListener('click', (event) => {
                event.preventDefault();
                submitToken();
            });
        }

        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                stopRelativeClock();
                stopRefresh();
            } else {
                updateRelativeElements();
                if (!relativeTimerId) {
                    startRelativeClock();
                }
                if (!refreshTimerId) {
                    scheduleRefresh();
                }
            }
        });
    });
})();

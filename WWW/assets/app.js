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

    const subscribers = new Set();
    const globalBanState = {
        active: document.body?.dataset?.banActive === '1',
        notice: (typeof window.remoteaccesorBanNotice === 'object' && window.remoteaccesorBanNotice !== null)
            ? window.remoteaccesorBanNotice
            : null,
    };
    let wasBanActive = !!globalBanState.active;
    let reloadScheduled = false;

    const emitBanChange = (active, detail) => {
        globalBanState.active = !!active;
        globalBanState.notice = detail || null;
        subscribers.forEach((callback) => {
            if (typeof callback !== 'function') {
                return;
            }
            try {
                callback(globalBanState.active, globalBanState.notice);
            } catch (error) {
                console.error('remoteaccesor:ban-listener-error', error);
            }
        });
    };

    const scheduleBanReload = () => {
        if (reloadScheduled) {
            return;
        }
        reloadScheduled = true;
        window.setTimeout(() => {
            try {
                window.location.reload();
            } catch (error) {
                window.location.href = window.location.href;
            }
        }, 150);
    };

    const handleBanActivated = (event) => {
        const detail = (event && typeof event.detail === 'object') ? event.detail : null;
        if (!wasBanActive) {
            emitBanChange(true, detail);
            scheduleBanReload();
        } else if (detail) {
            globalBanState.notice = detail;
        }
        wasBanActive = true;
    };

    const handleBanCleared = () => {
        if (wasBanActive) {
            emitBanChange(false, null);
        } else {
            globalBanState.notice = null;
        }
        wasBanActive = false;
        reloadScheduled = false;
    };

    window.remoteaccesorBanState = globalBanState;
    window.remoteaccesorOnBanChange = (callback) => {
        if (typeof callback !== 'function') {
            return () => {};
        }
        subscribers.add(callback);
        return () => {
            subscribers.delete(callback);
        };
    };

    document.addEventListener('remoteaccesor:ban-active', handleBanActivated);
    document.addEventListener('remoteaccesor:ban-cleared', handleBanCleared);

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
        startLiveClock()
        let currentCsrf = document.body.getAttribute('data-csrf') || '';
        const updateCsrfToken = (value) => {
            if (typeof value === 'string' && value) {
                currentCsrf = value;
                document.body.setAttribute('data-csrf', value);
            }
        };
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

        const tokenModal = document.querySelector('[data-token-modal]');
        let tokenModalOpen = false;
        const setTokenModalState = (open) => {
            if (!tokenModal) {
                return;
            }
            tokenModalOpen = open;
            if (open) {
                tokenModal.hidden = false;
                requestAnimationFrame(() => {
                    tokenModal.classList.add('is-open');
                });
            } else {
                tokenModal.classList.remove('is-open');
                window.setTimeout(() => {
                    if (!tokenModalOpen) {
                        tokenModal.hidden = true;
                    }
                }, 200);
            }
        };
        const openTokenModal = () => {
            setTokenModalState(true);
            closeAccountMenu?.();
            const input = tokenModal?.querySelector('[data-token-input]');
            if (input) {
                window.setTimeout(() => {
                    input.focus();
                }, 150);
            }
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

        document.querySelectorAll('[data-token-modal-open]').forEach((element) => {
            element.addEventListener('click', (event) => {
                event.preventDefault();
                openTokenModal();
            });
        });
        const searchInput = document.querySelector('[data-search-input]');
        const filterButtons = document.querySelectorAll('[data-filter]');
        const cardMap = new Map();
        document.querySelectorAll('.computer-card').forEach((card) => {
            const appId = card.getAttribute('data-app-id');
            if (appId) {
                cardMap.set(appId, card);
            }
        });

        const applyFilters = () => {
            const cards = Array.from(cardMap.values());
            const query = (searchInput?.value || '').toLowerCase().trim();
            const activeButton = document.querySelector('[data-filter].is-active');
            const activeFilter = activeButton ? activeButton.getAttribute('data-filter') : 'all';

            let visibleCount = 0;
            cards.forEach((card) => {
                const haystack = card.getAttribute('data-search') || '';
                const matchesSearch = !query || haystack.includes(query);
                const status = card.getAttribute('data-status');
                const matchesFilter = activeFilter === 'all' || status === activeFilter;
                const shouldShow = matchesSearch && matchesFilter;
                card.style.display = shouldShow ? '' : 'none';
                if (shouldShow) {
                    visibleCount += 1;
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

        const tokenManager = document.querySelector('[data-token-manager]');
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

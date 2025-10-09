(function () {
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const debounce = (fn, delay = 300) => {
        let timer = null;
        return (...args) => {
            if (timer) {
                clearTimeout(timer);
            }
            timer = setTimeout(() => fn(...args), delay);
        };
    };

    const escapeHtml = (value) => {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    };

    const formatDateTime = (isoString) => {
        if (!isoString) {
            return null;
        }
        const date = new Date(isoString);
        if (Number.isNaN(date.getTime())) {
            return null;
        }
        return `${date.getDate().toString().padStart(2, '0')}.${(date.getMonth() + 1).toString().padStart(2, '0')}.${date.getFullYear()} ${date.getHours().toString().padStart(2, '0')}:${date.getMinutes().toString().padStart(2, '0')}:${date.getSeconds().toString().padStart(2, '0')}`;
    };

    const stringifyContextValue = (value) => {
        if (value === null || value === undefined) {
            return '—';
        }
        if (Array.isArray(value) || (typeof value === 'object' && value !== null)) {
            try {
                return JSON.stringify(value, null, 0);
            } catch (error) {
                return '[złożony obiekt]';
            }
        }
        if (typeof value === 'boolean') {
            return value ? 'true' : 'false';
        }
        return String(value);
    };

    const renderLogCard = (log) => {
        const category = (log.category || 'INFO').toString().toUpperCase();
        const state = ((log.status_summary && log.status_summary.state) || 'unknown').toString().toLowerCase();
        const priority = (log.priority || 'low').toString().toLowerCase();
        const timestampIso = log.log_timestamp || null;
        const timestampLabel = log.log_timestamp_label || formatDateTime(timestampIso);
        const timestampAgo = log.log_timestamp_ago ? `${log.log_timestamp_ago} temu` : null;
        const createdLabel = log.created_at_label || null;
        const agent = log.agent || {};
        const status = log.status_summary || {};
        const context = log.context && typeof log.context === 'object' ? { ...log.context } : null;
        const responseId = log.response_id || null;
        const message = log.message || '';
        const statusLabel = status.label || 'Brak danych';
        const heartbeatLabel = status.last_heartbeat_label || null;
        const heartbeatAgo = status.last_heartbeat_ago ? `${status.last_heartbeat_ago} temu` : null;
        const insight = log.insight || null;
        let actionIdContext = null;
        if (context && Object.prototype.hasOwnProperty.call(context, 'action_id')) {
            actionIdContext = context.action_id;
            delete context.action_id;
        } else if (context && Object.prototype.hasOwnProperty.call(context, 'actionId')) {
            actionIdContext = context.actionId;
            delete context.actionId;
        }
        if (actionIdContext === null && responseId && /^\d+$/.test(String(responseId))) {
            actionIdContext = responseId;
        }

        const timeParts = [];
        if (timestampLabel) {
            timeParts.push(`<time datetime="${escapeHtml(timestampIso || '')}">${escapeHtml(timestampLabel)}</time>`);
        }
        if (timestampAgo) {
            timeParts.push(`<span class="log-card__ago">${escapeHtml(timestampAgo)}</span>`);
        }

        const heartbeatParts = [];
        if (heartbeatAgo) {
            heartbeatParts.push(`<span class="log-card__heartbeat">HB: ${escapeHtml(heartbeatAgo)}</span>`);
        }

        if (responseId) {
            heartbeatParts.push(`<span class="log-card__response">ID odpowiedzi: ${escapeHtml(responseId)}</span>`);
        }

        const metaBlocks = [];
        metaBlocks.push(`<div><dt>Agent</dt><dd>${escapeHtml(agent.display_name || log.application_id || 'Agent')}</dd></div>`);
        if (log.application_id) {
            metaBlocks.push(`<div><dt>ID</dt><dd>${escapeHtml(log.application_id)}</dd></div>`);
        }
        if (agent.computer_name && agent.computer_name !== agent.display_name) {
            metaBlocks.push(`<div><dt>Nazwa komputera</dt><dd>${escapeHtml(agent.computer_name)}</dd></div>`);
        }
        if (agent.hostname) {
            metaBlocks.push(`<div><dt>Host</dt><dd>${escapeHtml(agent.hostname)}</dd></div>`);
        }
        if (heartbeatLabel) {
            metaBlocks.push(`<div><dt>Heartbeat</dt><dd>${escapeHtml(heartbeatLabel)}</dd></div>`);
        }
        if (createdLabel && createdLabel !== timestampLabel) {
            metaBlocks.push(`<div><dt>Zapisano</dt><dd>${escapeHtml(createdLabel)}</dd></div>`);
        }
        if (actionIdContext !== null && actionIdContext !== undefined && actionIdContext !== '') {
            metaBlocks.push(`<div><dt>ID akcji</dt><dd>${escapeHtml(String(actionIdContext))}</dd></div>`);
        }

        const metaHtml = metaBlocks.length
            ? `<dl class="log-card__meta">${metaBlocks.join('')}</dl>`
            : '';

        let contextHtml = '';
        if (context && Object.keys(context).length > 0) {
            const items = Object.entries(context).map(([key, value]) => {
                return `<li><span>${escapeHtml(key)}</span><span>${escapeHtml(stringifyContextValue(value))}</span></li>`;
            });
            contextHtml = `<details class="log-card__context"><summary>Dodatkowe dane</summary><ul class="log-card__context-list">${items.join('')}</ul></details>`;
        }

        const actionIdAttr = actionIdContext !== null && actionIdContext !== undefined && actionIdContext !== ''
            ? ` data-action-id="${escapeHtml(String(actionIdContext))}"`
            : '';

        return `
            <article class="log-card log-card--${escapeHtml(category.toLowerCase())} log-card--state-${escapeHtml(state)} log-card--priority-${escapeHtml(priority)}"
                data-log-id="${escapeHtml(String(log.id || ''))}"
                data-category="${escapeHtml(category)}"
                data-state="${escapeHtml(state)}"
                data-priority="${escapeHtml(priority)}"${actionIdAttr}
            >
                <header class="log-card__header">
                    <div class="log-card__identity">
                        <span class="log-card__badge">${escapeHtml(category)}</span>
                        <div class="log-card__timestamps">${timeParts.join(' · ')}</div>
                    </div>
                    <div class="log-card__status">
                        <span class="status-chip status-chip--${escapeHtml(state)}">${escapeHtml(statusLabel)}</span>
                        ${heartbeatParts.join('')}
                    </div>
                </header>
                <div class="log-card__body">
                    <pre class="log-card__message">${escapeHtml(message)}</pre>
                    ${metaHtml}
                    ${contextHtml}
                </div>
                <footer class="log-card__footer">
                    <span class="log-card__priority">Priorytet: <strong>${escapeHtml(priority.charAt(0).toUpperCase() + priority.slice(1))}</strong></span>
                    ${insight ? `<div class="log-card__insight">${escapeHtml(insight)}</div>` : ''}
                </footer>
            </article>
        `;
    };

    ready(() => {
        const body = document.body;
        const apiEndpoint = body.getAttribute('data-api-endpoint');
        if (!apiEndpoint) {
            return;
        }

        const autoRefreshAttr = document.querySelector('[data-auto-refresh-interval]');
        const autoRefreshInterval = autoRefreshAttr ? Number(autoRefreshAttr.getAttribute('data-auto-refresh-interval')) || 10 : 10;
        const bootstrapEl = document.getElementById('logs-bootstrap');
        let bootstrap = { logs: [], meta: {}, filters: {} };
        if (bootstrapEl && bootstrapEl.textContent) {
            try {
                bootstrap = JSON.parse(bootstrapEl.textContent);
            } catch (error) {
                console.warn('Nie można sparsować danych startowych logów:', error);
            }
        }

        const logList = document.querySelector('[data-log-list]');
        const summaryTotal = document.querySelector('[data-summary="total"]');
        const summaryLatest = document.querySelector('[data-summary-latest]');
        const summaryCategoryElements = new Map(Array.from(document.querySelectorAll('[data-summary-category]')).map((element) => [element.getAttribute('data-summary-category'), element]));
        const summaryStateElements = new Map(Array.from(document.querySelectorAll('[data-summary-state]')).map((element) => [element.getAttribute('data-summary-state'), element]));
        const searchInput = document.querySelector('[data-logs-search]');
        const sortSelect = document.querySelector('[data-logs-sort]');
        const limitSelect = document.querySelector('[data-logs-limit]');
        const autoRefreshToggle = document.querySelector('[data-logs-autorefresh]');
        const refreshStatus = document.querySelector('[data-refresh-status]');
        const categoryButtons = Array.from(document.querySelectorAll('[data-filter-category]'));

        const allCategories = categoryButtons.map((btn) => btn.getAttribute('data-filter-category'));

        const state = {
            logs: Array.isArray(bootstrap.logs) ? bootstrap.logs : [],
            meta: bootstrap.meta || {},
            filters: {
                applicationId: (bootstrap.filters && bootstrap.filters.application_id) || body.getAttribute('data-application-id') || '',
                search: (bootstrap.filters && bootstrap.filters.search) || '',
                sort: (bootstrap.filters && bootstrap.filters.sort) || 'newest',
                limit: (bootstrap.filters && bootstrap.filters.limit) || 100,
                actionId:
                    bootstrap.filters && Object.prototype.hasOwnProperty.call(bootstrap.filters, 'action_id') && bootstrap.filters.action_id !== null && bootstrap.filters.action_id !== undefined
                        ? String(bootstrap.filters.action_id)
                        : body.getAttribute('data-action-id') || '',
            },
            categories: new Set(
                Array.isArray(bootstrap.filters && bootstrap.filters.categories) && (bootstrap.filters.categories || []).length
                    ? bootstrap.filters.categories
                    : allCategories
            ),
            autoRefresh: true,
            loading: false,
            lastUpdatedAt: null,
            highlightedActionId: null,
        };

        const updateCategoryButtons = () => {
            const activeCategories = state.categories.size === 0 ? new Set(allCategories) : state.categories;
            categoryButtons.forEach((button) => {
                const category = button.getAttribute('data-filter-category');
                const isActive = activeCategories.has(category);
                button.classList.toggle('is-active', isActive);
            });
        };

        const updateSummary = () => {
            if (summaryTotal) {
                summaryTotal.textContent = Number(state.meta.total || state.logs.length || 0);
            }
            if (summaryLatest) {
                const latest = state.meta.latest_log_timestamp || null;
                summaryLatest.textContent = latest ? `Ostatni wpis: ${formatDateTime(latest) || latest}` : 'Brak danych';
            }
            if (state.meta.counts && typeof state.meta.counts === 'object') {
                for (const [category, element] of summaryCategoryElements.entries()) {
                    if (!element) {
                        continue;
                    }
                    const value = state.meta.counts[category] ?? 0;
                    element.textContent = Number(value);
                }
            }
            if (state.meta.state_counts && typeof state.meta.state_counts === 'object') {
                for (const [stateKey, element] of summaryStateElements.entries()) {
                    if (!element) {
                        continue;
                    }
                    element.textContent = Number(state.meta.state_counts[stateKey] ?? 0);
                }
            }
            categoryButtons.forEach((button) => {
                const category = button.getAttribute('data-filter-category');
                const counter = button.querySelector('[data-category-count]');
                if (counter && state.meta.counts) {
                    counter.textContent = Number(state.meta.counts[category] ?? 0);
                }
            });
        };

        const renderLogs = () => {
            if (!logList) {
                return;
            }
            if (!state.logs || state.logs.length === 0) {
                logList.innerHTML = '<p class="logs-empty">Brak zarejestrowanych logów dla wybranych filtrów.</p>';
                state.highlightedActionId = null;
                return;
            }
            logList.innerHTML = state.logs.map((log) => renderLogCard(log)).join('');
            const highlightActionId = state.filters.actionId ? String(state.filters.actionId).trim() : '';
            if (logList.querySelectorAll) {
                logList.querySelectorAll('.log-card.is-highlighted').forEach((element) => {
                    element.classList.remove('is-highlighted');
                });
            }
            if (highlightActionId) {
                const selector = `[data-action-id="${highlightActionId}"]`;
                const target = logList.querySelector(selector);
                if (target) {
                    target.classList.add('is-highlighted');
                    if (state.highlightedActionId !== highlightActionId && typeof target.scrollIntoView === 'function') {
                        target.scrollIntoView({ block: 'center', behavior: state.highlightedActionId ? 'auto' : 'smooth' });
                    }
                    state.highlightedActionId = highlightActionId;
                } else {
                    state.highlightedActionId = null;
                }
            } else {
                state.highlightedActionId = null;
            }
        };

        const setRefreshStatus = (message, mode = 'info') => {
            if (!refreshStatus) {
                return;
            }
            refreshStatus.textContent = message;
            refreshStatus.classList.toggle('is-error', mode === 'error');
        };

        const buildQueryParams = () => {
            const params = new URLSearchParams();
            if (state.filters.applicationId) {
                params.set('application_id', state.filters.applicationId);
            }
            if (state.filters.search) {
                params.set('search', state.filters.search);
            }
            if (state.filters.sort) {
                params.set('sort', state.filters.sort);
            }
            if (state.filters.limit) {
                params.set('limit', String(state.filters.limit));
            }
            if (state.filters.actionId) {
                params.set('action_id', state.filters.actionId);
            }
            const activeCategories = Array.from(state.categories);
            if (activeCategories.length && activeCategories.length < allCategories.length) {
                params.set('categories', activeCategories.join(','));
            }
            return params;
        };

        const applyResponseMeta = (meta) => {
            if (!meta || typeof meta !== 'object') {
                return;
            }
            state.meta = meta;
            if (meta.filters && typeof meta.filters === 'object') {
                const filters = meta.filters;
                state.filters.search = filters.search || state.filters.search;
                state.filters.sort = filters.sort || state.filters.sort;
                state.filters.limit = Number(filters.limit || state.filters.limit || 100);
                if (Object.prototype.hasOwnProperty.call(filters, 'action_id')) {
                    state.filters.actionId = filters.action_id !== null && filters.action_id !== undefined
                        ? String(filters.action_id)
                        : '';
                }
                if (Array.isArray(filters.categories) && filters.categories.length) {
                    state.categories = new Set(filters.categories);
                } else if (!filters.categories || filters.categories.length === 0) {
                    state.categories = new Set(allCategories);
                }
            }
            if (sortSelect) {
                sortSelect.value = state.filters.sort;
            }
            if (limitSelect) {
                limitSelect.value = String(state.filters.limit);
            }
            if (searchInput && document.activeElement !== searchInput) {
                searchInput.value = state.filters.search || '';
            }
        };

        const fetchLogs = async () => {
            if (!apiEndpoint) {
                return;
            }
            if (state.loading) {
                return;
            }
            state.loading = true;
            setRefreshStatus('Aktualizuję…', 'info');

            try {
                const params = buildQueryParams();
                const url = `${apiEndpoint}?${params.toString()}`;
                const response = await fetch(url, {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                    },
                    cache: 'no-store',
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (!payload.success) {
                    throw new Error(payload.error || 'Nieznany błąd API');
                }
                state.logs = Array.isArray(payload.logs) ? payload.logs : [];
                applyResponseMeta(payload.meta);
                renderLogs();
                updateSummary();
                updateCategoryButtons();
                state.lastUpdatedAt = new Date();
                const timeLabel = state.lastUpdatedAt.toLocaleTimeString('pl-PL', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
                setRefreshStatus(`Ostatnia aktualizacja: ${timeLabel}`, 'info');
            } catch (error) {
                console.error('Nie udało się pobrać logów:', error);
                setRefreshStatus('Błąd odświeżania – sprawdź połączenie', 'error');
            } finally {
                state.loading = false;
            }
        };

        const scheduleAutoRefresh = (() => {
            let timer = null;
            return () => {
                if (timer) {
                    clearInterval(timer);
                }
                if (!state.autoRefresh) {
                    return;
                }
                const intervalMs = Math.max(5, Number(autoRefreshInterval || 10)) * 1000;
                timer = setInterval(fetchLogs, intervalMs);
            };
        })();

        const toggleCategory = (category) => {
            if (!category) {
                return;
            }
            if (state.categories.has(category)) {
                if (state.categories.size > 1) {
                    state.categories.delete(category);
                }
            } else {
                state.categories.add(category);
            }
            if (state.categories.size === 0) {
                state.categories = new Set(allCategories);
            }
            updateCategoryButtons();
            fetchLogs();
        };

        if (searchInput) {
            searchInput.value = state.filters.search || '';
            searchInput.addEventListener('input', debounce((event) => {
                state.filters.search = event.target.value.trim();
                fetchLogs();
            }, 400));
        }

        if (sortSelect) {
            sortSelect.value = state.filters.sort;
            sortSelect.addEventListener('change', (event) => {
                state.filters.sort = event.target.value;
                fetchLogs();
            });
        }

        if (limitSelect) {
            limitSelect.value = String(state.filters.limit);
            limitSelect.addEventListener('change', (event) => {
                state.filters.limit = Number(event.target.value) || 100;
                fetchLogs();
            });
        }

        if (autoRefreshToggle) {
            autoRefreshToggle.checked = state.autoRefresh;
            autoRefreshToggle.addEventListener('change', (event) => {
                state.autoRefresh = event.target.checked;
                if (state.autoRefresh) {
                    setRefreshStatus('Auto-odświeżanie aktywne', 'info');
                } else {
                    setRefreshStatus('Auto-odświeżanie wstrzymane', 'info');
                }
                scheduleAutoRefresh();
            });
        }

        categoryButtons.forEach((button) => {
            button.addEventListener('click', () => {
                const category = button.getAttribute('data-filter-category');
                toggleCategory(category);
            });
        });

        updateCategoryButtons();
        renderLogs();
        updateSummary();
        scheduleAutoRefresh();
        setRefreshStatus('Auto-odświeżanie aktywne', 'info');
    });
})();
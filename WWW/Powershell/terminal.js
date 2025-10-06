(function () {
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const pad = (value) => value.toString().padStart(2, '0');

    const formatDate = (isoString) => {
        if (!isoString) {
            return null;
        }
        const date = new Date(isoString);
        if (Number.isNaN(date.getTime())) {
            return null;
        }
        return `${pad(date.getDate())}.${pad(date.getMonth() + 1)}.${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
    };

    const createEntryElement = (entry) => {
        const kind = entry.kind || 'output';
        const element = document.createElement('div');
        element.className = `terminal__entry terminal__entry--${kind}`;

        const prompt = document.createElement('div');
        prompt.className = 'terminal__prompt';
        if (kind === 'command') {
            prompt.textContent = 'PS C:\\>'; // placeholder, replaced below
        } else if (kind === 'error') {
            prompt.textContent = 'ERR';
        } else {
            prompt.textContent = entry.direction === 'inbound' ? '↳' : '·';
        }

        const content = document.createElement('pre');
        const text = kind === 'command' ? (entry.command || '') : (entry.output || entry.message || '');
        content.textContent = text;

        if (kind === 'command') {
            prompt.textContent = entry.prompt || 'PS C:\\>';
        }

        element.appendChild(prompt);
        element.appendChild(content);

        if (entry.action_id !== undefined) {
            element.dataset.actionId = String(entry.action_id);
        }


        if (entry.status || entry.created_at) {
            const info = document.createElement('div');
            info.className = 'terminal__timestamp';
            const parts = [];
            if (entry.status) {
                parts.push(entry.status);
            }
            if (entry.created_at) {
                const formatted = formatDate(entry.created_at);
                if (formatted) {
                    parts.push(formatted);
                }
            }
            info.textContent = parts.join(' · ');
            element.appendChild(info);
        }

        return element;
    };

    ready(() => {
        const body = document.body;
        const appId = body.getAttribute('data-app-id');
        const fetchUrlAttr = body.getAttribute('data-fetch-url');
        const refreshUrlAttr = body.getAttribute('data-refresh-url');
        if (!appId || !fetchUrlAttr) {
            return;
        }

        const fetchUrl = new URL(fetchUrlAttr, window.location.href).toString();
        const refreshUrl = refreshUrlAttr ? new URL(refreshUrlAttr, window.location.href).toString() : null;

        const terminal = document.querySelector('[data-terminal-output]');
        const placeholder = document.querySelector('[data-terminal-placeholder]');
        const overlay = document.querySelector('[data-terminal-overlay]');
        const form = document.querySelector('[data-terminal-form]');
        const input = document.querySelector('[data-terminal-command]');
        const statusChip = document.querySelector('[data-status-chip]');
        const adminBadge = document.querySelector('[data-terminal-admin]');
        const statusLabel = document.querySelector('[data-terminal-status-label]');
        const timestamp = document.querySelector('[data-terminal-timestamp]');
        const flash = document.querySelector('[data-terminal-flash]');
        const refreshButton = document.querySelector('[data-terminal-refresh]');

        let pollTimer = null;
        let isFetching = false;
        let lastEventId = 0;
        let agentOnline = (body.getAttribute('data-status-state') || '').toLowerCase() === 'online';
        const initialAdmin = body.getAttribute('data-initial-admin');
        let lastAdminState = initialAdmin === 'true' ? true : (initialAdmin === 'false' ? false : null);
        const pollInterval = Number(body.getAttribute('data-poll-interval') || '2000') || 2000;
        let inputFocused = false;
        const commandEntries = new Map();

        const setFlash = (message, tone = 'info') => {
            if (!flash) {
                return;
            }
            flash.textContent = message || '';
            flash.dataset.tone = tone;
        };

        const scrollToBottom = () => {
            if (!terminal) {
                return;
            }
            terminal.scrollTop = terminal.scrollHeight;
        };

        const updateExistingCommandEntry = (entry) => {
            const actionId = Number(entry && entry.action_id);
            if (!actionId || !commandEntries.has(actionId)) {
                return false;
            }
            const record = commandEntries.get(actionId);
            if (!record || !record.element) {
                return false;
            }

            const merged = { ...(record.data || {}), ...entry };

            const element = record.element;
            element.dataset.actionId = String(actionId);
            const promptElement = element.querySelector('.terminal__prompt');
            const contentElement = element.querySelector('pre');
            const timestampElement = element.querySelector('.terminal__timestamp');

            if (promptElement && merged.prompt) {
                promptElement.textContent = merged.prompt;
            }
            if (contentElement && merged.command !== undefined) {
                contentElement.textContent = merged.command || '';
            }

            const parts = [];
            if (merged.status) {
                parts.push(merged.status);
            }
            if (merged.created_at) {
                const formatted = formatDate(merged.created_at);
                if (formatted) {
                    parts.push(formatted);
                }
            }

            if (parts.length > 0) {
                let infoElement = timestampElement;
                if (!infoElement) {
                    infoElement = document.createElement('div');
                    infoElement.className = 'terminal__timestamp';
                    element.appendChild(infoElement);
                }
                infoElement.textContent = parts.join(' · ');
            } else if (timestampElement) {
                timestampElement.textContent = '';
            }

            record.data = merged;
            return true;
        };

        const appendEntries = (entries = []) => {
            if (!terminal || !Array.isArray(entries) || entries.length === 0) {
                return;
            }
            if (placeholder) {
                placeholder.remove();
            }

            const fragment = document.createDocumentFragment();
            let appended = false;

            entries.forEach((entry) => {
                if (!entry || typeof entry !== 'object') {
                    return;
                }

                if (entry.kind === 'command' && updateExistingCommandEntry(entry)) {
                    return;
                }

                const element = createEntryElement(entry);
                if (!element) {
                    return;
                }

                if (entry.kind === 'command' && typeof entry.action_id === 'number') {
                    commandEntries.set(Number(entry.action_id), { element, data: entry });
                }

                fragment.appendChild(element);
                appended = true;
            });

            if (appended) {
                terminal.appendChild(fragment);
                scrollToBottom();
            }
        };

        const normalizeStatusState = (state) => {
            const normalized = (state || '').toString().toLowerCase();
            if (['online', 'offline', 'unknown'].includes(normalized)) {
                return normalized;
            }
            return 'unknown';
        };

        const updateStatusUi = (state, label, adminState, heartbeatIso, heartbeatLabel) => {
            const normalizedState = normalizeStatusState(state);
            agentOnline = normalizedState === 'online';
            body.setAttribute('data-status-state', normalizedState);

            if (statusChip) {
                statusChip.textContent = label || '';
                statusChip.className = `status-chip status-chip--${normalizedState}`;
            }

            if (statusLabel) {
                statusLabel.textContent = label || '';
            }

            if (timestamp) {
                const formattedIso = formatDate(heartbeatIso);
                const display = heartbeatLabel || formattedIso;
                timestamp.textContent = display ? `Ostatni heartbeat: ${display}` : '';
            }

            let adminLabel = 'Nieokreślono';
            let adminClass = 'badge badge--muted';
            let adminValue = null;
            if (adminState === true) {
                adminLabel = 'Administrator';
                adminClass = 'badge badge--success';
                adminValue = true;
            } else if (adminState === false) {
                adminLabel = 'Zwykły użytkownik';
                adminClass = 'badge badge--warning';
                adminValue = false;
            }
            lastAdminState = adminValue;

            if (adminBadge) {
                adminBadge.textContent = adminLabel;
                adminBadge.className = adminClass;
            }

            if (overlay) {
                overlay.classList.toggle('is-active', !agentOnline);
            }

            if (input) {
                input.disabled = !agentOnline;
                if (agentOnline && !inputFocused) {
                    input.focus();
                    inputFocused = true;
                } else if (!agentOnline) {
                    inputFocused = false;
                }
            }
            if (form) {
                const submitButton = form.querySelector('button[type="submit"]');
                if (submitButton) {
                    submitButton.disabled = !agentOnline;
                }
            }
        };

        const updateLastEventId = (value) => {
            if (typeof value !== 'number') {
                return;
            }
            if (value > lastEventId) {
                lastEventId = value;
            }
        };

        const schedulePoll = () => {
            if (pollTimer) {
                clearTimeout(pollTimer);
            }
            pollTimer = setTimeout(() => {
                void loadData({ incremental: true });
            }, pollInterval);
        };

        const loadData = async ({ incremental = false, manual = false } = {}) => {
            if (isFetching) {
                schedulePoll();
                return;
            }
            isFetching = true;
            try {
                const params = new URLSearchParams({ application_id: appId });
                if (incremental && lastEventId) {
                    params.set('since_id', String(lastEventId));
                }
                const response = await fetch(`${fetchUrl}?${params.toString()}`, {
                    method: 'GET',
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    throw new Error(`Żądanie nie powiodło się (${response.status})`);
                }
                const data = await response.json();
                if (!data || !data.success) {
                    throw new Error(data && data.message ? data.message : 'Nie udało się pobrać danych.');
                }

                if (Array.isArray(data.entries)) {
                    appendEntries(data.entries);
                    const lastEntry = data.entries[data.entries.length - 1];
                    if (lastEntry && typeof lastEntry.id === 'number') {
                        updateLastEventId(lastEntry.id);
                    }
                }

                if (typeof data.last_event_id === 'number') {
                    updateLastEventId(data.last_event_id);
                }

                if (data.computer) {
                    const status = data.computer.status || {};
                    const agent = data.computer.agent || {};
                    updateStatusUi(
                        status.state,
                        status.label,
                        agent.is_admin,
                        status.last_heartbeat,
                        status.last_heartbeat_label
                    );
                }

                if (manual && data.message) {
                    setFlash(data.message, 'info');
                } else {
                    setFlash('');
                }
            } catch (error) {
                setFlash(error instanceof Error ? error.message : 'Wystąpił nieznany błąd.', 'error');
            } finally {
                isFetching = false;
                schedulePoll();
            }
        };

        const requestRefresh = async () => {
            if (!refreshUrl) {
                await loadData({ incremental: false, manual: true });
                return;
            }
            try {
                const response = await fetch(refreshUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ application_id: appId, kind: 'status' }),
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    throw new Error('Nie udało się wysłać prośby o odświeżenie.');
                }
                const data = await response.json();
                if (!data || !data.success) {
                    throw new Error(data && data.message ? data.message : 'Nie udało się wysłać prośby o odświeżenie.');
                }
                setFlash('Wysłano prośbę o odświeżenie statusu.', 'info');
            } catch (error) {
                setFlash(error instanceof Error ? error.message : 'Nie udało się wysłać prośby o odświeżenie.', 'error');
            } finally {
                await loadData({ incremental: false });
            }
        };

        const sendCommand = async (command) => {
            if (!command) {
                return;
            }
            try {
                if (input) {
                    input.disabled = true;
                }
                if (form) {
                    const button = form.querySelector('button[type="submit"]');
                    if (button) {
                        button.disabled = true;
                    }
                }
                const response = await fetch(fetchUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ application_id: appId, command }),
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || !data || !data.success) {
                    const message = data && data.message ? data.message : 'Nie udało się wysłać polecenia.';
                    throw new Error(message);
                }
                if (data.entry) {
                    appendEntries([data.entry]);
                    if (typeof data.last_event_id === 'number') {
                        updateLastEventId(data.last_event_id);
                    } else if (typeof data.entry.id === 'number') {
                        updateLastEventId(data.entry.id);
                    }
                }
                setFlash(data.message || 'Polecenie zostało dodane do kolejki.', 'success');
            } catch (error) {
                setFlash(error instanceof Error ? error.message : 'Nie udało się wysłać polecenia.', 'error');
            } finally {
                if (input) {
                    input.disabled = !agentOnline;
                    input.value = '';
                    input.focus();
                }
                if (form) {
                    const button = form.querySelector('button[type="submit"]');
                    if (button) {
                        button.disabled = !agentOnline;
                    }
                }
                await loadData({ incremental: true });
            }
        };

        if (form && input) {
            form.addEventListener('submit', (event) => {
                event.preventDefault();
                const command = input.value.trim();
                if (!command) {
                    setFlash('Podaj polecenie PowerShell.', 'warning');
                    return;
                }
                if (!agentOnline) {
                    setFlash('Agent jest offline. Nie można wysłać polecenia.', 'error');
                    return;
                }
                void sendCommand(command);
            });
        }

        if (refreshButton) {
            refreshButton.addEventListener('click', () => {
                void requestRefresh();
            });
        }

        void loadData({ incremental: false });
    });
})();
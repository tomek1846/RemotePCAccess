(function () {
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const pad = (value) => value.toString().padStart(2, '0');

    const DEFAULT_PROMPT = 'PS C:\\>';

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

    const estimateTextLineCount = (value) => {
        if (value === null || value === undefined) {
            return 1;
        }
        const text = value.toString();
        if (!text) {
            return 1;
        }
        const lines = text.split(/\r?\n/).length;
        return Math.max(1, lines);
    };

    const estimateEntryLineCount = (element) => {
        const pre = element.querySelector('pre');
        if (!pre) {
            return 1;
        }
        return estimateTextLineCount(pre.textContent || '');
    };

    const createEntryElement = (entry) => {
        const kind = entry.kind || 'output';
        const element = document.createElement('div');
        element.className = `terminal__entry terminal__entry--${kind}`;

        const prompt = document.createElement('div');
        prompt.className = 'terminal__prompt';
        if (kind === 'command') {
            const promptValue = entry.prompt || DEFAULT_PROMPT;
            prompt.textContent = promptValue;
        } else if (kind === 'error') {
            prompt.textContent = 'ERR';
        } else {
            prompt.textContent = entry.direction === 'inbound' ? '↳' : '·';
        }

        const content = document.createElement('pre');
        const text = kind === 'command' ? (entry.command || '') : (entry.output || entry.message || '');
        content.textContent = text;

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
        if (!appId || !fetchUrlAttr) {
            return;
        }

        const fetchUrl = new URL(fetchUrlAttr, window.location.href).toString();
        const terminal = document.querySelector('[data-terminal-output]');
        const placeholder = document.querySelector('[data-terminal-placeholder]');
        const overlay = document.querySelector('[data-terminal-overlay]');
        const form = document.querySelector('[data-terminal-form]');
        const input = document.querySelector('[data-terminal-command]');
        const promptDisplay = form ? form.querySelector('.terminal__prompt') : null;
        const statusChip = document.querySelector('[data-status-chip]');
        const adminBadge = document.querySelector('[data-terminal-admin]');
        const flash = document.querySelector('[data-terminal-flash]');
        const limitControl = document.querySelector('[data-terminal-limit]');
        const adminForm = document.querySelector('[data-terminal-admin-form]');
        const adminButton = adminForm ? adminForm.querySelector('[data-terminal-admin-button]') : null;

        let pollTimer = null;
        let isFetching = false;
        let lastEventId = 0;
        let agentOnline = (body.getAttribute('data-status-state') || '').toLowerCase() === 'online';
        const initialAdminAttr = (body.getAttribute('data-initial-admin') || '').toLowerCase();
        let lastAdminState = initialAdminAttr === 'true' ? true : (initialAdminAttr === 'false' ? false : null);
        const pollInterval = Number(body.getAttribute('data-poll-interval') || '2000') || 2000;
        const adminRequestUrl = body.getAttribute('data-admin-request-url');
        const defaultPrompt = body.getAttribute('data-terminal-prompt') || DEFAULT_PROMPT;
        let currentPrompt = defaultPrompt;
        let inputFocused = false;
        let adminActionState = 'ready';

        const commandEntries = new Map();
        const entryOrder = [];
        let totalVisibleLines = 0;
        let maxVisibleLines = Number.parseInt(limitControl && limitControl.value ? limitControl.value : '70', 10);
        if (!Number.isFinite(maxVisibleLines) || maxVisibleLines <= 0) {
            maxVisibleLines = 70;
        }

        const setPrompt = (value) => {
            const normalized = value && value.toString().trim() ? value.toString() : defaultPrompt;
            currentPrompt = normalized;
            if (promptDisplay) {
                promptDisplay.textContent = normalized;
            }
        };
        setPrompt(currentPrompt);

        const setFlash = (message, tone = 'info') => {
            if (!flash) {
                return;
            }
            if (message) {
                flash.textContent = message;
                flash.dataset.tone = tone;
            } else {
                flash.textContent = '';
                delete flash.dataset.tone;
            }
        };

        const showFlash = (message, tone = 'info', { scroll = false } = {}) => {
            setFlash(message, tone);
            if (scroll && typeof window.scrollTo === 'function') {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }
        };

        const scrollToBottom = () => {
            if (!terminal) {
                return;
            }
            terminal.scrollTop = terminal.scrollHeight;
        };

        const registerEntry = (element) => {
            const lines = estimateEntryLineCount(element);
            element.dataset.lineCount = String(lines);
            entryOrder.push(element);
            totalVisibleLines += lines;
        };

        const pruneEntries = () => {
            if (!terminal) {
                return;
            }
            while (totalVisibleLines > maxVisibleLines && entryOrder.length > 0) {
                const oldest = entryOrder.shift();
                const lines = Number.parseInt(oldest.dataset.lineCount || '1', 10) || 1;
                totalVisibleLines -= lines;
                if (totalVisibleLines < 0) {
                    totalVisibleLines = 0;
                }
                if (oldest.parentElement === terminal) {
                    terminal.removeChild(oldest);
                }
                const actionIdAttr = oldest.dataset.actionId;
                if (actionIdAttr) {
                    commandEntries.delete(Number(actionIdAttr));
                }
            }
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
                setPrompt(merged.prompt);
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

            const previousLines = Number.parseInt(element.dataset.lineCount || '1', 10) || 1;
            const newLines = estimateEntryLineCount(element);
            if (newLines !== previousLines) {
                totalVisibleLines += newLines - previousLines;
                element.dataset.lineCount = String(newLines);
                pruneEntries();
            }

            record.data = merged;
            commandEntries.set(actionId, record);
            return true;
        };

        const appendEntries = (entries = []) => {
            if (!terminal || !Array.isArray(entries) || entries.length === 0) {
                return;
            }
            if (placeholder && placeholder.parentElement) {
                placeholder.parentElement.removeChild(placeholder);
            }

            const fragment = document.createDocumentFragment();
            let appended = false;

            entries.forEach((rawEntry) => {
                if (!rawEntry || typeof rawEntry !== 'object') {
                    return;
                }

                const entry = { ...rawEntry };
                if (entry.kind === 'command' && typeof entry.action_id === 'number') {
                    if (updateExistingCommandEntry(entry)) {
                        return;
                    }
                    entry.prompt = entry.prompt || currentPrompt;
                }

                if (entry.kind === 'command' && !entry.command) {
                    entry.command = '';
                }
                if (entry.kind !== 'command') {
                    if (entry.output === undefined && entry.message !== undefined) {
                        entry.output = entry.message;
                    }
                }

                const element = createEntryElement(entry);
                if (!element) {
                    return;
                }

                if (entry.kind === 'command' && typeof entry.action_id === 'number') {
                    commandEntries.set(Number(entry.action_id), { element, data: entry });
                    if (entry.prompt) {
                        setPrompt(entry.prompt);
                    }
                }

                registerEntry(element);
                fragment.appendChild(element);
                appended = true;
            });

            if (appended) {
                terminal.appendChild(fragment);
                pruneEntries();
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

        const setAdminActionState = (state, { force = false } = {}) => {
            if (!adminButton) {
                return;
            }
            if (!force && adminActionState === state) {
                return;
            }
            adminActionState = state;
            let label = 'Wymuś uprawnienia administratora';
            let disabled = false;
            switch (state) {
                case 'offline':
                    label = 'Agent offline';
                    disabled = true;
                    break;
                case 'already-admin':
                    label = 'Uprawnienia aktywne';
                    disabled = true;
                    break;
                case 'pending':
                    label = 'Wysyłanie…';
                    disabled = true;
                    break;
                default:
                    break;
            }
            adminButton.textContent = label;
            adminButton.disabled = disabled;
            adminButton.setAttribute('aria-disabled', disabled ? 'true' : 'false');
        };

        const updateAdminControlState = ({ force = false } = {}) => {
            if (!adminButton) {
                return;
            }
            if (adminActionState === 'pending' && !force) {
                return;
            }
            let nextState = 'ready';
            if (!agentOnline) {
                nextState = 'offline';
            } else if (lastAdminState === true) {
                nextState = 'already-admin';
            }
            setAdminActionState(nextState, { force: adminActionState !== nextState || force });
        };

        const updateStatusUi = (state, label, adminState, heartbeatIso, heartbeatLabel) => {
            const normalizedState = normalizeStatusState(state);
            agentOnline = normalizedState === 'online';
            body.setAttribute('data-status-state', normalizedState);

            if (statusChip) {
                statusChip.textContent = label || '';
                statusChip.className = `status-chip status-chip--${normalizedState}`;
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

            updateAdminControlState({ force: true });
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

        const loadData = async ({ incremental = false } = {}) => {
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

                setFlash('');
            } catch (error) {
                setFlash(error instanceof Error ? error.message : 'Wystąpił nieznany błąd.', 'error');
            } finally {
                isFetching = false;
                schedulePoll();
            }
        };

        const requestAdminPrivileges = async () => {
            if (!adminRequestUrl) {
                return { success: false, message: 'Brak adresu do wysłania żądania podniesienia uprawnień.' };
            }
            try {
                const response = await fetch(adminRequestUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ application_id: appId }),
                });
                let payload = null;
                try {
                    payload = await response.json();
                } catch {
                    payload = null;
                }
                if (!response.ok) {
                    return {
                        success: false,
                        message: payload && payload.message ? payload.message : 'Nie udało się wysłać prośby o podniesienie uprawnień.',
                    };
                }
                if (payload && payload.success) {
                    return { success: true };
                }
                return {
                    success: false,
                    message: payload && payload.message ? payload.message : 'Nie udało się wysłać prośby o podniesienie uprawnień.',
                };
            } catch {
                return {
                    success: false,
                    message: 'Nie udało się nawiązać połączenia z serwerem.',
                };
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
                showFlash(data.message || 'Polecenie zostało dodane do kolejki.', 'success');
            } catch (error) {
                showFlash(error instanceof Error ? error.message : 'Nie udało się wysłać polecenia.', 'error', { scroll: true });
            } finally {
                if (input) {
                    input.disabled = !agentOnline;
                    input.value = '';
                    if (agentOnline) {
                        input.focus();
                    }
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
                    showFlash('Podaj polecenie PowerShell.', 'warning', { scroll: true });
                    return;
                }
                if (!agentOnline) {
                    showFlash('Agent jest offline. Nie można wysłać polecenia.', 'error', { scroll: true });
                    return;
                }
                void sendCommand(command);
            });
        }

        if (limitControl) {
            limitControl.addEventListener('change', () => {
                const parsed = Number.parseInt(limitControl.value || '0', 10);
                if (!Number.isFinite(parsed) || parsed <= 0) {
                    return;
                }
                maxVisibleLines = parsed;
                pruneEntries();
                scrollToBottom();
            });
        }

        if (adminForm && adminButton) {
            adminForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (!agentOnline) {
                    showFlash('Agent jest offline. Nie można wysłać prośby o podniesienie uprawnień.', 'error', { scroll: true });
                    updateAdminControlState({ force: true });
                    return;
                }
                if (lastAdminState === true) {
                    showFlash('Agent już działa z uprawnieniami administratora.', 'info', { scroll: true });
                    updateAdminControlState({ force: true });
                    return;
                }
                if (adminActionState === 'pending') {
                    return;
                }

                setAdminActionState('pending', { force: true });
                const result = await requestAdminPrivileges();
                if (result.success) {
                    showFlash('Wysłano prośbę o podniesienie uprawnień.', 'success', { scroll: true });
                    await loadData({ incremental: false });
                } else {
                    showFlash(result.message || 'Nie udało się wysłać prośby o podniesienie uprawnień.', 'error', { scroll: true });
                }
                updateAdminControlState({ force: true });
            });
        }

        updateAdminControlState({ force: true });
        void loadData({ incremental: false });
    });
})();

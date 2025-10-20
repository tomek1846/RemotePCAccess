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

        const banState = window.remoteaccesorBanState || {};
        const subscribeBan = typeof window.remoteaccesorOnBanChange === 'function'
            ? window.remoteaccesorOnBanChange
            : null;
        let banActive = !!banState.active;
        if (subscribeBan) {
            subscribeBan((active) => {
                if (active && !banActive) {
                    banActive = true;
                    window.setTimeout(() => {
                        try {
                            window.location.reload();
                        } catch (error) {
                            window.location.href = window.location.href;
                        }
                    }, 100);
                } else if (!active) {
                    banActive = false;
                }
            });
        }
        if (banActive) {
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
        const alertStack = document.querySelector('[data-alert-stack]');
        const limitControl = document.querySelector('[data-terminal-limit]');
        const adminForm = document.querySelector('[data-terminal-admin-form]');
        const clearHistoryButton = document.querySelector('[data-terminal-history-clear]');
        const clearHistoryDefaultLabel = clearHistoryButton ? clearHistoryButton.textContent : '';
        const adminButton = adminForm ? adminForm.querySelector('[data-terminal-admin-button]') : null;
        const shellLabelElement = document.querySelector('[data-terminal-shell-label]');
        const shellButtons = Array.from(document.querySelectorAll('[data-terminal-shell-button]'));
        const widthToggle = document.querySelector('[data-terminal-width-toggle]');

        let pollTimer = null;
        let isFetching = false;
        let lastEventId = 0;
        let agentOnline = (body.getAttribute('data-status-state') || '').toLowerCase() === 'online';
        const initialAdminAttr = (body.getAttribute('data-initial-admin') || '').toLowerCase();
        let lastAdminState = initialAdminAttr === 'true' ? true : (initialAdminAttr === 'false' ? false : null);
        const pollInterval = Number(body.getAttribute('data-poll-interval') || '2000') || 2000;
        const adminRequestUrl = body.getAttribute('data-admin-request-url');
        const canRequestAdminPermission = (body.getAttribute('data-can-request-admin') || '').toLowerCase() === 'true';
        const isLockdown = (body.getAttribute('data-lockdown') || '').toLowerCase() === 'true';
        const canManageTerminal = (body.getAttribute('data-can-manage') || '').toLowerCase() === 'true';
        const hasHomeAccess = (body.getAttribute('data-can-access-home') || '').toLowerCase() === 'true';
        const terminalBlockReason = isLockdown
            ? 'lockdown'
            : (!hasHomeAccess ? 'home' : (!canManageTerminal ? 'permissions' : null));
        const terminalAccessEnabled = terminalBlockReason === null;
        const defaultPromptAttr = body.getAttribute('data-terminal-prompt') || DEFAULT_PROMPT;
        const defaultPrompts = {
            powershell: body.getAttribute('data-terminal-prompt-powershell') || defaultPromptAttr,
            cmd: body.getAttribute('data-terminal-prompt-cmd') || 'C:\\>',
        };
        const placeholderTexts = {
            powershell: body.getAttribute('data-terminal-placeholder-powershell') || 'Wpisz polecenie PowerShell i naciśnij Enter',
            cmd: body.getAttribute('data-terminal-placeholder-cmd') || 'Wpisz polecenie CMD i naciśnij Enter',
        };
        const shellLabels = {
            powershell: 'PowerShell',
            cmd: 'CMD',
        };
        const placeholderFallback = input ? (input.getAttribute('placeholder') || '') : '';

        const STORAGE_KEYS = {
            lineLimit: 'remoteaccesor.terminal.lineLimit',
            wideLayout: 'remoteaccesor.terminal.isWide',
        };

        const ALERT_TONE_MAP = {
            success: 'success',
            error: 'error',
            warning: 'warning',
            info: 'info',
        };
        const ALERT_FLASH_KEY = 'terminal-flash';
        const ALERT_RUNTIME_KEY = 'terminal-runtime';
        const ALERT_WIDTH_KEY = 'terminal-width';

        const ADMIN_MESSAGES = {
            already: 'Agent pracuje już z największymi uprawnieniami.',
            queued: 'Polecenie podniesienia uprawnień zostało wysłane do agenta.',
            failed: 'Nie udało się wysłać polecenia podniesienia uprawnień.',
        };
        const ADMIN_PERMISSION_MESSAGE = 'Wysyłanie próśb o uprawnienia administratora zostało wyłączone przez administratora.';
        const TERMINAL_PERMISSION_MESSAGES = {
            lockdown: 'Terminal został wyłączony przez administratora podczas całkowitej blokady.',
            home: 'Dostęp do terminala został wyłączony przez administratora.',
            permissions: 'Zdalne zarządzanie tym komputerem jest wyłączone przez administratora.',
        };
        const TERMINAL_PERMISSION_DEDUPE_KEY = 'terminal-permission';

        const storage = {
            get: (key) => {
                try {
                    return window.localStorage.getItem(key);
                } catch (error) {
                    console.warn('Nie udało się odczytać localStorage:', error);
                    return null;
                }
            },
            set: (key, value) => {
                try {
                    window.localStorage.setItem(key, value);
                } catch (error) {
                    console.warn('Nie udało się zapisać localStorage:', error);
                }
            },
            remove: (key) => {
                try {
                    window.localStorage.removeItem(key);
                } catch (error) {
                    console.warn('Nie udało się usunąć wartości z localStorage:', error);
                }
            },
        };
        const normalizeShell = (value) => {
            if (value === null || value === undefined) {
                return null;
            }
            const normalized = value.toString().trim().toLowerCase();
            if (normalized === 'cmd' || normalized === 'command') {
                return 'cmd';
            }
            if (normalized === 'powershell' || normalized === 'ps') {
                return 'powershell';
            }
            return null;
        };

        const getShellPrompt = (shell) => {
            const normalized = normalizeShell(shell) || 'powershell';
            return defaultPrompts[normalized] || defaultPromptAttr;
        };

        const getShellPlaceholder = (shell) => {
            const normalized = normalizeShell(shell) || 'powershell';
            return placeholderTexts[normalized] || placeholderFallback;
        };

        const getShellLabel = (shell) => {
            const normalized = normalizeShell(shell) || 'powershell';
            return shellLabels[normalized] || shellLabels.powershell;
        };

        let currentShell = normalizeShell(body.getAttribute('data-terminal-shell-default')) || 'powershell';
        const shellPrompts = {
            powershell: getShellPrompt('powershell'),
            cmd: getShellPrompt('cmd'),
        };
        let defaultPrompt = shellPrompts[currentShell] || getShellPrompt(currentShell);
        let currentPrompt = shellPrompts[currentShell] || defaultPrompt;
        let inputFocused = false;
        let isWideLayout = body.classList.contains('layout--terminal-wide');
        let adminActionState = canRequestAdminPermission ? 'ready' : 'blocked';
        let isClearingHistory = false;
        let smoothScrollResetTimer = null;

        const parseLineLimit = (value) => {
            if (value === null || value === undefined) {
                return 250;
            }
            const normalized = value.toString().trim();
            if (!normalized) {
                return 250;
            }
            if (normalized.toLowerCase() === 'infinity') {
                return Number.POSITIVE_INFINITY;
            }
            const parsed = Number.parseInt(normalized, 10);
            if (!Number.isFinite(parsed) || parsed <= 0) {
                return 250;
            }
            return parsed;
        };

        const formatLineLimitValue = (value) => {
            if (!Number.isFinite(value)) {
                return 'Infinity';
            }
            return String(value);
        };

        const createShellHistory = () => ({
            entries: [],
            totalLines: 0,
            commandEntries: new Map(),
            entryById: new Map(),
        });

        const shellHistories = {
            powershell: createShellHistory(),
            cmd: createShellHistory(),
        };

        const getShellHistory = (shell) => {
            const normalized = normalizeShell(shell) || 'powershell';
            return shellHistories[normalized];
        };

        let maxVisibleLines = 250;
        const storedLimit = storage.get(STORAGE_KEYS.lineLimit);
        if (storedLimit !== null) {
            maxVisibleLines = parseLineLimit(storedLimit);
        } else if (limitControl && limitControl.value) {
            maxVisibleLines = parseLineLimit(limitControl.value);
        }

        if (limitControl) {
            const normalizedValue = formatLineLimitValue(maxVisibleLines);
            if (limitControl.value !== normalizedValue) {
                limitControl.value = normalizedValue;
            }
        }

        const setPrompt = (value, { shell = currentShell } = {}) => {
            const normalizedShell = normalizeShell(shell) || currentShell;
            const fallback = getShellPrompt(normalizedShell);
            const normalizedValue = value && value.toString().trim() ? value.toString() : fallback;
            shellPrompts[normalizedShell] = normalizedValue;
            if (normalizedShell === currentShell) {
                currentPrompt = normalizedValue;
                defaultPrompt = fallback;
                if (promptDisplay) {
                    promptDisplay.textContent = normalizedValue;
                }
            }
        };
        const updateShellUi = ({ focus = false } = {}) => {
            body.setAttribute('data-terminal-shell', currentShell);
            shellButtons.forEach((button) => {
                const targetShell = normalizeShell(button.dataset.terminalShellButton);
                button.classList.toggle('is-active', targetShell === currentShell);
            });
            if (shellLabelElement) {
                shellLabelElement.textContent = getShellLabel(currentShell);
            }
            if (input) {
                input.placeholder = getShellPlaceholder(currentShell);
                if (focus && agentOnline && terminalAccessEnabled) {
                    input.focus();
                    inputFocused = true;
                }
            }
        };

        const scrollToBottom = () => {
            if (!terminal) {
                return;
            }
            terminal.scrollTop = terminal.scrollHeight;
        };

        const temporarilyDisableTerminalSmoothScroll = () => {
            if (!terminal) {
                return;
            }
            terminal.classList.add('terminal--no-smooth');
            if (smoothScrollResetTimer) {
                window.clearTimeout(smoothScrollResetTimer);
            }
            smoothScrollResetTimer = window.setTimeout(() => {
                terminal.classList.remove('terminal--no-smooth');
                smoothScrollResetTimer = null;
            }, 250);
        };

        const ensurePlaceholderVisibility = () => {
            if (!terminal || !placeholder) {
                return;
            }

            const history = getShellHistory(currentShell);
            const hasEntries = history && history.entries.length > 0;
            if (!hasEntries) {
                if (placeholder.parentElement !== terminal) {
                    terminal.appendChild(placeholder);
                }
            } else if (placeholder.parentElement === terminal) {
                terminal.removeChild(placeholder);
            }
        };

        const updatePromptFromHistory = (shell) => {
            const history = getShellHistory(shell);
            if (!history) {
                return;
            }
            for (let index = history.entries.length - 1; index >= 0; index -= 1) {
                const record = history.entries[index];
                if (record && record.data && record.data.kind === 'command' && record.data.prompt) {
                    setPrompt(record.data.prompt, { shell });
                    return;
                }
            }
            const normalizedShell = normalizeShell(shell) || currentShell;
            const stored = shellPrompts[normalizedShell] || getShellPrompt(normalizedShell);
            setPrompt(stored, { shell: normalizedShell });
        };

        const renderShellHistory = (shell) => {
            if (!terminal) {
                return;
            }
            while (terminal.firstChild) {
                terminal.removeChild(terminal.firstChild);
            }
            const history = getShellHistory(shell);
            if (!history || history.entries.length === 0) {
                if (placeholder) {
                    terminal.appendChild(placeholder);
                }
                return;
            }
            if (placeholder && placeholder.parentElement === terminal) {
                terminal.removeChild(placeholder);
            }
            updatePromptFromHistory(shell);
            const fragment = document.createDocumentFragment();
            history.entries.forEach((record) => {
                fragment.appendChild(record.element);
            });
            terminal.appendChild(fragment);
            scrollToBottom();
        };

        const clearTerminal = (shell = currentShell, { preservePrompt = false } = {}) => {
            const normalized = normalizeShell(shell) || 'powershell';
            const history = getShellHistory(normalized);
            if (!history) {
                return;
            }
            history.entries.forEach((record) => {
                if (record.element && record.element.parentElement === terminal) {
                    terminal.removeChild(record.element);
                }
            });
            history.entries = [];
            history.totalLines = 0;
            history.commandEntries.clear();
            if (history.entryById) {
                history.entryById.clear();
            }
            const promptToRestore = preservePrompt
                ? shellPrompts[normalized] || getShellPrompt(normalized)
                : getShellPrompt(normalized);
            if (!preservePrompt) {
                setPrompt(promptToRestore, { shell: normalized });
            }
            if (normalized === currentShell) {
                if (terminal) {
                    while (terminal.firstChild) {
                        terminal.removeChild(terminal.firstChild);
                    }
                }
                if (preservePrompt) {
                    setPrompt(shellPrompts[normalized] || promptToRestore, { shell: normalized });
                }
                ensurePlaceholderVisibility();
                if (input) {
                    if (agentOnline && terminalAccessEnabled) {
                        input.focus();
                        inputFocused = true;
                    } else {
                        inputFocused = false;
                    }
                }
            } else if (!preservePrompt) {
                shellPrompts[normalized] = promptToRestore;
            }
        };

        const clearAllShellHistories = ({ preservePrompt = true } = {}) => {
            ['powershell', 'cmd'].forEach((shell) => {
                clearTerminal(shell, { preservePrompt });
            });
            ensurePlaceholderVisibility();
        };

        const pruneShellHistory = (shell) => {
            if (!Number.isFinite(maxVisibleLines)) {
                return;
            }
            const normalized = normalizeShell(shell) || 'powershell';
            const history = getShellHistory(normalized);
            if (!history) {
                return;
            }
            while (history.totalLines > maxVisibleLines && history.entries.length > 0) {
                const oldest = history.entries.shift();
                history.totalLines -= oldest.lineCount;
                if (history.totalLines < 0) {
                    history.totalLines = 0;
                }
                if (oldest.data && typeof oldest.data.action_id === 'number') {
                    history.commandEntries.delete(Number(oldest.data.action_id));
                }
                if (typeof oldest.entryId === 'number' && history.entryById) {
                    history.entryById.delete(Number(oldest.entryId));
                }
                if (normalized === currentShell && oldest.element && oldest.element.parentElement === terminal) {
                    terminal.removeChild(oldest.element);
                }
            }
        };

        const mergeEntryRecord = (history, record, entry, shell) => {
            if (!history || !record) {
                return false;
            }
            const normalizedShell = normalizeShell(shell || entry.shell || record.data && record.data.shell) || 'powershell';
            const mergedData = { ...(record.data || {}), ...entry, shell: normalizedShell };
            const replacement = createEntryElement(mergedData);
            if (!replacement) {
                return false;
            }
            const previousLines = record.lineCount
                || Number.parseInt((record.element && record.element.dataset && record.element.dataset.lineCount) || '1', 10)
                || 1;
            const newLines = estimateEntryLineCount(replacement);
            replacement.dataset.lineCount = String(newLines);
            if (record.element && record.element.parentElement) {
                record.element.parentElement.replaceChild(replacement, record.element);
            }
            record.element = replacement;
            record.data = mergedData;
            record.lineCount = newLines;
            history.totalLines += newLines - previousLines;
            if (history.totalLines < 0) {
                history.totalLines = 0;
            }
            const entryId = typeof mergedData.id === 'number' ? mergedData.id : null;
            if (entryId !== null && history.entryById) {
                record.entryId = entryId;
                history.entryById.set(entryId, record);
            }
            if (mergedData.kind === 'command') {
                if (typeof mergedData.action_id === 'number') {
                    history.commandEntries.set(Number(mergedData.action_id), record);
                }
                if (mergedData.prompt) {
                    shellPrompts[normalizedShell] = mergedData.prompt;
                    if (normalizedShell === currentShell) {
                        setPrompt(mergedData.prompt, { shell: normalizedShell });
                    }
                }
            }
            return true;
        };

        const updateExistingCommandEntry = (entry) => {
            const actionId = Number(entry && entry.action_id);
            if (!actionId) {
                return false;
            }

            const targetShell = normalizeShell(entry.shell);
            const shellsToCheck = targetShell ? [targetShell] : ['powershell', 'cmd'];
            for (const shell of shellsToCheck) {
                const history = getShellHistory(shell);
                if (!history || !history.commandEntries.has(actionId)) {
                    continue;
                }
                const record = history.commandEntries.get(actionId);
                if (!record || !record.element) {
                    continue;
                }

                const merged = { ...(record.data || {}), ...entry, action_id: actionId };
                if (!mergeEntryRecord(history, record, merged, shell)) {
                    continue;
                }
                pruneShellHistory(shell);
                if (shell === currentShell) {
                    scrollToBottom();
                }
                return true;
            }

            return false;
        };

        const appendEntries = (entries = []) => {
            if (!Array.isArray(entries) || entries.length === 0) {
                return;
            }
            let appendedToActiveShell = false;
            let updatedActiveShell = false;

            entries.forEach((rawEntry) => {
                if (!rawEntry || typeof rawEntry !== 'object') {
                    return;
                }

                const entry = { ...rawEntry };
                const entryShell = normalizeShell(entry.shell) || currentShell;
                entry.shell = entryShell;
                const history = getShellHistory(entryShell);
                if (!history) {
                    return;
                }
                const entryId = typeof entry.id === 'number' ? Number(entry.id) : null;
                if (entry.kind === 'command' && typeof entry.action_id === 'number') {
                    if (updateExistingCommandEntry(entry)) {
                        return;
                    }
                    if (!entry.prompt) {
                        entry.prompt = getShellPrompt(entryShell);
                    }
                }

                if (entryId !== null && history.entryById && history.entryById.has(entryId)) {
                    const existingRecord = history.entryById.get(entryId);
                    if (existingRecord) {
                        if (mergeEntryRecord(history, existingRecord, entry, entryShell) && entryShell === currentShell) {
                            updatedActiveShell = true;
                        }
                        pruneShellHistory(entryShell);
                    }
                    return;
                }

                if (entry.kind === 'command' && !entry.command) {
                    entry.command = '';
                }
                if (entry.kind !== 'command' && entry.output === undefined && entry.message !== undefined) {
                    entry.output = entry.message;
                }

                const element = createEntryElement(entry);
                if (!element) {
                    return;
                }

                const lineCount = estimateEntryLineCount(element);
                element.dataset.lineCount = String(lineCount);
                const record = { element, data: entry, lineCount };
                history.entries.push(record);
                history.totalLines += lineCount;
                if (history.totalLines < 0) {
                    history.totalLines = 0;
                }

                if (entryId !== null && history.entryById) {
                    record.entryId = entryId;
                    history.entryById.set(entryId, record);
                }

                if (entry.kind === 'command' && typeof entry.action_id === 'number') {
                    history.commandEntries.set(Number(entry.action_id), record);
                }
                if (entry.kind === 'command' && entry.prompt) {
                    setPrompt(entry.prompt, { shell: entryShell });
                }

                pruneShellHistory(entryShell);

                if (entryShell === currentShell && terminal) {
                    if (placeholder && placeholder.parentElement === terminal) {
                        terminal.removeChild(placeholder);
                    }
                    terminal.appendChild(element);
                    appendedToActiveShell = true;
                }
            });

            if (appendedToActiveShell || updatedActiveShell) {
                ensurePlaceholderVisibility();
                scrollToBottom();
            }
        };

        const setShell = (shell, { force = false, focus = false } = {}) => {
            const normalized = normalizeShell(shell);
            if (!normalized) {
                return false;
            }
            const changed = normalized !== currentShell;
            if (changed) {
                currentShell = normalized;
            } else if (!force) {
                updateShellUi({ focus });
                return false;
            }
            defaultPrompt = getShellPrompt(currentShell);
            const targetPrompt = shellPrompts[currentShell] || defaultPrompt;
            setPrompt(targetPrompt, { shell: currentShell });
            updateShellUi({ focus });
            renderShellHistory(currentShell);
            ensurePlaceholderVisibility();
            return changed;
        };

        setShell(currentShell, { force: true });

        const mapToneToAlert = (tone) => {
            const normalized = (tone || '').toString().toLowerCase();
            return ALERT_TONE_MAP[normalized] || ALERT_TONE_MAP.info;
        };

        const removeAlertByKey = (key) => {
            if (!alertStack || !key) {
                return;
            }
            const existing = alertStack.querySelector(`[data-alert-key="${key}"]`);
            if (existing && existing.parentElement) {
                existing.parentElement.removeChild(existing);
            }
        };

        const scrollToAlertStack = () => {
            if (!alertStack) {
            }
            if (typeof window.scrollTo === 'function') {
                window.scrollTo({ top: 0, behavior: 'smooth' });
                return;
            }
            if (typeof document !== 'undefined') {
                if (document.documentElement) {
                    document.documentElement.scrollTop = 0;
                }
                if (document.body) {
                    document.body.scrollTop = 0;
                }
            }
        };

        const showAlert = (message, tone = 'info', { dedupeKey = null, duration = 6000, scroll = false } = {}) => {
            if (!message) {
                if (dedupeKey) {
                    removeAlertByKey(dedupeKey);
                }
                return;
            }
            if (!alertStack) {
                if (typeof window !== 'undefined' && typeof window.alert === 'function') {
                    window.alert(message);
                }
                return;
            }
            if (dedupeKey) {
                removeAlertByKey(dedupeKey);
            }
            const alert = document.createElement('div');
            alert.className = `alert alert--${mapToneToAlert(tone)}`;
            if (dedupeKey) {
                alert.setAttribute('data-alert-key', dedupeKey);
            }
            alert.textContent = message;
            alertStack.appendChild(alert);

            if (scroll) {
                if (typeof window.requestAnimationFrame === 'function') {
                    window.requestAnimationFrame(scrollToAlertStack);
                } else {
                    scrollToAlertStack();
                }
            }

            if (duration > 0) {
                window.setTimeout(() => {
                    if (alert.parentElement) {
                        alert.parentElement.removeChild(alert);
                    }
                }, duration);
            }
        };

        const FLASH_DEFAULT_DURATION = 3200;

        const setFlash = (message, tone = 'info', options = {}) => {
            if (!message) {
                removeAlertByKey(ALERT_FLASH_KEY);
                return;
            }
            const duration = typeof options.duration === 'number' ? options.duration : FLASH_DEFAULT_DURATION;
            showAlert(message, tone, { dedupeKey: ALERT_FLASH_KEY, duration });
        };

        const showFlash = (message, tone = 'info', { scroll = false, duration = 6000, dedupeKey = ALERT_RUNTIME_KEY } = {}) => {
            if (!message) {
                return;
            }
            showAlert(message, tone, { dedupeKey, duration, scroll });
        };

        const ensureTerminalAccess = ({ scroll = false } = {}) => {
            if (terminalAccessEnabled) {
                return true;
            }
            const message = TERMINAL_PERMISSION_MESSAGES[terminalBlockReason]
                || 'Dostęp do terminala został wyłączony przez administratora.';
            showFlash(message, 'error', { scroll, dedupeKey: TERMINAL_PERMISSION_DEDUPE_KEY });
            return false;
        };

        const applyWidthState = (wide, { save = false, announce = false, force = false } = {}) => {
            const nextState = Boolean(wide);
            const stateChanged = isWideLayout !== nextState;
            if (!stateChanged && !force && !announce) {
                    return;
                }
            if (stateChanged) {
                temporarilyDisableTerminalSmoothScroll();
            }
                isWideLayout = nextState;
                body.classList.toggle('layout--terminal-wide', nextState);
                if (widthToggle) {
                    widthToggle.classList.toggle('is-active', nextState);
                    widthToggle.setAttribute('aria-pressed', nextState ? 'true' : 'false');
                    widthToggle.textContent = nextState ? 'Zwiń terminal' : 'Rozszerz terminal';
                }
                if (save) {
                    storage.set(STORAGE_KEYS.wideLayout, nextState ? 'true' : 'false');
                }
                if (announce) {
                    showAlert(
                        nextState
                            ? 'Terminal został rozszerzony na pełną szerokość.'
                            : 'Przywrócono standardową szerokość terminala.',
                        'info',
                        { dedupeKey: ALERT_WIDTH_KEY, duration: 4000, scroll: false }
                    );
                }
        };

        applyWidthState(isWideLayout, { force: true });
            const storedWidthPreference = storage.get(STORAGE_KEYS.wideLayout);
            applyWidthState(storedWidthPreference === 'true');

            if (widthToggle) {
                widthToggle.addEventListener('click', () => {
                    applyWidthState(!isWideLayout, { save: true, announce: true });
                });
            }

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
            if (!canRequestAdminPermission) {
                state = 'blocked';
            }
            if (!force && adminActionState === state) {
                return;
            }
            adminActionState = state;
            let label = 'Wymuś uprawnienia administratora';
            let disableInteraction = false;
            let ariaDisabled = false;
            switch (state) {
                case 'blocked':
                    label = 'Funkcja niedostępna';
                    disableInteraction = true;
                    ariaDisabled = true;
                    break;
                case 'offline':
                    label = 'Agent offline';
                    disableInteraction = true;
                    ariaDisabled = true;
                    break;
                case 'already-admin':
                    label = 'Uprawnienia aktywne';
                    ariaDisabled = true;
                    break;
                case 'pending':
                    label = 'Wysyłanie…';
                    disableInteraction = true;
                    ariaDisabled = true;
                    break;
                default:
                    break;
            }
            adminButton.textContent = label;
            if (disableInteraction) {
                adminButton.disabled = true;
            } else {
                adminButton.disabled = false;
                adminButton.removeAttribute('disabled');
            }
            if (ariaDisabled) {
                adminButton.setAttribute('aria-disabled', 'true');
            } else {
                adminButton.setAttribute('aria-disabled', 'false');
            }
            adminButton.classList.toggle('is-disabled', ariaDisabled);
        };

        const updateAdminControlState = ({ force = false } = {}) => {
            if (!adminButton) {
                return;
            }
            if (adminActionState === 'pending' && !force) {
                return;
            }
            let nextState = 'ready';
            if (!canRequestAdminPermission) {
                nextState = 'blocked';
            } else if (!agentOnline) {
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

            const allowInteraction = agentOnline && terminalAccessEnabled;

            if (overlay) {
                overlay.classList.toggle('is-active', !allowInteraction);
            }

            if (input) {
                input.disabled = !allowInteraction;
                if (allowInteraction && !inputFocused) {
                    input.focus();
                    inputFocused = true;
                } else if (!allowInteraction) {
                    inputFocused = false;
                }
            }
            if (form) {
                const submitButton = form.querySelector('button[type="submit"]');
                if (submitButton) {
                    submitButton.disabled = !allowInteraction;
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

                if (!incremental) {
                    clearTerminal('powershell', { preservePrompt: true });
                    clearTerminal('cmd', { preservePrompt: true });
                    ensurePlaceholderVisibility();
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
            } catch (error) {
                setFlash(error instanceof Error ? error.message : 'Wystąpił nieznany błąd.', 'error', { duration: 6000 });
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
                        message: payload && payload.message ? payload.message : ADMIN_MESSAGES.failed,
                    };
                }
                if (payload && payload.success) {
                    return { success: true };
                }
                return {
                    success: false,
                    message: payload && payload.message ? payload.message : ADMIN_MESSAGES.failed,
                };
            } catch {
                return {
                    success: false,
                    message: 'Nie udało się nawiązać połączenia z serwerem.',
                };
            }
        };

        const handleLocalCommand = (rawValue) => {
            if (rawValue === null || rawValue === undefined) {
                return { handled: false };
            }
            const trimmed = rawValue.toString().trim();
            if (!trimmed) {
                return { handled: false };
            }
            const normalized = trimmed.toLowerCase();
            if (normalized === 'cls' || normalized === 'clear') {
                clearAllShellHistories();
                ensurePlaceholderVisibility();
                void clearHistoryOnServer({ scroll: true });
                return { handled: true };
            }
            if (normalized === 'powershell' || normalized === 'cmd') {
                const targetShell = normalized === 'cmd' ? 'cmd' : 'powershell';
                const previousPrompt = currentPrompt;
                const previousShell = currentShell;
                const changed = setShell(targetShell, { focus: true });
                appendEntries([
                    {
                        kind: 'command',
                        command: trimmed,
                        prompt: previousPrompt,
                        shell: previousShell,
                        direction: 'outbound',
                    },
                    {
                        kind: 'info',
                        output: changed
                            ? `Przełączono terminal na ${getShellLabel(targetShell)} (lokalnie).`
                            : `Terminal już pracuje w trybie ${getShellLabel(targetShell)}.`,
                        direction: 'inbound',
                        shell: targetShell,
                    },
                ]);
                return { handled: true };
            }
            return { handled: false };
        };

        const sendCommand = async (command) => {
            if (!command) {
                return;
            }
            if (!terminalAccessEnabled) {
                ensureTerminalAccess({ scroll: true });
                return;
            }
            const shellLabel = getShellLabel(currentShell);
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
                    body: JSON.stringify({ application_id: appId, command, shell: currentShell }),
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || !data || !data.success) {
                    const message = data && data.message ? data.message : `Nie udało się wysłać polecenia ${shellLabel}.`;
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
                const successMessage = data.message || `Polecenie ${shellLabel} zostało dodane do kolejki.`;
                showFlash(successMessage, 'success', { scroll: true });
            } catch (error) {
                const fallback = `Nie udało się wysłać polecenia ${shellLabel}.`;
                const message = error instanceof Error ? (error.message || fallback) : fallback;
                showFlash(message, 'error', { scroll: true });
            } finally {
                const allowInteraction = agentOnline && terminalAccessEnabled;
                if (input) {
                    input.disabled = !allowInteraction;
                    input.value = '';
                    if (allowInteraction) {
                        input.focus();
                        inputFocused = true;
                    } else {
                        inputFocused = false;
                    }
                }
                if (form) {
                    const button = form.querySelector('button[type="submit"]');
                    if (button) {
                        button.disabled = !allowInteraction;
                    }
                }
                await loadData({ incremental: true });
            }
        };

        if (form && input) {
            form.addEventListener('submit', (event) => {
                event.preventDefault();
                const rawValue = input.value;
                const command = rawValue.trim();
                if (!command) {
                    showFlash(`Podaj polecenie ${getShellLabel(currentShell)}.`, 'warning', { scroll: true });
                    return;
                }
                const localResult = handleLocalCommand(rawValue);
                if (localResult && localResult.handled) {
                    input.value = '';
                    if (localResult.message) {
                        setFlash(localResult.message, localResult.tone || 'info');
                    } else {
                        setFlash('');
                    }
                    return;
                }
                if (!terminalAccessEnabled) {
                    ensureTerminalAccess({ scroll: true });
                    return;
                }
                if (!agentOnline) {
                    showFlash(`Agent jest offline. Nie można wysłać polecenia ${getShellLabel(currentShell)}.`, 'error', { scroll: true });
                    return;
                }
                void sendCommand(command);
            });
        }

        shellButtons.forEach((button) => {
            button.addEventListener('click', () => {
                const target = normalizeShell(button.dataset.terminalShellButton);
                if (!target) {
                    return;
                }
                setShell(target, { focus: true });
            });
        });


        if (limitControl) {
            limitControl.addEventListener('change', () => {
                const parsed = parseLineLimit(limitControl.value);
                maxVisibleLines = parsed;
                limitControl.value = formatLineLimitValue(parsed);
                storage.set(STORAGE_KEYS.lineLimit, limitControl.value);
                ['powershell', 'cmd'].forEach((shell) => {
                    pruneShellHistory(shell);
                });
                if (shellHistories[currentShell] && shellHistories[currentShell].entries.length > 0) {
                    scrollToBottom();
                }
                ensurePlaceholderVisibility();
            });
        }

        const clearHistoryOnServer = async ({ scroll = true } = {}) => {
            if (isClearingHistory) {
                return;
            }
            isClearingHistory = true;
            if (clearHistoryButton) {
                clearHistoryButton.disabled = true;
                clearHistoryButton.setAttribute('aria-disabled', 'true');
                clearHistoryButton.textContent = 'Czyszczenie…';
            }
            try {
                const response = await fetch(fetchUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ application_id: appId, action: 'clear_history' }),
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || !data || !data.success) {
                    const message = data && data.message ? data.message : 'Nie udało się wyczyścić historii terminala.';
                    throw new Error(message);
                }
                clearAllShellHistories();
                if (typeof data.last_event_id === 'number') {
                    updateLastEventId(data.last_event_id);
                }
                setFlash(data.message || 'Historia terminala została wyczyszczona.', 'info');
                if (scroll) {
                    scrollToAlertStack();
                }
                await loadData({ incremental: false });
            } catch (error) {
                const fallback = 'Nie udało się wyczyścić historii terminala.';
                const message = error instanceof Error ? (error.message || fallback) : fallback;
                showFlash(message, 'error', { scroll: true });
                await loadData({ incremental: false });
            } finally {
                isClearingHistory = false;
                if (clearHistoryButton) {
                    clearHistoryButton.disabled = false;
                    clearHistoryButton.removeAttribute('aria-disabled');
                    clearHistoryButton.textContent = clearHistoryDefaultLabel || 'Wyczyść historię';
                }
            }
        };

        if (clearHistoryButton) {
            clearHistoryButton.addEventListener('click', () => {
                void clearHistoryOnServer({ scroll: true });
            });
        }

        if (adminForm && adminButton) {
            adminForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (!canRequestAdminPermission) {
                    showFlash(ADMIN_PERMISSION_MESSAGE, 'error', { scroll: true });
                    updateAdminControlState({ force: true });
                    return;
                }
                if (!agentOnline) {
                    showFlash('Agent jest offline. Nie można wysłać polecenia podniesienia uprawnień.', 'error', { scroll: true });
                    updateAdminControlState({ force: true });
                    return;
                }
                if (lastAdminState === true) {
                    showFlash(ADMIN_MESSAGES.already, 'info', { scroll: true });
                    updateAdminControlState({ force: true });
                    return;
                }
                if (adminActionState === 'pending') {
                    return;
                }

                setAdminActionState('pending', { force: true });
                const result = await requestAdminPrivileges();
                if (result.success) {
                    showFlash(ADMIN_MESSAGES.queued, 'success', { scroll: true });
                    await loadData({ incremental: false });
                } else {
                    showFlash(result.message || ADMIN_MESSAGES.failed, 'error', { scroll: true });
                }
                updateAdminControlState({ force: true });
            });
        }

        updateAdminControlState({ force: true });
        void loadData({ incremental: false });
    });
})();

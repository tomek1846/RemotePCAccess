(function () {
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const pad = (value) => value.toString().padStart(2, '0');

    const formatBytes = (value) => {
        if (value === null || typeof value === 'undefined') {
            return '';
        }
        const size = Number(value);
        if (!Number.isFinite(size)) {
            return '';
        }
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        let index = 0;
        let current = size;
        while (current >= 1024 && index < units.length - 1) {
            current /= 1024;
            index += 1;
        }
        const precision = index === 0 ? 0 : current >= 100 ? 0 : 1;
        return `${current.toFixed(precision)} ${units[index]}`;
    };

    const formatDate = (isoString) => {
        if (!isoString) {
            return '';
        }
        const date = new Date(isoString);
        if (Number.isNaN(date.getTime())) {
            return '';
        }
        return `${pad(date.getDate())}.${pad(date.getMonth() + 1)}.${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}`;
    };

    const formatTimestamp = (isoString) => {
        if (!isoString) {
            return '';
        }
        const date = new Date(isoString);
        if (Number.isNaN(date.getTime())) {
            return '';
        }
        return `${pad(date.getDate())}.${pad(date.getMonth() + 1)}.${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
    };

    const createElement = (tag, options = {}) => {
        const element = document.createElement(tag);
        if (options.className) {
            element.className = options.className;
        }
        if (options.text) {
            element.textContent = options.text;
        }
        if (options.html) {
            element.innerHTML = options.html;
        }
        return element;
    };

    const showAlert = (container, type, message) => {
        if (!container || !message) {
            return;
        }
        const alert = createElement('div', { className: `alert alert--${type}` });
        alert.textContent = message;
        container.appendChild(alert);
        window.setTimeout(() => {
            alert.classList.add('is-hidden');
            window.setTimeout(() => alert.remove(), 300);
        }, 8000);
    };

    const updateStatus = (element, message, { tone = 'info' } = {}) => {
        if (!element) {
            return;
        }
        element.textContent = message || '';
        element.dataset.tone = tone;
        element.classList.toggle('is-hidden', !message);
    };

    const triggerDownload = (payload) => {
        if (!payload || !payload.file) {
            return;
        }
        const base64 = payload.file;
        const fileName = payload.file_name || 'pobieranie.bin';
        const contentType = payload.content_type || 'application/octet-stream';
        const binary = window.atob(base64);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.charCodeAt(i);
        }
        const blob = new Blob([bytes], { type: contentType });
        const url = window.URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = fileName;
        document.body.appendChild(link);
        link.click();
        window.setTimeout(() => {
            document.body.removeChild(link);
            window.URL.revokeObjectURL(url);
        }, 100);
    };

        const getParentPath = (path) => {
            if (!path) {
                return '';
            }
            const trimmed = path.toString().replace(/[\\/]+$/, '');
            const separator = trimmed.includes('\\') ? '\\' : '/';
            const parts = trimmed.split(separator).filter(Boolean);
            if (!parts.length) {
                if (separator === '\\') {
                    return trimmed.length >= 2 ? `${trimmed.substring(0, 2)}\\` : '\\';
                }
                return '/';
            }
            parts.pop();
            if (!parts.length) {
                return separator === '\\' ? `${trimmed.substring(0, 2)}\\` : '/';
            }
            return parts.join(separator);
        };

        const normalizeOperation = (value) => {
            if (!value) {
                return '';
            }
            const text = value.toString().trim().toLowerCase();
            switch (text) {
                case 'file_list':
                    return 'list';
                case 'file_download':
                    return 'download';
                case 'file_upload':
                    return 'upload';
                case 'file_delete':
                    return 'delete';
                case 'file_rename':
                    return 'rename';
                default:
                    return text;
            }
        };

        const getOperationLabel = (operation) => {
            switch ((operation || '').toString().toLowerCase()) {
                case 'list':
                    return 'Lista katalogu';
                case 'download':
                    return 'Pobieranie pliku';
                case 'upload':
                    return 'Wysyłanie pliku';
                case 'delete':
                    return 'Usuwanie elementu';
                case 'rename':
                    return 'Zmiana nazwy';
                default:
                    return operation ? operation.toUpperCase() : 'Operacja';
            }
        };

        const getLogPrompt = (kind, operation) => {
            const normalized = (kind || '').toString().toLowerCase();
            if (normalized === 'request') {
                return operation === 'list' ? 'LS' : 'CMD';
            }
            if (normalized === 'success') {
                return 'OK';
            }
            if (normalized === 'error') {
                return 'ERR';
            }
            return '·';
        };

        const ADMIN_MESSAGES = {
            already: 'Agent pracuje już z uprawnieniami administratora.',
            queued: 'Polecenie podniesienia uprawnień zostało wysłane do agenta.',
            failed: 'Nie udało się wysłać polecenia podniesienia uprawnień.',
        };

    ready(() => {
        const body = document.body;
        const appId = body.getAttribute('data-app-id');
        const fetchUrlAttr = body.getAttribute('data-fetch-url');
        if (!appId || !fetchUrlAttr) {
            return;
        }

        const fetchUrl = new URL(fetchUrlAttr, window.location.href).toString();
        const pollAttr = Number(body.getAttribute('data-poll-interval') || '0');
        const pollInterval = Number.isFinite(pollAttr) && pollAttr > 0 ? Math.max(800, pollAttr) : 1500;
        const alerts = document.querySelector('[data-alert-stack]');
        const tableBody = document.querySelector('[data-file-rows]');
        const statusMessage = document.querySelector('[data-status-message]');
        const pathInput = document.querySelector('[data-path-input]');
        const upButton = document.querySelector('[data-nav-up]');
        const goButton = document.querySelector('[data-path-go]');
        const refreshButton = document.querySelector('[data-refresh]');
        const downloadButton = document.querySelector('[data-download]');
        const renameButton = document.querySelector('[data-rename]');
        const deleteButton = document.querySelector('[data-delete]');
        const uploadLabel = document.querySelector('.file-manager__upload');
        const uploadInput = document.querySelector('[data-upload-input]');
        const uploadButton = document.querySelector('[data-upload]');
        const logOutput = document.querySelector('[data-log-output]');
        const logPlaceholder = document.querySelector('[data-log-placeholder]');
        const clearLogButton = document.querySelector('[data-log-clear]');
        const overlay = document.querySelector('[data-file-manager-overlay]');
        const statusChip = document.querySelector('[data-status-chip]');
        const adminBadge = document.querySelector('[data-file-manager-admin-badge]');
        const adminForm = document.querySelector('[data-file-manager-admin-form]');
        const adminButton = document.querySelector('[data-file-manager-admin-button]');

        const adminRequestUrl = body.getAttribute('data-admin-request-url') || '';
        const initialAdminAttr = (body.getAttribute('data-initial-admin') || '').toLowerCase();
        let adminState = initialAdminAttr === 'true' ? true : initialAdminAttr === 'false' ? false : null;

        const initialStatusState = (body.getAttribute('data-status-state') || 'unknown').toLowerCase();
        const initialStatusLabel = statusChip ? statusChip.textContent || '' : '';
        const statusLabels = {
            online: initialStatusState === 'online' ? initialStatusLabel || 'Online' : 'Online',
            offline: initialStatusState === 'offline' ? initialStatusLabel || 'Offline' : 'Offline',
        };

        let agentOnline = initialStatusState === 'online';
        const offlineStatusText = 'Agent offline – połącz komputer, aby przeglądać pliki.';

        let lastEventId = 0;
        let pollTimer = null;
        let isPolling = false;
        let pollErrorAnnounced = false;
        let currentPath = '';
        let selectedPath = null;
        let uploadFile = null;
        let lastAnnouncedAgentOnline = null;
        let adminActionState = 'ready';

        const LOG_MAX_ENTRIES = 250;

        const ensureLogPlaceholder = () => {
            if (!logOutput || !logPlaceholder) {
                return;
            }
            const hasEntries = Boolean(logOutput.querySelector('.file-manager__log-entry'));
            logPlaceholder.classList.toggle('is-hidden', hasEntries);
        };

        const appendLogEntry = (kind, message, { path = null, status = null, timestamp = null, detail = null, operation = null } = {}) => {
            if (!logOutput || !message) {
                return;
            }
            const entry = createElement('div', { className: `file-manager__log-entry file-manager__log-entry--${kind}` });
            const prompt = createElement('div', { className: 'file-manager__log-prompt', text: getLogPrompt(kind, operation) });
            entry.appendChild(prompt);

            const content = createElement('div', { className: 'file-manager__log-content' });
            content.appendChild(createElement('div', { className: 'file-manager__log-message', text: message }));

            if (detail) {
                content.appendChild(createElement('div', { className: 'file-manager__log-detail', text: detail }));
            }
            if (path) {
                content.appendChild(createElement('div', { className: 'file-manager__log-path', text: path }));
            }

            const metaParts = [];
            if (status) {
                metaParts.push(status);
            }
            if (timestamp) {
                const formatted = formatTimestamp(timestamp);
                if (formatted) {
                    metaParts.push(formatted);
                }
            }
            if (metaParts.length) {
                const meta = createElement('div', { className: 'file-manager__log-meta' });
                metaParts.forEach((part) => {
                    meta.appendChild(createElement('span', { text: part }));
                });
                content.appendChild(meta);
            }
            entry.appendChild(content);
            logOutput.appendChild(entry);

            const entries = logOutput.querySelectorAll('.file-manager__log-entry');
            if (entries.length > LOG_MAX_ENTRIES) {
                for (let i = 0; i < entries.length - LOG_MAX_ENTRIES; i += 1) {
                    entries[i].remove();
                }
            }

            if (typeof logOutput.scrollTo === 'function') {
                logOutput.scrollTo({ top: logOutput.scrollHeight, behavior: 'smooth' });
            } else {
                logOutput.scrollTop = logOutput.scrollHeight;
            }
            ensureLogPlaceholder();
        };

        const clearLog = () => {
            if (!logOutput) {
                return;
            }
            Array.from(logOutput.querySelectorAll('.file-manager__log-entry')).forEach((entry) => entry.remove());
            ensureLogPlaceholder();
        };

        const schedulePoll = (delay = pollInterval) => {
            if (pollTimer) {
                window.clearTimeout(pollTimer);
            }
            pollTimer = window.setTimeout(() => {
                void poll();
            }, Math.max(0, delay));
        };

        const setButtonsState = () => {
            const selectedRow = tableBody?.querySelector('.is-selected');
            const selectionIsUp = selectedRow?.classList.contains('file-manager__row--up');
            const hasSelection = Boolean(selectedPath) && !selectionIsUp && agentOnline;
            downloadButton?.toggleAttribute('disabled', !hasSelection);
            renameButton?.toggleAttribute('disabled', !hasSelection);
            deleteButton?.toggleAttribute('disabled', !hasSelection);
            const canUpload = agentOnline && Boolean(uploadFile);
            uploadButton?.toggleAttribute('disabled', !canUpload);

            if (uploadInput) {
                const wasDisabled = uploadInput.disabled;
                uploadInput.disabled = !agentOnline;
                if (uploadInput.disabled && !wasDisabled) {
                    uploadInput.value = '';
                    uploadFile = null;
                    if (uploadLabel) {
                        const span = uploadLabel.querySelector('span');
                        if (span) {
                            span.textContent = 'Wybierz plik';
                        }
                    }
                }
            }
            if (uploadLabel) {
                uploadLabel.classList.toggle('is-disabled', !agentOnline);
            }
        };

        const clearSelection = () => {
            selectedPath = null;
            Array.from(tableBody?.querySelectorAll('.is-selected') || []).forEach((row) => {
                row.classList.remove('is-selected');
            });
            setButtonsState();
        };

        const markSelection = (row, path) => {
            Array.from(tableBody?.querySelectorAll('.is-selected') || []).forEach((item) => item.classList.remove('is-selected'));
            selectedPath = path;
            if (row) {
                row.classList.add('is-selected');
            }
            setButtonsState();
        };

        const updateAdminBadge = () => {
            if (!adminBadge) {
                return;
            }
            let label = 'Nieokreślono';
            let className = 'badge badge--muted';
            if (adminState === true) {
                label = 'Administrator';
                className = 'badge badge--success';
            } else if (adminState === false) {
                label = 'Zwykły użytkownik';
                className = 'badge badge--warning';
            }
            adminBadge.textContent = label;
            adminBadge.className = className;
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
            let disable = false;
            let ariaDisabled = false;
            switch (state) {
                case 'offline':
                    label = 'Agent offline';
                    disable = true;
                    ariaDisabled = true;
                    break;
                case 'already-admin':
                    label = 'Uprawnienia aktywne';
                    disable = true;
                    ariaDisabled = true;
                    break;
                case 'pending':
                    label = 'Wysyłanie…';
                    disable = true;
                    ariaDisabled = true;
                    break;
                case 'queued':
                    label = 'Prośba wysłana';
                    disable = true;
                    ariaDisabled = true;
                    break;
                default:
                    break;
            }
            adminButton.textContent = label;
            if (disable) {
                adminButton.setAttribute('disabled', 'true');
            } else {
                adminButton.removeAttribute('disabled');
            }
            adminButton.setAttribute('aria-disabled', ariaDisabled ? 'true' : 'false');
            adminButton.classList.toggle('is-disabled', ariaDisabled || disable);
        };

        const updateAdminControls = ({ force = false } = {}) => {
            if (!adminButton) {
                return;
            }
            let nextState = 'ready';
            if (!agentOnline) {
                nextState = 'offline';
            } else if (adminState === true) {
                nextState = 'already-admin';
            }
            setAdminActionState(nextState, { force: force || adminActionState !== nextState });
        };

        async function requestAdminPrivileges() {
            if (!adminRequestUrl) {
                return { success: false, message: 'Brak adresu do wysłania polecenia podniesienia uprawnień.' };
            }
            try {
                const response = await fetch(adminRequestUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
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
                    schedulePoll(200);
                    return { success: true };
                }
                return {
                    success: false,
                    message: payload && payload.message ? payload.message : ADMIN_MESSAGES.failed,
                };
            } catch (error) {
                return {
                    success: false,
                    message: 'Nie udało się nawiązać połączenia z serwerem.',
                };
            }
        }

        const setAgentOnline = (online, { announce = true } = {}) => {
            const normalized = Boolean(online);
            const changed = agentOnline !== normalized;
            agentOnline = normalized;
            body.setAttribute('data-status-state', normalized ? 'online' : 'offline');
            if (statusChip) {
                statusChip.className = `status-chip status-chip--${normalized ? 'online' : 'offline'}`;
                statusChip.textContent = normalized ? statusLabels.online : statusLabels.offline;
            }
            if (overlay) {
                overlay.classList.toggle('is-active', !normalized);
            }
            if (!normalized) {
                updateStatus(statusMessage, offlineStatusText, { tone: 'warning' });
                clearSelection();
            }
            setButtonsState();
            updateAdminControls({ force: true });
            if (announce && (changed || lastAnnouncedAgentOnline === null)) {
                appendLogEntry('info', normalized ? 'Agent połączony – operacje plików dostępne.' : 'Agent offline – operacje plików zostały wstrzymane.', {
                    timestamp: new Date().toISOString(),
                });
                lastAnnouncedAgentOnline = normalized;
            } else if (changed) {
                lastAnnouncedAgentOnline = normalized;
            }
        };

        async function postOperation(payload, options = {}) {
            const { isUpload = false } = options;
            const headers = { Accept: 'application/json' };
            let body;
            if (isUpload && payload instanceof FormData) {
                body = payload;
            } else {
                headers['Content-Type'] = 'application/json';
                body = JSON.stringify(payload);
            }
            const response = await fetch(fetchUrl, {
                method: 'POST',
                headers,
                body,
                credentials: 'same-origin',
            });
            let data = null;
            try {
                data = await response.json();
            } catch {
                data = null;
            }
            if (!response.ok) {
                const error = new Error((data && data.message) || `Żądanie zakończone kodem ${response.status}`);
                error.payload = data;
                error.status = response.status;
                throw error;
            }
            if (data && data.success) {
                schedulePoll(200);
            }
            setAgentOnline(true, { announce: false });
            return data;
        }

        async function requestList(path) {
            updateStatus(statusMessage, 'Ładowanie zawartości katalogu...', { tone: 'info' });
            try {
                const response = await postOperation({
                    application_id: appId,
                    operation: 'list',
                    path: path || '',
                });
                if (response && response.event_id) {
                    const eventId = Number(response.event_id);
                    if (Number.isFinite(eventId)) {
                        lastEventId = Math.max(lastEventId, eventId);
                    }
                }
            } catch (error) {
                console.error('Nie udało się zażądać listy katalogów:', error);
                const offline = error && typeof error === 'object' && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false, { announce: true });
                    const message = 'Agent jest offline – połącz komputer, aby pobrać listę katalogów.';
                    updateStatus(statusMessage, message, { tone: 'error' });
                    showAlert(alerts, 'error', message);
                    appendLogEntry('error', message, {
                        operation: 'list',
                        timestamp: new Date().toISOString(),
                    });
                } else {
                    showAlert(alerts, 'error', 'Nie udało się wysłać żądania listy katalogu.');
                    updateStatus(statusMessage, 'Błąd podczas pobierania katalogu.', { tone: 'error' });
                }
            }
        }

        function renderEntries(entries, rootPath, parentPath) {
            if (!tableBody) {
                return;
            }
            const previousSelection = selectedPath;
            tableBody.innerHTML = '';
            const effectiveRoot = rootPath || currentPath || '';
            const effectiveParent = parentPath || effectiveRoot || '';

            const parentRow = createElement('tr', { className: 'file-manager__row file-manager__row--up' });
            parentRow.dataset.path = effectiveParent;
            parentRow.dataset.type = 'directory';
            const parentCells = [
                { className: 'file-manager__name file-manager__name--directory', text: '...' },
                { text: 'Folder' },
                { text: '' },
                { text: '' },
                { text: '' },
            ];
            parentCells.forEach((cell, index) => {
                const td = createElement('td');
                if (index === 0) {
                    const label = createElement('span', { className: cell.className, text: cell.text });
                    td.appendChild(label);
                } else if (cell.text) {
                    td.textContent = cell.text;
                }
                parentRow.appendChild(td);
            });
            parentRow.addEventListener('click', () => {
                markSelection(parentRow, parentRow.dataset.path || null);
            });
            parentRow.addEventListener('dblclick', () => {
                requestList(parentRow.dataset.path || effectiveRoot);
            });
            tableBody.appendChild(parentRow);
            if (!entries || !entries.length) {
                const row = createElement('tr', { className: 'file-manager__empty' });
                const cell = createElement('td', { text: 'Katalog jest pusty.' });
                cell.colSpan = 5;
                row.appendChild(cell);
                tableBody.appendChild(row);
                clearSelection();
                return;
            }

            let reselected = false;

            entries.forEach((entry) => {
                const row = createElement('tr', { className: 'file-manager__row' });
                row.dataset.path = entry.path || '';
                row.dataset.type = entry.is_directory ? 'directory' : entry.is_file ? 'file' : 'other';

                const nameCell = createElement('td');
                const label = createElement('span', {
                    className: entry.is_directory ? 'file-manager__name file-manager__name--directory' : 'file-manager__name',
                    text: entry.name || '(bez nazwy)',
                });
                nameCell.appendChild(label);
                row.appendChild(nameCell);

                const typeCell = createElement('td', { text: entry.is_directory ? 'Folder' : 'Plik' });
                row.appendChild(typeCell);

                const sizeCell = createElement('td', { text: entry.is_directory ? '' : formatBytes(entry.size ?? null) });
                row.appendChild(sizeCell);

                const modifiedCell = createElement('td', { text: formatDate(entry.modified_at) });
                row.appendChild(modifiedCell);

                const rights = [];
                if (entry.is_readable) {
                    rights.push('R');
                }
                if (entry.is_writable) {
                    rights.push('W');
                }
                const rightsCell = createElement('td', { text: rights.join('') });
                row.appendChild(rightsCell);

                row.addEventListener('click', () => {
                    markSelection(row, row.dataset.path || null);
                });

                row.addEventListener('dblclick', () => {
                    if (entry.is_directory) {
                        requestList(row.dataset.path || effectiveRoot);
                    } else {
                        markSelection(row, row.dataset.path || null);
                    }
                });

                if (!reselected && previousSelection && (row.dataset.path || '') === previousSelection) {
                    markSelection(row, row.dataset.path || null);
                    reselected = true;
                }

                tableBody.appendChild(row);
            });

            if (!reselected) {
                clearSelection();
            }
        }

        const processEvent = (entry) => {
            if (!entry || !entry.payload) {
                return;
            }
            const payload = entry.payload;
            const operation = normalizeOperation(payload.operation || payload.action || '');
            const payloadKind = (payload.kind || '').toString().toLowerCase();
            const success = Boolean(payload.success);

            if (payload.path) {
                currentPath = payload.path;
            } else if (payload.parent_path) {
                currentPath = payload.parent_path;
            }
            if (pathInput && currentPath) {
                pathInput.value = currentPath;
            }

            if (typeof payload.agent_is_admin === 'boolean') {
                adminState = payload.agent_is_admin;
                updateAdminBadge();
                updateAdminControls({ force: true });
            }

            const timestamp = entry.created_at || null;
            const statusLabel = entry.status || null;
            const operationLabel = getOperationLabel(operation);

            if (payloadKind === 'request') {
                setAgentOnline(true, { announce: false });
                appendLogEntry('request', `${operationLabel} – wysłano do agenta.`, {
                    path: payload.path || payload.parent_path || '',
                    status: statusLabel || 'OCZEKUJE',
                    timestamp,
                    operation,
                });
                if (operation === 'list') {
                    updateStatus(statusMessage, 'Oczekiwanie na odpowiedź agenta...', { tone: 'info' });
                }
                return;
            }

            if (payloadKind !== 'result') {
                return;
            }

            const detailParts = [];
            if (operation === 'list' && Array.isArray(payload.entries)) {
                detailParts.push(`Elementów: ${payload.entries.length}`);
            }
            const detail = detailParts.length ? detailParts.join(' · ') : null;

            if (operation === 'list') {
                if (success && Array.isArray(payload.entries)) {
                    setAgentOnline(true, { announce: false });
                    renderEntries(payload.entries, payload.path || currentPath, payload.parent_path);
                    updateStatus(statusMessage, `Wyświetlono ${payload.entries.length} elementów`, { tone: 'success' });
                    appendLogEntry('success', payload.message || `${operationLabel} zakończona.`, {
                        path: payload.path || currentPath || '',
                        status: statusLabel || 'OK',
                        timestamp,
                        operation,
                        detail,
                    });
                    setButtonsState();
                } else {
                    const message = payload.message || 'Nie udało się pobrać listy katalogu.';
                    updateStatus(statusMessage, message, { tone: 'error' });
                    showAlert(alerts, 'error', message);
                    appendLogEntry('error', message, {
                        path: payload.path || currentPath || '',
                        status: statusLabel || 'BŁĄD',
                        timestamp,
                        operation,
                    });
                }
                return;
            }

            if (operation === 'download' && success) {
                triggerDownload(payload);
            } else if (operation === 'upload' && success) {
                requestList(currentPath || payload.path || '');
            } else if (operation === 'delete' && success) {
                requestList(currentPath || payload.parent_path || payload.path || '');
            } else if (operation === 'rename' && success) {
                const refreshPath = payload.parent_path || (payload.path ? getParentPath(payload.path) : currentPath);
                requestList(refreshPath);
            }

            const message = payload.message || (success ? `${operationLabel} zakończona.` : `${operationLabel} zakończyła się niepowodzeniem.`);
            appendLogEntry(success ? 'success' : 'error', message, {
                path: payload.path || payload.parent_path || '',
                status: statusLabel || (success ? 'OK' : 'BŁĄD'),
                timestamp,
                operation,
                detail,
            });

            if (success) {
                showAlert(alerts, 'success', message);
                setAgentOnline(true, { announce: false });
            } else {
                showAlert(alerts, 'error', message);
            }
        };

        const poll = async () => {
            if (isPolling) {
                return;
            }
            isPolling = true;
            try {
                const params = new URLSearchParams({ application_id: appId });
                if (lastEventId > 0) {
                    params.set('since_id', String(lastEventId));
                }
                const response = await fetch(`${fetchUrl}?${params.toString()}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    throw new Error(`Kod odpowiedzi ${response.status}`);
                }
                const data = await response.json();
                pollErrorAnnounced = false;
                if (Array.isArray(data.entries)) {
                    data.entries.forEach((item) => {
                        if (item && typeof item.id === 'number') {
                            lastEventId = Math.max(lastEventId, item.id);
                        }
                        processEvent(item);
                    });
                }
                if (typeof data.last_event_id === 'number') {
                    lastEventId = Math.max(lastEventId, data.last_event_id);
                }
            } catch (error) {
                console.error('Błąd odpytywania menedżera plików:', error);
                if (!pollErrorAnnounced) {
                    appendLogEntry('error', 'Nie udało się pobrać danych z agenta.', {
                        status: 'BŁĄD',
                        timestamp: new Date().toISOString(),
                    });
                    pollErrorAnnounced = true;
                }
                updateStatus(statusMessage, 'Nie udało się pobrać danych z agenta.', { tone: 'error' });
            } finally {
                isPolling = false;
                schedulePoll(pollInterval);
            }
        };

        const handleRename = async () => {
            const selectedRow = tableBody?.querySelector('.is-selected');
            if (!selectedPath || selectedRow?.classList.contains('file-manager__row--up')) {
                return;
            }
            const currentName = selectedPath.split(/\\|\//).pop();
            const newName = window.prompt('Podaj nową nazwę:', currentName || '');
            if (!newName) {
                return;
            }
            try {
                await postOperation({
                    application_id: appId,
                    operation: 'rename',
                    path: selectedPath,
                    new_name: newName,
                });
                showAlert(alerts, 'info', 'Polecenie zmiany nazwy zostało wysłane.');
            } catch (error) {
                console.error('Zmiana nazwy nie powiodła się:', error);
                const offline = error && typeof error === 'object' && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false, { announce: true });
                    showAlert(alerts, 'error', 'Agent jest offline. Nie można zmienić nazwy.');
                } else {
                    showAlert(alerts, 'error', 'Nie udało się wysłać polecenia zmiany nazwy.');
                }
            }
        };

        const handleDelete = async () => {
            const selectedRow = tableBody?.querySelector('.is-selected');
            if (!selectedPath || selectedRow?.classList.contains('file-manager__row--up')) {
                return;
            }
            const confirmed = window.confirm('Czy na pewno chcesz usunąć zaznaczony element?');
            if (!confirmed) {
                return;
            }
            try {
                await postOperation({
                    application_id: appId,
                    operation: 'delete',
                    path: selectedPath,
                });
                showAlert(alerts, 'info', 'Polecenie usunięcia zostało wysłane.');
            } catch (error) {
                console.error('Usuwanie nie powiodło się:', error);
                const offline = error && typeof error === 'object' && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false, { announce: true });
                    showAlert(alerts, 'error', 'Agent jest offline. Nie można usunąć elementu.');
                } else {
                    showAlert(alerts, 'error', 'Nie udało się wysłać polecenia usunięcia.');
                }
            }
        };

        const handleDownload = async () => {
            const selectedRow = tableBody?.querySelector('.is-selected');
            if (!selectedPath || selectedRow?.classList.contains('file-manager__row--up')) {
                return;
            }
            try {
                await postOperation({
                    application_id: appId,
                    operation: 'download',
                    path: selectedPath,
                });
                showAlert(alerts, 'info', 'Rozpoczęto przygotowanie pobierania.');
            } catch (error) {
                console.error('Pobieranie nie powiodło się:', error);
                const offline = error && typeof error === 'object' && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false, { announce: true });
                    showAlert(alerts, 'error', 'Agent jest offline. Nie można rozpocząć pobierania.');
                } else {
                    showAlert(alerts, 'error', 'Nie udało się rozpocząć pobierania.');
                }
            }
        };

        const handleUpload = async () => {
            if (!uploadFile) {
                return;
            }
            if (!agentOnline) {
                showAlert(alerts, 'error', 'Agent jest offline. Nie można wysłać pliku.');
                return;
            }
            const formData = new FormData();
            formData.append('application_id', appId);
            formData.append('operation', 'upload');
            formData.append('path', currentPath || '');
            formData.append('file', uploadFile);
            try {
                await postOperation(formData, { isUpload: true });
                showAlert(alerts, 'info', 'Plik wysłano do agenta.');
                if (uploadInput) {
                    uploadInput.value = '';
                }
                uploadFile = null;
                setButtonsState();
            } catch (error) {
                console.error('Wysyłanie pliku nie powiodło się:', error);
                const offline = error && typeof error === 'object' && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false, { announce: true });
                    showAlert(alerts, 'error', 'Agent jest offline. Nie można wysłać pliku.');
                } else {
                    showAlert(alerts, 'error', 'Nie udało się wysłać pliku.');
                }
            }
        };

        if (clearLogButton) {
            clearLogButton.addEventListener('click', () => {
                clearLog();
            });
        }

        if (uploadInput) {
            uploadInput.addEventListener('change', () => {
                uploadFile = uploadInput.files && uploadInput.files[0] ? uploadInput.files[0] : null;
                if (uploadLabel) {
                    const span = uploadLabel.querySelector('span');
                    if (span) {
                        span.textContent = uploadFile ? uploadFile.name : 'Wybierz plik';
                    }
                }
                setButtonsState()
            });
        }

        uploadButton?.addEventListener('click', handleUpload);
        renameButton?.addEventListener('click', handleRename);
        deleteButton?.addEventListener('click', handleDelete);
        downloadButton?.addEventListener('click', handleDownload);
        refreshButton?.addEventListener('click', () => {
            void requestList(currentPath || '');
        });
        goButton?.addEventListener('click', () => {
            void requestList(pathInput?.value || '');
        });
        upButton?.addEventListener('click', () => {
            const parent = getParentPath(currentPath) || currentPath || '';
            void requestList(parent);
        });
        pathInput?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                void requestList(pathInput.value || '');
            }
        });

        if (adminForm && adminButton) {
            adminForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (!agentOnline) {
                    showAlert(alerts, 'error', 'Agent jest offline. Nie można wysłać polecenia podniesienia uprawnień.');
                    updateAdminControls({ force: true });
                    return;
                }
                if (adminState === true) {
                    showAlert(alerts, 'info', ADMIN_MESSAGES.already);
                    setAdminActionState('already-admin', { force: true });
                    window.setTimeout(() => updateAdminControls({ force: true }), 3200);
                    return;
                }
                if (adminActionState === 'pending') {
                    return;
                }
                setAdminActionState('pending', { force: true });
                const result = await requestAdminPrivileges();
                if (result.success) {
                    showAlert(alerts, 'success', ADMIN_MESSAGES.queued);
                    appendLogEntry('info', ADMIN_MESSAGES.queued, {
                        timestamp: new Date().toISOString(),
                    });
                    setAdminActionState('queued', { force: true });
                    window.setTimeout(() => updateAdminControls({ force: true }), 4000);
                } else {
                    showAlert(alerts, 'error', result.message || ADMIN_MESSAGES.failed);
                    updateAdminControls({ force: true });
                }
            });
        }

        updateAdminBadge();
        updateAdminControls({ force: true });
        ensureLogPlaceholder();
        setButtonsState();
        setAgentOnline(agentOnline, { announce: true });
        if (agentOnline) {
            updateStatus(statusMessage, 'Wybierz katalog, aby wyświetlić zawartość.', { tone: 'info' });
        } else {
            updateStatus(statusMessage, offlineStatusText, { tone: 'warning' });
        }

        schedulePoll(0);
        void requestList('');
    });
})();
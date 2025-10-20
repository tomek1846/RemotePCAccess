(function () {
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const VIEWER_STORAGE_PREFIX = 'remoteaccesor:file-viewer:';
    const EVENT_CURSOR_STORAGE_PREFIX = 'remoteaccesor:file-events:';
    const WINDOW_TRANSFER_STORAGE_KEY = 'remoteaccesorViewerPayload';

    const loadWindowNamePayload = (expectedType, expectedToken = null) => {
        const raw = window.name;
        if (!raw) {
            return null;
        }
        let payloadEntry = null;
        let parsed = null;
        try {
            parsed = JSON.parse(raw);
            if (parsed && typeof parsed === 'object' && parsed[WINDOW_TRANSFER_STORAGE_KEY]) {
                payloadEntry = parsed[WINDOW_TRANSFER_STORAGE_KEY];
            }
        } catch (error) {
            console.warn('Nie udało się odczytać danych edytora z window.name:', error);
            return null;
        }
        if (!payloadEntry || typeof payloadEntry !== 'object') {
            return null;
        }
        if (expectedToken && payloadEntry.token && payloadEntry.token !== expectedToken) {
            return null;
        }
        if (expectedType && payloadEntry.type && payloadEntry.type !== expectedType) {
            return null;
        }
        try {
            if (parsed && typeof parsed === 'object') {
                delete parsed[WINDOW_TRANSFER_STORAGE_KEY];
                const remainingKeys = parsed && Object.keys(parsed).length > 0;
                window.name = remainingKeys ? JSON.stringify(parsed) : '';
            } else {
                window.name = '';
            }
        } catch (error) {
            console.warn('Nie udało się wyczyścić window.name:', error);
        }
        return payloadEntry.payload || null;
    };

    const loadViewerPayload = (token, expectedType) => {
        const storage = window.sessionStorage;
        if (token && token.startsWith('window:')) {
            const windowPayload = loadWindowNamePayload(expectedType, token);
            if (windowPayload) {
                return windowPayload;
            }
        }
        if (token && storage) {
            const key = `${VIEWER_STORAGE_PREFIX}${token}`;
            try {
                const raw = storage.getItem(key);
                if (raw) {
                    storage.removeItem(key);
                    const parsed = JSON.parse(raw);
                    if (!parsed || typeof parsed !== 'object') {
                        return loadWindowNamePayload(expectedType);
                    }
                    if (expectedType && parsed.type && parsed.type !== expectedType) {
                        return loadWindowNamePayload(expectedType);
                    }
                    return parsed.payload || loadWindowNamePayload(expectedType);
                }
            } catch (error) {
                console.warn('Nie udało się odczytać danych edytora:', error);
                try {
                    storage.removeItem(key);
                } catch (cleanupError) {
                    console.warn('Nie udało się usunąć uszkodzonego wpisu edytora:', cleanupError);
                }
                return loadWindowNamePayload(expectedType);
            }
        }
        return loadWindowNamePayload(expectedType);
    };

    const readEventCursor = (appId) => {
        if (!appId || !window.sessionStorage) {
            return 0;
        }
        try {
            const raw = window.sessionStorage.getItem(`${EVENT_CURSOR_STORAGE_PREFIX}${appId}`);
            if (!raw) {
                return 0;
            }
            const parsed = Number.parseInt(raw, 10);
            return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
        } catch (error) {
            console.warn('Nie udało się odczytać kursora zdarzeń:', error);
            return 0;
        }
    };

    const writeEventCursor = (appId, value) => {
        if (!appId || !window.sessionStorage) {
            return;
        }
        const key = `${EVENT_CURSOR_STORAGE_PREFIX}${appId}`;
        if (!Number.isFinite(value) || value <= 0) {
            window.sessionStorage.removeItem(key);
            return;
        }
        try {
            window.sessionStorage.setItem(key, String(Math.floor(value)));
        } catch (error) {
            console.warn('Nie udało się zapisać kursora zdarzeń:', error);
        }
    };

    const triggerDownload = (payload) => {
        if (!payload || !payload.file) {
            return;
        }
        const base64 = payload.file;
        const fileName = payload.file_name || 'plik.bin';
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

    const clamp = (value, min, max) => {
        if (!Number.isFinite(value)) {
            return min;
        }
        return Math.min(Math.max(value, min), max);
    };

    const WAITING_PREVIEW_MESSAGE = 'Agent przygotowuje podgląd – proszę czekać.';
    const PREPARING_DOWNLOAD_MESSAGE = 'Agent przygotowuje plik do pobrania.';

    const getFileNameFromPath = (path) => {
        if (!path) {
            return '';
        }
        const normalized = path.replace(/\\/g, '/');
        const segments = normalized.split('/').filter(Boolean);
        if (!segments.length) {
            return '';
        }
        return segments[segments.length - 1];
    };

    const deriveDownloadName = (path, fallbackName = '') => {
        const candidate = getFileNameFromPath(path) || fallbackName;
        return candidate || 'pobieranie.bin';
    };

    const extractProgress = (payload) => {
        if (!payload || typeof payload !== 'object') {
            return null;
        }

        const pickNumber = (source, keys) => {
            if (!source) {
                return null;
            }
            for (let i = 0; i < keys.length; i += 1) {
                const key = keys[i];
                if (Object.prototype.hasOwnProperty.call(source, key)) {
                    const value = Number(source[key]);
                    if (Number.isFinite(value)) {
                        return value;
                    }
                }
            }
            return null;
        };

        const direct = pickNumber(payload, [
            'progress_percent',
            'progress_percentage',
            'progressPercent',
            'progressPercentage',
            'percent',
            'percentage',
        ]);
        if (Number.isFinite(direct)) {
            return { percent: clamp(direct, 0, 100) };
        }

        if (payload.progress && typeof payload.progress === 'object') {
            const nested = pickNumber(payload.progress, [
                'progress_percent',
                'progress_percentage',
                'percent',
                'percentage',
            ]);
            if (Number.isFinite(nested)) {
                return { percent: clamp(nested, 0, 100) };
            }
        }

        const current = pickNumber(payload, [
            'progress_current',
            'progress_value',
            'bytes_transferred',
            'processed_bytes',
            'done',
            'current',
        ]);
        const total = pickNumber(payload, [
            'progress_total',
            'progress_max',
            'bytes_total',
            'total_bytes',
            'total',
            'size',
        ]);
        if (Number.isFinite(current) && Number.isFinite(total) && total > 0) {
            return { percent: clamp((current / total) * 100, 0, 100) };
        }

        return null;
    };

    const parseSuccessLike = (value) => {
        if (typeof value === 'boolean') {
            return value;
        }
        if (typeof value === 'number') {
            if (Number.isFinite(value)) {
                return value > 0;
            }
            return null;
        }
        if (typeof value === 'string') {
            const normalized = value.trim().toLowerCase();
            if (!normalized) {
                return null;
            }
            if (['1', 'true', 'yes', 'y', 'on', 'ok', 'success', 'completed', 'complete', 'done'].includes(normalized)) {
                return true;
            }
            if (['0', 'false', 'no', 'n', 'off', 'failed', 'failure', 'error', 'errored', 'canceled', 'cancelled'].includes(normalized)) {
                return false;
            }
        }
        return null;
    };

    const isOperationSuccessful = (payload, fallbackStatus = '') => {
        const direct = parseSuccessLike(payload?.success);
        if (direct !== null) {
            return direct;
        }
        const status = parseSuccessLike(payload?.status);
        if (status !== null) {
            return status;
        }
        const entryStatus = parseSuccessLike(fallbackStatus);
        if (entryStatus !== null) {
            return entryStatus;
        }
        return false;
    };

    const decodeBase64ToText = (base64) => {
        if (!base64) {
            return '';
        }
        try {
            const decoded = window.atob(base64);
            const bytes = new Uint8Array(decoded.length);
            for (let i = 0; i < decoded.length; i += 1) {
                bytes[i] = decoded.charCodeAt(i);
            }
            const decoder = new TextDecoder('utf-8', { fatal: false });
            return decoder.decode(bytes);
        } catch (error) {
            console.warn('Nie udało się zdekodować danych tekstowych:', error);
            return '';
        }
    };

    const normalizeOperation = (value) => {
        if (!value) {
            return '';
        }
        const text = value.toString().trim().toLowerCase();
        switch (text) {
            case 'file_save_text':
                return 'save_text';
            case 'file_download':
                return 'download';
            case 'file_preview':
                return 'preview';
            default:
                return text;
        }
    };

    const getParentPath = (path) => {
        if (!path) {
            return '';
        }
        const normalized = path.replace(/\\/g, '/');
        const segments = normalized.split('/');
        if (segments.length <= 1) {
            return '';
        }
        segments.pop();
        let parent = segments.join('/');
        if (/^[A-Za-z]:$/.test(parent)) {
            parent += '/';
        }
        if (path.includes('\\') && !path.includes('/')) {
            parent = parent.replace(/\//g, '\\');
        }
        return parent;
    };

    const getOperationLabel = (operation) => {
        switch (operation) {
            case 'save_text':
                return 'Zapis pliku tekstowego';
            case 'download':
                return 'Pobieranie pliku';
            case 'preview':
                return 'Podgląd pliku';
            default:
                return 'Operacja';
        }
    };

    const showAlert = (container, type, message) => {
        if (!container || !message) {
            return null;
        }
        const alert = document.createElement('div');
        alert.className = `alert alert--${type}`;
        alert.textContent = message;
        container.appendChild(alert);
        window.setTimeout(() => {
            while (container.children.length > 4) {
                container.removeChild(container.firstElementChild);
            }
            alert.classList.add('is-hidden');
            window.setTimeout(() => alert.remove(), 300);
        }, 6000);
        return alert;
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

        const storageAvailable = (() => {
            try {
                const { localStorage } = window;
                if (!localStorage) {
                    return false;
                }
                const testKey = 'remoteaccesor:file-manager:test';
                localStorage.setItem(testKey, '1');
                localStorage.removeItem(testKey);
                return true;
            } catch (error) {
                return false;
            }
        })();

        const makeStorageKey = (name) => `remoteaccesor:file-manager:${name}:${appId || ''}`;
        const lastPathKey = makeStorageKey('last-path');

        const rememberLastPath = (path) => {
            if (!storageAvailable) {
                return;
            }
            try {
                const value = typeof path === 'string' ? path : '';
                window.localStorage.setItem(lastPathKey, value);
            } catch (error) {
                console.warn('Nie udało się zapisać ścieżki powrotu edytora:', error);
            }
        };

        const fetchUrl = new URL(fetchUrlAttr, window.location.href).toString();
        const downloadUrlAttr = body.getAttribute('data-download-url');
        const downloadUrl = downloadUrlAttr
            ? new URL(downloadUrlAttr, window.location.href).toString()
            : '';
        const pollAttr = Number(body.getAttribute('data-poll-interval') || '0');
        const pollInterval = Number.isFinite(pollAttr) && pollAttr > 0 ? Math.max(800, pollAttr) : 1500;
        const viewerToken = body.getAttribute('data-viewer-token') || '';
        const backUrl = body.getAttribute('data-back-url') || '';
        const fallbackPath = body.getAttribute('data-initial-path') || '';
        const fallbackName = body.getAttribute('data-initial-name') || '';
        const statusChip = document.querySelector('[data-status-chip]');
        const alerts = document.querySelector('[data-alert-stack]');
        const viewerStatus = document.querySelector('[data-viewer-status]');
        const editorName = document.querySelector('[data-editor-name]');
        const editorPath = document.querySelector('[data-editor-path]');
        const editorExtension = document.querySelector('[data-editor-extension]');
        const textarea = document.querySelector('[data-editor-text]');
        const downloadButton = document.querySelector('[data-editor-download]');
        const saveButton = document.querySelector('[data-editor-save]');
        const exitButton = document.querySelector('[data-editor-exit]');
        const backLink = document.querySelector('[data-viewer-back-link]');
        const searchButton = document.querySelector('[data-editor-search]');
        const lineIndicator = document.querySelector('[data-editor-line]');
        const lineNumbers = document.querySelector('[data-editor-lines]');

        const initialState = body.getAttribute('data-status-state') || 'unknown';
        const statusLabels = {
            online: initialState === 'online' && statusChip ? statusChip.textContent || 'Online' : 'Online',
            offline: initialState === 'offline' && statusChip ? statusChip.textContent || 'Offline' : 'Offline',
        };

        let agentOnline = initialState === 'online';
        let lastEventId = readEventCursor(appId);
        const persistLastEventId = () => writeEventCursor(appId, lastEventId);
        let pollTimer = null;
        let isPolling = false;
        let pollErrorAnnounced = false;
        const pendingSaveActions = new Set();
        const pendingDownloadActions = new Map();

        const updateStatus = (message, tone = 'info') => {
            const normalizedMessage = (message || '').toString().trim();
            if (!normalizedMessage) {
                return;
            }
            const toneMap = {
                success: 'success',
                warning: 'warning',
                error: 'error',
                info: 'info',
                muted: 'info',
            };
            const variant = toneMap[tone] || 'info';
            if (alerts) {
                const statusAlerts = alerts.querySelectorAll('.alert[data-status-alert="true"]');
                statusAlerts.forEach((node) => {
                    if (node && node.parentElement === alerts) {
                        node.remove();
                    }
                });
            }
            const alert = showAlert(alerts, variant, normalizedMessage);
            if (alert) {
                alert.dataset.statusAlert = 'true';
            }
        };

        const updateViewerStatus = (message, tone = 'muted') => {
            if (!viewerStatus) {
                return;
            }
            viewerStatus.textContent = message || '';
            viewerStatus.dataset.tone = tone;
            viewerStatus.classList.toggle('is-hidden', !message);
        };

        const syncLineNumbersScroll = () => {
            if (!textarea || !lineNumbers) {
                return;
            }
            lineNumbers.style.transform = `translateY(${-textarea.scrollTop}px)`;
        };

        const refreshLineNumbers = () => {
            if (!textarea || !lineNumbers) {
                return;
            }
            const value = textarea.value ?? '';
            const lines = value ? value.split(/\r\n|\r|\n/).length : 1;
            const count = Math.max(1, lines);
            const numbers = [];
            for (let index = 1; index <= count; index += 1) {
                numbers.push(index);
            }
            lineNumbers.textContent = numbers.length > 0 ? numbers.join('\n') : '1';
            syncLineNumbersScroll();
        };

        const updateLineIndicator = () => {
            if (!textarea || !lineIndicator) {
                return;
            }
            const value = textarea.value ?? '';
            let caret = 0;
            try {
                caret = textarea.selectionStart ?? 0;
            } catch (error) {
                caret = 0;
            }
            const normalizedCaret = Number.isFinite(caret)
                ? Math.max(0, Math.min(caret, value.length))
                : 0;
            const prefix = value.slice(0, normalizedCaret);
            const lineNumber = prefix ? prefix.split(/\r\n|\r|\n/).length : 1;
            lineIndicator.textContent = `Linia ${lineNumber}`;
            syncLineNumbersScroll();
        };

        let lastSearchQuery = '';

        const handleSearch = () => {
            if (!textarea) {
                return;
            }
            const promptValue = window.prompt('Wprowadź szukany tekst:', lastSearchQuery);
            if (promptValue === null) {
                return;
            }
            const query = promptValue.trim();
            if (!query) {
                return;
            }
            lastSearchQuery = query;
            const content = textarea.value || '';
            if (!content) {
                updateStatus('Dokument jest pusty.', 'warning');
                return;
            }
            const startIndex = textarea.selectionEnd ?? 0;
            const forwardIndex = content.indexOf(query, startIndex === content.length ? 0 : startIndex);
            const foundIndex = forwardIndex !== -1 ? forwardIndex : content.indexOf(query);
            if (foundIndex === -1) {
                updateStatus('Nie znaleziono szukanej frazy.', 'warning');
                return;
            }
            const endIndex = foundIndex + query.length;
            textarea.focus();
            textarea.setSelectionRange(foundIndex, endIndex);
            const preceding = content.slice(0, foundIndex);
            const lineNumber = preceding ? preceding.split(/\r\n|\r|\n/).length : 1;
            updateStatus(`Znaleziono frazę na linii ${lineNumber}.`, 'info');
            updateLineIndicator();
        };

        const setAgentOnline = (online, { announce = true } = {}) => {
            const normalized = Boolean(online);
            const changed = agentOnline !== normalized;
            agentOnline = normalized;
            body.setAttribute('data-status-state', normalized ? 'online' : 'offline');
            if (statusChip) {
                statusChip.className = `status-chip status-chip--${normalized ? 'online' : 'offline'}`;
                statusChip.textContent = normalized ? statusLabels.online : statusLabels.offline;
            }
            if (!normalized) {
                updateStatus('Agent offline – nie można wykonać operacji.', 'warning');
                updateViewerStatus('Agent offline – edycja niedostępna.', 'warning');
            }
            if (announce && changed) {
                showAlert(alerts, normalized ? 'success' : 'warning', normalized
                    ? 'Agent połączony – zapisywanie dostępne.'
                    : 'Agent offline – funkcje zostały wstrzymane.');
            }
            if (changed && normalized) {
                updateViewerStatus('Agent online – edycja dostępna.', 'success');
            }
            setButtonsState();
        };

        const viewerData = loadViewerPayload(viewerToken, 'text');
        const pendingActionIdAttr = Number(body?.dataset?.pendingActionId
            ?? body?.getAttribute?.('data-pending-action-id') ?? NaN);
        let initialPendingActionId = Number(viewerData?.pendingActionId
            ?? viewerData?.pending_action_id ?? NaN);
        if (!Number.isFinite(initialPendingActionId) && Number.isFinite(pendingActionIdAttr)) {
            initialPendingActionId = pendingActionIdAttr;
        }
        let currentFile = {
            path: viewerData?.path || fallbackPath || '',
            name: viewerData?.name || fallbackName || fallbackPath.split(/[\\/]/).pop() || 'Nowy plik tekstowy',
            isNew: Boolean(viewerData?.isNew),
            lastSavedContent: viewerData?.content ?? '',
            dirty: false,
            saving: false,
            pendingContent: null,
            pendingActionId: Number(initialPendingActionId),
        };
        if (!Number.isFinite(currentFile.pendingActionId) || currentFile.pendingActionId <= 0) {
            currentFile.pendingActionId = null;
        }

        const persistCurrentDirectory = () => {
            const sourcePath = currentFile?.path || fallbackPath || '';
            const directory = getParentPath(sourcePath);
            rememberLastPath(directory || sourcePath || '');
        };

        persistCurrentDirectory();

        let shouldRequestInitialPreview = false;
        const initialPreviewPath = currentFile.path || fallbackPath || '';

        if (!viewerData) {
            if (initialPreviewPath) {
                shouldRequestInitialPreview = true;
                updateStatus('Brak danych pliku – ponawiam żądanie podglądu.', 'info');
                updateViewerStatus('Brak danych pliku – trwa ponowne pobieranie z agenta.', 'info');
            } else {
                updateStatus('Brak danych pliku – wróć do eksploratora.', 'error');
                updateViewerStatus('Nie udało się odczytać danych pliku.', 'error');
            }
            if (textarea) {
                textarea.value = '';
                refreshLineNumbers();
                updateLineIndicator();
                textarea.setAttribute('disabled', 'true');
            }
            downloadButton?.setAttribute('disabled', 'true');
            saveButton?.setAttribute('disabled', 'true');
        } else if (textarea) {
            textarea.value = viewerData.content ?? '';
            refreshLineNumbers();
            updateLineIndicator();
            if (currentFile.pendingActionId && !viewerData.content) {
                textarea.setAttribute('disabled', 'true');
            } else {
                textarea.removeAttribute('disabled');
            }
        }

        const computeExtensionLabel = (file) => {
            if (!file) {
                return '';
            }
            const sourceName = (file.name || '').toString();
            const path = (file.path || '').toString();
            const candidate = sourceName || (path.split(/[\\/]/).pop() || '');
            if (!candidate) {
                return '';
            }
            const lastDot = candidate.lastIndexOf('.');
            if (lastDot <= 0 || lastDot === candidate.length - 1) {
                return '';
            }
            return candidate.slice(lastDot + 1).toUpperCase();
        };

        const updateFileMetadata = () => {
            if (editorName) {
                editorName.textContent = currentFile.name || '';
                editorName.classList.toggle('is-hidden', !currentFile.name);
            }
            if (editorPath) {
                editorPath.textContent = currentFile.path || '';
                editorPath.classList.toggle('is-hidden', !currentFile.path);
            }
            if (editorExtension) {
                const extension = computeExtensionLabel(currentFile);
                const label = extension || 'Brak';
                editorExtension.textContent = label;
                editorExtension.dataset.empty = extension ? 'false' : 'true';
            }
        };

        const setButtonsState = () => {
            const hasFile = Boolean(currentFile);
            const canDownload = hasFile && Boolean(currentFile.path) && agentOnline;
            downloadButton?.toggleAttribute('disabled', !canDownload);
            const canSave = hasFile && textarea && agentOnline && !currentFile.pendingActionId;
            saveButton?.toggleAttribute('disabled', !canSave || currentFile.saving);
            const canSearch = hasFile && textarea && !textarea.hasAttribute('disabled');
            searchButton?.toggleAttribute('disabled', !canSearch);
        };

        if (viewerData?.pending && !currentFile.pendingActionId && initialPreviewPath) {
            shouldRequestInitialPreview = true;
        }

        if (currentFile.pendingActionId) {
            updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
        } else {
            updateViewerStatus(currentFile.isNew
                ? 'Nowy plik – zapisz, aby utworzyć na dysku.'
                : 'Zawartość wczytana z agenta.', 'info');
        }
        updateFileMetadata();
        setButtonsState();
        refreshLineNumbers();
        updateLineIndicator();

        let previewRequestInFlight = false;
        let previewRequested = Boolean(currentFile.pendingActionId);
        const initialPreviewTarget = initialPreviewPath;

        const requestPreview = async (path, { force = false } = {}) => {
            const normalizedPath = (path || '').toString().trim();
            if (!normalizedPath) {
                return;
            }
            if (previewRequestInFlight) {
                return;
            }
            if (!force && (currentFile?.pendingActionId || previewRequested)) {
                return;
            }
            if (!agentOnline) {
                updateStatus('Agent offline – podgląd niedostępny.', 'warning');
                updateViewerStatus('Agent offline – podgląd niedostępny.', 'warning');
                previewRequested = false;
                return;
            }
            previewRequestInFlight = true;
            previewRequested = true;
            currentFile.pendingActionId = null;
            currentFile.path = currentFile.path || normalizedPath;
            updateFileMetadata();
            updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
            updateStatus('Wysyłanie żądania podglądu do agenta.', 'info');
            if (textarea) {
                textarea.setAttribute('disabled', 'true');
            }
            setButtonsState();
            try {
                const response = await postOperation({
                    application_id: appId,
                    operation: 'preview',
                    path: normalizedPath,
                });
                const actionId = Number(response?.action_id ?? NaN);
                if (Number.isFinite(actionId) && actionId > 0) {
                    currentFile.pendingActionId = actionId;
                    updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
                    updateStatus(WAITING_PREVIEW_MESSAGE, 'info');
                    persistCurrentDirectory();
                } else {
                    previewRequested = false;
                    const message = 'Nie otrzymano identyfikatora żądania podglądu.';
                    updateViewerStatus(message, 'error');
                    updateStatus(message, 'error');
                }
            } catch (error) {
                previewRequested = false;
                console.error('Ponowne żądanie podglądu nie powiodło się:', error);
                const offline = error && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false);
                    updateViewerStatus('Agent offline – podgląd niedostępny.', 'error');
                    updateStatus('Agent offline – podgląd niedostępny.', 'error');
                } else if (error && error.payload && error.payload.message) {
                    updateViewerStatus(error.payload.message, 'error');
                    updateStatus(error.payload.message, 'error');
                } else {
                    updateViewerStatus('Nie udało się wysłać żądania podglądu.', 'error');
                    updateStatus('Nie udało się wysłać żądania podglądu.', 'error');
                }
            } finally {
                previewRequestInFlight = false;
                setButtonsState();
            }
        };

        const schedulePoll = (delay = pollInterval) => {
            if (pollTimer) {
                window.clearTimeout(pollTimer);
            }
            pollTimer = window.setTimeout(() => {
                void poll();
            }, Math.max(0, delay));
        };

        const startDownloadStream = (actionId, path) => {
            if (!downloadUrl || !Number.isFinite(actionId)) {
                return false;
            }
            try {
                const url = new URL(downloadUrl);
                url.searchParams.set('application_id', appId);
                url.searchParams.set('action_id', String(actionId));
                if (path) {
                    url.searchParams.set('path', path);
                }
                url.searchParams.set('_', Date.now().toString());
                const link = document.createElement('a');
                link.href = url.toString();
                link.rel = 'noopener';
                const suggestedName = deriveDownloadName(path || currentFile?.path, currentFile?.name);
                link.setAttribute('download', suggestedName);
                link.style.display = 'none';
                document.body.appendChild(link);
                link.click();
                window.setTimeout(() => {
                    if (link.parentNode) {
                        link.parentNode.removeChild(link);
                    }
                }, 1000);
                return true;
            } catch (error) {
                console.error('Nie udało się rozpocząć pobierania pliku:', error);
                return false;
            }
        };

        const registerDownloadAction = (actionId, path) => {
            if (!Number.isFinite(actionId)) {
                return;
            }
            const record = {
                path: path || null,
                started: false,
            };
            if (downloadUrl) {
                record.started = startDownloadStream(actionId, record.path || undefined);
                if (!record.started) {
                    console.warn('Nie udało się zainicjować strumieniowego pobierania – oczekiwanie na dane od agenta.');
                }
            }
            pendingDownloadActions.set(actionId, record);
            schedulePoll(0);
        };

        const resolveDownloadAction = (actionId) => {
            if (!Number.isFinite(actionId)) {
                return null;
            }
            const record = pendingDownloadActions.get(actionId);
            if (!record) {
                return null;
            }
            pendingDownloadActions.delete(actionId);
            return record;
        };

        const postOperation = async (payload) => {
            const response = await fetch(fetchUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                },
                credentials: 'same-origin',
                body: JSON.stringify(payload),
            });
            let data = null;
            try {
                data = await response.json();
            } catch (error) {
                data = null;
            }
            if (!response.ok) {
                const err = new Error(data && data.message ? data.message : `Żądanie zakończone kodem ${response.status}`);
                err.payload = data;
                err.status = response.status;
                throw err;
            }
            if (data && data.success) {
                schedulePoll(200);
            }
            setAgentOnline(true, { announce: false });
            return data;
        };

        if (shouldRequestInitialPreview && initialPreviewTarget) {
            void requestPreview(initialPreviewTarget, { force: true });
        }

        const handleSave = async () => {
            if (!textarea || !currentFile) {
                return;
            }
            if (!agentOnline) {
                showAlert(alerts, 'error', 'Agent jest offline. Nie można zapisać pliku.');
                return;
            }
            const path = currentFile.path || '';
            if (!path) {
                showAlert(alerts, 'error', 'Brak ścieżki pliku do zapisania. Wróć do eksploratora.');
                return;
            }
            const content = textarea.value ?? '';
            currentFile.saving = true;
            updateViewerStatus('Proszę czekać trwa zapisywanie.', 'info');
            setButtonsState();
            try {
                const response = await postOperation({
                    application_id: appId,
                    operation: 'save_text',
                    path,
                    content,
                });
                if (response && typeof response.action_id === 'number') {
                    pendingSaveActions.add(Number(response.action_id));
                }
                currentFile.pendingContent = content;
                updateStatus('Polecenie zapisu wysłane do agenta.', 'info');
            } catch (error) {
                currentFile.saving = false;
                setButtonsState();
                console.error('Zapis pliku nie powiódł się:', error);
                const offline = error && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false);
                    showAlert(alerts, 'error', 'Agent jest offline. Nie można zapisać pliku.');
                    updateViewerStatus('Agent offline – zapis niedostępny.', 'error');
                } else if (error && error.payload && error.payload.message) {
                    updateViewerStatus(error.payload.message, 'error');
                    showAlert(alerts, 'error', error.payload.message);
                } else {
                    updateViewerStatus('Błąd podczas zapisywania.', 'error');
                    showAlert(alerts, 'error', 'Nie udało się wysłać polecenia zapisu pliku.');
                }
            }
        };

        const handleDownload = async () => {
            if (!currentFile || !currentFile.path) {
                updateStatus('Brak ścieżki pliku – zapisz plik przed pobraniem.', 'warning');
                updateViewerStatus('Brak ścieżki pliku – zapisz plik przed pobraniem.', 'warning');
                return;
            }
            if (!agentOnline) {
                updateStatus('Agent jest offline. Nie można pobrać pliku.', 'error');
                updateViewerStatus('Agent offline – pobieranie niedostępne.', 'error');
                return;
            }
            updateViewerStatus('Zlecanie pobrania pliku.', 'info');
            updateStatus('Żądanie pobrania wysłane do agenta.', 'info');
            try {
                const response = await postOperation({
                    application_id: appId,
                    operation: 'download',
                    path: currentFile.path,
                });
                if (response && typeof response.action_id === 'number') {
                    registerDownloadAction(Number(response.action_id), currentFile.path);
                    updateViewerStatus(PREPARING_DOWNLOAD_MESSAGE, 'info');
                    updateStatus(PREPARING_DOWNLOAD_MESSAGE, 'info');
                }
            } catch (error) {
                console.error('Pobieranie pliku nie powiodło się:', error);
                const offline = error && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false);
                    updateStatus('Agent jest offline. Nie można pobrać pliku.', 'error');
                    updateViewerStatus('Agent offline – pobieranie niedostępne.', 'error');
                } else if (error && error.payload && error.payload.message) {
                    updateStatus(error.payload.message, 'error');
                    updateViewerStatus(error.payload.message, 'error');
                } else {
                    updateStatus('Nie udało się zlecić pobrania pliku.', 'error');
                    updateViewerStatus('Nie udało się zlecić pobrania pliku.', 'error');
                }
            }
        };

        const processEvent = (entry) => {
            if (!entry || !entry.payload) {
                return;
            }
            const payload = entry.payload;
            const operation = normalizeOperation(payload.operation || payload.action || '');
            const kind = (payload.payload_kind || payload.kind || '').toString().toLowerCase();
            const success = isOperationSuccessful(payload, entry.status);
            const actionId = Number(payload.action_id ?? payload.actionId ?? NaN);

            if (kind === 'request') {
                setAgentOnline(true, { announce: false });
                if (operation === 'save_text') {
                    updateViewerStatus('Proszę czekać trwa zapisywanie.', 'info');
                } else if (operation === 'download') {
                    updateViewerStatus(PREPARING_DOWNLOAD_MESSAGE, 'info');
                    updateStatus(PREPARING_DOWNLOAD_MESSAGE, 'info');
                } else if (operation === 'preview' && currentFile.pendingActionId
                    && Number.isFinite(actionId) && actionId === currentFile.pendingActionId) {
                    updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
                }
                return;
            }

            if (kind === 'progress') {
                const progress = extractProgress(payload);
                if (progress) {
                    if (operation === 'download') {
                        updateViewerStatus(PREPARING_DOWNLOAD_MESSAGE, 'info');
                        updateStatus(PREPARING_DOWNLOAD_MESSAGE, 'info');
                    } else if (operation === 'preview' && currentFile.pendingActionId
                        && Number.isFinite(actionId) && actionId === currentFile.pendingActionId) {
                        updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
                    }
                }
                return;
            }

            if (kind !== 'result') {
                return;
            }

            if (operation === 'save_text') {
                if (Number.isFinite(actionId)) {
                    pendingSaveActions.delete(actionId);
                }
                currentFile.saving = false;
                setButtonsState();
                if (success) {
                    currentFile.isNew = false;
                    currentFile.path = payload.path || currentFile.path;
                    currentFile.name = payload.file_name || currentFile.name;
                    currentFile.lastSavedContent = currentFile.pendingContent ?? textarea?.value ?? '';
                    currentFile.pendingContent = null;
                    currentFile.dirty = false;
                    persistCurrentDirectory();
                    updateViewerStatus('Zmiany zapisane.', 'success');
                    updateStatus('Zapis pliku zakończony powodzeniem.', 'success');
                    updateFileMetadata();
                    refreshLineNumbers();
                    updateLineIndicator();
                } else {
                    const message = payload.message || 'Błąd podczas zapisywania.';
                    updateViewerStatus(message, 'error');
                    showAlert(alerts, 'error', message);
                }
                return;
            }

            if (operation === 'preview' && currentFile.pendingActionId
                && Number.isFinite(actionId) && actionId === currentFile.pendingActionId) {
                currentFile.pendingActionId = null;
                if (success && payload.file) {
                    const text = decodeBase64ToText(payload.file);
                    currentFile.path = payload.path || currentFile.path;
                    currentFile.name = payload.file_name || currentFile.name;
                    currentFile.lastSavedContent = text;
                    currentFile.dirty = false;
                    currentFile.isNew = false;
                    if (textarea) {
                        textarea.value = text;
                        textarea.removeAttribute('disabled');
                        refreshLineNumbers();
                        updateLineIndicator();
                    }
                    updateFileMetadata();
                    persistCurrentDirectory();
                    updateViewerStatus('Plik wczytany – można rozpocząć edycję.', 'success');
                    updateStatus('Podgląd pliku został wczytany.', 'success');
                } else {
                    const message = payload.message || 'Nie udało się wczytać pliku.';
                    updateViewerStatus(message, 'error');
                    updateStatus(message, 'error');
                }
                setButtonsState();
                return;
            }

            if (operation === 'download') {
                const downloadMeta = resolveDownloadAction(actionId);
                if (success) {
                    if ((!downloadMeta || !downloadMeta.started) && payload.file) {
                        triggerDownload(payload);
                    }
                    updateViewerStatus('Plik pobrany.', 'success');
                    updateStatus('Plik pobrano na urządzenie.', 'success');
                } else {
                    const message = payload.message || 'Nie udało się pobrać pliku.';
                    updateViewerStatus(message, 'error');
                    showAlert(alerts, 'error', message);
                }
                return;
            }
        };

        const poll = async () => {
            if (isPolling) {
                return;
            }
            isPolling = true;
            try {
                const params = new URLSearchParams({
                    application_id: appId,
                });
                if (lastEventId > 0) {
                    params.set('since_id', String(lastEventId));
                }
                const response = await fetch(`${fetchUrl}?${params.toString()}`, {
                    method: 'GET',
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const data = await response.json();
                if (data && data.success && Array.isArray(data.entries)) {
                    data.entries.forEach((entry) => {
                        if (entry && entry.id) {
                            lastEventId = Math.max(lastEventId, Number(entry.id));
                        }
                        processEvent(entry);
                    });
                    pollErrorAnnounced = false;
                } else {
                    if (!pollErrorAnnounced) {
                        showAlert(alerts, 'error', 'Nie udało się pobrać komunikatów od agenta.');
                        pollErrorAnnounced = true;
                    }
                }
                if (data && typeof data.last_event_id === 'number') {
                    lastEventId = Math.max(lastEventId, Number(data.last_event_id));
                }
                persistLastEventId();
            } catch (error) {
                console.error('Błąd podczas odpytywania agenta:', error);
                if (!pollErrorAnnounced) {
                    showAlert(alerts, 'error', 'Błąd połączenia z serwerem zdarzeń.');
                    pollErrorAnnounced = true;
                }
            } finally {
                isPolling = false;
                schedulePoll(pollInterval);
            }
        };

        schedulePoll(0);

        textarea?.addEventListener('input', () => {
            if (!currentFile) {
                return;
            }
            const text = textarea.value ?? '';
            currentFile.dirty = currentFile.isNew || text !== (currentFile.lastSavedContent ?? '');
            updateViewerStatus(
                currentFile.dirty ? 'Wprowadzone zmiany nie są zapisane.' : 'Wszystkie zmiany zapisane.',
                currentFile.dirty ? 'warning' : 'success',
            );
            refreshLineNumbers();
            updateLineIndicator();
        });

        textarea?.addEventListener('keyup', updateLineIndicator);
        textarea?.addEventListener('click', updateLineIndicator);
        textarea?.addEventListener('select', updateLineIndicator);
        textarea?.addEventListener('focus', updateLineIndicator);
        textarea?.addEventListener('scroll', syncLineNumbersScroll);

        searchButton?.addEventListener('click', (event) => {
            event.preventDefault();
            handleSearch();
        });

        saveButton?.addEventListener('click', (event) => {
            event.preventDefault();
            void handleSave();
        });

        downloadButton?.addEventListener('click', (event) => {
            event.preventDefault();
            void handleDownload();
        });

        backLink?.addEventListener('click', () => {
            persistCurrentDirectory();
        });

        exitButton?.addEventListener('click', (event) => {
            event.preventDefault();
            if (currentFile && currentFile.dirty) {
                const confirmed = window.confirm('Masz niezapisane zmiany. Czy na pewno chcesz wyjść?');
                if (!confirmed) {
                    return;
                }
            }
            persistCurrentDirectory();
            if (backUrl) {
                window.location.href = backUrl;
            } else {
                window.history.back();
            }
        });

        window.addEventListener('beforeunload', (event) => {
            if (currentFile && currentFile.dirty) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
    });
})();
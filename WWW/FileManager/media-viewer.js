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
            console.warn('Nie udało się odczytać danych podglądu z window.name:', error);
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
                console.warn('Nie udało się odczytać danych podglądu:', error);
                try {
                    storage.removeItem(key);
                } catch (cleanupError) {
                    console.warn('Nie udało się usunąć uszkodzonego wpisu podglądu:', cleanupError);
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

    const normalizeOperation = (value) => {
        if (!value) {
            return '';
        }
        const text = value.toString().trim().toLowerCase();
        switch (text) {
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

    const showAlert = (container, type, message) => {
        if (!container || !message) {
            return null;
        }
        const alert = document.createElement('div');
        alert.className = `alert alert--${type}`;
        alert.textContent = message;
        container.appendChild(alert);
        while (container.children.length > 4) {
            container.removeChild(container.firstElementChild);
        }
        window.setTimeout(() => {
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
                console.warn('Nie udało się zapisać ścieżki powrotu:', error);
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
        const titleElement = document.querySelector('[data-media-title]');
        const extensionElement = document.querySelector('[data-media-extension]');
        const pathElement = document.querySelector('[data-media-path]');
        const container = document.querySelector('[data-media-container]');
        const placeholder = document.querySelector('[data-media-placeholder]');
        const downloadButton = document.querySelector('[data-media-download]');
        const exitButton = document.querySelector('[data-media-exit]');
        const backLink = document.querySelector('[data-viewer-back-link]');
        const kindAttr = body.getAttribute('data-media-kind') || '';

        const zoomClass = 'viewer-media--zoomed';
        const bodyZoomClass = 'viewer-media-is-zoomed';

        const closeZoom = () => {
            container?.classList.remove(zoomClass);
            document.body.classList.remove(bodyZoomClass);
        };

        const toggleZoom = (force) => {
            if (!container) {
                return;
            }
            const shouldZoom = typeof force === 'boolean'
                ? force
                : !container.classList.contains(zoomClass);
            container.classList.toggle(zoomClass, shouldZoom);
            document.body.classList.toggle(bodyZoomClass, shouldZoom);
        };

        const attachZoom = (element) => {
            if (!element) {
                return;
            }
            element.classList.add('viewer-media__content');
            element.addEventListener('click', (event) => {
                if (event.button !== 0) {
                    return;
                }
                toggleZoom();
            });
        };

        container?.addEventListener('click', (event) => {
            if (!container.classList.contains(zoomClass)) {
                return;
            }
            if (event.target === container) {
                toggleZoom(false);
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeZoom();
            }
        });

        const initialState = body.getAttribute('data-status-state') || 'unknown';
        const statusLabels = {
            online: initialState === 'online' && statusChip ? statusChip.textContent || 'Online' : 'Online',
            offline: initialState === 'offline' && statusChip ? statusChip.textContent || 'Offline' : 'Offline',
        };

        let agentOnline = initialState === 'online';
        let lastEventId = readEventCursor(appId);
        const persistLastEventId = () => writeEventCursor(appId, lastEventId);
        let isPolling = false;
        let pollTimer = null;
        let pollErrorAnnounced = false;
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

        const updateMetadata = () => {
            if (titleElement) {
                titleElement.textContent = currentFile.name || '';
                titleElement.classList.toggle('is-hidden', !currentFile.name);
            }
            if (pathElement) {
                pathElement.textContent = currentFile.path || '';
                pathElement.classList.toggle('is-hidden', !currentFile.path);
            }
            if (extensionElement) {
                const extension = computeExtensionLabel(currentFile);
                const label = extension || 'Brak';
                extensionElement.textContent = label;
                extensionElement.dataset.empty = extension ? 'false' : 'true';
            }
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
                updateStatus('Agent offline – odśwież stronę po połączeniu.', 'warning');
                updateViewerStatus('Agent offline – podgląd tylko do odczytu.', 'warning');
            }
            if (announce && changed) {
                showAlert(alerts, normalized ? 'success' : 'warning', normalized
                    ? 'Agent połączony – funkcje podglądu dostępne.'
                    : 'Agent offline – działania zostały wstrzymane.');
            }
            if (changed && normalized) {
                updateViewerStatus('Agent online – pobieranie dostępne.', 'success');
            }
            setButtonsState();
        };

        const getCandidateFileName = (file) => {
            if (!file) {
                return '';
            }
            const name = (file.name || '').toString().trim();
            if (name) {
                return name;
            }
            const path = (file.path || '').toString();
            if (!path) {
                return '';
            }
            const normalized = path.replace(/\\/g, '/');
            const segments = normalized.split('/');
            if (!segments.length) {
                return '';
            }
            return segments[segments.length - 1];
        };

        const getExtension = (file) => {
            const candidate = getCandidateFileName(file);
            if (!candidate) {
                return '';
            }
            const lastDot = candidate.lastIndexOf('.');
            if (lastDot <= 0 || lastDot === candidate.length - 1) {
                return '';
            }
            return candidate.slice(lastDot + 1).trim().toLowerCase();
        };

        const isExtensionIn = (extension, list) => {
            if (!extension) {
                return false;
            }
            return list.includes(extension.toLowerCase());
        };

        const inferMediaKind = (file) => {
            const normalizedKind = (file?.kind || '').toString().trim().toLowerCase();
            if (['image', 'video', 'audio'].includes(normalizedKind)) {
                return normalizedKind;
            }
            const contentType = (file?.contentType || '').toString().trim().toLowerCase();
            if (contentType.startsWith('image/')) {
                return 'image';
            }
            if (contentType.startsWith('video/')) {
                return 'video';
            }
            if (contentType.startsWith('audio/')) {
                return 'audio';
            }
            const extension = getExtension(file);
            if (isExtensionIn(extension, ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'svg', 'tiff', 'tif', 'heic'])) {
                return 'image';
            }
            if (isExtensionIn(extension, ['mp4', 'm4v', 'mkv', 'mov', 'avi', 'wmv', 'webm', 'mpeg', 'mpg'])) {
                return 'video';
            }
            if (isExtensionIn(extension, ['mp3', 'ogg', 'wav', 'aac', 'flac', 'm4a'])) {
                return 'audio';
            }
            return normalizedKind || 'video';
        };

        const base64ToBlob = (base64, contentType) => {
            if (!base64) {
                return null;
            }
            try {
                const binary = window.atob(base64);
                const length = binary.length;
                const bytes = new Uint8Array(length);
                for (let index = 0; index < length; index += 1) {
                    bytes[index] = binary.charCodeAt(index);
                }
                return new Blob([bytes], { type: contentType || 'application/octet-stream' });
            } catch (error) {
                console.error('Nie udało się utworzyć bloba z danych podglądu:', error);
                return null;
            }
        };

        let currentObjectUrl = null;

        const revokeCurrentObjectUrl = () => {
            if (currentObjectUrl) {
                try {
                    window.URL.revokeObjectURL(currentObjectUrl);
                } catch (error) {
                    console.warn('Nie udało się zwolnić adresu URL podglądu:', error);
                }
                currentObjectUrl = null;
            }
        };

        window.addEventListener('beforeunload', () => {
            revokeCurrentObjectUrl();
        });

        const viewerData = loadViewerPayload(viewerToken, 'media');
        const pendingActionIdAttr = Number(body?.dataset?.pendingActionId
            ?? body?.getAttribute?.('data-pending-action-id') ?? NaN);
        let initialPendingActionId = Number(viewerData?.pendingActionId
            ?? viewerData?.pending_action_id ?? NaN);
        if (!Number.isFinite(initialPendingActionId) && Number.isFinite(pendingActionIdAttr)) {
            initialPendingActionId = pendingActionIdAttr;
        }
        let currentFile = {
            path: viewerData?.path || fallbackPath || '',
            name: viewerData?.name || fallbackName || fallbackPath.split(/[\\/]/).pop() || 'Podgląd pliku',
            base64: viewerData?.base64 || '',
            contentType: viewerData?.contentType || '',
            kind: viewerData?.kind || kindAttr || '',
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

        if (currentFile.pendingActionId) {
            updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
        }

        const setButtonsState = () => {
            const canDownload = agentOnline && Boolean(currentFile.path);
            downloadButton?.toggleAttribute('disabled', !canDownload);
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

        const renderMedia = () => {
            if (!container) {
                return;
            }
            closeZoom();
            container.innerHTML = '';
            if (currentFile?.pendingActionId && !currentFile.base64) {
                updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
                const info = document.createElement('p');
                info.className = 'file-viewer__placeholder';
                info.textContent = WAITING_PREVIEW_MESSAGE;
                container.appendChild(info);
                return;
            }
            updateViewerStatus('Wczytywanie podglądu…', 'info');
            if (!currentFile || !currentFile.base64) {
                const info = document.createElement('p');
                info.className = 'file-viewer__placeholder';
                info.textContent = 'Brak danych do wyświetlenia – wróć do eksploratora.';
                container.appendChild(info);
                updateStatus('Nie udało się odczytać podglądu pliku.', 'error');
                updateViewerStatus('Nie udało się wczytać podglądu pliku.', 'error');
                return;
            }
            revokeCurrentObjectUrl();
            const kind = inferMediaKind(currentFile);
            const normalizedKind = kind || 'video';
            const fallbackContentType = normalizedKind === 'image'
                ? 'image/*'
                : normalizedKind === 'audio'
                    ? 'audio/mpeg'
                    : 'video/mp4';
            const contentType = currentFile.contentType || fallbackContentType;
            if (normalizedKind === 'image') {
                const img = document.createElement('img');
                img.className = 'file-viewer__media-image viewer-media__content';
                img.alt = currentFile.name || 'Podgląd';
                const blob = base64ToBlob(currentFile.base64, contentType || 'image/*');
                if (blob) {
                    currentObjectUrl = window.URL.createObjectURL(blob);
                    img.src = currentObjectUrl;
                } else {
                    img.src = `data:${contentType || 'image/*'};base64,${currentFile.base64}`;
                }
                img.addEventListener('load', () => {
                    updateViewerStatus('Podgląd obrazu gotowy.', 'success');
                }, { once: true });
                img.addEventListener('error', () => {
                    updateViewerStatus('Nie udało się wczytać obrazu.', 'error');
                }, { once: true });
                attachZoom(img);
                container.appendChild(img);
                container.classList.remove(zoomClass);
                document.body.classList.remove(bodyZoomClass);
            } else if (normalizedKind === 'audio') {
                const audio = document.createElement('audio');
                audio.controls = true;
                audio.autoplay = false;
                audio.className = 'file-viewer__media-audio viewer-media__content';
                const blob = base64ToBlob(currentFile.base64, contentType || 'audio/mpeg');
                if (blob) {
                    currentObjectUrl = window.URL.createObjectURL(blob);
                    audio.src = currentObjectUrl;
                } else {
                    audio.src = `data:${contentType || 'audio/mpeg'};base64,${currentFile.base64}`;
                }
                audio.addEventListener('loadeddata', () => {
                    updateViewerStatus('Odtwarzacz audio gotowy.', 'success');
                }, { once: true });
                audio.addEventListener('error', () => {
                    updateViewerStatus('Nie udało się wczytać pliku audio.', 'error');
                });
                container.appendChild(audio);
                updateStatus('Gotowe do odtwarzania.', 'info');
            } else {
                const video = document.createElement('video');
                video.controls = true;
                video.autoplay = false;
                video.className = 'file-viewer__media-video viewer-media__content';
                video.setAttribute('playsinline', 'true');
                const blob = base64ToBlob(currentFile.base64, contentType || 'video/mp4');
                if (blob) {
                    currentObjectUrl = window.URL.createObjectURL(blob);
                    video.src = currentObjectUrl;
                } else {
                    video.src = `data:${contentType || 'video/mp4'};base64,${currentFile.base64}`;
                }
                video.addEventListener('loadeddata', () => {
                    updateViewerStatus('Odtwarzacz wideo gotowy.', 'success');
                }, { once: true });
                video.addEventListener('error', () => {
                    updateViewerStatus('Nie udało się wczytać pliku wideo.', 'error');
                });
                container.appendChild(video);
                attachZoom(video);
                updateStatus('Gotowe do odtwarzania.', 'info');
            }
        };

        if (placeholder) {
            placeholder.remove();
        }

        updateMetadata();

        if (!viewerData) {
            if (initialPreviewPath) {
                shouldRequestInitialPreview = true;
                updateStatus('Brak danych podglądu – ponawiam żądanie u agenta.', 'info');
                updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
            } else {
                updateStatus('Brak danych pliku – wróć do eksploratora.', 'error');
                showAlert(alerts, 'error', 'Nie udało się wczytać danych podglądu.');
                updateViewerStatus('Brak danych do wyświetlenia.', 'error');
            }
        } else if (!currentFile.base64 && !currentFile.pendingActionId && initialPreviewPath) {
            if (viewerData.pending) {
                shouldRequestInitialPreview = true;
            }
            updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
        }

        if (currentFile.base64 || currentFile.pendingActionId) {
            renderMedia();
        }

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
            updateMetadata();
            updateViewerStatus(WAITING_PREVIEW_MESSAGE, 'info');
            updateStatus('Wysyłanie żądania podglądu do agenta.', 'info');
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
                    renderMedia();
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

        setButtonsState();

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

        const handleDownload = async () => {
            if (!currentFile || !currentFile.path) {
                updateStatus('Brak ścieżki pliku – wróć do eksploratora.', 'warning');
                updateViewerStatus('Brak ścieżki pliku – wróć do eksploratora.', 'warning');
                return;
            }
            if (!agentOnline) {
                showAlert(alerts, 'error', 'Agent jest offline. Nie można pobrać pliku.');
                updateStatus('Agent jest offline. Nie można pobrać pliku.', 'error');
                return;
            }
            updateViewerStatus('Zlecanie pobrania pliku.', 'info');
            updateStatus('Zlecanie pobrania pliku.', 'info');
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
                console.error('Nie udało się pobrać pliku:', error);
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
                if (operation === 'download') {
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

            if (operation === 'preview' && currentFile.pendingActionId
                && Number.isFinite(actionId) && actionId === currentFile.pendingActionId) {
                if (success && payload.file) {
                    currentFile.base64 = payload.file;
                    currentFile.contentType = payload.content_type || currentFile.contentType || '';
                    currentFile.path = payload.path || currentFile.path || '';
                    currentFile.name = payload.file_name || currentFile.name;
                    currentFile.kind = (payload.preview_kind || payload.kind || currentFile.kind || '').toString().toLowerCase();
                    currentFile.pendingActionId = null;
                    updateMetadata();
                    renderMedia();
                    updateViewerStatus('Podgląd pliku gotowy.', 'success');
                    updateStatus('Podgląd pliku został wczytany.', 'success');
                } else {
                    const message = payload.message || 'Nie udało się wczytać podglądu.';
                    currentFile.pendingActionId = null;
                    updateViewerStatus(message, 'error');
                    updateStatus(message, 'error');
                }
                return;
            }

            if (operation === 'download') {
                const downloadMeta = resolveDownloadAction(actionId);
                if (success) {
                    if ((!downloadMeta || !downloadMeta.started) && payload.file) {
                        triggerDownload(payload);
                    }
                    updateStatus('Plik pobrano na urządzenie.', 'success');
                    showAlert(alerts, 'success', 'Pobieranie zakończone powodzeniem.');
                    updateViewerStatus('Plik pobrany.', 'success');
                } else {
                    const message = payload.message || 'Nie udało się pobrać pliku.';
                    updateStatus(message, 'error');
                    showAlert(alerts, 'error', message);
                    updateViewerStatus(message, 'error');
                }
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
                } else if (!pollErrorAnnounced) {
                    showAlert(alerts, 'error', 'Nie udało się pobrać komunikatów od agenta.');
                    pollErrorAnnounced = true;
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

        downloadButton?.addEventListener('click', (event) => {
            event.preventDefault();
            void handleDownload();
        });

        backLink?.addEventListener('click', () => {
            persistCurrentDirectory();
        });


        exitButton?.addEventListener('click', (event) => {
            event.preventDefault();
            if (backUrl) {
                persistCurrentDirectory();
                closeZoom();
                window.location.href = backUrl;
            } else {
                persistCurrentDirectory();
                window.history.back();
            }
        });
    });
})();
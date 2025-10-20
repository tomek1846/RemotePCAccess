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

    const clamp = (value, min, max) => {
        if (!Number.isFinite(value)) {
            return min;
        }
        return Math.min(Math.max(value, min), max);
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

        const directPercent = pickNumber(payload, [
            'progress_percent',
            'progress_percentage',
            'progressPercent',
            'progressPercentage',
            'percent',
            'percentage',
        ]);
        if (Number.isFinite(directPercent)) {
            return { percent: clamp(directPercent, 0, 100) };
        }

        if (payload.progress && typeof payload.progress === 'object') {
            const nestedPercent = pickNumber(payload.progress, [
                'percent',
                'percentage',
                'progress_percent',
                'progress_percentage',
            ]);
            if (Number.isFinite(nestedPercent)) {
                return { percent: clamp(nestedPercent, 0, 100) };
            }
        }

        const current = pickNumber(payload, [
            'progress_current',
            'progress_value',
            'progressCurrent',
            'progressValue',
            'bytes_transferred',
            'bytesTransferred',
            'processed_bytes',
            'processedBytes',
            'done',
            'current',
        ]);
        const total = pickNumber(payload, [
            'progress_total',
            'progress_max',
            'progressTotal',
            'progressMax',
            'bytes_total',
            'bytesTotal',
            'total_bytes',
            'totalBytes',
            'total',
            'size',
        ]);
        if (Number.isFinite(current) && Number.isFinite(total) && total > 0) {
            const ratio = clamp((current / total) * 100, 0, 100);
            return { percent: ratio };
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

    const WAITING_PREVIEW_MESSAGE = 'Agent przygotowuje podgląd – proszę czekać.';
    const PREPARING_DOWNLOAD_MESSAGE = 'Agent przygotowuje plik do pobrania.';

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

    const VIEWER_STORAGE_PREFIX = 'remoteaccesor:file-viewer:';
    const EVENT_CURSOR_STORAGE_PREFIX = 'remoteaccesor:file-events:';
    const WINDOW_TRANSFER_STORAGE_KEY = 'remoteaccesorViewerPayload';

    const createViewerToken = () => {
        if (window.crypto && window.crypto.getRandomValues) {
            const bytes = new Uint8Array(12);
            window.crypto.getRandomValues(bytes);
            return Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
        }
        return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
    };

    const isQuotaExceededError = (error) => {
        if (!error) {
            return false;
        }
        const name = error.name || '';
        return name === 'QuotaExceededError'
            || name === 'NS_ERROR_DOM_QUOTA_REACHED'
            || error.code === 22
            || error.code === 1014
            || error.number === -2147024882;
    };

    const cleanupViewerStorage = (storage) => {
        if (!storage) {
            return;
        }
        const now = Date.now();
        const entries = [];
        for (let i = storage.length - 1; i >= 0; i -= 1) {
            const key = storage.key(i);
            if (!key || !key.startsWith(VIEWER_STORAGE_PREFIX)) {
                continue;
            }
            try {
                const raw = storage.getItem(key);
                if (!raw) {
                    storage.removeItem(key);
                    continue;
                }
                const parsed = JSON.parse(raw);
                const createdAt = Number(parsed?.createdAt ?? 0);
                if (Number.isFinite(createdAt) && createdAt > 0 && now - createdAt > 10 * 60 * 1000) {
                    storage.removeItem(key);
                    continue;
                }
                entries.push({ key, createdAt: Number.isFinite(createdAt) ? createdAt : 0 });
            } catch (error) {
                console.warn('Nie udało się oczyścić wpisu podglądu:', error);
                storage.removeItem(key);
            }
        }
        entries.sort((a, b) => a.createdAt - b.createdAt);
        while (entries.length > 5) {
            const entry = entries.shift();
            if (entry) {
                storage.removeItem(entry.key);
            }
        }
    };

    const storeViewerPayloadInWindowName = (type, payload) => {
        try {
            const token = `window:${createViewerToken()}`;
            const data = {
                token,
                type,
                createdAt: Date.now(),
                payload,
            };
            let existing = {};
            try {
                if (window.name) {
                    const parsed = JSON.parse(window.name);
                    if (parsed && typeof parsed === 'object') {
                        existing = parsed;
                    }
                }
            } catch (error) {
                existing = {};
            }
            existing[WINDOW_TRANSFER_STORAGE_KEY] = data;
            window.name = JSON.stringify(existing);
            return token;
        } catch (error) {
            console.warn('Nie udało się zapisać danych podglądu w window.name:', error);
            return null;
        }
    };

    const storeViewerPayloadInSessionStorage = (type, payload) => {
        if (!type) {
            return null;
        }
        const storage = window.sessionStorage;
        if (!storage) {
            return null;
        }
        const token = createViewerToken();
        const key = `${VIEWER_STORAGE_PREFIX}${token}`;
        const data = {
            type,
            createdAt: Date.now(),
            payload,
        };
        try {
            cleanupViewerStorage(storage);
            storage.setItem(key, JSON.stringify(data));
            return token;
        } catch (error) {
            if (isQuotaExceededError(error)) {
                try {
                    storage.removeItem(key);
                } catch (removeError) {
                    console.warn('Nie udało się usunąć wpisu podglądu po błędzie limitu:', removeError);
                }
                return null;
            }
            console.warn('Nie udało się zapisać danych podglądu w sessionStorage:', error);
            try {
                storage.removeItem(key);
            } catch (removeError) {
                console.warn('Nie udało się usunąć wpisu podglądu:', removeError);
            }
            return null;
        }
    };

    const storeViewerPayload = (type, payload) => {
        if (!type) {
            return null;
        }
        const sessionToken = storeViewerPayloadInSessionStorage(type, payload);
        if (sessionToken) {
            return sessionToken;
        }
        return storeViewerPayloadInWindowName(type, payload);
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

    const TEXT_EXTENSIONS = new Set([
        'txt', 'log', 'md', 'json', 'xml', 'yaml', 'yml', 'csv', 'ini', 'cfg', 'conf', 'config', 'bat', 'cmd', 'ps1', 'cs',
        'java', 'kt', 'kts', 'py', 'sh', 'zsh', 'bash', 'php', 'html', 'htm', 'css', 'scss', 'sass', 'less', 'js', 'mjs', 'ts',
        'tsx', 'jsx', 'rs', 'go', 'c', 'h', 'cpp', 'hpp', 'sql', 'env', 'properties', 'toml', 'graphql', 'prisma', 'gradle',
        'gitignore', 'dockerfile', 'rb', 'swift', 'scala', 'vue'
    ]);

    const TEXT_FILENAMES = new Set([
        'dockerfile',
        'makefile',
        'readme',
        'license',
        '.env',
        '.env.local',
        '.env.example',
        '.gitignore',
        '.gitattributes',
        '.editorconfig',
        '.npmrc',
        '.yarnrc',
        '.babelrc',
        '.prettierrc',
        '.stylelintrc',
        '.eslintrc',
        '.clang-format',
        '.clang-tidy',
        '.pylintrc',
    ]);

    const IMAGE_EXTENSIONS = new Set([
        'png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp', 'svg', 'ico', 'avif', 'heic', 'heif', 'tiff', 'tif'
    ]);

    const VIDEO_EXTENSIONS = new Set([
        'mp4', 'm4v', 'mov', 'avi', 'mkv', 'webm', 'ogg', 'ogv', 'wmv', 'flv'
    ]);

    const normalizeExtension = (value) => (value || '').toString().trim().toLowerCase();

    const isTextExtension = (value) => TEXT_EXTENSIONS.has(normalizeExtension(value));
    const isImageExtension = (value) => IMAGE_EXTENSIONS.has(normalizeExtension(value));
    const isVideoExtension = (value) => VIDEO_EXTENSIONS.has(normalizeExtension(value));

    const getPathSeparator = (value) => {
        if (!value) {
            return '/';
        }
        if (/^[A-Za-z]:$/.test(value)) {
            return '\\';
        }
        return value.includes('\\') && !value.includes('/') ? '\\' : '/';
    };

    const joinPath = (base, name) => {
        if (!base) {
            return name || '';
        }
        const separator = getPathSeparator(base);
        const trimmed = base.replace(/[\\/]+$/, '');
        return `${trimmed}${separator}${name || ''}`;
    };

    const getParentPath = (path) => {
        if (!path) {
            return '';
        }
        const raw = path.toString();
        const trimmed = raw.replace(/[\\/]+$/, '');
        const effective = trimmed === '' ? raw : trimmed;

        if (/^[A-Za-z]:$/i.test(effective)) {
            return `${effective}\\`;
        }

        const isUnc = effective.startsWith('\\\\');
        const segments = effective.split(/[\\/]+/).filter(Boolean);
        const separator = effective.includes('\\') && !effective.includes('/') ? '\\' : '/';

        if (!segments.length) {
            if (isUnc) {
                return effective;
            }
            return separator === '\\' ? '\\' : '/';
        }

        if ((isUnc && segments.length <= 2) || (!isUnc && segments.length <= 1)) {
            if (isUnc) {
                return `\\\\${segments.join('\\')}`;
            }
            if (/^[A-Za-z]:$/i.test(segments[0])) {
                return `${segments[0]}\\`;
            }
            return raw.startsWith('/') ? '/' : '';
        }
        segments.pop();
        let parent = segments.join(separator);
        if (isUnc) {
            parent = `\\\\${parent}`;
        } else if (separator === '\\' && /^[A-Za-z]:$/i.test(parent)) {
            parent = `${parent}\\`;
        } else if (separator === '/' && raw.startsWith('/') && !parent.startsWith('/')) {
            parent = `/${parent}`;
        }
        return parent || (separator === '\\' ? '\\' : '/');
    };

    const getFileNameFromPath = (path) => {
        if (!path) {
            return '';
        }
        const segments = path.toString().split(/[\\/]+/).filter(Boolean);
        return segments.length ? segments[segments.length - 1] : '';
    };

    const DIRECTORY_CACHE_TTL = 15 * 1000;
    const DIRECTORY_CACHE_MAX_ENTRIES = 50;
    const directoryCache = new Map();

    const getDirectoryCacheKey = (path) => (path || '').toString();

    const pruneDirectoryCache = () => {
        if (directoryCache.size <= DIRECTORY_CACHE_MAX_ENTRIES) {
            return;
        }
        const entries = Array.from(directoryCache.entries());
        entries.sort((left, right) => {
            const leftTime = left[1].lastUsed ?? left[1].cachedAt ?? 0;
            const rightTime = right[1].lastUsed ?? right[1].cachedAt ?? 0;
            return leftTime - rightTime;
        });
        for (let index = 0; index < entries.length - DIRECTORY_CACHE_MAX_ENTRIES; index += 1) {
            directoryCache.delete(entries[index][0]);
        }
    };

    const rememberDirectoryCache = (path, entries) => {
        const key = getDirectoryCacheKey(path);
        const snapshot = Array.isArray(entries) ? entries.map((entry) => ({ ...entry })) : [];
        const now = Date.now();
        directoryCache.set(key, { entries: snapshot, cachedAt: now, lastUsed: now });
        pruneDirectoryCache();
    };

    const getDirectoryCacheEntry = (path) => {
        const key = getDirectoryCacheKey(path);
        const entry = directoryCache.get(key);
        if (!entry) {
            return null;
        }
        if (Date.now() - entry.cachedAt > DIRECTORY_CACHE_TTL) {
            directoryCache.delete(key);
            return null;
        }
        entry.lastUsed = Date.now();
        return entry;
    };

    const invalidateDirectoryCache = (path) => {
        const key = getDirectoryCacheKey(path);
        if (directoryCache.has(key)) {
            directoryCache.delete(key);
        }
    };

    const invalidateDirectoryCacheBranch = (path) => {
        if (!path) {
            return;
        }
        invalidateDirectoryCache(path);
        const parent = getParentPath(path);
        if (parent && parent !== path) {
            invalidateDirectoryCache(parent);
        }
    };

    const renderCachedDirectory = (path, parentPath) => {
        const entry = getDirectoryCacheEntry(path);
        if (!entry) {
            return false;
        }
        renderEntries(entry.entries, path, parentPath, { reselect: false, fromCache: true });
        return true;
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
                case 'file_preview':
                    return 'preview';
                case 'file_create_directory':
                    return 'create_directory';
                case 'file_save_text':
                    return 'save_text';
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
                case 'preview':
                    return 'Podgląd pliku';
                case 'create_directory':
                    return 'Tworzenie katalogu';
                case 'save_text':
                    return 'Zapis pliku tekstowego';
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
        const downloadUrlAttr = body.getAttribute('data-download-url');
        const downloadUrl = downloadUrlAttr
            ? new URL(downloadUrlAttr, window.location.href).toString()
            : '';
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
        const createWrapper = document.querySelector('[data-create-wrapper]');
        const createToggle = document.querySelector('[data-create-toggle]');
        const createMenu = document.querySelector('[data-create-menu]');
        const createDirectoryButton = document.querySelector('[data-create-directory]');
        const createFileButton = document.querySelector('[data-create-file]');
        const layoutContainer = document.querySelector('[data-file-layout]');
        const logPanel = document.querySelector('[data-log-panel]');
        const logToggleButton = document.querySelector('[data-log-toggle]');
        const logOutput = document.querySelector('[data-log-output]');
        const logPlaceholder = document.querySelector('[data-log-placeholder]');
        const clearLogButton = document.querySelector('[data-log-clear]');
        const overlay = document.querySelector('[data-file-manager-overlay]');
        const statusChip = document.querySelector('[data-status-chip]');
        const adminBadge = document.querySelector('[data-file-manager-admin-badge]');
        const adminForm = document.querySelector('[data-file-manager-admin-form]');
        const adminButton = document.querySelector('[data-file-manager-admin-button]');
        const mediaViewer = document.querySelector('[data-media-viewer]');
        const mediaTitle = document.querySelector('[data-media-title]');
        const mediaPath = document.querySelector('[data-media-path]');
        const mediaBody = document.querySelector('[data-media-body]');
        const mediaDownloadButton = document.querySelector('[data-media-download]');
        const mediaCloseButtons = document.querySelectorAll('[data-media-close]');
        const editorOverlay = document.querySelector('[data-text-editor]');
        const editorTitle = document.querySelector('[data-editor-title]');
        const editorPath = document.querySelector('[data-editor-path]');
        const editorTextarea = document.querySelector('[data-editor-text]');
        const editorSaveButton = document.querySelector('[data-editor-save]');
        const editorDownloadButton = document.querySelector('[data-editor-download]');
        const editorStatus = document.querySelector('[data-editor-status]');
        const editorCloseButtons = document.querySelectorAll('[data-editor-close]');

        const adminRequestUrl = body.getAttribute('data-admin-request-url') || '';
        const initialAdminAttr = (body.getAttribute('data-initial-admin') || '').toLowerCase();
        let adminState = initialAdminAttr === 'true' ? true : initialAdminAttr === 'false' ? false : null;
        const permissionsAttr = body.getAttribute('data-permissions') || '{}';
        let permissionFlags = {
            access: true,
            download: true,
            upload: true,
            delete: true,
            rename: true,
            create: true,
            open_text: true,
            edit_text: true,
            open_media: true,
        };
        try {
            const parsed = JSON.parse(permissionsAttr);
            if (parsed && typeof parsed === 'object') {
                permissionFlags = { ...permissionFlags, ...parsed };
            }
        } catch (error) {
            console.warn('Nie udało się zinterpretować uprawnień menedżera plików:', error);
        }
        const canRequestAdminPermission = (body.getAttribute('data-can-request-admin') || '').toLowerCase() === 'true';
        const PERMISSION_MESSAGES = {
            access: 'Menedżer plików został wyłączony przez administratora.',
            download: 'Pobieranie plików zostało wyłączone przez administratora.',
            upload: 'Wysyłanie plików zostało wyłączone przez administratora.',
            delete: 'Usuwanie plików i katalogów zostało wyłączone przez administratora.',
            rename: 'Zmiana nazw plików została wyłączona przez administratora.',
            create: 'Tworzenie nowych elementów zostało wyłączone przez administratora.',
            open_text: 'Otwieranie plików w edytorze tekstowym zostało wyłączone przez administratora.',
            edit_text: 'Edycja plików tekstowych została wyłączona przez administratora.',
            open_media: 'Odtwarzanie plików multimedialnych zostało wyłączone przez administratora.',
            request_admin: 'Wysyłanie próśb o uprawnienia administratora zostało wyłączone przez administratora.',
        };
        const hasPermission = (key) => Boolean(permissionFlags[key]);
        const ensurePermission = (key, { message } = {}) => {
            if (!hasPermission(key)) {
                const text = message || PERMISSION_MESSAGES[key] || PERMISSION_MESSAGES.access;
                if (text) {
                    showAlert(alerts, 'error', text);
                    updateStatus(statusMessage, text, { tone: 'error' });
                }
                return false;
            }
            return true;
        };

        const initialStatusState = (body.getAttribute('data-status-state') || 'unknown').toLowerCase();
        const initialStatusLabel = statusChip ? statusChip.textContent || '' : '';
        const statusLabels = {
            online: initialStatusState === 'online' ? initialStatusLabel || 'Online' : 'Online',
            offline: initialStatusState === 'offline' ? initialStatusLabel || 'Offline' : 'Offline',
        };

        let agentOnline = initialStatusState === 'online';
        const offlineStatusText = 'Agent offline – połącz komputer, aby przeglądać pliki.';

        let lastEventId = readEventCursor(appId);
        const persistLastEventId = () => writeEventCursor(appId, lastEventId);
        let pollTimer = null;
        let isPolling = false;
        let pollErrorAnnounced = false;
        let currentPath = '';
        let selectedPath = null;
        let uploadFile = null;
        let lastAnnouncedAgentOnline = null;
        let adminActionState = canRequestAdminPermission ? 'ready' : 'blocked';
        const previewRequests = new Map();
        const downloadRequests = new Map();
        let currentPreview = null;
        let currentEditorState = null;
        let activeRowActionsMenu = null;
        const pendingSaveActions = new Set();
        let listAccessDeniedAnnounced = false;

        const openDownloadStream = (actionId, { path } = {}) => {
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
                link.setAttribute('download', '');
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

        const LOG_MAX_ENTRIES = 250;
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
        const logVisibilityKey = makeStorageKey('log-visible');

        const readStoredPath = () => {
            if (!storageAvailable) {
                return '';
            }
            try {
                return window.localStorage.getItem(lastPathKey) || '';
            } catch (error) {
                console.warn('Nie udało się odczytać ostatniej ścieżki z pamięci przeglądarki:', error);
                return '';
            }
        };

        const writeStoredPath = (value) => {
            if (!storageAvailable) {
                return;
            }
            try {
                if (typeof value === 'string') {
                    window.localStorage.setItem(lastPathKey, value);
                } else {
                    window.localStorage.removeItem(lastPathKey);
                }
            } catch (error) {
                console.warn('Nie udało się zapisać ostatniej ścieżki w pamięci przeglądarki:', error);
            }
        };

        const readStoredLogVisibility = () => {
            if (!storageAvailable) {
                return null;
            }
            try {
                const raw = window.localStorage.getItem(logVisibilityKey);
                if (raw === null) {
                    return null;
                }
                return raw === 'true';
            } catch (error) {
                console.warn('Nie udało się odczytać ustawienia panelu komunikatów:', error);
                return null;
            }
        };

        let logPanelVisible = false;

        const applyLogVisibility = (visible, { save = true } = {}) => {
            logPanelVisible = Boolean(visible);
            if (logPanel) {
                if (logPanelVisible) {
                    logPanel.removeAttribute('hidden');
                } else {
                    logPanel.setAttribute('hidden', 'hidden');
                }
            }
            if (layoutContainer) {
                layoutContainer.classList.toggle('file-manager__layout--log-hidden', !logPanelVisible);
            }
            if (logToggleButton) {
                logToggleButton.textContent = logPanelVisible ? 'Ukryj komunikaty' : 'Pokaż komunikaty';
            }
            if (save && storageAvailable) {
                try {
                    window.localStorage.setItem(logVisibilityKey, logPanelVisible ? 'true' : 'false');
                } catch (error) {
                    console.warn('Nie udało się zapisać ustawienia panelu komunikatów:', error);
                }
            }
        };

        const rememberLastPath = (path) => {
            const value = typeof path === 'string' ? path : '';
            writeStoredPath(value);
        };

        const closeRowActionsMenu = () => {
            if (activeRowActionsMenu) {
                activeRowActionsMenu.classList.remove('is-open');
                activeRowActionsMenu = null;
            }
        };

        const openRowActionsMenu = (wrapper) => {
            if (!wrapper) {
                return;
            }
            if (activeRowActionsMenu === wrapper && wrapper.classList.contains('is-open')) {
                return;
            }
            closeRowActionsMenu();
            wrapper.classList.add('is-open');
            activeRowActionsMenu = wrapper;
        };


        const openTextEditorPage = ({ path, name, content, isNew = false, pendingActionId = null }) => {
            const payload = {
                path: path || '',
                name: name || getFileNameFromPath(path) || 'Nowy plik tekstowy',
                content: content ?? '',
                isNew: Boolean(isNew),
            };
            if (Number.isFinite(pendingActionId)) {
                payload.pendingActionId = pendingActionId;
                payload.pending = true;
            }
            const token = storeViewerPayload('text', payload);
            if (!token) {
                showAlert(alerts, 'error', 'Nie udało się otworzyć edytora tekstu.');
                return false;
            }
            const directory = path ? getParentPath(path) : currentPath;
            rememberLastPath(directory || currentPath || '');
            const url = new URL('text-editor.php', window.location.href);
            url.searchParams.set('application_id', appId);
            url.searchParams.set('token', token);
            if (path) {
                url.searchParams.set('path', path);
            }
            if (name) {
                url.searchParams.set('name', name);
            }
            if (Number.isFinite(pendingActionId)) {
                url.searchParams.set('action_id', String(pendingActionId));
            }
            window.location.href = url.toString();
            return true;
        };

        const openMediaViewerPage = ({ path, name, base64, contentType, kind, pendingActionId = null }) => {
            const payload = {
                path: path || '',
                name: name || getFileNameFromPath(path) || 'Podgląd pliku',
                base64: base64 || '',
                contentType: contentType || '',
                kind: kind || '',
            };
            if (Number.isFinite(pendingActionId)) {
                payload.pendingActionId = pendingActionId;
                payload.pending = true;
            } else if (!payload.base64) {
                showAlert(alerts, 'error', 'Brak danych do otwarcia podglądu.');
                return false;
            }
            const token = storeViewerPayload('media', payload);
            if (!token) {
                showAlert(alerts, 'error', 'Nie udało się otworzyć podglądu pliku.');
                return false;
            }
            const directory = path ? getParentPath(path) : currentPath;
            rememberLastPath(directory || currentPath || '');
            const url = new URL('media-viewer.php', window.location.href);
            url.searchParams.set('application_id', appId);
            url.searchParams.set('token', token);
            if (kind) {
                url.searchParams.set('kind', kind);
            }
            if (path) {
                url.searchParams.set('path', path);
            }
            if (name) {
                url.searchParams.set('name', name);
            }
            if (Number.isFinite(pendingActionId)) {
                url.searchParams.set('action_id', String(pendingActionId));
            }
            window.location.href = url.toString();
            return true;
        };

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

        const ensureBodyModalState = () => {
            if (!body) {
                return;
            }
            const hasActiveModal = Boolean(
                mediaViewer?.classList.contains('is-active') || editorOverlay?.classList.contains('is-active')
            );
            body.classList.toggle('has-modal-open', hasActiveModal);
        };

        const setModalVisibility = (element, visible) => {
            if (!element) {
                return;
            }
            if (visible) {
                element.classList.add('is-active');
                element.removeAttribute('hidden');
            } else {
                element.classList.remove('is-active');
                element.setAttribute('hidden', 'hidden');
            }
            ensureBodyModalState();
        };

        const closeCreateMenu = () => {
            if (createMenu) {
                createMenu.classList.remove('is-open');
            }
        };

        const toggleCreateMenu = () => {
            if (!createMenu || createToggle?.hasAttribute('disabled')) {
                return;
            }
            createMenu.classList.toggle('is-open');
        };

        const clearMediaViewer = () => {
            if (!mediaBody) {
                return;
            }
            Array.from(mediaBody.children).forEach((child) => child.remove());
        };

        const closeMediaViewer = () => {
            if (!mediaViewer) {
                return;
            }
            const video = mediaBody?.querySelector('video');
            if (video && typeof video.pause === 'function') {
                try {
                    video.pause();
                } catch (error) {
                    console.warn('Nie udało się zatrzymać odtwarzania filmu:', error);
                }
            }
            clearMediaViewer();
            currentPreview = null;
            setModalVisibility(mediaViewer, false);
        };

        const openMediaViewer = ({ name, path, base64, contentType, kind }) =>
            openMediaViewerPage({ name, path, base64, contentType, kind });

        const updateEditorStatus = (message, tone = 'muted') => {
            if (!editorStatus) {
                return;
            }
            editorStatus.textContent = message || '';
            editorStatus.dataset.tone = tone;
            editorStatus.classList.toggle('is-hidden', !message);
        };

        const updateEditorControls = () => {
            const hasEditor = Boolean(currentEditorState);
            if (editorDownloadButton) {
                editorDownloadButton.toggleAttribute('disabled', !hasEditor);
            }
            if (editorSaveButton) {
                const canSave = agentOnline && hasEditor && (
                    currentEditorState.isNew || currentEditorState.dirty || currentEditorState.saving
                );
                editorSaveButton.toggleAttribute('disabled', !canSave || Boolean(currentEditorState?.saving));
            }
        };

        const setEditorDirty = (dirty) => {
            if (currentEditorState) {
                currentEditorState.dirty = Boolean(dirty);
            }
            updateEditorControls();
        };

        const setEditorSaving = (saving) => {
            if (currentEditorState) {
                currentEditorState.saving = Boolean(saving);
            }
            updateEditorControls();
        };

        const closeTextEditor = ({ force = false } = {}) => {
            if (!editorOverlay) {
                return;
            }
            if (!force && currentEditorState && currentEditorState.dirty) {
                const confirmed = window.confirm('Masz niezapisane zmiany. Czy na pewno chcesz zamknąć edytor?');
                if (!confirmed) {
                    return;
                }
            }
            currentEditorState = null;
            if (editorTextarea) {
                editorTextarea.value = '';
            }
            updateEditorStatus('');
            setModalVisibility(editorOverlay, false);
            updateEditorControls();
        };

        const openTextEditor = ({ path, name, content, isNew = false }) =>
            openTextEditorPage({ path, name, content, isNew });

        const decodeBase64ToUint8Array = (base64) => {
            if (!base64) {
                return new Uint8Array();
            }
            const binary = window.atob(base64);
            const bytes = new Uint8Array(binary.length);
            for (let i = 0; i < binary.length; i += 1) {
                bytes[i] = binary.charCodeAt(i);
            }
            return bytes;
        };

        const decodeBase64ToText = (base64) => {
            if (!base64) {
                return '';
            }
            try {
                if (window.TextDecoder) {
                    return new TextDecoder('utf-8', { fatal: false }).decode(decodeBase64ToUint8Array(base64));
                }
            } catch (error) {
                console.warn('Dekoder tekstu nieobsługiwany:', error);
            }
            try {
                return decodeURIComponent(escape(window.atob(base64)));
            } catch (error) {
                try {
                    return window.atob(base64);
                } catch (fallbackError) {
                    console.error('Nie udało się zdekodować danych tekstowych:', fallbackError);
                    return '';
                }
            }
        };

        const inferKindFromContentType = (contentType) => {
            if (!contentType) {
                return null;
            }
            const lowered = contentType.toString().toLowerCase();
            if (lowered.startsWith('text/')) {
                return 'text';
            }
            if (lowered.startsWith('image/')) {
                return 'image';
            }
            if (lowered.startsWith('video/')) {
                return 'video';
            }
            if (['application/json', 'application/xml', 'application/javascript'].includes(lowered)) {
                return 'text';
            }
            return null;
        };

        const inferPreviewKind = (extension, contentType, fallback) => {
            if (fallback) {
                return fallback;
            }
            const normalized = normalizeExtension(extension);
            if (isTextExtension(normalized)) {
                return 'text';
            }
            if (isImageExtension(normalized)) {
                return 'image';
            }
            if (isVideoExtension(normalized)) {
                return 'video';
            }
            return inferKindFromContentType(contentType);
        };

        const downloadTextContent = (name, content) => {
            const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
            const url = window.URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = name || 'plik.txt';
            document.body.appendChild(link);
            link.click();
            window.setTimeout(() => {
                document.body.removeChild(link);
                window.URL.revokeObjectURL(url);
            }, 100);
        };

        const requestPreview = async (path, kind) => {
            if (!path) {
                return;
            }
            if (!ensurePermission('access')) {
                return;
            }
            if (kind === 'text') {
                if (!ensurePermission('open_text')) {
                    return;
                }
            } else if (kind === 'image' || kind === 'video') {
                if (!ensurePermission('open_media')) {
                    return;
                }
            } else if (!ensurePermission('open_text') && !ensurePermission('open_media')) {
                return;
            }
            if (!agentOnline) {
                showAlert(alerts, 'error', 'Agent jest offline. Nie można otworzyć pliku.');
                return;
            }
            try {
                const response = await postOperation({
                    application_id: appId,
                    operation: 'preview',
                    path,
                    kind,
                });
                const actionId = Number(response?.action_id ?? NaN);
                const fileName = getFileNameFromPath(path) || '';
                showAlert(alerts, 'info', 'Polecenie otwarcia pliku zostało wysłane.');
                updateStatus(statusMessage, WAITING_PREVIEW_MESSAGE, { tone: 'info' });
                if (Number.isFinite(actionId)) {
                    const navigateSucceeded = kind === 'text'
                        ? openTextEditorPage({ path, name: fileName || path, content: '', isNew: false, pendingActionId: actionId })
                        : openMediaViewerPage({ path, name: fileName || path, base64: '', contentType: '', kind, pendingActionId: actionId });
                    if (!navigateSucceeded) {
                        previewRequests.set(actionId, { path, kind });
                    }
                }
            } catch (error) {
                console.error('Podgląd pliku nie powiódł się:', error);
                const offline = error && typeof error === 'object' && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false, { announce: true });
                    showAlert(alerts, 'error', 'Agent jest offline. Nie można otworzyć pliku.');
                } else {
                    showAlert(alerts, 'error', 'Nie udało się wysłać polecenia podglądu pliku.');
                }
            }
        };

        const handlePreviewResult = (payload, success) => {
            const actionId = Number(payload?.action_id ?? payload?.actionId ?? NaN);
            const meta = Number.isFinite(actionId) ? previewRequests.get(actionId) : null;
            if (Number.isFinite(actionId)) {
                previewRequests.delete(actionId);
            }
            if (!meta) {
                if (success) {
                    console.info('Ignoruję wynik podglądu bez powiązanego żądania.');
                }
                return false;
            }
            if (!success) {
                const message = payload?.message || 'Nie udało się otworzyć pliku.';
                showAlert(alerts, 'error', message);
                updateStatus(statusMessage, message, { tone: 'error' });
                return true;
            }
            const base64 = payload?.file || '';
            const contentType = payload?.content_type || '';
            const path = payload?.path || meta?.path || '';
            const fileName = payload?.file_name || getFileNameFromPath(path) || 'plik';
            const extension = fileName.includes('.') ? fileName.split('.').pop() : '';
            const kind = inferPreviewKind(extension, contentType, meta?.kind);
            if (kind === 'text') {
                const text = decodeBase64ToText(base64);
                currentPreview = null;
                const opened = openTextEditor({ path, name: fileName, content: text, isNew: false });
                if (opened) {
                    updateEditorStatus('Wczytano plik z agenta.', 'info');
                    updateStatus(statusMessage, 'Plik otwarto w edytorze.', { tone: 'success' });
                } else {
                    triggerDownload({
                        file: base64,
                        file_name: fileName,
                        content_type: contentType || 'text/plain',
                    });
                    showAlert(alerts, 'warning', 'Nie udało się otworzyć edytora – pobrano plik.');
                }
            } else if (kind === 'image' || kind === 'video') {
                const opened = openMediaViewer({ path, name: fileName, base64, contentType, kind });
                if (opened) {
                    updateStatus(statusMessage, 'Podgląd pliku został otwarty.', { tone: 'success' });
                } else {
                    triggerDownload({
                        file: base64,
                        file_name: fileName,
                        content_type: contentType || 'application/octet-stream',
                    });
                    showAlert(alerts, 'warning', 'Nie udało się otworzyć podglądu – plik został pobrany.');
                    updateStatus(statusMessage, 'Pobrano plik na urządzenie.', { tone: 'warning' });
                }
            } else if (base64) {
                triggerDownload({
                    file: base64,
                    file_name: fileName,
                    content_type: contentType || 'application/octet-stream',
                });
                showAlert(alerts, 'warning', 'Typ pliku nieobsługiwany w podglądzie – pobrano plik.');
                updateStatus(statusMessage, 'Typ pliku nieobsługiwany – plik pobrano na urządzenie.', { tone: 'warning' });
            } else {
                showAlert(alerts, 'error', 'Nie otrzymano danych do podglądu pliku.');
            }
            return true;
        };

        const registerDownloadRequest = (actionId, meta = {}) => {
            if (!Number.isFinite(actionId)) {
                return;
            }
            const record = {
                timeoutId: window.setTimeout(() => {
                    downloadRequests.delete(actionId);
                }, 10 * 60 * 1000),
                path: meta?.path || null,
                started: false,
            };
            downloadRequests.set(actionId, record);
            if (downloadUrl) {
                record.started = openDownloadStream(actionId, { path: record.path || undefined });
                if (!record.started) {
                    console.warn('Nie udało się zainicjować strumieniowego pobierania – oczekiwanie na dane od agenta.');
                }
            }
            schedulePoll(0);
        };

        const resolveDownloadRequest = (actionId) => {
            if (!Number.isFinite(actionId)) {
                return null;
            }
            const record = downloadRequests.get(actionId);
            if (!record) {
                return null;
            }
            if (record.timeoutId) {
                window.clearTimeout(record.timeoutId);
            }
            downloadRequests.delete(actionId);
            return record;
        };

        const handleDownloadResult = (payload, success) => {
            const actionId = Number(payload?.action_id ?? payload?.actionId ?? NaN);
            const record = resolveDownloadRequest(actionId);
            if (!record) {
                if (success && payload?.file) {
                    triggerDownload(payload);
                    return true;
                }
                return false;
            }
            if (success) {
                if (!record.started) {
                    triggerDownload(payload);
                }
            }
            return true;
        };

        const handleOpenFile = (row, entry) => {
            if (!row) {
                return;
            }
            const path = row.dataset.path || entry.path || '';
            if (!path) {
                return;
            }
            if (currentEditorState && currentEditorState.dirty && currentEditorState.path !== path) {
                const confirmed = window.confirm('Masz niezapisane zmiany w innym pliku. Otworzyć kolejny plik?');
                if (!confirmed) {
                    return;
                }
            }
            const fileName = entry.name || getFileNameFromPath(path) || '';
            const normalizedName = fileName.toLowerCase();
            if (TEXT_FILENAMES.has(normalizedName)
                || normalizedName.startsWith('.env')
                || normalizedName.startsWith('.gitignore')) {
                void requestPreview(path, 'text');
                return;
            }
            const extension = entry.extension || (fileName.includes('.') ? fileName.split('.').pop() : '');
            const normalized = normalizeExtension(extension);
            if (isTextExtension(normalized)) {
                void requestPreview(path, 'text');
                return;
            }
            if (isImageExtension(normalized)) {
                void requestPreview(path, 'image');
                return;
            }
            if (isVideoExtension(normalized)) {
                void requestPreview(path, 'video');
                return;
            }
            showAlert(alerts, 'warning', 'Ten typ pliku nie ma podglądu – użyj przycisku Pobierz.');
        };

        const handleCreateDirectory = async () => {
            closeCreateMenu();
            if (!agentOnline) {
                showAlert(alerts, 'error', 'Agent jest offline. Nie można utworzyć katalogu.');
                updateStatus(statusMessage, 'Agent jest offline – nie można utworzyć katalogu.', { tone: 'error' });
                return;
            }
            if (!ensurePermission('access') || !ensurePermission('create')) {
                return;
            }
            const basePath = currentPath || pathInput?.value || '';
            const name = window.prompt('Podaj nazwę nowego katalogu:');
            const trimmedName = name ? name.trim() : '';
            if (!trimmedName) {
                return;
            }
            try {
                await postOperation({
                    application_id: appId,
                    operation: 'create_directory',
                    path: basePath,
                    name: trimmedName,
                });
                showAlert(alerts, 'info', 'Polecenie utworzenia katalogu zostało wysłane.');
                updateStatus(statusMessage, 'Tworzenie katalogu w toku...', { tone: 'info' });
            } catch (error) {
                console.error('Tworzenie katalogu nie powiodło się:', error);
                const offline = error && typeof error === 'object' && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false, { announce: true });
                    showAlert(alerts, 'error', 'Agent jest offline. Nie można utworzyć katalogu.');
                    updateStatus(statusMessage, 'Agent jest offline – nie można utworzyć katalogu.', { tone: 'error' });
                } else if (error && error.payload && error.payload.message) {
                    showAlert(alerts, 'error', error.payload.message);
                    updateStatus(statusMessage, error.payload.message, { tone: 'error' });
                } else {
                    showAlert(alerts, 'error', 'Nie udało się wysłać polecenia utworzenia katalogu.');
                    updateStatus(statusMessage, 'Nie udało się wysłać polecenia utworzenia katalogu.', { tone: 'error' });
                }
            }
        };

        const handleCreateFile = () => {
            closeCreateMenu();
            if (!agentOnline) {
                showAlert(alerts, 'error', 'Agent jest offline. Nie można utworzyć pliku.');
                updateStatus(statusMessage, 'Agent jest offline – nie można utworzyć pliku.', { tone: 'error' });
                return;
            }
            if (!ensurePermission('access') || !ensurePermission('create') || !ensurePermission('open_text')) {
                return;
            }
            const basePath = currentPath || pathInput?.value || '';
            if (!basePath) {
                showAlert(alerts, 'warning', 'Najpierw wybierz katalog, w którym chcesz utworzyć plik.');
                updateStatus(statusMessage, 'Najpierw wybierz katalog, w którym chcesz utworzyć plik.', { tone: 'warning' });
            }
            const name = window.prompt('Podaj nazwę pliku tekstowego (np. notatki.txt):');
            const trimmedName = name ? name.trim() : '';
            if (!trimmedName) {
                return;
            }
            const extension = trimmedName.includes('.') ? trimmedName.split('.').pop() : '';
            if (!isTextExtension(extension)) {
                showAlert(alerts, 'error', 'Obsługiwane są wyłącznie pliki tekstowe – dodaj odpowiednie rozszerzenie.');
                updateStatus(statusMessage, 'Obsługiwane są wyłącznie pliki tekstowe – dodaj rozszerzenie.', { tone: 'error' });
                return;
            }
            const targetPath = joinPath(basePath || currentPath || '', trimmedName);
            const opened = openTextEditor({ path: targetPath, name: trimmedName, content: '', isNew: true });
            if (opened) {
                updateStatus(statusMessage, 'Nowy plik gotowy do edycji.', { tone: 'info' });
            }
        };

        const handleEditorSave = async () => {
            if (!currentEditorState || !editorTextarea) {
                return;
            }
            if (!agentOnline) {
                showAlert(alerts, 'error', 'Agent jest offline. Nie można zapisać pliku.');
                return;
            }
            if (!ensurePermission('access') || !ensurePermission('edit_text')) {
                return;
            }
            const targetPath = currentEditorState.path
                || joinPath(currentPath || pathInput?.value || '', currentEditorState.name);
            if (!targetPath) {
                showAlert(alerts, 'error', 'Brak ścieżki pliku do zapisania.');
                return;
            }
            const content = editorTextarea.value ?? '';
            currentEditorState.pendingContent = content;
            setEditorSaving(true);
            updateEditorStatus('Zapisywanie pliku...', 'info');
            try {
                const response = await postOperation({
                    application_id: appId,
                    operation: 'save_text',
                    path: targetPath,
                    content,
                });
                currentEditorState.path = targetPath;
                if (response && typeof response.action_id === 'number') {
                    pendingSaveActions.add(Number(response.action_id));
                }
                showAlert(alerts, 'info', 'Polecenie zapisu zostało wysłane do agenta.');
            } catch (error) {
                setEditorSaving(false);
                console.error('Zapis pliku nie powiódł się:', error);
                const offline = error && typeof error === 'object' && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false, { announce: true });
                    showAlert(alerts, 'error', 'Agent jest offline. Nie można zapisać pliku.');
                    updateEditorStatus('Agent jest offline – nie można zapisać pliku.', 'error');
                } else if (error && error.payload && error.payload.message) {
                    showAlert(alerts, 'error', error.payload.message);
                    updateEditorStatus(error.payload.message, 'error');
                } else {
                    showAlert(alerts, 'error', 'Nie udało się wysłać polecenia zapisu pliku.');
                    updateEditorStatus('Nie udało się wysłać polecenia zapisu pliku.', 'error');
                }
            }
        };

        const setButtonsState = () => {
            const selectedRow = tableBody?.querySelector('.is-selected');
            const selectionIsUp = selectedRow?.classList.contains('file-manager__row--up');
            const baseSelection = Boolean(selectedPath) && !selectionIsUp && agentOnline && hasPermission('access');
            const allowDownload = baseSelection && hasPermission('download');
            const allowRename = baseSelection && hasPermission('rename');
            const allowDelete = baseSelection && hasPermission('delete');
            downloadButton?.toggleAttribute('disabled', !allowDownload);
            renameButton?.toggleAttribute('disabled', !allowRename);
            deleteButton?.toggleAttribute('disabled', !allowDelete);
            const canUpload = agentOnline && hasPermission('upload') && hasPermission('access') && Boolean(uploadFile);
            uploadButton?.toggleAttribute('disabled', !canUpload);

            if (uploadInput) {
                const wasDisabled = uploadInput.disabled;
                uploadInput.disabled = !agentOnline || !hasPermission('upload') || !hasPermission('access');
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
                uploadLabel.classList.toggle('is-disabled', !agentOnline || !hasPermission('upload') || !hasPermission('access'));
            }
            if (createToggle) {
                createToggle.toggleAttribute('disabled', !agentOnline || !hasPermission('create'));
            }
            if (createWrapper) {
                createWrapper.classList.toggle('is-disabled', !agentOnline || !hasPermission('create'));
            }
            if (!agentOnline) {
                closeCreateMenu();
            }
            refreshButton?.toggleAttribute('disabled', !agentOnline || !hasPermission('access'));
            goButton?.toggleAttribute('disabled', !agentOnline || !hasPermission('access'));
            upButton?.toggleAttribute('disabled', !agentOnline || !hasPermission('access'));
            if (pathInput) {
                pathInput.disabled = !agentOnline || !hasPermission('access');
            }
            Array.from(tableBody?.querySelectorAll('[data-row-actions-wrapper]') || []).forEach((wrapper) => {
                if (typeof wrapper.__updateMenuState === 'function') {
                    wrapper.__updateMenuState();
                }
                if (!agentOnline && wrapper.classList.contains('is-open')) {
                    wrapper.classList.remove('is-open');
                    if (activeRowActionsMenu === wrapper) {
                        activeRowActionsMenu = null;
                    }
                }
            });
            updateEditorControls();
        };

        const clearSelection = () => {
            selectedPath = null;
            Array.from(tableBody?.querySelectorAll('.is-selected') || []).forEach((row) => {
                row.classList.remove('is-selected');
            });
            closeRowActionsMenu();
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
            if (!canRequestAdminPermission) {
                state = 'blocked';
            }
            if (!force && adminActionState === state) {
                return;
            }
            adminActionState = state;
            let label = 'Wymuś uprawnienia administratora';
            let disable = false;
            let ariaDisabled = false;
            switch (state) {
                case 'blocked':
                    label = 'Funkcja niedostępna';
                    disable = true;
                    ariaDisabled = true;
                    break;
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
                schedulePoll(0);
            }
            setAgentOnline(true, { announce: false });
            return data;
        }

        async function requestList(path, options = {}) {
            const { skipCache = false } = options;
            const targetPath = path || '';
            if (!hasPermission('access')) {
                const message = PERMISSION_MESSAGES.access;
                if (!listAccessDeniedAnnounced) {
                    ensurePermission('access');
                    listAccessDeniedAnnounced = true;
                } else if (message) {
                    updateStatus(statusMessage, message, { tone: 'error' });
                }
                if (pathInput) {
                    pathInput.value = currentPath || '';
                }
                setButtonsState();
                return;
            }
            listAccessDeniedAnnounced = false;
            rememberLastPath(targetPath);
            const previousPath = currentPath;
            const parentPath = getParentPath(targetPath) || targetPath || '';
            if (skipCache) {
                invalidateDirectoryCache(targetPath);
            }
            currentPath = targetPath;
            if (pathInput) {
                pathInput.value = targetPath;
            }
            const usedCache = !skipCache && renderCachedDirectory(targetPath, parentPath);
            if (!usedCache) {
                renderEntries([], targetPath, parentPath, { isLoading: true, reselect: false });
            }
            setButtonsState();
            updateStatus(statusMessage, usedCache ? 'Odświeżanie katalogu...' : 'Ładowanie zawartości katalogu...',
                { tone: 'info' });
            try {
                const response = await postOperation({
                    application_id: appId,
                    operation: 'list',
                    path: targetPath,
                });
                if (response && response.event_id) {
                    const eventId = Number(response.event_id);
                    if (Number.isFinite(eventId)) {
                        lastEventId = Math.max(lastEventId, eventId);
                        persistLastEventId();
                    }
                }
            } catch (error) {
                console.error('Nie udało się zażądać listy katalogów:', error);
                const offline = error && typeof error === 'object' && error.payload && error.payload.error === 'agent_offline';
                if (offline) {
                    setAgentOnline(false, { announce: true });
                    const message = 'Agent jest offline – połącz komputer, aby pobrać listę katalogów.';
                    updateStatus(statusMessage, message, { tone: 'error' });
                    appendLogEntry('error', message, {
                        operation: 'list',
                        timestamp: new Date().toISOString(),
                    });
                } else {
                    showAlert(alerts, 'error', 'Nie udało się wysłać żądania listy katalogu.');
                    updateStatus(statusMessage, 'Błąd podczas pobierania katalogu.', { tone: 'error' });
                }
                if (!usedCache) {
                    currentPath = previousPath;
                    if (pathInput) {
                        pathInput.value = previousPath || '';
                    }
                    const fallbackParent = getParentPath(previousPath) || previousPath || '';
                    renderCachedDirectory(previousPath || '', fallbackParent);
                    setButtonsState();
                }
            }
        }

        function renderEntries(entries, rootPath, parentPath, options = {}) {
            if (!tableBody) {
                return;
            }
            closeRowActionsMenu();
            const { isLoading = false, reselect = true, fromCache = false } = options;
            const previousSelection = reselect ? selectedPath : null;
            if (!reselect) {
                selectedPath = null;
            }
            tableBody.innerHTML = '';
            const effectiveRoot = typeof rootPath === 'string' ? rootPath : currentPath || '';
            const computedParent = typeof parentPath === 'string' ? parentPath : getParentPath(effectiveRoot);
            const effectiveParent = computedParent || effectiveRoot || '';

            if (!fromCache && !isLoading && Array.isArray(entries)) {
                rememberDirectoryCache(effectiveRoot, entries);
            }

            const parentRow = createElement('tr', { className: 'file-manager__row file-manager__row--up' });
            parentRow.dataset.path = effectiveParent;
            parentRow.dataset.type = 'directory';
            const parentCells = [
                { className: 'file-manager__name file-manager__name--directory', text: '...' },
                { text: 'Folder' },
                { text: '' },
                { text: '' },
                { text: '' },
                { isActions: true },
            ];
            parentCells.forEach((cell, index) => {
                const options = {};
                if (cell.isActions) {
                    options.className = 'file-manager__cell--actions';
                }
                const td = createElement('td', options);
                if (cell.isActions) {
                } else if (index === 0) {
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
                const target = parentRow.dataset.path || effectiveRoot;
                rememberLastPath(target || '');
                void requestList(target);
            });
            tableBody.appendChild(parentRow);
            if (!entries || !entries.length) {
                if (!isLoading) {
                    const row = createElement('tr', { className: 'file-manager__empty' });
                    const cell = createElement('td', { text: 'Katalog jest pusty.' });
                    cell.colSpan = 6;
                    row.appendChild(cell);
                    tableBody.appendChild(row);
                    clearSelection();
                }
                return;
            }

            let reselected = false;

            entries.forEach((entry) => {
                const row = createElement('tr', { className: 'file-manager__row' });
                row.dataset.path = entry.path || '';
                row.dataset.type = entry.is_directory ? 'directory' : entry.is_file ? 'file' : 'other';
                row.dataset.extension = entry.extension || '';
                row.dataset.readable = entry.is_readable ? 'true' : 'false';
                row.dataset.writable = entry.is_writable ? 'true' : 'false';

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

                const actionsCell = createElement('td', { className: 'file-manager__cell--actions' });
                const actionsWrapper = createElement('div', { className: 'file-manager__row-actions' });
                actionsWrapper.dataset.rowActionsWrapper = 'true';
                const toggle = createElement('button', {
                    className: 'file-manager__row-actions-toggle',
                    html: '<span aria-hidden="true">⋯</span><span class="sr-only">Więcej działań</span>',
                });
                toggle.type = 'button';
                toggle.setAttribute('data-row-actions-toggle', 'true');
                const menu = createElement('div', { className: 'file-manager__row-actions-menu' });
                const openAction = createElement('button', { className: 'file-manager__row-actions-item', text: 'Otwórz' });
                openAction.type = 'button';
                const downloadAction = createElement('button', { className: 'file-manager__row-actions-item', text: 'Pobierz' });
                downloadAction.type = 'button';
                const renameAction = createElement('button', { className: 'file-manager__row-actions-item', text: 'Zmień nazwę' });
                renameAction.type = 'button';
                const deleteAction = createElement('button', { className: 'file-manager__row-actions-item', text: 'Usuń' });
                deleteAction.type = 'button';
                menu.appendChild(openAction);
                menu.appendChild(downloadAction);
                menu.appendChild(renameAction);
                menu.appendChild(deleteAction);
                actionsWrapper.appendChild(toggle);
                actionsWrapper.appendChild(menu);
                actionsCell.appendChild(actionsWrapper);
                row.appendChild(actionsCell);

                const updateMenuState = () => {
                    const isFile = Boolean(entry.is_file);
                    const canOpen = Boolean(entry.is_directory || entry.is_file);
                    const isWritable = Boolean(entry.is_writable);
                    openAction.toggleAttribute('disabled', !agentOnline || !canOpen);
                    downloadAction.toggleAttribute('disabled', !agentOnline || !isFile);
                    renameAction.toggleAttribute('disabled', !agentOnline || !isWritable);
                    deleteAction.toggleAttribute('disabled', !agentOnline || !isWritable);
                    toggle.toggleAttribute('disabled', !agentOnline);
                };
                actionsWrapper.__updateMenuState = updateMenuState;
                updateMenuState();

                toggle.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    if (toggle.hasAttribute('disabled')) {
                        return;
                    }
                    if (actionsWrapper.classList.contains('is-open')) {
                        closeRowActionsMenu();
                        return;
                    }
                    updateMenuState();
                    openRowActionsMenu(actionsWrapper);
                });

                openAction.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    if (openAction.hasAttribute('disabled')) {
                        return;
                    }
                    markSelection(row, row.dataset.path || null);
                    closeRowActionsMenu();
                    if (entry.is_directory) {
                        const target = row.dataset.path || effectiveRoot;
                        rememberLastPath(target || '');
                        void requestList(target);
                    } else if (entry.is_file) {
                        handleOpenFile(row, entry);
                    }
                });

                downloadAction.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    if (downloadAction.hasAttribute('disabled')) {
                        return;
                    }
                    markSelection(row, row.dataset.path || null);
                    closeRowActionsMenu();
                    void handleDownload();
                });

                renameAction.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    if (renameAction.hasAttribute('disabled')) {
                        return;
                    }
                    markSelection(row, row.dataset.path || null);
                    closeRowActionsMenu();
                    void handleRename();
                });

                deleteAction.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    if (deleteAction.hasAttribute('disabled')) {
                        return;
                    }
                    markSelection(row, row.dataset.path || null);
                    closeRowActionsMenu();
                    void handleDelete();
                });

                row.addEventListener('click', () => {
                    closeRowActionsMenu();
                    markSelection(row, row.dataset.path || null);
                });

                row.addEventListener('dblclick', () => {
                    closeRowActionsMenu();
                    if (entry.is_directory) {
                        const target = row.dataset.path || effectiveRoot;
                        rememberLastPath(target || '');
                        void requestList(target);
                    } else if (entry.is_file) {
                        markSelection(row, row.dataset.path || null);
                        handleOpenFile(row, entry);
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
            const success = isOperationSuccessful(payload, entry.status);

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
                } else if (operation === 'download') {
                    updateStatus(statusMessage, PREPARING_DOWNLOAD_MESSAGE, { tone: 'info' });
                } else if (operation === 'preview') {
                    updateStatus(statusMessage, WAITING_PREVIEW_MESSAGE, { tone: 'info' });
                }
                return;
            }

            if (payloadKind === 'progress') {
                const progress = extractProgress(payload);
                if (progress) {
                    if (operation === 'download') {
                        updateStatus(statusMessage, PREPARING_DOWNLOAD_MESSAGE, { tone: 'info' });
                    } else if (operation === 'preview') {
                        updateStatus(statusMessage, WAITING_PREVIEW_MESSAGE, { tone: 'info' });
                    }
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
                    const effectivePath = payload.path || payload.parent_path || currentPath || '';
                    currentPath = effectivePath;
                    if (pathInput) {
                        pathInput.value = effectivePath;
                    }
                    rememberLastPath(effectivePath);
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

            if (operation === 'preview') {
                const handled = handlePreviewResult(payload, success);
                if (!handled) {
                    return;
                }
            } else if (operation === 'download') {
                const handled = handleDownloadResult(payload, success);
                if (!handled) {
                    return;
                }
            } else if (operation === 'upload' && success) {
                const refreshPath = payload.parent_path || currentPath
                    || (payload.path ? getParentPath(payload.path) : '') || '';
                invalidateDirectoryCacheBranch(refreshPath);
                requestList(refreshPath, { skipCache: true });
            } else if (operation === 'delete' && success) {
                const refreshPath = payload.parent_path || (payload.path ? getParentPath(payload.path) : currentPath) || '';
                invalidateDirectoryCacheBranch(refreshPath);
                requestList(refreshPath, { skipCache: true });
            } else if (operation === 'rename' && success) {
                const refreshPath = payload.parent_path || (payload.path ? getParentPath(payload.path) : currentPath) || '';
                invalidateDirectoryCacheBranch(refreshPath);
                const legacyKeys = ['previous_path', 'old_path', 'source_path'];
                legacyKeys.forEach((key) => {
                    if (payload[key]) {
                        invalidateDirectoryCacheBranch(payload[key]);
                    }
                });
                if (payload.path) {
                    invalidateDirectoryCacheBranch(payload.path);
                }
                requestList(refreshPath, { skipCache: true });
            } else if (operation === 'create_directory' && success) {
                invalidateDirectoryCacheBranch(refreshPath);
                requestList(refreshPath, { skipCache: true });
            } else if (operation === 'save_text') {
                const actionId = Number(payload.action_id ?? payload.actionId ?? NaN);
                if (Number.isFinite(actionId)) {
                    pendingSaveActions.delete(actionId);
                }
                setEditorSaving(false);
                if (success) {
                    const savedPath = payload.path || currentEditorState?.path || '';
                    const savedName = payload.file_name || getFileNameFromPath(savedPath) || currentEditorState?.name;
                    if (currentEditorState) {
                        currentEditorState.isNew = false;
                        currentEditorState.path = savedPath;
                        currentEditorState.name = savedName || currentEditorState.name;
                        currentEditorState.lastSavedContent = currentEditorState.pendingContent ?? editorTextarea?.value ?? '';
                        currentEditorState.pendingContent = null;
                        setEditorDirty(false);
                    }
                    if (editorTitle && savedName) {
                        editorTitle.textContent = savedName;
                    }
                    if (editorPath) {
                        editorPath.textContent = savedPath;
                        editorPath.classList.toggle('is-hidden', !savedPath);
                    }
                    updateEditorStatus('Zmiany zapisane.', 'success');
                    updateStatus(statusMessage, 'Plik tekstowy zapisany.', { tone: 'success' });
                    const refreshPath = payload.parent_path || getParentPath(savedPath) || currentPath;
                    invalidateDirectoryCacheBranch(refreshPath);
                    requestList(refreshPath, { skipCache: true });
                } else {
                    const message = payload.message || 'Nie udało się zapisać pliku tekstowego.';
                    updateEditorStatus(message, 'error');
                    showAlert(alerts, 'error', message);
                }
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
                persistLastEventId();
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
            if (!ensurePermission('access') || !ensurePermission('rename')) {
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
            if (!ensurePermission('access') || !ensurePermission('delete')) {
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
            if (!ensurePermission('access') || !ensurePermission('download')) {
                return;
            }
            try {
                const response = await postOperation({
                    application_id: appId,
                    operation: 'download',
                    path: selectedPath,
                });
                if (response && typeof response.action_id === 'number') {
                    registerDownloadRequest(Number(response.action_id), { path: selectedPath });
                    updateStatus(statusMessage, PREPARING_DOWNLOAD_MESSAGE, { tone: 'info' });
                    showAlert(alerts, 'info', 'Przygotowywanie pliku – pobieranie rozpocznie się automatycznie.');
                } else {
                    updateStatus(statusMessage, PREPARING_DOWNLOAD_MESSAGE, { tone: 'info' });
                    showAlert(alerts, 'info', 'Rozpoczęto przygotowanie pobierania.');
                }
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
            if (!ensurePermission('access') || !ensurePermission('upload')) {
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
        logToggleButton?.addEventListener('click', (event) => {
            event.preventDefault();
            applyLogVisibility(!logPanelVisible);
        });
        createToggle?.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            toggleCreateMenu();
        });

        createDirectoryButton?.addEventListener('click', (event) => {
            event.preventDefault();
            void handleCreateDirectory();
        });

        createFileButton?.addEventListener('click', (event) => {
            event.preventDefault();
            handleCreateFile();
        });

        document.addEventListener('click', (event) => {
            const target = event.target;
            if (createMenu?.classList.contains('is-open') && !(createWrapper && createWrapper.contains(target))) {
                closeCreateMenu();
            }
            if (activeRowActionsMenu && !activeRowActionsMenu.contains(target)) {
                closeRowActionsMenu();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                if (createMenu?.classList.contains('is-open')) {
                    closeCreateMenu();
                } else if (activeRowActionsMenu) {
                    closeRowActionsMenu();
                } else if (mediaViewer?.classList.contains('is-active')) {
                    event.preventDefault();
                    closeMediaViewer();
                } else if (editorOverlay?.classList.contains('is-active')) {
                    event.preventDefault();
                    closeTextEditor();
                }
            }
        });

        mediaDownloadButton?.addEventListener('click', (event) => {
            event.preventDefault();
            if (currentPreview && currentPreview.payload) {
                triggerDownload(currentPreview.payload);
            }
        });

        mediaCloseButtons.forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                closeMediaViewer();
            });
        });

        mediaViewer?.addEventListener('click', (event) => {
            if (event.target === mediaViewer) {
                closeMediaViewer();
            }
        });

        editorCloseButtons.forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                closeTextEditor();
            });
        });

        editorDownloadButton?.addEventListener('click', (event) => {
            event.preventDefault();
            if (currentEditorState && editorTextarea) {
                downloadTextContent(currentEditorState.name, editorTextarea.value ?? '');
            }
        });

        editorSaveButton?.addEventListener('click', (event) => {
            event.preventDefault();
            void handleEditorSave();
        });

        editorTextarea?.addEventListener('input', () => {
            if (!currentEditorState || currentEditorState.saving) {
                return;
            }
            const text = editorTextarea.value ?? '';
            const isDirty = currentEditorState.isNew || text !== (currentEditorState.lastSavedContent ?? '');
            setEditorDirty(isDirty);
            if (isDirty) {
                updateEditorStatus('Zmiany nie zostały zapisane.', 'warning');
            } else if (!currentEditorState.isNew) {
                updateEditorStatus('Wszystkie zmiany zapisane.', 'success');
            }
        });
        renameButton?.addEventListener('click', handleRename);
        deleteButton?.addEventListener('click', handleDelete);
        downloadButton?.addEventListener('click', handleDownload);
        refreshButton?.addEventListener('click', () => {
            void requestList(currentPath || '', { skipCache: true });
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
                if (!canRequestAdminPermission) {
                    showAlert(alerts, 'error', PERMISSION_MESSAGES.request_admin);
                    updateAdminControls({ force: true });
                    return;
                }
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
        const storedLogVisibility = readStoredLogVisibility();
        applyLogVisibility(storedLogVisibility === null ? false : storedLogVisibility, { save: false });
        const initialPath = readStoredPath();
        if (pathInput && initialPath) {
            pathInput.value = initialPath;
        }
        setButtonsState();
        setAgentOnline(agentOnline, { announce: true });
        if (agentOnline) {
            updateStatus(statusMessage, 'Wybierz katalog, aby wyświetlić zawartość.', { tone: 'info' });
        } else {
            updateStatus(statusMessage, offlineStatusText, { tone: 'warning' });
        }

        schedulePoll(0);
        void requestList(initialPath || '');
    });
})();
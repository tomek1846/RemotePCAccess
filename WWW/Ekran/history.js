(function () {
    const ready = (fn) => {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        } else {
            fn();
        }
    };

    const formatBytes = (bytes) => {
        if (typeof bytes !== 'number' || !Number.isFinite(bytes) || bytes <= 0) {
            return null;
        }
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        let size = bytes;
        let unitIndex = 0;
        while (size >= 1024 && unitIndex < units.length - 1) {
            size /= 1024;
            unitIndex += 1;
        }
        return `${size.toFixed(size < 10 && unitIndex > 0 ? 1 : 0)} ${units[unitIndex]}`;
    };

    const formatDuration = (seconds) => {
        if (typeof seconds !== 'number' || !Number.isFinite(seconds) || seconds <= 0) {
            return '—';
        }
        const total = Math.max(0, Math.round(seconds));
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = (value) => String(value).padStart(2, '0');
        if (hours > 0) {
            return `${hours}:${pad(minutes)}:${pad(secs)}`;
        }
        return `${minutes}:${pad(secs)}`;
    };

    const startClock = (element) => {
        if (!element) {
            return;
        }
        const pad = (value) => String(value).padStart(2, '0');
        const update = () => {
            const now = new Date();
            const formatted = `${pad(now.getDate())}.${pad(now.getMonth() + 1)}.${now.getFullYear()} ${pad(now.getHours())}:${pad(
                now.getMinutes()
            )}:${pad(now.getSeconds())}`;
            element.textContent = formatted;
        };
        update();
        window.setInterval(update, 1000);
    };

    ready(() => {
        const script = document.currentScript || document.querySelector('script[data-sessions]');
        const root = document.querySelector('[data-history-root]');
        if (!script || !root) {
            return;
        }

        let sessions = [];
        try {
            sessions = JSON.parse(script.dataset.sessions || '[]');
        } catch (error) {
            sessions = [];
        }
        if (!Array.isArray(sessions)) {
            sessions = [];
        }

        const applicationId = script.dataset.applicationId || '';
        const exportBase = script.dataset.exportUrl || '';
        const video = root.querySelector('[data-history-video]');
        const overlay = root.querySelector('[data-history-overlay]');
        const overlayText = overlay ? overlay.querySelector('[data-history-overlay-text]') : null;
        const downloadButton = root.querySelector('[data-history-download]');
        const detailElements = {
            monitor: root.querySelector('[data-history-detail="monitor"]'),
            started: root.querySelector('[data-history-detail="started"]'),
            ended: root.querySelector('[data-history-detail="ended"]'),
            duration: root.querySelector('[data-history-detail="duration"]'),
            size: root.querySelector('[data-history-detail="size"]'),
        };
       const sessionButtons = Array.from(root.querySelectorAll('[data-history-session]'));

        if (video) {
            video.addEventListener('error', () => {
                setOverlayState('Wystąpił błąd podczas odtwarzania nagrania.', true);
            });
        }

        const sessionMap = new Map();
        sessions.forEach((session) => {
            if (session && typeof session.identifier === 'string') {
                sessionMap.set(session.identifier, session);
            }
        });

        const setOverlayState = (message, visible) => {
            if (!overlay) {
                return;
            }
            if (typeof message === 'string' && overlayText) {
                overlayText.textContent = message;
            }
            if (visible) {
                overlay.removeAttribute('hidden');
            } else {
                overlay.setAttribute('hidden', 'hidden');
            }
        };

        const toggleDownloadButton = (enabled, url) => {
            if (!downloadButton) {
                return;
            }
            if (enabled) {
                downloadButton.classList.remove('is-disabled');
                downloadButton.removeAttribute('aria-disabled');
                downloadButton.removeAttribute('tabindex');
                downloadButton.href = url || '#';
            } else {
                downloadButton.classList.add('is-disabled');
                downloadButton.setAttribute('aria-disabled', 'true');
                downloadButton.setAttribute('tabindex', '-1');
                downloadButton.href = '#';
            }
        };

        const updateDetails = (session) => {
            if (!session) {
                if (detailElements.monitor) {
                    detailElements.monitor.textContent = '—';
                }
                if (detailElements.started) {
                    detailElements.started.textContent = '—';
                }
                if (detailElements.ended) {
                    detailElements.ended.textContent = '—';
                }
                if (detailElements.duration) {
                    detailElements.duration.textContent = '—';
                }
                if (detailElements.size) {
                    detailElements.size.textContent = '—';
                }
                return;
            }
            if (detailElements.monitor) {
                detailElements.monitor.textContent = `${session.monitorLabel || 'Monitor'} (ID: ${session.monitor})`;
            }
            if (detailElements.started) {
                detailElements.started.textContent = session.startedAtLabel || '—';
            }
            if (detailElements.ended) {
                detailElements.ended.textContent = session.endedAtLabel || '—';
            }
            if (detailElements.duration) {
                detailElements.duration.textContent = formatDuration(session.durationSeconds);
            }
            if (detailElements.size) {
                const formatted = formatBytes(session.sizeBytes);
                detailElements.size.textContent = formatted || '—';
            }
        };

        const buildExportUrl = (session, options = {}) => {
            if (!session || !exportBase) {
                return '#';
            }
            const url = new URL(exportBase, window.location.origin);
            url.searchParams.set('application_id', applicationId);
            url.searchParams.set('session_id', session.id);
            url.searchParams.set('monitor', String(session.monitor));
            url.searchParams.set('format', 'mp4');
            if (options.download) {
                url.searchParams.set('download', '1');
            }
            if (options.stream) {
                url.searchParams.set('stream', '1');
            }
            if (options.nocache) {
                url.searchParams.set('_', String(Date.now()));
            }
            return url.toString();
        };

        let activeIdentifier = null;

        const markActiveButton = (identifier) => {
            sessionButtons.forEach((button) => {
                const isActive = button.dataset.historySession === identifier;
                button.classList.toggle('is-active', isActive);
            });
            activeIdentifier = identifier;
        };

        const playSession = (identifier) => {
            const session = sessionMap.get(identifier) || null;
            if (!session) {
                setOverlayState('Wybrane nagranie nie jest dostępne.', true);
                toggleDownloadButton(false);
                updateDetails(null);
                return;
            }
            markActiveButton(identifier);
            updateDetails(session);
            if (!session.hasSource) {
                setOverlayState('Nagranie nie zawiera źródłowego strumienia do odtworzenia.', true);
                toggleDownloadButton(false);
                if (video) {
                    video.removeAttribute('src');
                    video.load();
                }
                return;
            }
            const streamUrl = buildExportUrl(session, { stream: true, nocache: true });
            const downloadUrl = buildExportUrl(session, { download: true });
            toggleDownloadButton(true, downloadUrl);
            if (video) {
                video.pause();
                video.src = streamUrl;
                video.load();
                setOverlayState('Trwa przygotowywanie nagrania…', true);
                video.play().catch(() => {});
                const handleReady = () => {
                    setOverlayState('', false);
                    video.removeEventListener('playing', handleReady);
                    video.removeEventListener('loadeddata', handleReady);
                };
                video.addEventListener('playing', handleReady);
                video.addEventListener('loadeddata', handleReady);
            }
        };

        sessionButtons.forEach((button) => {
            button.addEventListener('click', () => {
                const identifier = button.dataset.historySession || '';
                if (!identifier || identifier === activeIdentifier) {
                    return;
                }
                playSession(identifier);
            });
        });

        const clock = document.querySelector('[data-screen-clock]');
        startClock(clock);

        if (sessions.length > 0) {
            playSession(sessions[0].identifier);
        }
    });
})();

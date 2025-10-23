(function () {
    const ready = (callback) => {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', callback, { once: true });
        } else {
            callback();
        }
    };

    const createElement = (tag, properties = {}) => {
        const element = document.createElement(tag);
        Object.assign(element, properties);
        return element;
    };

    const formatResolution = (width, height) => {
        if (!Number.isFinite(width) || !Number.isFinite(height)) {
            return '—';
        }
        return `${width}×${height}`;
    };

    const formatFps = (fps) => {
        if (!Number.isFinite(fps)) {
            return '—';
        }
        return `${fps} FPS`;
    };

    ready(() => {
        const container = document.querySelector('[data-stream-container]');
        if (!container) {
            return;
        }

        if (document.body.dataset.streamAvailable !== 'true') {
            return;
        }

        const video = container.querySelector('[data-stream-video]');
        const monitorSelect = container.querySelector('[data-stream-monitor]');
        const qualitySelect = container.querySelector('[data-stream-quality]');
        const fpsSelect = container.querySelector('[data-stream-frame-rate]');
        const resolutionLabel = container.querySelector('[data-stream-resolution]');
        const fpsLabel = container.querySelector('[data-stream-fps]');
        const timestampLabel = container.querySelector('[data-stream-timestamp]');
        const statusMessage = container.querySelector('[data-stream-status-message]');
        const overlay = container.querySelector('[data-stream-overlay]');

        const baseEndpoint = container.dataset.streamBase || '';
        const applicationId = container.dataset.streamApplication || '';

        if (!video || !monitorSelect || !qualitySelect || !fpsSelect || !baseEndpoint || !applicationId) {
            return;
        }

        const state = {
            monitors: new Map(),
            allowedResolutions: {},
            allowedFps: [],
            configuration: {},
            activeMonitorId: null,
            mediaSource: null,
            sourceBuffer: null,
            pendingSegments: [],
            draining: false,
            appendedSequences: new Set(),
            pollingTimer: null,
            lastDescribeAt: 0,
            waitingSince: Date.now(),
        };

        const buildUrl = (params = {}) => {
            const url = new URL(baseEndpoint, window.location.href);
            Object.entries({ application_id: applicationId, ...params }).forEach(([key, value]) => {
                if (value === undefined || value === null || value === '') {
                    return;
                }
                url.searchParams.set(key, value);
            });
            return url.toString();
        };

        const updateStatus = (message, type = 'info') => {
            if (!statusMessage) {
                return;
            }
            statusMessage.textContent = message;
            statusMessage.classList.toggle('is-hidden', !message);
            statusMessage.dataset.statusType = type;
        };

        const showOverlay = (title, description) => {
            if (!overlay) {
                return;
            }
            overlay.classList.remove('is-hidden');
            const titleEl = overlay.querySelector('[data-error-title]');
            const descriptionEl = overlay.querySelector('[data-error-description]');
            if (titleEl) {
                titleEl.textContent = title;
            }
            if (descriptionEl) {
                descriptionEl.textContent = description;
            }
        };

        const hideOverlay = () => {
            if (overlay) {
                overlay.classList.add('is-hidden');
            }
        };

        const stopPolling = () => {
            if (state.pollingTimer) {
                clearInterval(state.pollingTimer);
                state.pollingTimer = null;
            }
        };

        const resetStream = () => {
            stopPolling();
            state.pendingSegments.length = 0;
            state.appendedSequences.clear();
            state.draining = false;
            state.lastDescribeAt = 0;
            if (state.sourceBuffer) {
                try {
                    if (state.mediaSource && state.mediaSource.readyState === 'open') {
                        state.mediaSource.removeSourceBuffer(state.sourceBuffer);
                    }
                } catch (error) {
                    console.warn('Nie można usunąć SourceBuffer:', error);
                }
            }
            if (state.mediaSource) {
                try {
                    if (state.mediaSource.readyState === 'open') {
                        state.mediaSource.endOfStream();
                    }
                } catch (error) {
                    /* ignore */
                }
            }
            if (video.src) {
                URL.revokeObjectURL(video.src);
                video.removeAttribute('src');
            }
            state.mediaSource = null;
            state.sourceBuffer = null;
        };

        const waitForSourceBuffer = () => new Promise((resolve) => {
            const buffer = state.sourceBuffer;
            if (!buffer) {
                resolve();
                return;
            }
            if (!buffer.updating) {
                resolve();
                return;
            }
            const onUpdate = () => {
                buffer.removeEventListener('updateend', onUpdate);
                resolve();
            };
            buffer.addEventListener('updateend', onUpdate);
        });

        const drainQueue = async () => {
            if (state.draining) {
                return;
            }
            state.draining = true;
            try {
                while (state.pendingSegments.length > 0 && state.sourceBuffer) {
                    const segment = state.pendingSegments.shift();
                    if (!segment) {
                        continue;
                    }
                    await waitForSourceBuffer();
                    if (!state.sourceBuffer) {
                        break;
                    }
                    try {
                        state.sourceBuffer.appendBuffer(segment.data);
                        state.appendedSequences.add(segment.sequence);
                    } catch (error) {
                        console.error('Błąd podczas dodawania segmentu:', error);
                        updateStatus('Nie udało się przetworzyć danych strumienia.', 'error');
                        break;
                    }
                }
            } finally {
                state.draining = false;
            }
        };

        const fetchJson = async (params) => {
            const response = await fetch(buildUrl(params), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
            });
            if (!response.ok) {
                throw new Error(`Żądanie zakończyło się kodem ${response.status}`);
            }
            return response.json();
        };

        const fetchBinary = async (params) => {
            const response = await fetch(buildUrl(params), {
                credentials: 'same-origin',
            });
            if (!response.ok) {
                throw new Error(`Żądanie segmentu nie powiodło się (HTTP ${response.status}).`);
            }
            return response.arrayBuffer();
        };

        const loadDescribe = async () => {
            try {
                const result = await fetchJson({ action: 'describe' });
                if (!result.success) {
                    throw new Error(result.message || 'Brak danych strumienia.');
                }
                state.configuration = result.configuration || {};
                state.allowedResolutions = result.allowed_resolutions || {};
                state.allowedFps = Array.isArray(result.allowed_fps) ? result.allowed_fps : [];
                state.monitors.clear();
                (result.monitors || []).forEach((monitor) => {
                    state.monitors.set(String(monitor.id), monitor);
                });
                state.lastDescribeAt = Date.now();
                return result;
            } catch (error) {
                console.error('Nie można pobrać opisu strumienia:', error);
                updateStatus('Nie można połączyć się ze strumieniem.', 'error');
                throw error;
            }
        };

        const populateMonitors = () => {
            const selected = state.activeMonitorId;
            monitorSelect.textContent = '';
            for (const monitor of state.monitors.values()) {
                const option = createElement('option', {
                    value: monitor.id,
                    textContent: monitor.label || `Monitor ${monitor.id}`,
                });
                if (monitor.id === selected) {
                    option.selected = true;
                }
                monitorSelect.append(option);
            }
            if (!state.monitors.has(state.activeMonitorId) && monitorSelect.firstElementChild) {
                state.activeMonitorId = monitorSelect.firstElementChild.value;
                monitorSelect.value = state.activeMonitorId;
            }
        };

        const populateQualityControls = () => {
            const currentResolution = `${state.configuration.width}x${state.configuration.height}`;
            const currentFps = Number(state.configuration.fps) || 0;

            qualitySelect.textContent = '';
            Object.entries(state.allowedResolutions).forEach(([key, descriptor]) => {
                const option = createElement('option', {
                    value: key,
                    textContent: `${descriptor.width}×${descriptor.height}`,
                });
                if (key === currentResolution) {
                    option.selected = true;
                }
                qualitySelect.append(option);
            });

            fpsSelect.textContent = '';
            state.allowedFps.forEach((fps) => {
                const option = createElement('option', {
                    value: String(fps),
                    textContent: `${fps} FPS`,
                });
                if (fps === currentFps) {
                    option.selected = true;
                }
                fpsSelect.append(option);
            });
        };

        const updateMetadata = (monitor) => {
            if (resolutionLabel) {
                resolutionLabel.textContent = formatResolution(monitor?.width, monitor?.height);
            }
            if (fpsLabel) {
                const value = monitor?.fps || state.configuration.fps;
                fpsLabel.textContent = formatFps(value);
            }
            if (timestampLabel) {
                timestampLabel.textContent = monitor?.updated_at ? `Aktualizacja: ${monitor.updated_at}` : '';
            }
        };

        const enqueueSegment = (sequence, buffer) => {
            if (state.appendedSequences.has(sequence)) {
                return;
            }
            state.pendingSegments.push({ sequence, data: buffer });
            drainQueue().catch((error) => console.error('Błąd kolejki segmentów:', error));
        };

        const fetchAndAppendSegments = async (monitor) => {
            if (!monitor) {
                return;
            }
            const sequences = (monitor.available_segments || [])
                .map((entry) => Number(entry.sequence))
                .filter((sequence) => Number.isFinite(sequence))
                .sort((a, b) => a - b);

            for (const sequence of sequences) {
                if (state.appendedSequences.has(sequence)) {
                    continue;
                }
                try {
                    const data = await fetchBinary({
                        action: 'segment',
                        monitor: monitor.id,
                        type: 'media',
                        sequence,
                    });
                    enqueueSegment(sequence, data);
                } catch (error) {
                    console.warn('Nie udało się pobrać segmentu', sequence, error);
                }
            }
        };

        const startPolling = () => {
            stopPolling();
            state.pollingTimer = window.setInterval(async () => {
                try {
                    const result = await loadDescribe();
                    populateMonitors();
                    populateQualityControls();
                    const monitor = state.monitors.get(state.activeMonitorId || '');
                    updateMetadata(monitor);
                    if (monitor && monitor.available_segments && monitor.available_segments.length) {
                        hideOverlay();
                        updateStatus('Odbieranie strumienia…', 'info');
                        await fetchAndAppendSegments(monitor);
                    } else {
                        updateStatus('Oczekiwanie na pierwsze dane…', 'info');
                    }
                } catch (error) {
                    console.error('Błąd podczas odświeżania strumienia:', error);
                }
            }, 1200);
        };

        const requestPreferencesChange = async () => {
            const resolutionValue = qualitySelect.value;
            const fpsValue = Number(fpsSelect.value) || state.configuration.fps;
            try {
                const response = await fetch(buildUrl({ action: 'set_preferences' }), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        action: 'set_preferences',
                        application_id: applicationId,
                        resolution: resolutionValue,
                        fps: fpsValue,
                    }),
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json();
                if (!payload.success) {
                    throw new Error(payload.message || 'Aktualizacja konfiguracji nie powiodła się.');
                }
                state.configuration = payload.configuration || state.configuration;
                updateStatus('Zmieniono preferencje jakości strumienia.', 'info');
            } catch (error) {
                console.error('Nie udało się zapisać ustawień strumienia:', error);
                updateStatus('Nie udało się zapisać ustawień strumienia.', 'error');
            }
        };

        const initialiseStream = async () => {
            resetStream();
            updateStatus('Inicjalizacja strumienia…', 'info');
            const monitor = state.monitors.get(state.activeMonitorId || '');
            if (!monitor) {
                showOverlay('Brak danych', 'Agent nie przesyła jeszcze informacji o ekranie.');
                return;
            }
            try {
                const mediaSource = new MediaSource();
                state.mediaSource = mediaSource;

                mediaSource.addEventListener('sourceopen', async () => {
                    try {
                        const codec = 'video/mp4; codecs="avc1.640028"';
                        const sourceBuffer = mediaSource.addSourceBuffer(codec);
                        state.sourceBuffer = sourceBuffer;
                        const initData = await fetchBinary({ action: 'segment', monitor: monitor.id, type: 'init' });
                        sourceBuffer.appendBuffer(initData);
                        hideOverlay();
                        updateStatus('Trwa odbiór wideo…', 'success');
                        await fetchAndAppendSegments(monitor);
                        startPolling();
                    } catch (error) {
                        console.error('Nie udało się zainicjalizować MediaSource:', error);
                        updateStatus('Nie można zainicjalizować odtwarzacza.', 'error');
                        showOverlay('Błąd strumienia', 'Nie udało się uruchomić strumienia wideo.');
                    }
                }, { once: true });

                video.src = URL.createObjectURL(mediaSource);
                video.play().catch(() => {
                    /* Niektóre przeglądarki wymagają interakcji użytkownika. */
                });
            } catch (error) {
                console.error('Nie można utworzyć MediaSource:', error);
                updateStatus('Przeglądarka nie obsługuje odtwarzania CMAF.', 'error');
                showOverlay('Brak wsparcia', 'Twoja przeglądarka nie obsługuje wymaganego kodeka wideo.');
            }
        };

        monitorSelect.addEventListener('change', () => {
            state.activeMonitorId = monitorSelect.value;
            initialiseStream().catch((error) => console.error('Błąd podczas przełączania monitora:', error));
        });

        qualitySelect.addEventListener('change', () => {
            requestPreferencesChange().catch((error) => console.error('Błąd ustawień jakości:', error));
        });

        fpsSelect.addEventListener('change', () => {
            requestPreferencesChange().catch((error) => console.error('Błąd ustawień FPS:', error));
        });

        (async () => {
            try {
                const describe = await loadDescribe();
                if (!state.monitors.size) {
                    updateStatus('Agent nie przesyła jeszcze obrazu.', 'warning');
                    showOverlay('Brak danych', 'Oczekiwanie na pierwsze dane ze zdalnego komputera.');
                    return;
                }
                state.activeMonitorId = state.monitors.keys().next().value;
                populateMonitors();
                populateQualityControls();
                updateMetadata(state.monitors.get(state.activeMonitorId));
                await initialiseStream();
            } catch (error) {
                console.error('Nie udało się uruchomić strumienia:', error);
                showOverlay('Błąd odczytu', 'Nie udało się pobrać informacji o strumieniu.');
            }
        })();
    });
})();

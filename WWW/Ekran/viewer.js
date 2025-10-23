(() => {
    const METADATA_INTERVAL = 5000;
    const ICE_POLL_INTERVAL = 4000;
    const RECONNECT_DELAY = 3000;
    const FALLBACK_INTERVAL = 4000;
    const IMAGE_FRAME_MIN_DELAY = 25;
    const IMAGE_FAILURE_DELAY = 750;
    const DEFAULT_ICE_SERVERS = [{ urls: ['stun:stun.l.google.com:19302'] }];

    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const pad = (value) => value.toString().padStart(2, '0');

    const formatDateTime = (isoString) => {
        if (!isoString) {
            return null;
        }
        const date = new Date(isoString);
        if (Number.isNaN(date.getTime())) {
            return null;
        }
        return `${pad(date.getDate())}.${pad(date.getMonth() + 1)}.${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
    };

    const diffForHumans = (isoString) => {
        if (!isoString) {
            return null;
        }
        const target = new Date(isoString);
        if (Number.isNaN(target.getTime())) {
            return null;
        }
        let seconds = Math.max(0, Math.floor((Date.now() - target.getTime()) / 1000));
        const units = [
            { size: 86400, suffix: 'd' },
            { size: 3600, suffix: 'h' },
            { size: 60, suffix: 'm' },
        ];
        const parts = [];
        for (const unit of units) {
            if (seconds >= unit.size) {
                const value = Math.floor(seconds / unit.size);
                parts.push(`${value}${unit.suffix}`);
                seconds -= value * unit.size;
            }
        }
        if (parts.length < 3 && seconds > 0) {
            parts.push(`${seconds}s`);
        }
        if (!parts.length) {
            parts.push('0s');
        }
        return parts.slice(0, 3).join(' ');
    };

    const buildUrl = (base, params = {}) => {
        try {
            const url = new URL(base, window.location.href);
            Object.entries(params).forEach(([key, value]) => {
                if (value === undefined || value === null || value === '') {
                    return;
                }
                url.searchParams.set(key, value);
            });
            return url.toString();
        } catch (error) {
            return base;
        }
    };

    const withCacheBuster = (url) => {
        if (!url) {
            return null;
        }
        try {
            const target = new URL(url, window.location.href);
            target.searchParams.set('_', Date.now().toString());
            return target.toString();
        } catch (error) {
            const separator = url.includes('?') ? '&' : '?';
            return `${url}${separator}_=${Date.now()}`;
        }
    };

    const normalizeIceServers = (descriptor) => {
        const raw = descriptor && Array.isArray(descriptor.ice_servers) ? descriptor.ice_servers : [];
        return raw
            .map((entry) => {
                if (!entry || typeof entry !== 'object') {
                    return null;
                }
                const urls = Array.isArray(entry.urls)
                    ? entry.urls
                    : typeof entry.urls === 'string'
                        ? [entry.urls]
                        : [];
                const normalizedUrls = urls
                    .map((url) => (typeof url === 'string' ? url.trim() : ''))
                    .filter((url) => url);
                if (!normalizedUrls.length) {
                    return null;
                }
                const server = { urls: normalizedUrls };
                if (typeof entry.username === 'string' && entry.username.trim()) {
                    server.username = entry.username.trim();
                }
                const credential = typeof entry.credential === 'string' && entry.credential.trim()
                    ? entry.credential.trim()
                    : typeof entry.password === 'string' && entry.password.trim()
                        ? entry.password.trim()
                        : '';
                if (credential) {
                    server.credential = credential;
                }
                if (typeof entry.credentialType === 'string' && entry.credentialType.trim()) {
                    server.credentialType = entry.credentialType.trim();
                }
                return server;
            })
            .filter(Boolean);
    };

    const buildPeerConnectionConfig = (descriptor) => {
        const config = {};
        const iceServers = normalizeIceServers(descriptor || {});
        if (iceServers.length) {
            config.iceServers = iceServers;
        }
        const policy = descriptor && typeof descriptor.ice_transport_policy === 'string'
            ? descriptor.ice_transport_policy.trim().toLowerCase()
            : '';
        if (['all', 'public', 'relay'].includes(policy)) {
            config.iceTransportPolicy = policy;
        }
        if (!config.iceServers || !config.iceServers.length) {
            config.iceServers = DEFAULT_ICE_SERVERS.map((server) => ({ ...server }));
        }
        return config;
    };

    const serializeCandidate = (candidate) => {
        if (!candidate) {
            return null;
        }
        const serialized = {
            candidate: candidate.candidate,
            sdp_mid: typeof candidate.sdpMid === 'string' ? candidate.sdpMid : null,
            sdp_mline_index: Number.isFinite(candidate.sdpMLineIndex) ? candidate.sdpMLineIndex : null,
        };
        const serverUrl = typeof candidate.serverUrl === 'string'
            ? candidate.serverUrl.trim()
            : typeof candidate.url === 'string'
                ? candidate.url.trim()
                : '';
        if (serverUrl) {
            serialized.server_url = serverUrl;
        }
        return serialized;
    };

    const candidateKey = (candidate) => `${candidate.sdp_mid || ''}|${candidate.sdp_mline_index ?? ''}|${candidate.candidate}|${candidate.server_url || ''}`;

    const waitForIceGathering = (pc) => new Promise((resolve) => {
        if (!pc) {
            resolve();
            return;
        }
        if (pc.iceGatheringState === 'complete') {
            resolve();
            return;
        }
        const timeout = window.setTimeout(() => {
            pc.removeEventListener('icegatheringstatechange', handleChange);
            resolve();
        }, 2500);
        const handleChange = () => {
            if (pc.iceGatheringState === 'complete') {
                window.clearTimeout(timeout);
                pc.removeEventListener('icegatheringstatechange', handleChange);
                resolve();
            }
        };
        pc.addEventListener('icegatheringstatechange', handleChange);
    });

    ready(() => {
        const container = document.querySelector('[data-stream-container]');
        if (!container) {
            return;
        }

        const available = document.body.dataset.streamAvailable === 'true';
        if (!available) {
            return;
        }

        const baseUrl = (container.getAttribute('data-stream-base') || '').trim();
        const signalingUrl = (container.getAttribute('data-stream-signaling') || '').trim();
        const applicationId = (container.getAttribute('data-stream-application') || '').trim();
        if (!baseUrl || !signalingUrl || !applicationId) {
            return;
        }

        const token = (container.getAttribute('data-stream-token') || '').trim() || 'viewer';
        const video = container.querySelector('[data-stream-video]');
        const fallback = container.querySelector('[data-stream-fallback]');
        const imageElement = container.querySelector('[data-stream-image]');
        const monitorSelect = container.querySelector('[data-stream-monitor]');
        const controls = container.querySelector('[data-stream-controls]');
        const statusElement = container.querySelector('[data-stream-status-message]');
        const hintElement = container.querySelector('[data-stream-hint]');
        const resolutionElement = container.querySelector('[data-stream-resolution]');
        const fpsElement = container.querySelector('[data-stream-fps]');
        const timestampElement = container.querySelector('[data-stream-timestamp]');
        const player = container.querySelector('[data-stream-player]');
        const overlay = container.querySelector('[data-stream-overlay]');
        const overlayTitle = overlay ? overlay.querySelector('[data-error-title]') : null;
        const overlayDescription = overlay ? overlay.querySelector('[data-error-description]') : null;
        const overlayAction = overlay ? overlay.querySelector('[data-error-action]') : null;

        const overlayMessages = {
            'agent-offline': {
                title: 'Agent jest offline',
                description: 'Agent nie udostępnia obecnie żadnych obrazu do podglądu.',
            },
            connection: {
                title: 'Brak połączenia',
                description: 'Nie udało się nawiązać połączenia ze strumieniem wideo.',
            },
            'no-monitors': {
                title: 'Brak dostępnych monitorów',
                description: 'Agent nie udostępnia obecnie żadnych monitorów do podglądu.',
            },
            other: {
                title: 'Błąd podglądu',
                description: 'Wystąpił nieoczekiwany problem z podglądem ekranu.',
            },
        };

        const defaultHint = hintElement
            ? hintElement.dataset.hintDefault
                || hintElement.textContent.trim()
                || 'Transmisja w jakości Full HD 60 FPS z automatyczną akceleracją GPU.'
            : '';
        const waitingHint = hintElement
            ? hintElement.dataset.hintWaiting || 'Oczekiwanie na strumień wideo…'
            : 'Oczekiwanie na strumień wideo…';
        const offlineStatusMessage = 'Agent jest offline. Podgląd zostanie wznowiony automatycznie po ponownym połączeniu urządzenia.';

        const state = {
            baseUrl,
            signalingUrl,
            applicationId,
            token,
            monitors: [],
            currentMonitor: null,
            connectingMonitor: null,
            metadataTimer: null,
            metadataInFlight: false,
            peerConnection: null,
            peerConnectionConfig: null,
            offerId: null,
            localCandidates: [],
            sentCandidateKeys: new Set(),
            icePollTimer: null,
            reconnectTimer: null,
            fallbackTimer: null,
            lastFrameIso: null,
            timestampTimer: null,
            isComputerOffline: (container.getAttribute('data-stream-status') || '').toLowerCase() !== 'online',
            isStreaming: false,
            hasLiveMonitor: false,
            errorType: null,
            errorDetails: '',
            imageStreamMonitor: null,
            imageStreamTimer: null,
            imageStreamLoader: null,
        };

        const isEmbedView = !!(container.closest('.screen-viewer--embed')
            || document.body.classList.contains('screen-viewer--embed'));

        const clearTimeoutSafe = (handle) => {
            if (handle) {
                window.clearTimeout(handle);
            }
        };

        const clearIntervalSafe = (handle) => {
            if (handle) {
                window.clearInterval(handle);
            }
        };

        const setStatus = (message, { tone = 'info' } = {}) => {
            if (!statusElement) {
                return;
            }
            statusElement.classList.remove('screen-viewer__status--warning', 'screen-viewer__status--error');
            if (!message) {
                statusElement.textContent = '';
                statusElement.classList.add('is-hidden');
                return;
            }
            if (tone === 'warning') {
                statusElement.classList.add('screen-viewer__status--warning');
            } else if (tone === 'error') {
                statusElement.classList.add('screen-viewer__status--error');
            }
            statusElement.textContent = message;
            statusElement.classList.remove('is-hidden');
        };

        const updateHint = () => {
            if (hintElement) {
                if (!state.isStreaming) {
                    hintElement.textContent = waitingHint;
                } else {
                    hintElement.textContent = defaultHint;
                }
            }
        };

        const setErrorState = (type = null, details = '') => {
            state.errorType = type;
            state.errorDetails = details;
            if (!overlay || !player) {
                return;
            }
            if (!type) {
                overlay.classList.add('is-hidden');
                player.classList.remove('screen-viewer__player--has-overlay');
                return;
            }

            const preset = overlayMessages[type] || overlayMessages.other;
            let descriptionText = preset.description;
            if (type === 'other' && details) {
                descriptionText = details;
            }

            if (overlayTitle) {
                overlayTitle.textContent = preset.title;
            }
            if (overlayDescription) {
                overlayDescription.textContent = descriptionText;
            }

            if (overlayAction) {
                const fullViewUrl = (container.getAttribute('data-stream-full-url') || '').trim();
                if (isEmbedView && fullViewUrl) {
                    overlayAction.href = fullViewUrl;
                    overlayAction.classList.remove('is-hidden');
                } else {
                    overlayAction.classList.add('is-hidden');
                }
            }

            overlay.classList.remove('is-hidden');
            player.classList.add('screen-viewer__player--has-overlay');
        };

        const stopVideoStream = () => {
            if (!video) {
                return;
            }
            if (video.srcObject instanceof MediaStream) {
                video.srcObject.getTracks().forEach((track) => {
                    try {
                        track.stop();
                    } catch (error) {
                        /* ignore */
                    }
                });
            }
            video.srcObject = null;
            video.removeAttribute('src');
            if (typeof video.load === 'function') {
                video.load();
            }
        };

        const stopFallbackUpdates = () => {
            clearIntervalSafe(state.fallbackTimer);
            state.fallbackTimer = null;
            if (fallback) {
                fallback.classList.add('is-hidden');
                fallback.removeAttribute('src');
                delete fallback.dataset.currentSrc;
            }
        };

        const stopImageStream = () => {
            clearTimeoutSafe(state.imageStreamTimer);
            state.imageStreamTimer = null;
            state.imageStreamMonitor = null;
            if (state.imageStreamLoader) {
                state.imageStreamLoader.onload = null;
                state.imageStreamLoader.onerror = null;
            }
            state.imageStreamLoader = null;
            if (!state.peerConnection) {
                state.isStreaming = false;
            }
            if (imageElement) {
                imageElement.classList.add('is-hidden');
                imageElement.removeAttribute('src');
            }
        };

        const monitorUsesImageTransport = (monitor) => {
            if (!monitor) {
                return false;
            }
            const descriptor = monitor.transport && typeof monitor.transport === 'object'
                ? monitor.transport
                : null;
            if (descriptor && descriptor.type) {
                const type = String(descriptor.type).toLowerCase();
                if (['http-image', 'image', 'jpeg', 'mjpeg'].includes(type)) {
                    return true;
                }
                if (type === 'webrtc' || type === 'rtc') {
                    return false;
                }
            }
            if (descriptor && descriptor.format) {
                const format = String(descriptor.format).toLowerCase();
                if (['jpeg', 'mjpeg', 'image'].includes(format)) {
                    return true;
                }
            }
            if (monitor.webrtc) {
                return false;
            }
            return !!monitor.frame_url;
        };

        const scheduleImageFrame = (monitor, delayMs) => {
            clearTimeoutSafe(state.imageStreamTimer);
            const delay = Math.max(IMAGE_FRAME_MIN_DELAY, delayMs);
            state.imageStreamTimer = window.setTimeout(() => fetchImageFrame(monitor), delay);
        };

        const fetchImageFrame = (monitor) => {
            if (!monitor || state.imageStreamMonitor !== monitor.id) {
                return;
            }
            const frameUrl = monitor.frame_url;
            if (!frameUrl) {
                setStatus('Oczekiwanie na obraz z monitora…', { tone: 'warning' });
                scheduleImageFrame(monitor, IMAGE_FAILURE_DELAY);
                return;
            }

            const loader = new Image();
            loader.decoding = 'async';
            loader.onload = () => {
                if (state.imageStreamMonitor !== monitor.id) {
                    return;
                }
                state.imageStreamLoader = null;
                if (imageElement) {
                    imageElement.src = loader.src;
                    imageElement.classList.remove('is-hidden');
                }
                state.isStreaming = true;
                const nowIso = new Date().toISOString();
                state.lastFrameIso = nowIso;
                updateLastFrameLabel(nowIso);
                updateHint();
                setStatus('');
                setErrorState(null);
                const targetFps = Number.isFinite(monitor.target_fps) ? Math.max(1, monitor.target_fps) : 30;
                const interval = Math.max(IMAGE_FRAME_MIN_DELAY, Math.round(1000 / targetFps));
                scheduleImageFrame(monitor, interval);
            };
            loader.onerror = () => {
                if (state.imageStreamMonitor !== monitor.id) {
                    return;
                }
                state.imageStreamLoader = null;
                setStatus('Utracono połączenie z obrazem – ponawianie…', { tone: 'warning' });
                setErrorState('connection');
                scheduleImageFrame(monitor, IMAGE_FAILURE_DELAY);
            };
            loader.src = withCacheBuster(frameUrl);
            state.imageStreamLoader = loader;
        };

        const startImageStream = (monitor) => {
            stopImageStream();
            if (!monitor) {
                return;
            }
            state.connectingMonitor = null;
            state.imageStreamMonitor = monitor.id;
            state.isStreaming = false;
            if (video) {
                stopVideoStream();
                video.classList.add('is-hidden');
            }
            if (imageElement) {
                imageElement.classList.remove('is-hidden');
            }
            setStatus('Inicjalizacja strumienia obrazu…');
            setErrorState(null);
            scheduleImageFrame(monitor, IMAGE_FRAME_MIN_DELAY);
        };

        const refreshFallbackImage = () => {
            if (!fallback || !state.currentMonitor) {
                stopFallbackUpdates();
                return;
            }
            const monitor = state.monitors.find((item) => item && item.id === state.currentMonitor);
            if (!monitor || !monitor.frame_url) {
                stopFallbackUpdates();
                return;
            }
            const nextSrc = withCacheBuster(monitor.frame_url);
            if (nextSrc && fallback.dataset.currentSrc !== nextSrc) {
                fallback.dataset.currentSrc = nextSrc;
                fallback.src = nextSrc;
            }
            fallback.classList.remove('is-hidden');
        };

        const startFallbackUpdates = () => {
            refreshFallbackImage();
            clearIntervalSafe(state.fallbackTimer);
            state.fallbackTimer = window.setInterval(refreshFallbackImage, FALLBACK_INTERVAL);
        };

        const updateFallbackDisplay = () => {
            if (state.imageStreamMonitor) {
                stopFallbackUpdates();
                return;
            }
            const monitor = state.monitors.find((item) => item && item.id === state.currentMonitor);
            if (!monitor || !monitor.frame_url || state.peerConnection) {
                stopFallbackUpdates();
                return;
            }
            startFallbackUpdates();
        };

        const destroyPeerConnection = () => {
            clearIntervalSafe(state.icePollTimer);
            state.icePollTimer = null;
            clearTimeoutSafe(state.reconnectTimer);
            state.reconnectTimer = null;
            state.offerId = null;
            state.localCandidates = [];
            state.sentCandidateKeys.clear();
            stopImageStream();
            if (state.peerConnection) {
                try {
                    state.peerConnection.onicecandidate = null;
                    state.peerConnection.ontrack = null;
                    state.peerConnection.close();
                } catch (error) {
                    /* ignore */
                }
            }
            state.peerConnection = null;
            state.peerConnectionConfig = null;
            stopVideoStream();
            if (video) {
                video.classList.add('is-hidden');
            }
            state.isStreaming = false;
            updateHint();
        };

        const scheduleReconnect = () => {
            clearTimeoutSafe(state.reconnectTimer);
            if (!state.currentMonitor) {
                return;
            }
            state.reconnectTimer = window.setTimeout(() => {
                state.reconnectTimer = null;
                if (document.hidden) {
                    return;
                }
                const monitor = state.monitors.find((item) => item && item.id === state.currentMonitor);
                if (monitor && monitor.is_live) {
                    connectToMonitor(state.currentMonitor, { force: true });
                }
            }, RECONNECT_DELAY);
        };

        const updateMonitorOptions = () => {
            if (!monitorSelect || !controls) {
                return;
            }
            while (monitorSelect.firstChild) {
                monitorSelect.removeChild(monitorSelect.firstChild);
            }
            if (!state.monitors.length) {
                controls.classList.add('is-hidden');
                return;
            }
            controls.classList.remove('is-hidden');
            const fragment = document.createDocumentFragment();
            state.monitors.forEach((monitor, index) => {
                if (!monitor || !monitor.id) {
                    return;
                }
                const option = document.createElement('option');
                option.value = monitor.id;
                option.textContent = monitor.label || `Monitor ${index + 1}`;
                if (monitor.id === state.currentMonitor) {
                    option.selected = true;
                }
                fragment.appendChild(option);
            });
            monitorSelect.appendChild(fragment);
            monitorSelect.disabled = state.monitors.length <= 1;
        };

        const updateLastFrameLabel = (isoString) => {
            state.lastFrameIso = isoString || null;
            if (!timestampElement) {
                return;
            }
            if (!isoString) {
                timestampElement.textContent = 'Ostatnia klatka: —';
                return;
            }
            const formatted = formatDateTime(isoString) || '—';
            const relative = diffForHumans(isoString);
            timestampElement.textContent = relative
                ? `Ostatnia klatka: ${formatted} (${relative} temu)`
                : `Ostatnia klatka: ${formatted}`;
        };

        const startTimestampTicker = () => {
            clearIntervalSafe(state.timestampTimer);
            state.timestampTimer = window.setInterval(() => {
                if (state.lastFrameIso) {
                    updateLastFrameLabel(state.lastFrameIso);
                }
            }, 10000);
        };

        const updateMonitorMeta = (monitor) => {
            if (!monitor) {
                if (resolutionElement) {
                    resolutionElement.textContent = 'Rozdzielczość: —';
                }
                if (fpsElement) {
                    fpsElement.textContent = 'FPS: —';
                }
                updateLastFrameLabel(null);
                return;
            }
            if (resolutionElement) {
                if (monitor.width && monitor.height) {
                    resolutionElement.textContent = `Rozdzielczość: ${monitor.width} × ${monitor.height}`;
                } else {
                    resolutionElement.textContent = 'Rozdzielczość: —';
                }
            }
            if (fpsElement) {
                const targetFps = Number.isFinite(monitor.target_fps) ? monitor.target_fps : null;
                const refresh = Number.isFinite(monitor.refresh_hz) ? monitor.refresh_hz : null;
                const value = targetFps || refresh;
                let fpsLabel = value ? `FPS: ${Math.round(value)}` : 'FPS: —';
                const descriptor = monitor.transport && typeof monitor.transport === 'object'
                    ? monitor.transport
                    : null;
                if (descriptor && descriptor.format) {
                    fpsLabel += ` • ${String(descriptor.format).toUpperCase()}`;
                }
                fpsElement.textContent = fpsLabel;
            }
            updateLastFrameLabel(monitor.last_frame_at || null);
        };

        const submitAnswer = async (monitorId, offerId, description, candidates) => {
            if (!description || !description.type || !description.sdp) {
                throw new Error('Nieprawidłowa odpowiedź SDP.');
            }
            const payload = {
                action: 'submit_answer',
                application_id: state.applicationId,
                token: state.token,
                monitor: monitorId,
                offer_id: offerId,
                answer: {
                    type: description.type,
                    sdp: description.sdp,
                },
                candidates: Array.isArray(candidates) ? candidates : [],
            };
            const response = await fetch(state.signalingUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                },
                body: JSON.stringify(payload),
            });
            if (response.status === 409) {
                throw new Error('Transmisja została odświeżona. Ponawianie połączenia…');
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const result = await response.json().catch(() => null);
            if (result && result.success === false) {
                throw new Error(result.message || 'Nie można przesłać odpowiedzi.');
            }
        };

        const submitIceCandidates = async (monitorId, offerId, candidates) => {
            if (!Array.isArray(candidates) || !candidates.length) {
                return;
            }
            const payload = {
                action: 'submit_ice',
                application_id: state.applicationId,
                token: state.token,
                monitor: monitorId,
                offer_id: offerId,
                origin: 'viewer',
                candidates,
            };
            try {
                const response = await fetch(state.signalingUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                    },
                    body: JSON.stringify(payload),
                });
                if (response.status === 409) {
                    throw new Error('Transmisja została odświeżona.');
                }
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
            } catch (error) {
                console.warn('Nie można przesłać kandydatów ICE:', error);
            }
        };

        const pollRemoteIce = async (monitorId, offerId) => {
            const url = buildUrl(state.signalingUrl, {
                action: 'poll_ice',
                application_id: state.applicationId,
                token: state.token,
                monitor: monitorId,
                offer_id: offerId,
                target: 'agent',
                _: Date.now().toString(),
            });
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (response.status === 409) {
                throw new Error('Transmisja została odświeżona.');
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const payload = await response.json().catch(() => null);
            if (!payload || payload.success === false) {
                return [];
            }
            return Array.isArray(payload.candidates) ? payload.candidates : [];
        };

        const startIcePolling = (monitorId, offerId) => {
            clearIntervalSafe(state.icePollTimer);
            state.icePollTimer = window.setInterval(async () => {
                if (!state.peerConnection) {
                    return;
                }
                try {
                    const candidates = await pollRemoteIce(monitorId, offerId);
                    candidates.forEach((candidate) => {
                        try {
                            state.peerConnection.addIceCandidate(new RTCIceCandidate({
                                candidate: candidate.candidate,
                                sdpMid: candidate.sdp_mid ?? null,
                                sdpMLineIndex: typeof candidate.sdp_mline_index === 'number' ? candidate.sdp_mline_index : undefined,
                            }));
                        } catch (error) {
                            console.warn('Nie można dodać zdalnego kandydata ICE:', error);
                        }
                    });
                } catch (error) {
                    console.warn('Nie można pobrać kandydatów ICE:', error);
                }
            }, ICE_POLL_INTERVAL);
        };

        const fetchOffer = async (monitorId) => {
            const url = buildUrl(state.signalingUrl, {
                action: 'consume_offer',
                application_id: state.applicationId,
                token: state.token,
                monitor: monitorId,
                _: Date.now().toString(),
            });
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (response.status === 404) {
                throw new Error('Brak aktywnej transmisji dla wybranego monitora.');
            }
            if (response.status === 410) {
                throw new Error('Transmisja wygasła. Oczekiwanie na nową ofertę…');
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const payload = await response.json().catch(() => null);
            if (!payload || payload.success === false || !payload.offer_id || !payload.offer) {
                throw new Error(payload?.message || 'Transmisja jest chwilowo niedostępna.');
            }
            return payload;
        };

        const applyStream = (stream) => {
            if (!video || !stream) {
                return;
            }
            try {
                video.srcObject = stream;
                video.play().catch(() => {
                    /* Autoplay restrictions will resume playback on interaction. */
                });
            } catch (error) {
                console.warn('Nie można odtworzyć strumienia wideo:', error);
            }
            if (imageElement) {
                imageElement.classList.add('is-hidden');
                imageElement.removeAttribute('src');
            }
            stopImageStream();
            video.classList.remove('is-hidden');
            state.isStreaming = true;
            setStatus('');
            updateHint();
            stopFallbackUpdates();
            setErrorState(null);
        };

        const connectToMonitor = async (monitorId, { force = false } = {}) => {
            if (!monitorId) {
                destroyPeerConnection();
                stopFallbackUpdates();
                if (state.isComputerOffline) {
                    setStatus(offlineStatusMessage, { tone: 'warning' });
                    setErrorState('agent-offline');
                } else {
                    setStatus('Brak dostępnych monitorów.', { tone: 'warning' });
                    setErrorState('no-monitors');
                }
                return;
            }
            if (!force && (state.connectingMonitor === monitorId
                || (state.peerConnection && state.currentMonitor === monitorId)
                || (state.imageStreamMonitor === monitorId && state.isStreaming))) {
                return;
            }
            const monitor = state.monitors.find((item) => item && item.id === monitorId);
            if (!monitor) {
                destroyPeerConnection();
                stopFallbackUpdates();
                setStatus('Wybrany monitor nie jest dostępny.', { tone: 'warning' });
                setErrorState('no-monitors');
                return;
            }
            if (monitorUsesImageTransport(monitor)) {
                destroyPeerConnection();
                stopFallbackUpdates();
                startImageStream(monitor);
                return;
            }
            if (typeof window.RTCPeerConnection !== 'function') {
                destroyPeerConnection();
                setStatus('Twoja przeglądarka nie obsługuje WebRTC. Wyświetlam ostatnią zapisaną klatkę.', { tone: 'warning' });
                updateFallbackDisplay();
                setErrorState('other', 'Twoja przeglądarka nie obsługuje WebRTC.');
                return;
            }

            destroyPeerConnection();
            stopFallbackUpdates();
            state.connectingMonitor = monitorId;
            setStatus('Łączenie z monitorem…');
            if (state.errorType === 'agent-offline' || state.errorType === 'no-monitors') {
                setErrorState(null);
            }

            try {
                const payload = await fetchOffer(monitorId);
                state.offerId = payload.offer_id;
                const descriptor = Object.assign({}, payload.descriptor || {}, monitor || {});
                state.peerConnectionConfig = buildPeerConnectionConfig(descriptor);
                const peerConnection = new RTCPeerConnection(state.peerConnectionConfig);
                state.peerConnection = peerConnection;
                state.sentCandidateKeys.clear();
                state.localCandidates = [];

                peerConnection.addEventListener('icecandidate', (event) => {
                    if (!event.candidate) {
                        return;
                    }
                    const serialized = serializeCandidate(event.candidate);
                    if (!serialized) {
                        return;
                    }
                    const key = candidateKey(serialized);
                    if (state.sentCandidateKeys.has(key)) {
                        return;
                    }
                    state.localCandidates.push(serialized);
                    state.sentCandidateKeys.add(key);
                    if (state.offerId) {
                        submitIceCandidates(monitorId, state.offerId, [serialized]);
                    }
                });

                peerConnection.addEventListener('connectionstatechange', () => {
                    const { connectionState } = peerConnection;
                    if (connectionState === 'connected') {
                        setStatus('');
                        setErrorState(null);
                    } else if (connectionState === 'connecting') {
                        setStatus('Trwa łączenie z monitorem…');
                        if (state.errorType === 'agent-offline' || state.errorType === 'no-monitors') {
                            setErrorState(null);
                        }
                    } else if (['disconnected', 'failed'].includes(connectionState)) {
                        setStatus('Połączenie utracone – ponawianie…', { tone: 'warning' });
                        setErrorState('connection');
                        scheduleReconnect();
                    }
                });

                peerConnection.addEventListener('track', (event) => {
                    const [firstStream] = event.streams || [];
                    const stream = firstStream || (event.track ? new MediaStream([event.track]) : null);
                    if (stream) {
                        applyStream(stream);
                    }
                });

                const remoteDescription = new RTCSessionDescription(payload.offer);
                await peerConnection.setRemoteDescription(remoteDescription);

                if (Array.isArray(payload.candidates)) {
                    payload.candidates.forEach((candidate) => {
                        try {
                            peerConnection.addIceCandidate(new RTCIceCandidate({
                                candidate: candidate.candidate,
                                sdpMid: candidate.sdp_mid ?? null,
                                sdpMLineIndex: typeof candidate.sdp_mline_index === 'number' ? candidate.sdp_mline_index : undefined,
                            }));
                        } catch (error) {
                            console.warn('Nie można dodać początkowego kandydata ICE:', error);
                        }
                    });
                }

                const answer = await peerConnection.createAnswer();
                await peerConnection.setLocalDescription(answer);
                await waitForIceGathering(peerConnection);

                const initialCandidates = state.localCandidates.slice();
                state.localCandidates = [];

                await submitAnswer(monitorId, state.offerId, peerConnection.localDescription, initialCandidates);
                startIcePolling(monitorId, state.offerId);
                updateHint();
            } catch (error) {
                console.warn('Nie można nawiązać połączenia WebRTC:', error);
                destroyPeerConnection();
                setStatus(error.message || 'Transmisja jest chwilowo niedostępna.', { tone: 'warning' });
                setErrorState('connection', error.message || 'Transmisja jest chwilowo niedostępna.');
                updateFallbackDisplay();
                scheduleReconnect();
            } finally {
                state.connectingMonitor = null;
            }
        };

        const scheduleMetadata = (delay = METADATA_INTERVAL) => {
            clearTimeoutSafe(state.metadataTimer);
            state.metadataTimer = window.setTimeout(fetchMetadata, delay);
        };

        const fetchMetadata = async () => {
            if (state.metadataInFlight) {
                return;
            }
            state.metadataInFlight = true;
            try {
                const url = buildUrl(state.baseUrl, {
                    application_id: state.applicationId,
                    _: Date.now().toString(),
                });
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const payload = await response.json().catch(() => null);
                if (!payload || payload.success === false) {
                    throw new Error(payload?.message || 'Nie można pobrać danych strumienia.');
                }
                const activeMonitorIds = Array.isArray(payload.active_monitors)
                    ? payload.active_monitors
                        .map((value) => (value != null ? String(value) : ''))
                        .filter((value) => value !== '')
                    : [];
                const activeMonitorSet = new Set(activeMonitorIds);
                const list = Array.isArray(payload.monitors) ? payload.monitors : [];
                state.monitors = list
                    .map((entry, index) => {
                        if (!entry || typeof entry !== 'object') {
                            return null;
                        }
                        const id = entry.id ? String(entry.id) : entry.source_id ? String(entry.source_id) : String(index + 1);
                        const streaming = entry.streaming === true || activeMonitorSet.has(id);
                        return {
                            id,
                            label: entry.label || entry.source_id || `Monitor ${index + 1}`,
                            width: Number.isFinite(entry.width) ? Number(entry.width) : null,
                            height: Number.isFinite(entry.height) ? Number(entry.height) : null,
                            refresh_hz: Number.isFinite(entry.refresh_hz) ? Number(entry.refresh_hz) : null,
                            target_fps: Number.isFinite(entry.target_fps) ? Number(entry.target_fps) : null,
                            frame_url: typeof entry.frame_url === 'string' ? entry.frame_url : null,
                            last_frame_at: entry.last_frame_at || null,
                            is_live: !!entry.is_live || streaming,
                            streaming,
                            transport: entry.transport && typeof entry.transport === 'object' ? entry.transport : null,
                            webrtc: entry.webrtc && typeof entry.webrtc === 'object' ? entry.webrtc : null,
                            ice_servers: entry.ice_servers || null,
                            ice_transport_policy: entry.ice_transport_policy || null,
                        };
                    })
                    .filter(Boolean);

                const streamingActive = payload.streaming === true;
                const hasLiveMonitor = state.monitors.some((monitor) => monitor.is_live || monitor.streaming);
                const isOnline = hasLiveMonitor || streamingActive;
                state.hasLiveMonitor = isOnline;
                state.isComputerOffline = !isOnline;
                container.setAttribute('data-stream-status', isOnline ? 'online' : 'offline');
                updateHint();
                updateMonitorOptions();

                if (!state.monitors.length) {
                    if (state.isComputerOffline) {
                        setStatus(offlineStatusMessage, { tone: 'warning' });
                        setErrorState('agent-offline');
                    } else {
                        setStatus('Brak dostępnych monitorów.', { tone: 'warning' });
                        setErrorState('no-monitors');
                    }
                } else if (!isOnline) {
                    if (state.errorType !== 'connection' && state.errorType !== 'other') {
                        setStatus(offlineStatusMessage, { tone: 'warning' });
                        setErrorState('agent-offline');
                    }
                } else if (state.errorType === 'agent-offline' || state.errorType === 'no-monitors') {
                    setErrorState(null);
                }

                const defaultMonitorId = (payload.default_monitor && state.monitors.some((monitor) => monitor.id === payload.default_monitor))
                    ? payload.default_monitor
                    : null;

                let nextMonitor = state.currentMonitor && state.monitors.some((monitor) => monitor.id === state.currentMonitor)
                    ? state.currentMonitor
                    : defaultMonitorId || (state.monitors[0] ? state.monitors[0].id : null);

                if (!nextMonitor && state.monitors.length) {
                    nextMonitor = state.monitors[0].id;
                }

                if (nextMonitor) {
                    state.currentMonitor = nextMonitor;
                    if (monitorSelect) {
                        monitorSelect.value = nextMonitor;
                    }
                    const monitor = state.monitors.find((item) => item && item.id === nextMonitor) || null;
                    updateMonitorMeta(monitor);
                    startTimestampTicker();
                    if (monitor && monitor.is_live) {
                        connectToMonitor(nextMonitor);
                    } else {
                        destroyPeerConnection();
                        updateFallbackDisplay();
                        setStatus(offlineStatusMessage, { tone: 'warning' });
                        if (state.errorType !== 'connection' && state.errorType !== 'other') {
                            setErrorState('agent-offline');
                        }
                    }
                } else {
                    destroyPeerConnection();
                    updateMonitorMeta(null);
                    stopFallbackUpdates();
                    if (state.isComputerOffline) {
                        setStatus(offlineStatusMessage, { tone: 'warning' });
                        setErrorState('agent-offline');
                    } else {
                        setStatus('Brak dostępnych monitorów.', { tone: 'warning' });
                        setErrorState('no-monitors');
                    }
                }
            } catch (error) {
                console.warn('Nie można pobrać metadanych strumienia:', error);
                setStatus('Nie udało się pobrać metadanych podglądu.', { tone: 'warning' });
                setErrorState('connection', 'Nie udało się pobrać metadanych podglądu.');
                scheduleMetadata(METADATA_INTERVAL * 2);
                state.metadataInFlight = false;
                return;
            }

            state.metadataInFlight = false;
            scheduleMetadata();
        };

        if (monitorSelect) {
            monitorSelect.addEventListener('change', (event) => {
                const monitorId = event.target.value;
                if (!monitorId) {
                    return;
                }
                state.currentMonitor = monitorId;
                const monitor = state.monitors.find((item) => item && item.id === monitorId) || null;
                updateMonitorMeta(monitor);
                if (monitor && monitor.is_live) {
                    connectToMonitor(monitorId, { force: true });
                } else {
                    destroyPeerConnection();
                    updateFallbackDisplay();
                    if (state.errorType !== 'connection' && state.errorType !== 'other') {
                        setErrorState('agent-offline');
                    }
                }
            });
        }

        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && state.currentMonitor) {
                scheduleMetadata(0);
            }
        });

        updateHint();
        fetchMetadata();
    });
})();

(() => {
    const script = document.currentScript;
    const initialCsrf = script?.dataset?.csrf || '';
    const body = document.body;
    const rawBase = script?.dataset?.baseUrl || body?.dataset?.baseUrl || '';
    const page = body?.dataset?.page || '';
    let profileToken = script?.dataset?.profileToken || body?.dataset?.profileToken || '';

    const basePath = (() => {
        if (!rawBase || rawBase === '/') {
            return '';
        }
        return rawBase.replace(/\/+$/, '');
    })();

    let csrfToken = initialCsrf;

    const updateProfileToken = (value) => {
        if (typeof value === 'string' && value) {
            profileToken = value;
        } else if (value === null || value === '' || typeof value === 'undefined') {
            profileToken = '';
        }

        if (body) {
            if (profileToken) {
                body.dataset.profileToken = profileToken;
            } else {
                delete body.dataset.profileToken;
            }
        }
    };

    updateProfileToken(profileToken);

    const registerBackControls = () => {
        const nodes = document.querySelectorAll('[data-account-back]');
        if (!nodes.length) {
            return;
        }

        nodes.forEach((node) => {
            node.addEventListener('click', (event) => {
                if (event.defaultPrevented) {
                    return;
                }
                event.preventDefault();

                if (window.history.length > 1) {
                    window.history.back();
                    return;
                }

                const fallback = node.dataset.backFallback || node.getAttribute('href') || '';
                if (fallback) {
                    window.location.href = toAbsoluteUrl(fallback);
                }
            });
        });
    };

    const toAbsoluteUrl = (path = '') => {
        if (!path) {
            return basePath || '/';
        }
        if (/^[a-z]+:/i.test(path) || path.startsWith('//')) {
            return path;
        }
        const normalized = path.replace(/^\/+/, '');
        if (!normalized) {
            return basePath || '/';
        }
        if (!basePath) {
            return `/${normalized}`;
        }
        return `${basePath}/${normalized}`;
    };

    const buildNicknamePath = (tokenValue = profileToken) => {
        if (typeof tokenValue === 'string' && tokenValue) {
            return `Account/nickname.php?token=${encodeURIComponent(tokenValue)}`;
        }
        return 'Account/nickname.php';
    };

    const bufferDecode = (value) => {
        if (!value) {
            return new ArrayBuffer(0);
        }
        const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
        const padded = normalized.padEnd(Math.ceil(normalized.length / 4) * 4, '=');
        const binary = atob(padded);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    };

    const bufferDecodeView = (value) => new Uint8Array(bufferDecode(value));

    const bufferEncode = (buffer) => {
        const bytes = new Uint8Array(buffer);
        let binary = '';
        for (let i = 0; i < bytes.byteLength; i += 1) {
            binary += String.fromCharCode(bytes[i]);
        }
        return btoa(binary);
    };

    const prepareCreateOptions = (options) => {
        if (!options) {
            throw new Error('Brak opcji rejestracji.');
        }
        const result = { ...options };
        const publicKey = { ...result.publicKey };
        publicKey.challenge = bufferDecodeView(publicKey.challenge);
        publicKey.user = { ...publicKey.user, id: bufferDecodeView(publicKey.user.id) };
        if (Array.isArray(publicKey.excludeCredentials)) {
            publicKey.excludeCredentials = publicKey.excludeCredentials.map((item) => ({
                ...item,
                id: bufferDecodeView(item.id),
            }));
        }
        result.publicKey = publicKey;
        return result;
    };

    const prepareRequestOptions = (options) => {
        if (!options) {
            throw new Error('Brak opcji logowania.');
        }
        const result = { ...options };
        const publicKey = { ...result.publicKey };
        publicKey.challenge = bufferDecodeView(publicKey.challenge);
        if (Array.isArray(publicKey.allowCredentials)) {
            publicKey.allowCredentials = publicKey.allowCredentials.map((item) => ({
                ...item,
                id: bufferDecodeView(item.id),
            }));
        }
        result.publicKey = publicKey;
        return result;
    };

    const extractTransports = (source) => {
        if (!source) {
            return null;
        }

        const transports = new Set();
        const pushAll = (list) => {
            if (!Array.isArray(list)) {
                return;
            }
            list.forEach((item) => {
                if (typeof item === 'string' && item.trim()) {
                    transports.add(item.trim());
                }
            });
        };

        try {
            if (typeof source.getTransports === 'function') {
                const list = source.getTransports();
                pushAll(Array.isArray(list) ? list : []);
            }
        } catch (error) {
            console.warn('Nie udało się pobrać transportów WebAuthn:', error);
        }

        const response = source.response || null;
        if (response) {
            try {
                if (typeof response.getTransports === 'function') {
                    const list = response.getTransports();
                    pushAll(Array.isArray(list) ? list : []);
                }
            } catch (error) {
                console.warn('Nie udało się pobrać transportów z odpowiedzi WebAuthn:', error);
            }

            if (Array.isArray(response.transports)) {
                pushAll(response.transports);
            }
        }

        if (Array.isArray(source.transports)) {
            pushAll(source.transports);
        }

        return transports.size > 0 ? Array.from(transports) : null;
    };

    const registrationPayload = (credential) => ({
        credential: {
            id: credential.id,
            rawId: bufferEncode(credential.rawId),
            type: credential.type,
            clientDataJSON: bufferEncode(credential.response.clientDataJSON),
            attestationObject: bufferEncode(credential.response.attestationObject),
            transports: extractTransports(credential),
        },
        csrf: csrfToken,
    });

    const authenticationPayload = (assertion) => ({
        credential: {
            id: bufferEncode(assertion.rawId),
            rawId: bufferEncode(assertion.rawId),
            type: assertion.type,
            clientDataJSON: bufferEncode(assertion.response.clientDataJSON),
            authenticatorData: bufferEncode(assertion.response.authenticatorData),
            signature: bufferEncode(assertion.response.signature),
            userHandle: assertion.response.userHandle ? bufferEncode(assertion.response.userHandle) : null,
            transports: extractTransports(assertion),
        },
        csrf: csrfToken,
    });

    const fetchJson = async (url, options = {}) => {
        const { skipRedirectOn401 = false, ...fetchOptions } = options;
        const response = await fetch(toAbsoluteUrl(url), {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                ...(fetchOptions.headers || {}),
            },
            ...fetchOptions,
        });

        let payload = null;
        try {
            payload = await response.json();
        } catch (error) {
            if (response.status >= 200 && response.status < 300) {
                throw error;
            }
        }

        if (payload && Object.prototype.hasOwnProperty.call(payload, 'profileToken')) {
            updateProfileToken(payload.profileToken);
        }

        if (response.status === 401 && !skipRedirectOn401) {
            window.location.href = toAbsoluteUrl('Account/login.php');
            return null;
        }

        if (!response.ok || payload?.success === false) {
            const error = new Error(payload?.message || 'Żądanie zakończyło się niepowodzeniem.');
            error.payload = payload;
            throw error;
        }

        return payload;
    };

    const updateCsrf = (value) => {
        if (typeof value === 'string' && value) {
            csrfToken = value;
        }
    };

    const host = window.location?.host || '';
    const isLocalhost = /^localhost(?::\d+)?$/i.test(host);
    const isSecure = window.isSecureContext || isLocalhost;

    const handleRegisterPage = () => {
        const statusNode = document.querySelector('[data-register-status]');
        const errorNode = document.querySelector('[data-register-error]');
        const retryButton = document.querySelector('[data-register-retry]');
        const spinner = statusNode?.querySelector('.account-progress__spinner');

        const setStatus = (title, description) => {
            if (!statusNode) {
                return;
            }
            const titleNode = statusNode.querySelector('strong');
            const descriptionNode = statusNode.querySelector('p');
            if (titleNode) {
                titleNode.textContent = title;
            }
            if (descriptionNode) {
                descriptionNode.textContent = description;
            }
        };

        const setError = (message) => {
            if (!errorNode) {
                return;
            }
            if (message) {
                errorNode.textContent = message;
                errorNode.classList.remove('is-hidden');
            } else {
                errorNode.textContent = '';
                errorNode.classList.add('is-hidden');
            }
        };

        const startSpinner = () => {
            spinner?.classList.remove('is-hidden');
        };

        const stopSpinner = () => {
            spinner?.classList.add('is-hidden');
        };

        const disableRetry = (value) => {
            if (retryButton) {
                retryButton.disabled = value;
            }
        };

        if (!window.PublicKeyCredential) {
            stopSpinner();
            setStatus('Twoje urządzenie nie obsługuje Windows Hello', 'Upewnij się, że korzystasz z aktualnego systemu Windows lub urządzenia z obsługą WebAuthn.');
            disableRetry(true);
            return;
        }

        if (!isSecure) {
            stopSpinner();
            setStatus('Brak bezpiecznego połączenia', 'Windows Hello wymaga połączenia HTTPS lub korzystania z localhost. Otwórz stronę w bezpieczny sposób.');
            disableRetry(true);
            return;
        }

        const handleRegistration = async () => {
            try {
                disableRetry(true);
                startSpinner();
                setError('');
                setStatus('Trwa autoryzacja Windows Hello…', 'Potwierdź operację w wyświetlonym oknie systemowym.');

                const start = await fetchJson('API/auth/start_registration.php', { method: 'POST', skipRedirectOn401: true });
                if (!start) {
                    return;
                }
                updateCsrf(start.csrf || '');
                const options = prepareCreateOptions(start.options);
                const credential = await navigator.credentials.create({ publicKey: options.publicKey });
                if (!credential) {
                    throw new Error('Rejestracja została przerwana.');
                }

                const finish = await fetchJson('API/auth/finish_registration.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(registrationPayload(credential)),
                    skipRedirectOn401: true,
                });
                if (!finish) {
                    return;
                }
                updateCsrf(finish.csrf || '');
                setStatus('Autoryzacja zakończona', 'Przenosimy Cię do konfiguracji profilu.');
                const target = buildNicknamePath(finish.profileToken ?? profileToken);
                window.location.href = toAbsoluteUrl(target);
            } catch (error) {
                console.error(error);
                stopSpinner();
                disableRetry(false);
                const message = error?.message || 'Nie udało się ukończyć rejestracji.';
                if (error?.payload?.csrf) {
                    updateCsrf(error.payload.csrf);
                }
                if (error?.name === 'NotAllowedError' || error?.name === 'AbortError') {
                    setError('Rejestracja została anulowana. Spróbuj ponownie.');
                    return;
                }
                setError(message);
            }
        };

        retryButton?.addEventListener('click', (event) => {
            event.preventDefault();
            handleRegistration();
        });

        handleRegistration();
    };

    const performWebauthnSignin = async () => {
        const start = await fetchJson('API/auth/start_authentication.php', { method: 'POST', skipRedirectOn401: true });
        if (!start) {
            return null;
        }

        updateCsrf(start.csrf || '');
        const options = prepareRequestOptions(start.options);
        const assertion = await navigator.credentials.get({ publicKey: options.publicKey });
        if (!assertion) {
            throw new Error('Logowanie zostało przerwane.');
        }

        const finish = await fetchJson('API/auth/finish_authentication.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(authenticationPayload(assertion)),
            skipRedirectOn401: true,
        });

        if (!finish) {
            return null;
        }

        updateCsrf(finish.csrf || '');

        return finish;
    };

    const completeSignin = (payload, notify) => {
        if (!payload) {
            return;
        }

        if (payload.pendingProfile) {
            notify?.('Wymagana konfiguracja profilu. Za chwilę nastąpi przekierowanie…');
            const target = buildNicknamePath(payload.profileToken ?? profileToken);
            window.location.href = toAbsoluteUrl(target);
            return;
        }

        updateProfileToken(payload.profileToken ?? '');
        window.location.href = toAbsoluteUrl('index.php');
    };

    const handleSigninPage = () => {
        const button = document.querySelector('[data-action="signin-webauthn"]');
        const messageNode = document.querySelector('[data-signin-message]');
        const originalHref = button?.getAttribute('href') || '';
        const codeInput = document.querySelector('[data-access-code-input]');
        const copyButton = document.querySelector('[data-action="copy-code"]');
        const downloadButton = document.querySelector('[data-action="download-code"]');
        const feedbackNode = document.querySelector('[data-code-feedback]');

        const showMessage = (message, type = 'info') => {
            if (!messageNode) {
                if (message) {
                    alert(message);
                }
                return;
            }
            messageNode.textContent = message;
            messageNode.classList.remove('account-alert--info', 'account-alert--error');
            messageNode.classList.add(type === 'error' ? 'account-alert--error' : 'account-alert--info');
            messageNode.classList.toggle('is-hidden', !message);
        };

        const disableSigninControl = () => {
            if (!button) {
                return;
            }
            if (button.tagName === 'A') {
                if (!button.dataset.href && originalHref) {
                    button.dataset.href = originalHref;
                }
                button.setAttribute('href', '#');
                button.setAttribute('aria-disabled', 'true');
                button.classList.add('is-disabled');
            } else {
                button.setAttribute('disabled', 'disabled');
            }
        };

        const isSigninControlDisabled = () => {
            if (!button) {
                return true;
            }
            if (button.tagName === 'A') {
                return button.getAttribute('aria-disabled') === 'true';
            }
            return button.hasAttribute('disabled');
        };

        let feedbackTimer = null;
        const showFeedback = (message, state = 'info') => {
            if (feedbackNode) {
                if (feedbackTimer) {
                    window.clearTimeout(feedbackTimer);
                    feedbackTimer = null;
                }
                feedbackNode.textContent = message || '';
                if (state === 'success' || state === 'error') {
                    feedbackNode.dataset.state = state;
                } else {
                    delete feedbackNode.dataset.state;
                }
                if (message) {
                    feedbackTimer = window.setTimeout(() => {
                        feedbackNode.textContent = '';
                        delete feedbackNode.dataset.state;
                        feedbackTimer = null;
                    }, 4000);
                }
            } else if (message) {
                console.info(message);
            }
        };

        const getCodeValues = () => {
            const raw = codeInput?.value ?? '';
            return { raw, normalized: raw.trim() };
        };

        const handleCopyCode = async () => {
            const { raw, normalized } = getCodeValues();
            if (!normalized) {
                showFeedback('Wpisz kod, aby skorzystać z przycisków.', 'error');
                return;
            }
            try {
                if (navigator.clipboard?.writeText) {
                    await navigator.clipboard.writeText(raw);
                } else if (codeInput) {
                    const { selectionStart, selectionEnd } = codeInput;
                    codeInput.focus();
                    codeInput.select();
                    const successful = document.execCommand('copy');
                    if (!successful) {
                        throw new Error('Kopiowanie nie jest dostępne.');
                    }
                    window.requestAnimationFrame(() => {
                        const start = typeof selectionStart === 'number' ? selectionStart : raw.length;
                        const end = typeof selectionEnd === 'number' ? selectionEnd : raw.length;
                        codeInput.setSelectionRange(start, end);
                    });
                } else {
                    throw new Error('Brak pola kodu.');
                }
                showFeedback('Kod skopiowany do schowka.', 'success');
            } catch (error) {
                console.error('Nie udało się skopiować kodu:', error);
                showFeedback('Nie udało się skopiować kodu.', 'error');
            }
        };

        const handleDownloadCode = () => {
            const { raw, normalized } = getCodeValues();
            if (!normalized) {
                showFeedback('Wpisz kod, aby pobrać plik.', 'error');
                return;
            }
            try {
                const blob = new Blob([`${raw}\n`], { type: 'text/plain;charset=utf-8' });
                const url = URL.createObjectURL(blob);
                const anchor = document.createElement('a');
                anchor.href = url;
                anchor.download = 'remoteaccessor-kod.txt';
                document.body.appendChild(anchor);
                anchor.click();
                document.body.removeChild(anchor);
                window.setTimeout(() => {
                    URL.revokeObjectURL(url);
                }, 0);
                showFeedback('Plik z kodem został pobrany.', 'success');
            } catch (error) {
                console.error('Nie udało się pobrać kodu:', error);
                showFeedback('Nie udało się pobrać kodu.', 'error');
            }
        };

        copyButton?.addEventListener('click', (event) => {
            event.preventDefault();
            handleCopyCode();
        });

        downloadButton?.addEventListener('click', (event) => {
            event.preventDefault();
            handleDownloadCode();
        });

        codeInput?.addEventListener('input', () => {
            if (!feedbackNode) {
                return;
            }
            if (!codeInput.value.trim()) {
                feedbackNode.textContent = '';
                delete feedbackNode.dataset.state;
            }
        });

        if (!window.PublicKeyCredential) {
            disableSigninControl();
            showMessage('Twoje urządzenie nie obsługuje Windows Hello. Skorzystaj z kodu dostępu.', 'error');
            return;
        }

        if (!isSecure) {
            disableSigninControl();
            showMessage('Windows Hello wymaga bezpiecznego połączenia HTTPS lub localhost.', 'error');
            return;
        }

        button?.addEventListener('click', (event) => {
            if (isSigninControlDisabled()) {
                event.preventDefault();
                return;
            }
            event.preventDefault();
            window.location.href = toAbsoluteUrl('Account/signin_webauthn.php');
        });
    };

    const handleSigninProgressPage = () => {
        const statusNode = document.querySelector('[data-signin-status]');
        const errorNode = document.querySelector('[data-signin-error]');
        const retryButton = document.querySelector('[data-signin-retry]');
        const spinner = statusNode?.querySelector('.account-progress__spinner');

        const setStatus = (title, description) => {
            if (!statusNode) {
                return;
            }
            const titleNode = statusNode.querySelector('strong');
            const descriptionNode = statusNode.querySelector('p');
            if (titleNode) {
                titleNode.textContent = title;
            }
            if (descriptionNode) {
                descriptionNode.textContent = description;
            }
        };

        const setError = (message) => {
            if (!errorNode) {
                if (message) {
                    alert(message);
                }
                return;
            }
            if (message) {
                errorNode.textContent = message;
                errorNode.classList.remove('is-hidden');
            } else {
                errorNode.textContent = '';
                errorNode.classList.add('is-hidden');
            }
        };

        const setRetryDisabled = (disabled) => {
            if (!retryButton) {
                return;
            }
            if (disabled) {
                retryButton.setAttribute('disabled', 'disabled');
            } else {
                retryButton.removeAttribute('disabled');
            }
        };

        const startSpinner = () => {
            spinner?.classList.remove('is-hidden');
        };

        const stopSpinner = () => {
            spinner?.classList.add('is-hidden');
        };

        if (!window.PublicKeyCredential) {
            setStatus('Twoje urządzenie nie obsługuje Windows Hello', 'Zaloguj się przy użyciu kodu dostępu.');
            setError('Twoje urządzenie nie obsługuje Windows Hello.');
            setRetryDisabled(true);
            stopSpinner();
            return;
        }

        if (!isSecure) {
            setStatus('Wymagane bezpieczne połączenie', 'Windows Hello wymaga HTTPS lub połączenia lokalnego.');
            setError('Połącz się przez HTTPS lub użyj kodu dostępu.');
            setRetryDisabled(true);
            stopSpinner();
            return;
        }

        const handleAuthentication = async () => {
            setError('');
            setRetryDisabled(true);
            startSpinner();
            try {
                const finish = await performWebauthnSignin();
                if (!finish) {
                    return;
                }
                completeSignin(finish, (message) => setStatus('Logowanie zakończone', message || 'Przekierowujemy Cię…'));
            } catch (error) {
                console.error(error);
                if (error?.payload?.csrf) {
                    updateCsrf(error.payload.csrf);
                }
                if (error?.name === 'NotAllowedError' || error?.name === 'AbortError') {
                    setError('Logowanie Windows Hello zostało anulowane.');
                } else {
                    setError(error?.message || 'Nie udało się zalogować przy pomocy Windows Hello.');
                }
                setStatus('Logowanie nie powiodło się', 'Spróbuj ponownie lub wróć do ekranu logowania.');
            } finally {
                stopSpinner();
                setRetryDisabled(false);
            }
        };

        retryButton?.addEventListener('click', (event) => {
            event.preventDefault();
            handleAuthentication();
        });

        handleAuthentication();
    };

    const handleNicknamePage = () => {
        const form = document.querySelector('[data-nickname-form]');
        const errorNode = document.querySelector('[data-nickname-error]');
        const button = form?.querySelector('[data-action="save-nickname"]');
        const input = form?.querySelector('input[name="nickname"]');

        if (!form || !input || !button) {
            return;
        }

        const setError = (message) => {
            if (!errorNode) {
                if (message) {
                    alert(message);
                }
                return;
            }
            errorNode.textContent = message;
            errorNode.classList.toggle('is-hidden', !message);
        };

        if (!profileToken) {
            setError('Sesja konfiguracji profilu wygasła. Odśwież stronę, aby kontynuować.');
        }

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const nickname = input.value.trim();
            if (nickname.length < 3) {
                setError('Nick musi mieć co najmniej 3 znaki.');
                return;
            }
            if (!profileToken) {
                setError('Brak aktywnej sesji konfiguracji profilu. Odśwież stronę i spróbuj ponownie.');
                return;
            }
            try {
                setError('');
                button.disabled = true;
                button.textContent = 'Zapisywanie…';
                const response = await fetchJson('API/auth/set_nickname.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ nickname, csrf: csrfToken, token: profileToken }),
                });
                updateCsrf(response.csrf || '');
                window.location.href = toAbsoluteUrl('Account/complete.php');
            } catch (error) {
                console.error(error);
                button.disabled = false;
                button.textContent = 'Zapisz i kontynuuj';
                if (error?.payload?.csrf) {
                    updateCsrf(error.payload.csrf);
                }
                if (error?.payload && Object.prototype.hasOwnProperty.call(error.payload, 'profileToken')) {
                    updateProfileToken(error.payload.profileToken);
                }
                setError(error?.message || 'Nie udało się zapisać nicku. Spróbuj ponownie.');
            }
        });
    };

    const handleCompletePage = () => {
        const container = document.querySelector('[data-code-container]');
        if (!container) {
            return;
        }

        const copyButton = container.querySelector('[data-code-action="copy"]');
        const downloadButton = container.querySelector('[data-code-action="download"]');
        const feedbackNode = container.querySelector('[data-code-feedback]');

        let feedbackTimer = null;
        const setFeedback = (message, state = '') => {
            if (!feedbackNode) {
                if (message) {
                    alert(message);
                }
                return;
            }
            if (feedbackTimer) {
                window.clearTimeout(feedbackTimer);
                feedbackTimer = null;
            }
            feedbackNode.textContent = message || '';
            if (state) {
                feedbackNode.dataset.state = state;
            } else {
                delete feedbackNode.dataset.state;
            }
            if (message) {
                feedbackTimer = window.setTimeout(() => {
                    feedbackNode.textContent = '';
                    delete feedbackNode.dataset.state;
                    feedbackTimer = null;
                }, 4000);
            }
        };

        const resolveCode = () => {
            const direct = container.dataset.codeValue || '';
            if (direct.trim()) {
                return direct;
            }
            const textNode = container.querySelector('[data-code-text]');
            return (textNode?.textContent || '').trim();
        };

        copyButton?.addEventListener('click', async (event) => {
            event.preventDefault();
            const code = resolveCode();
            if (!code) {
                setFeedback('Brak kodu do skopiowania.', 'error');
                return;
            }
            try {
                if (navigator.clipboard?.writeText) {
                    await navigator.clipboard.writeText(code);
                } else {
                    throw new Error('Schowek niedostępny.');
                }
                setFeedback('Kod skopiowany do schowka.', 'success');
            } catch (error) {
                console.error('Nie udało się skopiować kodu:', error);
                setFeedback('Nie udało się skopiować kodu.', 'error');
            }
        });

        downloadButton?.addEventListener('click', (event) => {
            event.preventDefault();
            const code = resolveCode();
            if (!code) {
                setFeedback('Brak kodu do pobrania.', 'error');
                return;
            }
            try {
                const blob = new Blob([`${code}\n`], { type: 'text/plain;charset=utf-8' });
                const url = URL.createObjectURL(blob);
                const anchor = document.createElement('a');
                anchor.href = url;
                anchor.download = 'remoteaccessor-kod.txt';
                document.body.appendChild(anchor);
                anchor.click();
                document.body.removeChild(anchor);
                window.setTimeout(() => URL.revokeObjectURL(url), 0);
                setFeedback('Plik z kodem został pobrany.', 'success');
            } catch (error) {
                console.error('Nie udało się pobrać kodu:', error);
                setFeedback('Nie udało się pobrać kodu.', 'error');
            }
        });
    };

    registerBackControls();

    switch (page) {
        case 'register':
            handleRegisterPage();
            break;
        case 'signin':
            handleSigninPage();
            break;
        case 'signin-webauthn':
            handleSigninProgressPage();
            break;
        case 'nickname':
            handleNicknamePage();
            break;
        case 'complete':
            handleCompletePage();
            break;
        default:
            break;
    }
})();

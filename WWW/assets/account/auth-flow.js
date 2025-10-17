(() => {
    const script = document.currentScript;
    const initialCsrf = script?.dataset?.csrf || '';
    const body = document.body;
    const rawBase = script?.dataset?.baseUrl || body?.dataset?.baseUrl || '';
    const page = body?.dataset?.page || '';

    const basePath = (() => {
        if (!rawBase || rawBase === '/') {
            return '';
        }
        return rawBase.replace(/\/+$/, '');
    })();

    let csrfToken = initialCsrf;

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

    const registrationPayload = (credential) => ({
        credential: {
            id: credential.id,
            rawId: bufferEncode(credential.rawId),
            type: credential.type,
            clientDataJSON: bufferEncode(credential.response.clientDataJSON),
            attestationObject: bufferEncode(credential.response.attestationObject),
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
                window.location.href = toAbsoluteUrl('Account/nickname.php');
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

    const handleSigninPage = () => {
        const button = document.querySelector('[data-action="signin-webauthn"]');
        const messageNode = document.querySelector('[data-signin-message]');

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

        if (!window.PublicKeyCredential) {
            button?.setAttribute('disabled', 'disabled');
            showMessage('Twoje urządzenie nie obsługuje Windows Hello. Skorzystaj z kodu dostępu.', 'error');
            return;
        }

        if (!isSecure) {
            button?.setAttribute('disabled', 'disabled');
            showMessage('Windows Hello wymaga bezpiecznego połączenia HTTPS lub localhost.', 'error');
            return;
        }

        const handleAuthentication = async () => {
            if (!button) {
                return;
            }
            try {
                button.disabled = true;
                showMessage('Trwa logowanie przez Windows Hello…');
                const start = await fetchJson('API/auth/start_authentication.php', { method: 'POST', skipRedirectOn401: true });
                if (!start) {
                    return;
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
                    return;
                }
                updateCsrf(finish.csrf || '');

                if (finish.pendingProfile) {
                    showMessage('Wymagana konfiguracja profilu. Za chwilę nastąpi przekierowanie…');
                    window.location.href = toAbsoluteUrl('Account/nickname.php');
                    return;
                }

                window.location.href = toAbsoluteUrl('index.php');
            } catch (error) {
                console.error(error);
                button.disabled = false;
                if (error?.payload?.csrf) {
                    updateCsrf(error.payload.csrf);
                }
                if (error?.name === 'NotAllowedError' || error?.name === 'AbortError') {
                    showMessage('Logowanie Windows Hello zostało anulowane.', 'error');
                    return;
                }
                showMessage(error?.message || 'Nie udało się zalogować przy pomocy Windows Hello.', 'error');
            }
        };

        button?.addEventListener('click', (event) => {
            event.preventDefault();
            handleAuthentication();
        });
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

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const nickname = input.value.trim();
            if (nickname.length < 3) {
                setError('Nick musi mieć co najmniej 3 znaki.');
                return;
            }
            try {
                setError('');
                button.disabled = true;
                button.textContent = 'Zapisywanie…';
                const response = await fetchJson('API/auth/set_nickname.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ nickname, csrf: csrfToken }),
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
                setError(error?.message || 'Nie udało się zapisać nicku. Spróbuj ponownie.');
            }
        });
    };

    switch (page) {
        case 'register':
            handleRegisterPage();
            break;
        case 'signin':
            handleSigninPage();
            break;
        case 'nickname':
            handleNicknamePage();
            break;
        default:
            break;
    }
})();

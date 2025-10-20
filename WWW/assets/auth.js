(() => {
    const script = document.currentScript;
    const initialCsrf = script?.dataset?.csrf || '';
    const rawBase = script?.dataset?.baseUrl || document.body?.dataset?.baseUrl || '';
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

    const toBasePayload = (credential) => ({
        id: credential.id,
        rawId: bufferEncode(credential.rawId),
        type: credential.type,
    });

    const registrationPayload = (credential) => ({
        credential: {
            ...toBasePayload(credential),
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
                'Accept': 'application/json',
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
            window.location.href = toAbsoluteUrl('login.php');
            return null;
        }
        if (response.status === 401 && payload) {
            const error = new Error(payload.message || 'Sesja wygasła. Zaloguj się ponownie.');
            error.payload = payload;
            throw error;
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

    const panel = document.querySelector('[data-webauthn-panel]');
    if (!panel || !window.PublicKeyCredential) {
        return;
    }

    const showElement = (selector) => {
        const element = panel.querySelector(selector);
        if (element) {
            element.classList.remove('is-hidden');
            element.removeAttribute('hidden');
        }
        return element;
    };

    const hideElement = (selector) => {
        const element = panel.querySelector(selector);
        if (element) {
            element.classList.add('is-hidden');
        }
        return element;
    };

    const registrationBody = panel.querySelector('[data-webauthn-body]');
    const nicknameForm = panel.querySelector('[data-nickname-form]');
    const registrationResult = panel.querySelector('[data-registration-result]');
    const tokenSection = document.querySelector('[data-token-onboarding]');
    const tokenList = tokenSection?.querySelector('[data-token-list]');
    const tokenInput = tokenSection?.querySelector('input[name="token"]');
    const addTokenButton = tokenSection?.querySelector('[data-add-token]');
    const skipTokensButton = tokenSection?.querySelector('[data-skip-tokens]');
    const addTokenStatus = tokenSection?.querySelector('[data-token-status]');

    const host = window.location?.host || '';
    const isLocalhost = /^localhost(?::\d+)?$/i.test(host);
    const isSecure = window.isSecureContext || isLocalhost;

    const ensureWebAuthnMessageNode = () => {
        let node = panel.querySelector('[data-webauthn-message]');
        if (!node) {
            node = document.createElement('div');
            node.setAttribute('data-webauthn-message', '');
            node.className = 'alert alert--error is-hidden';
            if (registrationBody) {
                registrationBody.appendChild(node);
            } else {
                panel.appendChild(node);
            }
        }
        return node;
    };

    const setWebAuthnMessage = (message, type = 'error') => {
        const node = ensureWebAuthnMessageNode();
        node.classList.remove('alert--info', 'alert--success', 'alert--error');
        node.classList.add(`alert--${type}`);
        node.textContent = message;
        node.classList.remove('is-hidden');
    };

    const disableWebAuthnButtons = () => {
        registrationBody?.querySelectorAll('button').forEach((button) => {
            /* eslint-disable-next-line no-param-reassign */
            button.disabled = true;
        });
    };

    if (!isSecure) {
        setWebAuthnMessage('PassKey Login jest niedostępne, ponieważ połączenie nie jest zabezpieczone. Otwórz stronę przez HTTPS lub skorzystaj z localhost.', 'error');
        disableWebAuthnButtons();
        return;
    }

    const setTokenStatus = (message, type = 'info') => {
        if (!addTokenStatus) {
            return;
        }
        addTokenStatus.textContent = message || '';
        addTokenStatus.classList.remove('is-success', 'is-error', 'is-info');
        addTokenStatus.classList.add(`is-${type}`);
        addTokenStatus.classList.toggle('is-hidden', !message);
    };

    const appendTokenToList = (token) => {
        if (!tokenList) {
            return;
        }
        const item = document.createElement('li');
        item.textContent = token;
        tokenList.prepend(item);
    };

    const handleRegistration = async () => {
        try {
            const start = await fetchJson('API/auth/start_registration.php', { method: 'POST', skipRedirectOn401: true });
            if (!start) {
                return;
            }
            updateCsrf(start.csrf || '');
            const options = prepareCreateOptions(start.options);
            const credential = await navigator.credentials.create({ publicKey: options.publicKey });
            if (!credential) {
                throw new Error('Przerwano rejestrację.');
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
            hideElement('[data-webauthn-body]');
            showElement('[data-nickname-form]');
            tokenSection?.removeAttribute('hidden');
            tokenSection?.classList.remove('is-hidden');
        } catch (error) {
            console.error(error);
            if (error.payload?.csrf) {
                updateCsrf(error.payload.csrf);
            }
            if (error?.name === 'NotAllowedError' || error?.name === 'AbortError') {
                alert('Rejestracja PassKey Login została anulowana.');
                return;
            }
            alert(error.message || 'Nie udało się ukończyć rejestracji.');
        }
    };

    const handleAuthentication = async () => {
        try {
            const start = await fetchJson('API/auth/start_authentication.php', { method: 'POST', skipRedirectOn401: true });
            if (!start) {
                return;
            }
            updateCsrf(start.csrf || '');
            const options = prepareRequestOptions(start.options);
            const assertion = await navigator.credentials.get({ publicKey: options.publicKey });
            if (!assertion) {
                throw new Error('Przerwano logowanie.');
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
                hideElement('[data-webauthn-body]');
                showElement('[data-nickname-form]');
                tokenSection?.removeAttribute('hidden');
                tokenSection?.classList.remove('is-hidden');
            } else {
                window.location.href = toAbsoluteUrl('index.php');
            }
        } catch (error) {
            console.error(error);
            if (error.payload?.csrf) {
                updateCsrf(error.payload.csrf);
            }
            if (error?.name === 'NotAllowedError' || error?.name === 'AbortError') {
                alert('Logowanie PassKey Login zostało anulowane.');
                return;
            }
            alert(error.message || 'Nie udało się zalogować przy pomocy PassKey Login.');
        }
    };

    const saveNicknameButton = nicknameForm?.querySelector('[data-save-nickname]');
    saveNicknameButton?.addEventListener('click', async (event) => {
        event.preventDefault();
        const nicknameInput = nicknameForm.querySelector('input[name="nickname"]');
        const nickname = nicknameInput?.value.trim() || '';
        if (nickname.length < 3) {
            alert('Nick musi mieć co najmniej 3 znaki.');
            return;
        }
        try {
            const response = await fetchJson('API/auth/set_nickname.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ nickname, csrf: csrfToken }),
            });
            updateCsrf(response.csrf || '');
            const codeNode = registrationResult?.querySelector('[data-access-code]');
            if (codeNode) {
                codeNode.textContent = response.accessCode || '—';
            }
            hideElement('[data-nickname-form]');
            showElement('[data-registration-result]');
        } catch (error) {
            console.error(error);
            if (error.payload?.csrf) {
                updateCsrf(error.payload.csrf);
            }
            alert(error.message || 'Nie udało się zapisać nicku.');
        }
    });

    panel.querySelector('[data-webauthn-register]')?.addEventListener('click', (event) => {
        event.preventDefault();
        handleRegistration();
    });

    panel.querySelector('[data-webauthn-login]')?.addEventListener('click', (event) => {
        event.preventDefault();
        handleAuthentication();
    });

    panel.querySelector('[data-finish-registration]')?.addEventListener('click', (event) => {
        event.preventDefault();
        window.location.href = toAbsoluteUrl('index.php');
    });

    const submitToken = async () => {
        if (!tokenSection || !tokenInput) {
            return;
        }
        const value = tokenInput.value.trim();
        if (!value) {
            setTokenStatus('Podaj token komputera.', 'error');
            return;
        }
        try {
            setTokenStatus('Dodawanie tokenu...', 'info');
            const payload = await fetchJson('API/auth/add_token.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ token: value, csrf: csrfToken }),
            });
            updateCsrf(payload.csrf || '');
            tokenInput.value = '';
            if (payload.agent?.application_id) {
                appendTokenToList(payload.agent.application_id);
            }
            if (payload.granted) {
                setTokenStatus('Token dodany. Możesz dodać kolejny lub przejść dalej.', 'success');
            } else {
                setTokenStatus('Token był już przypisany do Twojego konta.', 'info');
            }
        } catch (error) {
            console.error(error);
            const message = error.payload?.message || 'Nie udało się dodać tokenu.';
            if (error.payload?.csrf) {
                updateCsrf(error.payload.csrf);
            }
            setTokenStatus(message, 'error');
        }
    };

    addTokenButton?.addEventListener('click', (event) => {
        event.preventDefault();
        submitToken();
    });

    tokenSection?.querySelector('[data-token-form]')?.addEventListener('submit', (event) => {
        event.preventDefault();
        submitToken();
    });

    skipTokensButton?.addEventListener('click', (event) => {
        event.preventDefault();
        window.location.href = toAbsoluteUrl('index.php');
    });
})();

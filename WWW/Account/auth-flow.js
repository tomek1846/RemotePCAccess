(() => {
    const script = document.currentScript;
    const initialCsrf = script?.dataset?.csrf || '';
    const body = document.body;
    const rawBase = script?.dataset?.baseUrl || body?.dataset?.baseUrl || '';
    const page = body?.dataset?.page || '';
    const defaultSigninMethod = body?.dataset?.defaultSigninMethod || '';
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

    const themeStorageKey = 'remoteaccessor.theme';
    const supportedThemes = new Set(['light', 'dark']);
    const themeToggle = document.querySelector('[data-theme-toggle]');
    const themeIcon = themeToggle?.querySelector('[data-theme-icon]');

    const updateThemeToggle = (theme) => {
        if (!themeToggle) {
            return;
        }
        const isDark = theme === 'dark';
        const label = isDark ? 'Włącz tryb jasny' : 'Włącz tryb ciemny';
        themeToggle.setAttribute('aria-label', label);
        themeToggle.setAttribute('title', label);
        if (themeIcon) {
            themeIcon.textContent = isDark ? '☀️' : '🌙';
        }
    };

    const applyTheme = (theme, { persist = true } = {}) => {
        const normalized = supportedThemes.has(theme) ? theme : 'dark';
        if (body) {
            body.dataset.theme = normalized;
        }
        if (persist) {
            try {
                window.localStorage.setItem(themeStorageKey, normalized);
            } catch (error) {
                console.warn('Nie udało się zapisać motywu:', error);
            }
        }
        updateThemeToggle(normalized);
        return normalized;
    };

    const resolvePreferredTheme = () => {
        try {
            const stored = window.localStorage.getItem(themeStorageKey);
            if (stored && supportedThemes.has(stored)) {
                return stored;
            }
        } catch (error) {
            console.warn('Nie udało się odczytać motywu:', error);
        }
        if (window.matchMedia?.('(prefers-color-scheme: light)').matches) {
            return 'light';
        }
        return 'dark';
    };

    let currentTheme = applyTheme(resolvePreferredTheme(), { persist: false });

    if (themeToggle) {
        themeToggle.addEventListener('click', (event) => {
            event.preventDefault();
            const nextTheme = currentTheme === 'dark' ? 'light' : 'dark';
            currentTheme = applyTheme(nextTheme);
        });
    }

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

    const openFlowWindow = (path, { name = 'remoteaccessor-flow', width = 520, height = 720 } = {}) => {
        const target = toAbsoluteUrl(path);
        const viewportWidth = window.innerWidth
            || document.documentElement?.clientWidth
            || window.screen?.width
            || width;
        const viewportHeight = window.innerHeight
            || document.documentElement?.clientHeight
            || window.screen?.height
            || height;
        const finalWidth = Math.round(Math.min(width, Math.max(360, viewportWidth * 0.9)));
        const finalHeight = Math.round(Math.min(height, Math.max(420, viewportHeight * 0.9)));
        const offsetLeft = window.screenX ?? window.screenLeft ?? 0;
        const offsetTop = window.screenY ?? window.screenTop ?? 0;
        const left = Math.round(offsetLeft + Math.max(0, (viewportWidth - finalWidth) / 2));
        const top = Math.round(offsetTop + Math.max(0, (viewportHeight - finalHeight) / 2));
        const features = [
            `width=${finalWidth}`,
            `height=${finalHeight}`,
            `left=${left}`,
            `top=${top}`,
            'resizable=yes',
            'scrollbars=yes',
            'noopener=yes',
        ];
        const popup = window.open(target, name, features.join(','));
        if (!popup || popup.closed) {
            window.location.href = target;
            return null;
        }
        popup.focus?.();
        return popup;
    };

    const buildNicknamePath = (tokenValue = profileToken) => {
        if (typeof tokenValue === 'string' && tokenValue) {
            return `Account/account_profile.php?view=nickname&token=${encodeURIComponent(tokenValue)}`;
        }
        return 'Account/account_profile.php?view=nickname';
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
            window.location.href = toAbsoluteUrl('Account/account_entry.php');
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
        const methodButtons = Array.from(document.querySelectorAll('[data-register-method]'));
        if (!methodButtons.length) {
            return;
        }

        const card = document.querySelector('[data-register-shell]');
        const normalizeCardState = (state) => {
            if (state === 'error' || state === 'success') {
                return state;
            }
            return 'neutral';
        };
        const setCardState = (state) => {
            if (!card) {
                return;
            }
            const normalized = normalizeCardState(state);
            card.dataset.cardState = normalized;
            card.classList.toggle('account-card--state-error', normalized === 'error');
            card.classList.toggle('account-card--state-success', normalized === 'success');
            card.classList.toggle('account-card--state-neutral', normalized === 'neutral');
        };
        if (card) {
            setCardState(card.dataset.cardState || 'neutral');
        }

        const methodsWrapper = document.querySelector('[data-register-methods-wrapper]');
        const panels = new Map();
        document.querySelectorAll('[data-register-panel]').forEach((panel) => {
            const key = panel.dataset.registerPanel;
            if (key) {
                panels.set(key, panel);
            }
        });

        const placeholder = document.querySelector('[data-register-placeholder]');
        const changeContainers = document.querySelectorAll('[data-register-change-container]');
        const changeButtons = document.querySelectorAll('[data-register-change-method]');
        const messageNode = document.querySelector('[data-register-message]');
        const actionLink = document.querySelector('[data-action="register-webauthn"]');
        const classicForm = document.querySelector('[data-register-classic-form]');
        const classicError = document.querySelector('[data-register-classic-error]');
        const classicSubmit = classicForm?.querySelector('[data-register-classic-submit]');

        const registerActionAvailable = Boolean(window.PublicKeyCredential) && isSecure;

        const togglePanel = (panel, visible) => {
            if (!panel) {
                return;
            }
            panel.classList.toggle('is-hidden', !visible);
            if (visible) {
                panel.removeAttribute('hidden');
            } else {
                panel.setAttribute('hidden', 'hidden');
            }
        };

        const showMessage = (message, type = 'info') => {
            if (!messageNode) {
                if (message) {
                    // eslint-disable-next-line no-alert
                    alert(message);
                }
                return;
            }

            const isVisible = Boolean(message);
            messageNode.textContent = message;
            messageNode.classList.remove('account-alert--info', 'account-alert--error');
            if (isVisible) {
                messageNode.classList.add(type === 'error' ? 'account-alert--error' : 'account-alert--info');
            }
            messageNode.classList.toggle('is-hidden', !isVisible);

            if (isVisible) {
                setCardState(type === 'error' ? 'error' : 'neutral');
            }
        };

        const disableRegisterAction = () => {
            if (!actionLink) {
                return;
            }
            if (actionLink.tagName === 'A') {
                if (!actionLink.dataset.href) {
                    actionLink.dataset.href = actionLink.getAttribute('href') || '';
                }
                actionLink.setAttribute('href', '#');
            }
            actionLink.classList.add('is-disabled');
            actionLink.setAttribute('aria-disabled', 'true');
        };

        const enableRegisterAction = () => {
            if (!actionLink) {
                return;
            }
            if (actionLink.tagName === 'A') {
                const original = actionLink.dataset.href || actionLink.getAttribute('href') || '';
                if (original) {
                    actionLink.setAttribute('href', original);
                }
            }
            actionLink.classList.remove('is-disabled');
            actionLink.removeAttribute('aria-disabled');
        };

        const isRegisterActionDisabled = () => {
            if (!actionLink) {
                return true;
            }
            if (actionLink.tagName === 'A') {
                return actionLink.getAttribute('aria-disabled') === 'true';
            }
            return actionLink.hasAttribute('disabled');
        };

        if (!registerActionAvailable) {
            disableRegisterAction();
            if (!window.PublicKeyCredential) {
                showMessage('Twoje urządzenie nie obsługuje Windows Hello. Skorzystaj z klasycznej rejestracji.', 'error');
            } else {
                showMessage('Windows Hello wymaga bezpiecznego połączenia HTTPS lub uruchomienia na localhost.', 'error');
            }
        } else {
            enableRegisterAction();
            showMessage('');
        }

        const setChangeVisibility = (visible) => {
            changeContainers.forEach((node) => {
                node.classList.toggle('is-hidden', !visible);
                if (visible) {
                    node.removeAttribute('hidden');
                } else {
                    node.setAttribute('hidden', 'hidden');
                }
            });
        };

        const setClassicError = (message) => {
            if (!classicError) {
                return;
            }
            if (message) {
                classicError.textContent = message;
                classicError.classList.remove('is-hidden');
                setCardState('error');
            } else {
                classicError.textContent = '';
                classicError.classList.add('is-hidden');
                setCardState('neutral');
            }
        };

        if (classicForm && classicSubmit) {
            classicForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                const formData = new FormData(classicForm);
                const email = (formData.get('email') ?? '').toString().trim();
                const password = (formData.get('password') ?? '').toString();

                if (!email || !password) {
                    setClassicError('Uzupełnij adres e-mail oraz hasło.');
                    return;
                }

                try {
                    classicSubmit.disabled = true;
                    setClassicError('');
                    const result = await fetchJson('API/auth/register_classic.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ email, password, csrf: csrfToken }),
                        skipRedirectOn401: true,
                    });
                    if (!result) {
                        return;
                    }
                    updateCsrf(result.csrf || '');
                    const target = buildNicknamePath(result.profileToken ?? profileToken);
                    window.location.href = toAbsoluteUrl(target);
                } catch (error) {
                    console.error(error);
                    if (error?.payload?.csrf) {
                        updateCsrf(error.payload.csrf);
                    }
                    setClassicError(error?.message || 'Nie udało się utworzyć konta.');
                } finally {
                    classicSubmit.disabled = false;
                }
            });
        }

        if (actionLink) {
            actionLink.addEventListener('click', (event) => {
                if (isRegisterActionDisabled()) {
                    event.preventDefault();
                    return;
                }
                if (actionLink.tagName === 'A') {
                    event.preventDefault();
                }
                openFlowWindow('Account/register_webauthn.php', {
                    name: 'remoteaccessor-register',
                    width: 520,
                    height: 720,
                });
            });
        }

        const setActiveMethod = (method) => {
            const activeMethod = method || null;
            methodButtons.forEach((button) => {
                const buttonMethod = button.dataset.registerMethod || '';
                const isActive = activeMethod !== null && buttonMethod === activeMethod;
                button.classList.toggle('is-active', isActive);
                button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });

            panels.forEach((panel, key) => {
                togglePanel(panel, activeMethod !== null && key === activeMethod);
            });

            if (placeholder) {
                placeholder.classList.toggle('is-hidden', activeMethod !== null);
                if (activeMethod !== null) {
                    placeholder.setAttribute('hidden', 'hidden');
                } else {
                    placeholder.removeAttribute('hidden');
                }
            }

            if (methodsWrapper) {
                methodsWrapper.classList.toggle('is-hidden', activeMethod !== null);
                if (activeMethod !== null) {
                    methodsWrapper.setAttribute('hidden', 'hidden');
                } else {
                    methodsWrapper.removeAttribute('hidden');
                }
            }

            setChangeVisibility(activeMethod !== null);

            if (activeMethod === 'webauthn') {
                if (registerActionAvailable) {
                    showMessage('Kliknij „Rozpocznij rejestrację Windows Hello”, aby kontynuować.');
                }
                if (actionLink && !isRegisterActionDisabled()) {
                    actionLink.focus();
                }
            } else if (registerActionAvailable) {
                showMessage('');
            }
        };

        changeButtons.forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                setActiveMethod(null);
                const focusTarget = methodButtons.find((item) => !item.disabled);
                focusTarget?.focus();
            });
        });

        methodButtons.forEach((button) => {
            if (button.disabled) {
                return;
            }
            button.addEventListener('click', () => {
                const method = button.dataset.registerMethod || '';
                if (method) {
                    setActiveMethod(method);
                } else {
                    setActiveMethod(null);
                }
            });
        });

        setActiveMethod(null);
    };

    const handleRegisterProgressPage = () => {
        const statusNode = document.querySelector('[data-register-status]');
        if (!statusNode) {
            return;
        }

        const errorNode = document.querySelector('[data-register-error]');
        const startButton = document.querySelector('[data-register-start]');
        const labelNode = startButton?.querySelector('[data-register-start-label]');
        const spinner = statusNode.querySelector('.account-progress__spinner');

        const defaultLabel = labelNode?.textContent?.trim() || 'Rozpocznij rejestrację';
        const busyLabel = 'Trwa rejestracja…';

        const setStatus = (title, description) => {
            const titleNode = statusNode.querySelector('strong');
            const descriptionNode = statusNode.querySelector('p');
            if (titleNode) {
                titleNode.textContent = title;
            }
            if (descriptionNode) {
                descriptionNode.textContent = description;
            }
        };

        const showError = (message) => {
            if (!errorNode) {
                if (message) {
                    // eslint-disable-next-line no-alert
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

        const toggleSpinner = (visible) => {
            if (!spinner) {
                return;
            }
            spinner.classList.toggle('is-hidden', !visible);
        };

        const setStartDisabled = (disabled) => {
            if (!startButton) {
                return;
            }
            if (disabled) {
                startButton.setAttribute('disabled', 'disabled');
                startButton.classList.add('is-busy');
                if (labelNode) {
                    labelNode.textContent = busyLabel;
                }
            } else {
                startButton.removeAttribute('disabled');
                startButton.classList.remove('is-busy');
                if (labelNode) {
                    labelNode.textContent = defaultLabel;
                }
            }
        };

        const registerSupported = Boolean(window.PublicKeyCredential) && isSecure;

        if (!registerSupported) {
            if (!window.PublicKeyCredential) {
                setStatus('Windows Hello niedostępne', 'Twoje urządzenie nie obsługuje WebAuthn. Wróć do wyboru metody rejestracji.');
                showError('Twoje urządzenie nie obsługuje Windows Hello.');
            } else {
                setStatus('Wymagane bezpieczne połączenie', 'Windows Hello wymaga HTTPS lub uruchomienia na localhost.');
                showError('Połącz się przez HTTPS lub localhost, aby kontynuować.');
            }
            toggleSpinner(false);
            setStartDisabled(true);
            return;
        }

        const runRegistration = async () => {
            toggleSpinner(true);
            setStartDisabled(true);
            showError('');
            setStatus('Trwa autoryzacja Windows Hello…', 'Potwierdź operację w wyświetlonym oknie systemowym.');
            try {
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
                updateProfileToken(finish.profileToken ?? profileToken);
                setStatus('Autoryzacja zakończona', 'Przenosimy Cię do konfiguracji profilu…');
                const target = buildNicknamePath(finish.profileToken ?? profileToken);
                window.location.href = toAbsoluteUrl(target);
            } catch (error) {
                console.error(error);
                if (error?.payload?.csrf) {
                    updateCsrf(error.payload.csrf);
                }
                if (error?.name === 'NotAllowedError' || error?.name === 'AbortError') {
                    showError('Rejestracja została anulowana. Spróbuj ponownie.');
                } else {
                    showError(error?.message || 'Nie udało się ukończyć rejestracji.');
                }
                setStatus('Spróbuj ponownie', 'Kliknij przycisk i ponownie potwierdź rejestrację w Windows Hello.');
            } finally {
                toggleSpinner(false);
                setStartDisabled(false);
            }
        };

        startButton?.addEventListener('click', (event) => {
            event.preventDefault();
            if (startButton.hasAttribute('disabled')) {
                return;
            }
            runRegistration();
        });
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
        const methodButtons = Array.from(document.querySelectorAll('[data-signin-method]'));
        if (!methodButtons.length) {
            return;
        }

        const card = document.querySelector('[data-signin-shell]');
        const normalizeCardState = (state) => {
            if (state === 'error' || state === 'success') {
                return state;
            }
            return 'neutral';
        };
        const setCardState = (state) => {
            if (!card) {
                return;
            }
            const normalized = normalizeCardState(state);
            card.dataset.cardState = normalized;
            card.classList.toggle('account-card--state-error', normalized === 'error');
            card.classList.toggle('account-card--state-success', normalized === 'success');
            card.classList.toggle('account-card--state-neutral', normalized === 'neutral');
        };
        if (card) {
            setCardState(card.dataset.cardState || 'neutral');
        }

        const methodsWrapper = document.querySelector('[data-signin-methods-wrapper]');
        const panels = new Map();
        document.querySelectorAll('[data-signin-panel]').forEach((panel) => {
            const key = panel.dataset.signinPanel;
            if (key) {
                panels.set(key, panel);
            }
        });

        const placeholder = document.querySelector('[data-signin-placeholder]');
        const changeContainers = document.querySelectorAll('[data-signin-change-container]');
        const changeButtons = document.querySelectorAll('[data-signin-change-method]');

        const togglePanel = (panel, visible) => {
            if (!panel) {
                return;
            }
            panel.classList.toggle('is-hidden', !visible);
            if (visible) {
                panel.removeAttribute('hidden');
            } else {
                panel.setAttribute('hidden', 'hidden');
            }
        };

        const messageNode = document.querySelector('[data-signin-message]');
        const button = document.querySelector('[data-action="signin-webauthn"]');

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
            if (message) {
                setCardState(type === 'error' ? 'error' : 'neutral');
            } else {
                setCardState('neutral');
            }
        };

        const disableSigninControl = () => {
            if (!button) {
                return;
            }
            if (button.tagName === 'A') {
                if (!button.dataset.href) {
                    button.dataset.href = button.getAttribute('href') || '';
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

        if (!window.PublicKeyCredential) {
            disableSigninControl();
            showMessage('Twoje urządzenie nie obsługuje Windows Hello. Skorzystaj z klasycznego logowania.', 'error');
        } else if (!isSecure) {
            disableSigninControl();
            showMessage('Windows Hello wymaga bezpiecznego połączenia HTTPS lub localhost.', 'error');
        } else if (button) {
            button.addEventListener('click', (event) => {
                if (isSigninControlDisabled()) {
                    event.preventDefault();
                    return;
                }
                event.preventDefault();
                openFlowWindow('Account/signin_webauthn.php', {
                    name: 'remoteaccessor-signin',
                    width: 520,
                    height: 680,
                });
            });
        }

        const passwordForm = document.querySelector('[data-signin-password-form]');
        const passwordError = document.querySelector('[data-signin-password-error]');
        const passwordSubmit = passwordForm?.querySelector('[data-signin-password-submit]');
        const identifierInput = passwordForm?.querySelector('input[name="identifier"]');

        const setPasswordError = (message) => {
            if (!passwordError) {
                if (message) {
                    alert(message);
                }
                return;
            }
            if (message) {
                passwordError.textContent = message;
                passwordError.classList.remove('is-hidden');
                setCardState('error');
            } else {
                passwordError.textContent = '';
                passwordError.classList.add('is-hidden');
                setCardState('neutral');
            }
        };

        if (passwordForm && passwordSubmit) {
            passwordForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                const formData = new FormData(passwordForm);
                const identifier = (formData.get('identifier') ?? '').toString().trim();
                const password = (formData.get('password') ?? '').toString();

                if (!identifier || !password) {
                    setPasswordError('Podaj nick lub adres e-mail oraz hasło.');
                    return;
                }

                try {
                    passwordSubmit.disabled = true;
                    setPasswordError('');
                    const result = await fetchJson('API/auth/signin_password.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ identifier, password, csrf: csrfToken }),
                        skipRedirectOn401: true,
                    });
                    if (!result) {
                        return;
                    }
                    updateCsrf(result.csrf || '');
                    completeSignin(result);
                } catch (error) {
                    console.error(error);
                    if (error?.payload?.csrf) {
                        updateCsrf(error.payload.csrf);
                    }
                    setPasswordError(error?.message || 'Nie udało się zalogować.');
                } finally {
                    passwordSubmit.disabled = false;
                }
            });
        }

        const codeInput = document.querySelector('[data-access-code-input]');
        const feedbackNode = document.querySelector('[data-code-feedback]');
        if (codeInput && feedbackNode) {
            codeInput.addEventListener('input', () => {
                if (!codeInput.value.trim()) {
                    feedbackNode.textContent = '';
                    delete feedbackNode.dataset.state;
                }
            });
        }

        const setChangeVisibility = (visible) => {
            changeContainers.forEach((node) => {
                node.classList.toggle('is-hidden', !visible);
                if (visible) {
                    node.removeAttribute('hidden');
                } else {
                    node.setAttribute('hidden', 'hidden');
                }
            });
        };

        const setActiveMethod = (method) => {
            const activeMethod = method || null;
            methodButtons.forEach((methodButton) => {
                const buttonMethod = methodButton.dataset.signinMethod || '';
                const isActive = activeMethod !== null && buttonMethod === activeMethod;
                methodButton.classList.toggle('is-active', isActive);
                methodButton.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });

            panels.forEach((panel, key) => {
                togglePanel(panel, activeMethod !== null && key === activeMethod);
            });

            if (placeholder) {
                placeholder.classList.toggle('is-hidden', activeMethod !== null);
                if (activeMethod !== null) {
                    placeholder.setAttribute('hidden', 'hidden');
                } else {
                    placeholder.removeAttribute('hidden');
                }
            }

            if (methodsWrapper) {
                methodsWrapper.classList.toggle('is-hidden', activeMethod !== null);
                if (activeMethod !== null) {
                    methodsWrapper.setAttribute('hidden', 'hidden');
                } else {
                    methodsWrapper.removeAttribute('hidden');
                }
            }

            setChangeVisibility(activeMethod !== null);

            if (activeMethod === 'classic') {
                identifierInput?.focus();
            } else if (activeMethod === 'webauthn' && button && !isSigninControlDisabled()) {
                button.focus();
            } else if (activeMethod === 'code') {
                codeInput?.focus();
            }
        };

        changeButtons.forEach((changeButton) => {
            changeButton.addEventListener('click', (event) => {
                event.preventDefault();
                setActiveMethod(null);
                const focusTarget = methodButtons.find((item) => !item.disabled);
                focusTarget?.focus();
            });
        });

        methodButtons.forEach((methodButton) => {
            if (methodButton.disabled) {
                return;
            }
            methodButton.addEventListener('click', () => {
                const method = methodButton.dataset.signinMethod || '';
                if (method) {
                    setActiveMethod(method);
                } else {
                    setActiveMethod(null);
                }
            });
        });

        setActiveMethod(null);
        if (defaultSigninMethod) {
            setActiveMethod(defaultSigninMethod);
        }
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
                window.location.href = toAbsoluteUrl('Account/account_profile.php?view=complete');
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
        case 'register-webauthn':
            handleRegisterProgressPage();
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

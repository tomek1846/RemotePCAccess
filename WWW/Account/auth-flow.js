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

    const THEME_STORAGE_KEY = 'remoteaccessor-theme';

    const readStoredTheme = () => {
        try {
            return window.localStorage?.getItem(THEME_STORAGE_KEY) || null;
        } catch (error) {
            console.warn('Nie udało się odczytać preferencji motywu:', error);
            return null;
        }
    };

    const writeStoredTheme = (value) => {
        try {
            if (!window.localStorage) {
                return;
            }
            if (value) {
                window.localStorage.setItem(THEME_STORAGE_KEY, value);
            } else {
                window.localStorage.removeItem(THEME_STORAGE_KEY);
            }
        } catch (error) {
            console.warn('Nie udało się zapisać preferencji motywu:', error);
        }
    };

    const detectSystemTheme = () => {
        try {
            return window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
        } catch (error) {
            return 'dark';
        }
    };

    const applyTheme = (theme) => {
        const normalized = theme === 'light' ? 'light' : 'dark';
        if (body) {
            body.dataset.theme = normalized;
        }
        document.documentElement.setAttribute('data-theme', normalized);
        return normalized;
    };

    let storedTheme = readStoredTheme();
    let currentTheme = applyTheme(storedTheme || detectSystemTheme());

    const updateThemeToggleButtons = () => {
        document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
            button.dataset.themeState = currentTheme;
            button.setAttribute(
                'aria-label',
                currentTheme === 'light' ? 'Włącz tryb ciemny' : 'Włącz tryb jasny',
            );
            button.setAttribute('aria-pressed', currentTheme === 'light' ? 'true' : 'false');
            const darkIcon = button.querySelector('.account-meta__icon--dark');
            const lightIcon = button.querySelector('.account-meta__icon--light');
            if (darkIcon) {
                darkIcon.classList.toggle('is-active', currentTheme !== 'light');
            }
            if (lightIcon) {
                lightIcon.classList.toggle('is-active', currentTheme === 'light');
            }
        });
    };

    const setTheme = (theme, persist = false) => {
        currentTheme = applyTheme(theme);
        updateThemeToggleButtons();
        if (persist) {
            storedTheme = currentTheme;
            writeStoredTheme(currentTheme);
        }
    };

    updateThemeToggleButtons();

    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            const nextTheme = currentTheme === 'light' ? 'dark' : 'light';
            setTheme(nextTheme, true);
        });
    });

    if (window.matchMedia) {
        try {
            const media = window.matchMedia('(prefers-color-scheme: light)');
            const handleMediaChange = (event) => {
                if (storedTheme) {
                    return;
                }
                setTheme(event.matches ? 'light' : 'dark');
            };
            if (typeof media.addEventListener === 'function') {
                media.addEventListener('change', handleMediaChange);
            } else if (typeof media.addListener === 'function') {
                media.addListener(handleMediaChange);
            }
        } catch (error) {
            console.warn('Nie udało się ustawić nasłuchiwania zmiany motywu systemowego:', error);
        }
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
        const webauthnInfo = document.querySelector('[data-register-webauthn-info]');
        const webauthnSupport = document.querySelector('[data-register-webauthn-support]');
        const webauthnButton = document.querySelector('[data-action="register-webauthn"]');
        const classicForm = document.querySelector('[data-register-classic-form]');
        const classicError = document.querySelector('[data-register-classic-error]');
        const classicSubmit = classicForm?.querySelector('[data-register-classic-submit]');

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

        const setWebauthnSupportMessage = (message, tone = 'info') => {
            if (!webauthnSupport) {
                return;
            }
            if (!message) {
                webauthnSupport.textContent = '';
                webauthnSupport.classList.add('is-hidden');
                delete webauthnSupport.dataset.state;
                return;
            }
            webauthnSupport.textContent = message;
            webauthnSupport.dataset.state = tone;
            webauthnSupport.classList.remove('is-hidden');
        };

        const setWebauthnDisabled = (disabled) => {
            if (!webauthnButton) {
                return;
            }
            if (webauthnButton.tagName === 'A') {
                if (!webauthnButton.dataset.href) {
                    webauthnButton.dataset.href = webauthnButton.getAttribute('href') || '';
                }
                if (disabled) {
                    webauthnButton.setAttribute('href', '#');
                } else if (webauthnButton.dataset.href) {
                    webauthnButton.setAttribute('href', webauthnButton.dataset.href);
                }
            } else {
                if (disabled) {
                    webauthnButton.setAttribute('disabled', 'disabled');
                } else {
                    webauthnButton.removeAttribute('disabled');
                }
            }
            if (disabled) {
                webauthnButton.setAttribute('aria-disabled', 'true');
                webauthnButton.classList.add('is-disabled');
            } else {
                webauthnButton.removeAttribute('aria-disabled');
                webauthnButton.classList.remove('is-disabled');
            }
        };

        if (webauthnButton) {
            webauthnButton.addEventListener('click', (event) => {
                if (webauthnButton.getAttribute('aria-disabled') === 'true') {
                    event.preventDefault();
                }
            });
        }

        if (!window.PublicKeyCredential) {
            setWebauthnDisabled(true);
            setWebauthnSupportMessage('Twoje urządzenie nie obsługuje Windows Hello. Skorzystaj z klasycznej rejestracji.', 'error');
        } else if (!isSecure) {
            setWebauthnDisabled(true);
            setWebauthnSupportMessage('Windows Hello wymaga połączenia HTTPS lub uruchomienia na localhost.', 'error');
        } else {
            setWebauthnDisabled(false);
            setWebauthnSupportMessage('Windows Hello jest gotowe do rejestracji na tym urządzeniu.', 'success');
        }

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

            setCardState('neutral');
            setChangeVisibility(activeMethod !== null);

            if (activeMethod === 'classic') {
                classicForm?.querySelector('input')?.focus();
            } else if (activeMethod === 'webauthn' && webauthnButton && webauthnButton.getAttribute('aria-disabled') !== 'true') {
                webauthnButton.focus();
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

        if (webauthnInfo && webauthnButton?.getAttribute('aria-disabled') === 'true') {
            webauthnInfo.classList.add('is-hidden');
        } else {
            webauthnInfo?.classList.remove('is-hidden');
        }
    };

    const performWebauthnRegistration = async () => {
        const start = await fetchJson('API/auth/start_registration.php', { method: 'POST', skipRedirectOn401: true });
        if (!start) {
            return null;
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
            return null;
        }

        updateCsrf(finish.csrf || '');

        return finish;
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
                window.location.href = toAbsoluteUrl('Account/signin_webauthn.php');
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

    const handleRegisterProgressPage = () => {
        const statusNode = document.querySelector('[data-register-status]');
        const errorNode = document.querySelector('[data-register-error]');
        const actionButton = document.querySelector('[data-register-start]');
        const spinner = statusNode?.querySelector('.account-progress__spinner');

        const startLabel = actionButton?.dataset.startLabel || 'Rozpocznij rejestrację';
        const retryLabel = actionButton?.dataset.retryLabel || 'Spróbuj ponownie';
        let hasAttempted = false;
        let registrationInProgress = false;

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

        const setButtonDisabled = (disabled) => {
            if (!actionButton) {
                return;
            }
            actionButton.disabled = disabled;
        };

        const updateButtonLabel = () => {
            if (!actionButton) {
                return;
            }
            actionButton.textContent = hasAttempted ? retryLabel : startLabel;
        };

        const startSpinner = () => {
            spinner?.classList.remove('is-hidden');
        };

        const stopSpinner = () => {
            spinner?.classList.add('is-hidden');
        };

        const ensureAvailability = () => {
            if (!window.PublicKeyCredential) {
                setStatus('Twoje urządzenie nie obsługuje Windows Hello', 'Skorzystaj z klasycznej rejestracji przy pomocy adresu e-mail.');
                setError('Twoje urządzenie nie obsługuje Windows Hello.');
                setButtonDisabled(true);
                return false;
            }
            if (!isSecure) {
                setStatus('Wymagane bezpieczne połączenie', 'Windows Hello wymaga połączenia HTTPS lub uruchomienia aplikacji na localhost.');
                setError('Połącz się przez HTTPS lub użyj klasycznej rejestracji.');
                setButtonDisabled(true);
                return false;
            }
            setButtonDisabled(false);
            return true;
        };

        const redirectToProfile = (payload) => {
            const target = buildNicknamePath(payload.profileToken ?? profileToken);
            window.location.href = toAbsoluteUrl(target);
        };

        const runRegistration = async () => {
            if (registrationInProgress) {
                return;
            }
            if (!ensureAvailability()) {
                return;
            }

            registrationInProgress = true;
            setError('');
            startSpinner();
            setButtonDisabled(true);
            try {
                const finish = await performWebauthnRegistration();
                if (!finish) {
                    throw new Error('Nie udało się ukończyć rejestracji.');
                }
                setStatus('Rejestracja zakończona', 'Przenosimy Cię do konfiguracji profilu…');
                redirectToProfile(finish);
            } catch (error) {
                console.error(error);
                if (error?.payload?.csrf) {
                    updateCsrf(error.payload.csrf);
                }
                if (error?.name === 'NotAllowedError' || error?.name === 'AbortError') {
                    setError('Rejestracja Windows Hello została anulowana.');
                } else {
                    setError(error?.message || 'Nie udało się ukończyć rejestracji.');
                }
                setStatus('Rejestracja nie powiodła się', 'Spróbuj ponownie lub wróć do wyboru metody.');
                hasAttempted = true;
                updateButtonLabel();
            } finally {
                stopSpinner();
                setButtonDisabled(false);
                registrationInProgress = false;
            }
        };

        updateButtonLabel();
        if (!ensureAvailability()) {
            return;
        }

        actionButton?.addEventListener('click', (event) => {
            event.preventDefault();
            runRegistration();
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

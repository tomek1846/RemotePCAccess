(() => {
    const body = document.body;
    if (!body || !body.classList.contains('profile-page')) {
        return;
    }

    const rawBasePath = body.dataset.baseUrl || '';
    const basePath = (() => {
        if (!rawBasePath || rawBasePath === '/') {
            return '';
        }
        return rawBasePath.replace(/\/+$/, '');
    })();

    let csrfToken = body.dataset.csrf || '';

    const setCsrf = (value) => {
        if (typeof value === 'string' && value) {
            csrfToken = value;
            body.dataset.csrf = value;
        }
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

    const handleResponseCsrf = (data) => {
        if (data && typeof data === 'object' && typeof data.csrf === 'string') {
            setCsrf(data.csrf);
        }
    };

    const requestJson = async (path, payload = {}, options = {}) => {
        const response = await fetch(toAbsoluteUrl(path), {
            method: options.method || 'POST',
            headers: {
                'Content-Type': 'application/json',
                ...options.headers,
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
        if (data) {
            handleResponseCsrf(data);
        }
        if (!response.ok) {
            const message = data?.message || 'Wystąpił nieoczekiwany błąd.';
            const error = new Error(message);
            error.response = data;
            error.status = response.status;
            throw error;
        }
        return data;
    };

    const showFeedback = (element, message, type = 'success') => {
        if (!element) {
            return;
        }
        element.textContent = message || '';
        element.dataset.state = type;
        element.hidden = !message;
    };

    const clearFeedback = (element) => {
        if (!element) {
            return;
        }
        element.textContent = '';
        element.removeAttribute('data-state');
        element.hidden = true;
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

    const bufferEncode = (value) => {
        const bytes = new Uint8Array(value);
        let binary = '';
        bytes.forEach((byte) => {
            binary += String.fromCharCode(byte);
        });
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
    };

    const credentialToJSON = (credential) => {
        if (!credential) {
            return null;
        }
        const response = credential.response || {};
        const clientDataJSON = response.clientDataJSON ? bufferEncode(response.clientDataJSON) : null;
        const attestationObject = response.attestationObject ? bufferEncode(response.attestationObject) : null;
        const authenticatorData = response.authenticatorData ? bufferEncode(response.authenticatorData) : null;
        const signature = response.signature ? bufferEncode(response.signature) : null;
        const userHandle = response.userHandle ? bufferEncode(response.userHandle) : null;
        const transports = credential.response?.getTransports?.();
        return {
            id: credential.id,
            type: credential.type,
            rawId: bufferEncode(credential.rawId),
            clientDataJSON,
            attestationObject,
            authenticatorData,
            signature,
            userHandle,
            transports,
        };
    };

    const preparePublicKeyOptions = (options) => {
        if (!options || typeof options !== 'object') {
            return null;
        }
        const publicKey = options.publicKey || options;
        if (!publicKey) {
            return null;
        }
        const prepared = { ...publicKey };
        if (prepared.challenge) {
            prepared.challenge = bufferDecode(prepared.challenge);
        }
        if (prepared.user && prepared.user.id) {
            prepared.user = { ...prepared.user, id: bufferDecode(prepared.user.id) };
        }
        if (Array.isArray(prepared.allowCredentials)) {
            prepared.allowCredentials = prepared.allowCredentials.map((cred) => ({
                ...cred,
                id: bufferDecode(cred.id),
            }));
        }
        if (Array.isArray(prepared.excludeCredentials)) {
            prepared.excludeCredentials = prepared.excludeCredentials.map((cred) => ({
                ...cred,
                id: bufferDecode(cred.id),
            }));
        }
        return { publicKey: prepared };
    };

    const ensureWebAuthnSupport = () => {
        if (typeof window.PublicKeyCredential === 'undefined') {
            throw new Error('Przeglądarka nie obsługuje kluczy bezpieczeństwa.');
        }
    };

    const startAssertion = async () => {
        ensureWebAuthnSupport();
        const data = await requestJson('API/profile/start_assertion.php', { csrf: csrfToken });
        const options = preparePublicKeyOptions(data.options);
        if (!options) {
            throw new Error('Nie udało się przygotować danych logowania.');
        }
        const credential = await navigator.credentials.get(options);
        return credentialToJSON(credential);
    };

    const startRegistration = async () => {
        ensureWebAuthnSupport();
        const data = await requestJson('API/profile/start_key_registration.php', { csrf: csrfToken });
        const options = preparePublicKeyOptions(data.options);
        if (!options) {
            throw new Error('Nie udało się przygotować danych rejestracji.');
        }
        const credential = await navigator.credentials.create(options);
        return credentialToJSON(credential);
    };

    const scrollSpy = () => {
        const links = Array.from(document.querySelectorAll('.profile__nav-link'));
        if (!links.length) {
            return;
        }
        const sections = links
            .map((link) => document.querySelector(link.getAttribute('href')))
            .filter(Boolean);
        const activate = (target) => {
            links.forEach((link) => {
                if (link.getAttribute('href') === `#${target.id}`) {
                    link.classList.add('is-active');
                } else {
                    link.classList.remove('is-active');
                }
            });
        };
        const observer = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    activate(entry.target);
                }
            });
        }, { rootMargin: '-40% 0px -40% 0px', threshold: 0.1 });
        sections.forEach((section) => observer.observe(section));
        links.forEach((link) => {
            link.addEventListener('click', (event) => {
                event.preventDefault();
                const target = document.querySelector(link.getAttribute('href'));
                if (target) {
                    target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            });
        });
    };

    const updateAccountName = (value) => {
        const node = document.querySelector('[data-account-name]');
        if (node && typeof value === 'string' && value) {
            node.textContent = value;
        }
    };

    const handleProfileForm = () => {
        const form = document.querySelector('[data-profile-form]');
        if (!form) {
            return;
        }
        const feedback = form.querySelector('[data-profile-feedback]');
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            clearFeedback(feedback);
            const formData = new FormData(form);
            const payload = {
                csrf: csrfToken,
                nickname: formData.get('nickname'),
                first_name: formData.get('first_name'),
                last_name: formData.get('last_name'),
                discord: formData.get('discord'),
                website: formData.get('website'),
                bio: formData.get('bio'),
            };
            try {
                const data = await requestJson('API/profile/update_profile.php', payload);
                showFeedback(feedback, 'Zaktualizowano dane profilu.', 'success');
                updateAccountName(data?.account?.nickname || payload.nickname || '');
            } catch (error) {
                showFeedback(feedback, error.message, 'error');
            }
        });
    };

    const updateAvatarPreview = (url) => {
        const container = document.querySelector('[data-avatar-preview]');
        if (!container) {
            return;
        }
        container.innerHTML = '';
        if (url) {
            const img = document.createElement('img');
            img.src = url;
            img.alt = 'Avatar użytkownika';
            container.appendChild(img);
        } else {
            const placeholder = document.createElement('span');
            placeholder.className = 'profile-avatar__placeholder';
            placeholder.textContent = (body.dataset.initial || 'U').slice(0, 1).toUpperCase();
            container.appendChild(placeholder);
        }
    };

    const handleAvatarForm = () => {
        const form = document.querySelector('[data-avatar-form]');
        if (!form) {
            return;
        }
        const feedback = form.querySelector('[data-avatar-feedback]');
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            clearFeedback(feedback);
            const formData = new FormData(form);
            formData.append('csrf', csrfToken);
            try {
                const response = await fetch(toAbsoluteUrl('API/profile/upload_avatar.php'), {
                    method: 'POST',
                    body: formData,
                });
                const data = await response.json();
                handleResponseCsrf(data);
                if (!response.ok) {
                    throw new Error(data?.message || 'Nie udało się zapisać avatara.');
                }
                updateAvatarPreview(data.avatar_url || null);
                showFeedback(feedback, 'Avatar został zaktualizowany.', 'success');
            } catch (error) {
                showFeedback(feedback, error.message, 'error');
            }
        });
        const removeButton = form.querySelector('[data-avatar-remove]');
        if (removeButton) {
            removeButton.addEventListener('click', async (event) => {
                event.preventDefault();
                clearFeedback(feedback);
                try {
                    await requestJson('API/profile/remove_avatar.php', { csrf: csrfToken });
                    updateAvatarPreview(null);
                    showFeedback(feedback, 'Avatar został usunięty.', 'success');
                } catch (error) {
                    showFeedback(feedback, error.message, 'error');
                }
            });
        }
    };

    const handleEmailForm = () => {
        const form = document.querySelector('[data-email-form]');
        if (!form) {
            return;
        }
        const feedback = form.querySelector('[data-email-feedback]');
        const passwordInput = form.querySelector('input[name="password"]');
        const emailInput = form.querySelector('input[name="email"]');
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            clearFeedback(feedback);
            const email = emailInput?.value || '';
            const password = passwordInput?.value || '';
            if (!password) {
                showFeedback(feedback, 'Wprowadź hasło lub użyj Windows Hello.', 'error');
                return;
            }
            try {
                await requestJson('API/profile/update_email.php', {
                    csrf: csrfToken,
                    email,
                    password,
                });
                showFeedback(feedback, 'Adres e-mail został zaktualizowany.', 'success');
                passwordInput.value = '';
            } catch (error) {
                showFeedback(feedback, error.message, 'error');
            }
        });
        const helloButton = form.querySelector('[data-email-webauthn]');
        if (helloButton) {
            helloButton.addEventListener('click', async (event) => {
                event.preventDefault();
                clearFeedback(feedback);
                try {
                    const credential = await startAssertion();
                    await requestJson('API/profile/update_email.php', {
                        csrf: csrfToken,
                        email: emailInput?.value || '',
                        credential,
                    });
                    showFeedback(feedback, 'Adres e-mail został zaktualizowany przy użyciu Windows Hello.', 'success');
                    if (passwordInput) {
                        passwordInput.value = '';
                    }
                } catch (error) {
                    showFeedback(feedback, error.message, 'error');
                }
            });
        }
    };

    const handlePasswordForm = () => {
        const form = document.querySelector('[data-password-form]');
        if (!form) {
            return;
        }
        const feedback = form.querySelector('[data-password-feedback]');
        const currentPasswordInput = form.querySelector('input[name="current_password"]');
        const newPasswordInput = form.querySelector('input[name="new_password"]');
        const confirmPasswordInput = form.querySelector('input[name="confirm_password"]');
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            clearFeedback(feedback);
            const payload = {
                csrf: csrfToken,
                current_password: currentPasswordInput?.value || '',
                new_password: newPasswordInput?.value || '',
                confirm_password: confirmPasswordInput?.value || '',
            };
            try {
                await requestJson('API/profile/update_password.php', payload);
                showFeedback(feedback, 'Hasło zostało zaktualizowane.', 'success');
                if (currentPasswordInput) currentPasswordInput.value = '';
                if (newPasswordInput) newPasswordInput.value = '';
                if (confirmPasswordInput) confirmPasswordInput.value = '';
                body.dataset.hasPassword = '1';
                const wrapper = form.querySelector('[data-current-password-wrapper]');
                if (wrapper) {
                    wrapper.classList.remove('is-hidden');
                }
            } catch (error) {
                showFeedback(feedback, error.message, 'error');
            }
        });
        const helloButton = form.querySelector('[data-password-webauthn]');
        if (helloButton) {
            helloButton.addEventListener('click', async (event) => {
                event.preventDefault();
                clearFeedback(feedback);
                try {
                    const credential = await startAssertion();
                    await requestJson('API/profile/update_password.php', {
                        csrf: csrfToken,
                        credential,
                        new_password: newPasswordInput?.value || '',
                        confirm_password: confirmPasswordInput?.value || '',
                    });
                    showFeedback(feedback, 'Hasło zostało zaktualizowane przy użyciu Windows Hello.', 'success');
                    if (currentPasswordInput) currentPasswordInput.value = '';
                    if (newPasswordInput) newPasswordInput.value = '';
                    if (confirmPasswordInput) confirmPasswordInput.value = '';
                    body.dataset.hasPassword = '1';
                    const wrapper = form.querySelector('[data-current-password-wrapper]');
                    if (wrapper) {
                        wrapper.classList.remove('is-hidden');
                    }
                } catch (error) {
                    showFeedback(feedback, error.message, 'error');
                }
            });
        }
    };

    const handleKeyManagement = () => {
        const container = document.querySelector('[data-security-keys]');
        const feedback = document.querySelector('[data-key-feedback]');
        const addButton = document.querySelector('[data-key-add]');
        const nameInput = document.querySelector('input[name="key_name"]');
        if (!container || !addButton) {
            return;
        }
        const updateListEmptyState = () => {
            if (!container.querySelector('.security-keys__list') || !container.querySelectorAll('.security-keys__item').length) {
                container.innerHTML = '<p class="muted">Nie dodano jeszcze żadnych kluczy bezpieczeństwa.</p>';
            }
        };
        container.addEventListener('click', async (event) => {
            const target = event.target;
            if (!(target instanceof HTMLElement)) {
                return;
            }
            if (!target.matches('[data-key-remove]')) {
                return;
            }
            const item = target.closest('.security-keys__item');
            if (!item) {
                return;
            }
            const keyId = parseInt(item.dataset.keyId || '0', 10);
            if (!Number.isInteger(keyId) || keyId <= 0) {
                return;
            }
            if (!window.confirm('Czy na pewno chcesz usunąć ten klucz bezpieczeństwa?')) {
                return;
            }
            clearFeedback(feedback);
            try {
                await requestJson('API/profile/remove_key.php', { csrf: csrfToken, id: keyId });
                item.remove();
                const currentCount = parseInt(body.dataset.keyCount || '0', 10) || 0;
                body.dataset.keyCount = Math.max(0, currentCount - 1).toString();
                showFeedback(feedback, 'Klucz bezpieczeństwa został usunięty.', 'success');
                updateListEmptyState();
            } catch (error) {
                showFeedback(feedback, error.message, 'error');
            }
        });
        addButton.addEventListener('click', async (event) => {
            event.preventDefault();
            clearFeedback(feedback);
            try {
                const credential = await startRegistration();
                const name = nameInput?.value || '';
                const data = await requestJson('API/profile/finish_key_registration.php', {
                    csrf: csrfToken,
                    credential,
                    name,
                });
                let list = container.querySelector('.security-keys__list');
                if (!list) {
                    container.innerHTML = '';
                    list = document.createElement('ul');
                    list.className = 'security-keys__list';
                    container.appendChild(list);
                }
                const li = document.createElement('li');
                li.className = 'security-keys__item';
                li.dataset.keyId = data?.credential?.id || '';
                const label = data?.credential?.name || name || 'Klucz bezpieczeństwa';
                const meta = data?.credential?.created_at ? `<span class="muted">dodano ${data.credential.created_at}</span>` : '';
                li.innerHTML = `<div><strong>${label}</strong>${meta}</div><button type="button" class="btn btn--ghost btn--small" data-key-remove>Usuń</button>`;
                list.appendChild(li);
                body.dataset.keyCount = (parseInt(body.dataset.keyCount || '0', 10) + 1).toString();
                if (nameInput) {
                    nameInput.value = '';
                }
                showFeedback(feedback, 'Nowy klucz bezpieczeństwa został dodany.', 'success');
            } catch (error) {
                showFeedback(feedback, error.message, 'error');
            }
        });
    };

    const updateTotpStatus = (enabled, label, enabledAt) => {
        const status = document.querySelector('[data-totp-status]');
        const disableButton = document.querySelector('[data-totp-disable]');
        if (disableButton) {
            disableButton.disabled = !enabled;
        }
        if (status) {
            if (enabled) {
                status.innerHTML = `<p><strong>2FA jest włączone.</strong>${enabledAt ? ` Aktywne od ${enabledAt}.` : ''}</p>` + (label ? `<p class="muted">Etykieta: ${label}</p>` : '');
            } else {
                status.innerHTML = '<p><strong>2FA jest wyłączone.</strong> Zalecamy włączenie weryfikacji dwuetapowej.</p>';
            }
        }
        body.dataset.totpEnabled = enabled ? '1' : '0';
    };

    const handleTotp = () => {
        const form = document.querySelector('[data-totp-form]');
        if (!form) {
            return;
        }
        const feedback = form.querySelector('[data-totp-feedback]');
        const passwordInput = form.querySelector('input[name="password"]');
        const labelInput = form.querySelector('input[name="label"]');
        const secretBox = form.querySelector('[data-totp-secret]');
        const secretValue = form.querySelector('[data-totp-secret-value]');
        const secretLink = form.querySelector('[data-totp-uri]');
        const generateButton = form.querySelector('[data-totp-generate]');
        const disableButton = form.querySelector('[data-totp-disable]');
        const helloButton = form.querySelector('[data-totp-webauthn]');

        const performGenerate = async (extra = {}) => {
            clearFeedback(feedback);
            const payload = {
                csrf: csrfToken,
                password: passwordInput?.value || '',
                label: labelInput?.value || '',
                ...extra,
            };
            const data = await requestJson('API/profile/generate_totp.php', payload);
            if (secretBox) {
                secretBox.hidden = false;
            }
            if (secretValue) {
                secretValue.textContent = data.secret;
            }
            if (secretLink) {
                secretLink.href = data.uri;
            }
            updateTotpStatus(true, data.label, data.profile?.totp_enabled_at || null);
            showFeedback(feedback, 'Nowy sekret 2FA został wygenerowany. Zeskanuj kod w aplikacji uwierzytelniającej.', 'success');
            if (passwordInput) {
                passwordInput.value = '';
            }
        };

        if (generateButton) {
            generateButton.addEventListener('click', async (event) => {
                event.preventDefault();
                try {
                    await performGenerate();
                } catch (error) {
                    showFeedback(feedback, error.message, 'error');
                }
            });
        }
        if (helloButton) {
            helloButton.addEventListener('click', async (event) => {
                event.preventDefault();
                try {
                    const credential = await startAssertion();
                    await performGenerate({ credential });
                } catch (error) {
                    showFeedback(feedback, error.message, 'error');
                }
            });
        }
        if (disableButton) {
            disableButton.addEventListener('click', async (event) => {
                event.preventDefault();
                clearFeedback(feedback);
                try {
                    const payload = {
                        csrf: csrfToken,
                        password: passwordInput?.value || '',
                    };
                    if (!payload.password) {
                        const credential = await startAssertion();
                        payload.credential = credential;
                    }
                    await requestJson('API/profile/disable_totp.php', payload);
                    updateTotpStatus(false, null, null);
                    if (secretBox) {
                        secretBox.hidden = true;
                    }
                    if (secretValue) {
                        secretValue.textContent = '';
                    }
                    if (secretLink) {
                        secretLink.removeAttribute('href');
                    }
                    showFeedback(feedback, 'Weryfikacja dwuetapowa została wyłączona.', 'success');
                } catch (error) {
                    showFeedback(feedback, error.message, 'error');
                }
            });
        }
    };

    const handleComputerManagement = () => {
        const form = document.querySelector('[data-token-form]');
        const feedback = form?.querySelector('[data-token-feedback]');
        const computersCard = document.querySelector('[data-computers-card]');
        const listFeedback = computersCard?.querySelector('[data-computers-feedback]');

        const getList = () => computersCard?.querySelector('[data-computer-list]') ?? null;
        const getEmptyState = () => computersCard?.querySelector('[data-computers-empty]') ?? null;

        const ensureList = () => {
            let list = getList();
            if (!list && computersCard) {
                list = document.createElement('ul');
                list.className = 'computer-list';
                list.dataset.computerList = '';
                const insertBefore = listFeedback && listFeedback.parentElement === computersCard ? listFeedback : null;
                if (insertBefore) {
                    computersCard.insertBefore(list, insertBefore);
                } else {
                    computersCard.appendChild(list);
                }
            }

            return list;
        };

        const showEmptyState = () => {
            if (!computersCard) {
                return;
            }
            let empty = getEmptyState();
            if (!empty) {
                empty = document.createElement('p');
                empty.className = 'muted';
                empty.dataset.computersEmpty = '';
                empty.textContent = 'Nie przypisano jeszcze żadnych komputerów do tego konta.';
                const insertBefore = listFeedback && listFeedback.parentElement === computersCard ? listFeedback : null;
                if (insertBefore) {
                    computersCard.insertBefore(empty, insertBefore);
                } else {
                    computersCard.appendChild(empty);
                }
            }
            empty.hidden = false;
        };

        const hideEmptyState = () => {
            const empty = getEmptyState();
            if (empty) {
                empty.remove();
            }
        };

        if (form) {
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                clearFeedback(feedback);
                const formData = new FormData(form);
                const token = (formData.get('token') || '').toString().trim();
                if (!token) {
                    showFeedback(feedback, 'Podaj token komputera.', 'error');
                    return;
                }
                try {
                    const data = await requestJson('API/auth/add_token.php', {
                        csrf: csrfToken,
                        token,
                    });
                    if (form.querySelector('input[name="token"]')) {
                        form.querySelector('input[name="token"]').value = '';
                    }
                    showFeedback(feedback, 'Komputer został dodany do konta.', 'success');
                    if (data?.agent) {
                        hideEmptyState();
                        const list = ensureList();
                        if (!list) {
                            window.location.reload();
                            return;
                        }
                        const item = document.createElement('li');
                        item.className = 'computer-list__item';
                        item.dataset.applicationId = data.agent.application_id || '';
                        const displayName = data.agent.computer_name || data.agent.hostname || 'Nowy komputer';
                        item.innerHTML = `<div><strong>${displayName}</strong><span class="muted">ID: ${data.agent.application_id}</span><span class="status-chip status-chip--unknown">Nowy</span></div><button type="button" class="btn btn--ghost btn--small" data-remove-computer>Usuń</button>`;
                        list.appendChild(item);
                    }
                } catch (error) {
                    showFeedback(feedback, error.message, 'error');
                }
            });
        }

        if (computersCard) {
            computersCard.addEventListener('click', async (event) => {
                const target = event.target;
                if (!(target instanceof HTMLElement) || !target.matches('[data-remove-computer]')) {
                    return;
                }
                const item = target.closest('[data-application-id]');
                if (!item) {
                    return;
                }
                const appId = item.dataset.applicationId || '';
                if (!appId) {
                    return;
                }
                if (!window.confirm('Czy na pewno chcesz usunąć ten komputer z konta?')) {
                    return;
                }
                clearFeedback(listFeedback);
                try {
                    await requestJson('API/profile/remove_computer.php', {
                        csrf: csrfToken,
                        application_id: appId,
                    });
                    item.remove();
                    showFeedback(listFeedback, 'Komputer został usunięty z konta.', 'success');
                    const list = getList();
                    if (!list || !list.querySelectorAll('.computer-list__item').length) {
                        if (list) {
                            list.remove();
                        }
                        showEmptyState();
                    }
                } catch (error) {
                    showFeedback(listFeedback, error.message, 'error');
                }
            });
        }
    };

    scrollSpy();
    handleProfileForm();
    handleAvatarForm();
    handleEmailForm();
    handlePasswordForm();
    handleKeyManagement();
    handleTotp();
    handleComputerManagement();
})();

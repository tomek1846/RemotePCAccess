(() => {
    const script = document.currentScript;
    const initialCsrf = script?.dataset?.csrf || '';
    const body = document.body;
    const rawBase = body?.dataset?.baseUrl || '';
    const toAbsoluteUrl = (path = '') => {
        if (!path) {
            return rawBase || '/';
        }
        if (/^[a-z]+:/i.test(path) || path.startsWith('//')) {
            return path;
        }
        const normalized = path.replace(/^\/+/, '');
        if (!rawBase || rawBase === '/') {
            return `/${normalized}`;
        }
        return `${rawBase.replace(/\/+$/, '')}/${normalized}`;
    };

    let csrfToken = initialCsrf || body?.dataset?.csrf || '';
    const updateCsrfToken = (value) => {
        if (typeof value === 'string' && value) {
            csrfToken = value;
            if (body) {
                body.dataset.csrf = value;
            }
        }
    };

    const toastContainer = document.createElement('div');
    toastContainer.className = 'profile-toast-container';
    document.body.appendChild(toastContainer);

    const showToast = (message, type = 'info') => {
        if (!message) {
            return;
        }
        const item = document.createElement('div');
        item.className = `profile-toast profile-toast--${type}`;
        item.textContent = message;
        toastContainer.appendChild(item);
        window.setTimeout(() => {
            item.classList.add('is-visible');
        }, 10);
        window.setTimeout(() => {
            item.classList.remove('is-visible');
            window.setTimeout(() => {
                item.remove();
            }, 300);
        }, 5000);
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

    const bufferEncode = (buffer) => {
        if (!buffer) {
            return '';
        }
        const bytes = buffer instanceof ArrayBuffer ? new Uint8Array(buffer) : new Uint8Array(buffer.buffer);
        let binary = '';
        for (let i = 0; i < bytes.byteLength; i += 1) {
            binary += String.fromCharCode(bytes[i]);
        }
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
    };

    const prepareRequestOptions = (options = {}) => {
        if (!options || typeof options !== 'object') {
            return options;
        }
        const prepared = { ...options };
        if (prepared.challenge) {
            prepared.challenge = bufferDecode(prepared.challenge);
        }
        if (Array.isArray(prepared.allowCredentials)) {
            prepared.allowCredentials = prepared.allowCredentials.map((credential) => ({
                ...credential,
                id: bufferDecode(credential.id),
            }));
        }
        return prepared;
    };

    const prepareCreationOptions = (options = {}) => {
        if (!options || typeof options !== 'object') {
            return options;
        }
        const prepared = { ...options };
        if (prepared.challenge) {
            prepared.challenge = bufferDecode(prepared.challenge);
        }
        if (prepared.user?.id) {
            prepared.user = { ...prepared.user, id: bufferDecode(prepared.user.id) };
        }
        if (Array.isArray(prepared.excludeCredentials)) {
            prepared.excludeCredentials = prepared.excludeCredentials.map((item) => ({
                ...item,
                id: bufferDecode(item.id),
            }));
        }
        return prepared;
    };

    const postJson = async (url, payload) => {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify(payload || {}),
        });
        const data = await response.json();
        if (data?.csrf) {
            updateCsrfToken(data.csrf);
        }
        return { ok: response.ok, status: response.status, data };
    };

    const reauthStartUrl = toAbsoluteUrl(body?.dataset?.reauthStart || 'API/account/reauth_start.php');
    const reauthFinishUrl = toAbsoluteUrl(body?.dataset?.reauthFinish || 'API/account/reauth_finish.php');
    const securityStartUrl = toAbsoluteUrl(body?.dataset?.securityStart || 'API/account/start_security_key.php');
    const securityFinishUrl = toAbsoluteUrl(body?.dataset?.securityFinish || 'API/account/finish_security_key.php');
    const securityRemoveUrl = toAbsoluteUrl(body?.dataset?.securityRemove || 'API/account/remove_security_key.php');

    const markReauthenticated = () => {
        if (body) {
            body.dataset.reauthenticated = 'true';
        }
    };

    const isReauthenticated = () => body?.dataset?.reauthenticated === 'true';

    const reauthenticateWithWebAuthn = async () => {
        if (!window.PublicKeyCredential) {
            showToast('Twoja przeglądarka nie obsługuje WebAuthn.', 'error');
            return false;
        }
        const start = await postJson(reauthStartUrl, {
            csrf: csrfToken,
            method: 'webauthn',
        });
        if (!start.ok || !start.data?.success) {
            showToast(start.data?.message || 'Nie udało się rozpocząć potwierdzenia.', 'error');
            return false;
        }
        const options = prepareRequestOptions(start.data.options?.publicKey || start.data.options || {});
        let assertion;
        try {
            assertion = await navigator.credentials.get({ publicKey: options });
        } catch (error) {
            showToast(error?.message || 'Uwierzytelnianie Windows Hello zostało przerwane.', 'error');
            return false;
        }
        const credentialPayload = {
            id: bufferEncode(assertion.rawId),
            clientDataJSON: bufferEncode(assertion.response.clientDataJSON),
            authenticatorData: bufferEncode(assertion.response.authenticatorData),
            signature: bufferEncode(assertion.response.signature),
            userHandle: assertion.response.userHandle ? bufferEncode(assertion.response.userHandle) : null,
            transports: assertion.response.getTransports ? assertion.response.getTransports() : undefined,
        };
        const finish = await postJson(reauthFinishUrl, {
            method: 'webauthn',
            credential: credentialPayload,
            csrf: start.data?.csrf || csrfToken,
        });
        if (!finish.ok || !finish.data?.success) {
            showToast(finish.data?.message || 'Nie udało się potwierdzić tożsamości.', 'error');
            return false;
        }
        markReauthenticated();
        showToast('Tożsamość potwierdzona.', 'success');
        return true;
    };

    const ensureReauthenticated = async () => {
        if (isReauthenticated()) {
            return true;
        }
        const result = await reauthenticateWithWebAuthn();
        return result;
    };

    const renderSecurityKeys = (credentials = []) => {
        const container = document.querySelector('[data-security-keys]');
        if (!container) {
            return;
        }
        container.innerHTML = '';
        if (!Array.isArray(credentials) || credentials.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'profile-empty';
            empty.textContent = 'Nie dodano jeszcze żadnych kluczy bezpieczeństwa.';
            container.appendChild(empty);
            return;
        }
        const list = document.createElement('ul');
        list.className = 'profile-list';
        credentials.forEach((credential) => {
            const item = document.createElement('li');
            item.className = 'profile-list__item';
            const name = document.createElement('span');
            name.className = 'profile-list__name';
            name.textContent = credential.name || 'Windows Hello';
            const meta = document.createElement('span');
            meta.className = 'profile-list__meta';
            const rawId = credential.credential_id || credential.credentialId || credential.id || '';
            let preview = '';
            if (rawId instanceof ArrayBuffer) {
                preview = bufferEncode(rawId);
            } else if (ArrayBuffer.isView(rawId)) {
                preview = bufferEncode(rawId.buffer);
            } else if (typeof rawId === 'string') {
                try {
                    const encoder = new TextEncoder();
                    preview = bufferEncode(encoder.encode(rawId));
                } catch (error) {
                    preview = btoa(rawId).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
                }
            } else {
                preview = String(rawId);
            }
            meta.textContent = `ID: ${preview.slice(0, 16)}...`;
            const removeButton = document.createElement('button');
            removeButton.type = 'button';
            removeButton.className = 'btn btn--ghost btn--small';
            removeButton.dataset.removeSecurityKey = String(credential.id || credential.credential_id);
            removeButton.textContent = 'Usuń';
            removeButton.addEventListener('click', () => handleRemoveSecurityKey(removeButton.dataset.removeSecurityKey));
            item.appendChild(name);
            item.appendChild(meta);
            item.appendChild(removeButton);
            list.appendChild(item);
        });
        container.appendChild(list);
    };

    const handleAddSecurityKey = async () => {
        if (!window.PublicKeyCredential) {
            showToast('Twoja przeglądarka nie obsługuje WebAuthn.', 'error');
            return;
        }
        const reauthOk = await ensureReauthenticated();
        if (!reauthOk) {
            return;
        }
        const start = await postJson(securityStartUrl, { csrf: csrfToken });
        if (!start.ok || !start.data?.success) {
            showToast(start.data?.message || 'Nie udało się rozpocząć dodawania klucza.', 'error');
            return;
        }
        const label = window.prompt('Podaj nazwę klucza bezpieczeństwa', 'Windows Hello');
        const options = prepareCreationOptions(start.data.options?.publicKey || start.data.options || {});
        let credential;
        try {
            credential = await navigator.credentials.create({ publicKey: options });
        } catch (error) {
            showToast(error?.message || 'Nie udało się dodać klucza bezpieczeństwa.', 'error');
            return;
        }
        const attestation = {
            id: bufferEncode(credential.rawId),
            type: credential.type,
            response: {
                clientDataJSON: bufferEncode(credential.response.clientDataJSON),
                attestationObject: bufferEncode(credential.response.attestationObject),
            },
            transports: credential.response.getTransports ? credential.response.getTransports() : undefined,
        };
        const finish = await postJson(securityFinishUrl, {
            credential: attestation,
            label: label || 'Windows Hello',
            csrf: start.data?.csrf || csrfToken,
        });
        if (!finish.ok || !finish.data?.success) {
            showToast(finish.data?.message || 'Nie udało się zapisać klucza bezpieczeństwa.', 'error');
            return;
        }
        renderSecurityKeys(finish.data.credentials || []);
        showToast('Dodano nowy klucz bezpieczeństwa.', 'success');
    };

    const handleRemoveSecurityKey = async (id) => {
        const credentialId = Number(id || 0);
        if (!credentialId) {
            return;
        }
        const reauthOk = await ensureReauthenticated();
        if (!reauthOk) {
            return;
        }
        const response = await postJson(securityRemoveUrl, {
            credentialId,
            csrf: csrfToken,
        });
        if (!response.ok || !response.data?.success) {
            showToast(response.data?.message || 'Nie udało się usunąć klucza bezpieczeństwa.', 'error');
            return;
        }
        renderSecurityKeys(response.data.credentials || []);
        showToast('Klucz bezpieczeństwa został usunięty.', 'success');
    };

    const registerEventHandlers = () => {
        document.querySelectorAll('[data-action="webauthn-reauth"]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                reauthenticateWithWebAuthn();
            });
        });

        const addKeyButton = document.querySelector('[data-add-security-key]');
        if (addKeyButton) {
            addKeyButton.addEventListener('click', (event) => {
                event.preventDefault();
                handleAddSecurityKey();
            });
        }

        document.querySelectorAll('[data-remove-security-key]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                handleRemoveSecurityKey(button.dataset.removeSecurityKey);
            });
        });
    };

    registerEventHandlers();
})();

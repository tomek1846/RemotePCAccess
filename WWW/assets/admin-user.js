(() => {
    const pageRoot = document.querySelector('[data-admin-page="admin-user-detail"]');
    if (!pageRoot) {
        return;
    }

    const adminAvatarInput = pageRoot.querySelector('[data-admin-avatar-input]');
    const adminAvatarTargets = Array.from(pageRoot.querySelectorAll('[data-admin-avatar-target]'));

    if (adminAvatarInput && adminAvatarTargets.length) {
        const applyAvatarState = (target, url, initial) => {
            if (!target) {
                return;
            }
            const image = target.querySelector('[data-avatar-image]');
            const fallback = target.querySelector('[data-avatar-initial]');
            if (typeof initial === 'string' && fallback) {
                fallback.textContent = initial;
            }
            if (image) {
                if (url) {
                    image.src = url;
                    image.removeAttribute('hidden');
                } else {
                    image.setAttribute('hidden', '');
                }
            }
            if (fallback) {
                if (url) {
                    fallback.setAttribute('hidden', '');
                } else {
                    fallback.removeAttribute('hidden');
                }
            }
        };

        const restoreOriginalAvatar = () => {
            adminAvatarTargets.forEach((target) => {
                const { avatarOriginalUrl = '', avatarOriginalInitial = '' } = target.dataset;
                applyAvatarState(target, avatarOriginalUrl, avatarOriginalInitial);
            });
        };

        adminAvatarInput.addEventListener('change', () => {
            const files = adminAvatarInput.files;
            if (!files || files.length === 0) {
                restoreOriginalAvatar();
                return;
            }
            const [file] = files;
            if (!file) {
                restoreOriginalAvatar();
                return;
            }
            if (file.type && !file.type.startsWith('image/')) {
                restoreOriginalAvatar();
                return;
            }

            const reader = new FileReader();
            reader.addEventListener('error', () => {
                restoreOriginalAvatar();
            });
            reader.addEventListener('load', () => {
                const result = typeof reader.result === 'string' ? reader.result : '';
                if (!result) {
                    restoreOriginalAvatar();
                    return;
                }
                adminAvatarTargets.forEach((target) => {
                    applyAvatarState(target, result);
                });
            });
            reader.readAsDataURL(file);
        });
    }

    const timezoneField = pageRoot.querySelector('[data-timezone-field]');
    const timezoneLabel = pageRoot.querySelector('[data-timezone-label]');
    const timezoneDisplay = pageRoot.querySelector('[data-timezone-display]');

    try {
        const { timeZone } = Intl.DateTimeFormat().resolvedOptions();
        if (timeZone) {
            if (timezoneField) {
                timezoneField.value = timeZone;
            }
            if (timezoneLabel) {
                timezoneLabel.textContent = timeZone;
            }
            if (timezoneDisplay) {
                timezoneDisplay.textContent = timeZone;
            }
        }
    } catch (error) {
        /* Ignore timezone detection issues. */
    }

    const statusNode = pageRoot.querySelector('[data-passkey-status]');
    const csrfNode = pageRoot.querySelector('[data-passkey-csrf]');
    const registerButton = pageRoot.querySelector('[data-passkey-register]');
    const labelField = pageRoot.querySelector('[data-passkey-label]');

    const setStatus = (message, type) => {
        if (!statusNode) {
            return;
        }
        statusNode.textContent = message || '';
        statusNode.classList.toggle('is-error', type === 'error');
        statusNode.classList.toggle('is-success', type === 'success');
    };

    const clearStatus = () => setStatus('', '');

    const bufferDecode = (value) => {
        const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
        const pad = normalized.length % 4;
        const padded = pad ? normalized + '='.repeat(4 - pad) : normalized;
        const binary = atob(padded);
        const buffer = new ArrayBuffer(binary.length);
        const view = new Uint8Array(buffer);
        for (let i = 0; i < binary.length; i += 1) {
            view[i] = binary.charCodeAt(i);
        }
        return buffer;
    };

    const bufferEncode = (buffer) => {
        const view = new Uint8Array(buffer);
        let binary = '';
        for (let i = 0; i < view.byteLength; i += 1) {
            binary += String.fromCharCode(view[i]);
        }
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
    };

    const prepareCreateOptions = (options) => {
        const prepared = JSON.parse(JSON.stringify(options));
        if (prepared.publicKey) {
            prepared.publicKey.challenge = bufferDecode(prepared.publicKey.challenge);
            if (prepared.publicKey.user && prepared.publicKey.user.id) {
                prepared.publicKey.user.id = bufferDecode(prepared.publicKey.user.id);
            }
            if (Array.isArray(prepared.publicKey.excludeCredentials)) {
                prepared.publicKey.excludeCredentials = prepared.publicKey.excludeCredentials.map((credential) => ({
                    ...credential,
                    id: bufferDecode(credential.id),
                }));
            }
        }
        return prepared;
    };

    const registrationPayload = (credential, extra = {}) => ({
        id: credential.id,
        rawId: bufferEncode(credential.rawId),
        type: credential.type,
        response: {
            clientDataJSON: bufferEncode(credential.response.clientDataJSON),
            attestationObject: bufferEncode(credential.response.attestationObject),
            transports: credential.response.getTransports ? credential.response.getTransports() : [],
        },
        clientExtensionResults: credential.getClientExtensionResults ? credential.getClientExtensionResults() : {},
        ...extra,
    });

    const checkResponse = async (response) => {
        let data = null;
        try {
            data = await response.json();
        } catch (error) {
            data = null;
        }
        if (!response.ok) {
            const message = data?.error || `Błąd ${response.status}`;
            throw new Error(message);
        }
        return data || {};
    };

    const beginRegistration = async (csrf) => {
        const formData = new FormData();
        formData.append('csrf', csrf);
        formData.append('action', 'begin_passkey');
        const response = await fetch(window.location.href, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
            },
        });
        const payload = await checkResponse(response);
        if (!payload?.ok || !payload.options) {
            throw new Error(payload?.error || 'Nie udało się przygotować rejestracji PassKey.');
        }
        return payload.options;
    };

    const finishRegistration = async (csrf, credential, label) => {
        const payload = registrationPayload(credential, label ? { name: label } : {});
        const formData = new FormData();
        formData.append('csrf', csrf);
        formData.append('action', 'finish_passkey');
        formData.append('payload', JSON.stringify(payload));
        if (label) {
            formData.append('label', label);
        }
        const response = await fetch(window.location.href, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
            },
        });
        const result = await checkResponse(response);
        if (!result?.ok) {
            throw new Error(result?.error || 'Nie udało się zapisać klucza PassKey.');
        }
        return result;
    };

    if (!registerButton) {
        return;
    }

    const isSupported = !!(window.PublicKeyCredential && typeof window.PublicKeyCredential === 'function');
    if (!isSupported) {
        registerButton.disabled = true;
        registerButton.title = 'PassKey Login nie jest dostępne w tej przeglądarce.';
        setStatus('PassKey Login nie jest obsługiwane w tej przeglądarce.', 'error');
        return;
    }

    registerButton.addEventListener('click', async () => {
        if (registerButton.disabled) {
            return;
        }
        const csrf = csrfNode ? csrfNode.value : '';
        if (!csrf) {
            setStatus('Brak tokenu bezpieczeństwa. Odśwież stronę.', 'error');
            return;
        }
        clearStatus();
        registerButton.disabled = true;
        try {
            setStatus('Rozpoczynanie rejestracji klucza…', '');
            const options = await beginRegistration(csrf);
            const prepared = prepareCreateOptions(options);
            const credential = await navigator.credentials.create({ publicKey: prepared.publicKey });
            if (!credential) {
                throw new Error('Rejestracja klucza została anulowana.');
            }
            const label = labelField ? labelField.value.trim() : '';
            await finishRegistration(csrf, credential, label);
            if (labelField) {
                labelField.value = '';
            }
            setStatus('Nowy klucz bezpieczeństwa został dodany. Odświeżanie…', 'success');
            window.setTimeout(() => {
                window.location.reload();
            }, 1200);
        } catch (error) {
            if (error?.name === 'AbortError' || error?.name === 'NotAllowedError') {
                setStatus('Rejestracja PassKey została anulowana.', 'error');
            } else {
                setStatus(error?.message || 'Nie udało się dodać klucza bezpieczeństwa.', 'error');
            }
        } finally {
            registerButton.disabled = false;
        }
    });
})();

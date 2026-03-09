(() => {
    const body = document.body;
    const rawBase = body?.dataset?.baseUrl || '';
    const basePath = rawBase && rawBase !== '/' ? rawBase.replace(/\/+$/, '') : '';
    let currentCsrf = body?.dataset?.csrf || '';

    const toUrl = (path = '') => {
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

    const updateCsrf = (value) => {
        if (typeof value === 'string' && value) {
            currentCsrf = value;
            body?.setAttribute('data-csrf', value);
            document.querySelectorAll('input[name="csrf"]').forEach((input) => {
                /* eslint-disable-next-line no-param-reassign */
                input.value = value;
            });
        }
    };

    const fetchJson = async (path, options = {}) => {
        const { skipRedirectOn401 = false, headers = {}, body: requestBody, method = 'POST' } = options;
        const requestInit = {
            method,
            credentials: 'same-origin',
            headers: { ...headers },
        };
        if (requestBody !== undefined) {
            requestInit.body = requestBody;
        }

        const response = await fetch(toUrl(path), requestInit);
        if (response.status === 401 && !skipRedirectOn401) {
            window.location.href = toUrl('login.php');
            return null;
        }

        let data = null;
        try {
            data = await response.json();
        } catch (error) {
            data = null;
        }

        if (data && typeof data.csrf === 'string' && data.csrf) {
            updateCsrf(data.csrf);
        }

        if (!response.ok) {
            const error = new Error(data?.message || 'Żądanie nie powiodło się.');
            error.payload = data;
            throw error;
        }

        return data;
    };

    const profileAvatarInput = document.querySelector('[data-profile-avatar-input]');
    const profileAvatarTargets = Array.from(document.querySelectorAll('[data-profile-avatar-target]'));

    if (profileAvatarInput && profileAvatarTargets.length) {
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
            profileAvatarTargets.forEach((target) => {
                const { avatarOriginalUrl = '', avatarOriginalInitial = '' } = target.dataset;
                applyAvatarState(target, avatarOriginalUrl, avatarOriginalInitial);
            });
        };

        profileAvatarInput.addEventListener('change', () => {
            const files = profileAvatarInput.files;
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
                profileAvatarTargets.forEach((target) => {
                    applyAvatarState(target, result);
                });
            });
            reader.readAsDataURL(file);
        });
    }

    const profileBannerInput = document.querySelector('[data-profile-banner-input]');
    const profileBannerTargets = Array.from(document.querySelectorAll('[data-profile-banner-target]'));

    if (profileBannerInput && profileBannerTargets.length) {
        const applyBannerState = (target, url) => {
            if (!target) {
                return;
            }
            const image = target.querySelector('[data-banner-image]');
            const placeholder = target.querySelector('[data-banner-placeholder]');
            if (image) {
                if (url) {
                    image.src = url;
                    image.removeAttribute('hidden');
                } else {
                    image.setAttribute('hidden', '');
                }
            }
            if (placeholder) {
                if (url) {
                    placeholder.setAttribute('hidden', '');
                } else {
                    placeholder.removeAttribute('hidden');
                }
            }
        };

        const restoreOriginalBanner = () => {
            profileBannerTargets.forEach((target) => {
                const originalUrl = target.dataset?.bannerOriginalUrl || '';
                applyBannerState(target, originalUrl);
            });
        };

        profileBannerInput.addEventListener('change', () => {
            const { files } = profileBannerInput;
            if (!files || files.length === 0) {
                restoreOriginalBanner();
                return;
            }

            const [file] = files;
            if (!file) {
                restoreOriginalBanner();
                return;
            }

            if (file.type && !file.type.startsWith('image/')) {
                restoreOriginalBanner();
                return;
            }

            const reader = new FileReader();
            reader.addEventListener('error', () => {
                restoreOriginalBanner();
            });
            reader.addEventListener('load', () => {
                const result = typeof reader.result === 'string' ? reader.result : '';
                if (!result) {
                    restoreOriginalBanner();
                    return;
                }
                profileBannerTargets.forEach((target) => {
                    applyBannerState(target, result);
                });
            });
            reader.readAsDataURL(file);
        });
    }

    const sections = Array.from(document.querySelectorAll('[data-profile-section]'));
    const navButtons = Array.from(document.querySelectorAll('[data-profile-nav]'));
    const securityFeedbackNode = document.querySelector('[data-security-feedback]');
    const flashContainer = document.querySelector('[data-flash-container]');
    const flashMessageKeys = new Set();
    let activeFlash = null;
    let flashTransitionUntil = 0;

    const panelTokenPrefix = body?.dataset?.panelTokenPrefix || '';
    const panelTokenButton = document.querySelector('[data-panel-token-preview-button]');
    const panelTokenModal = document.querySelector('[data-panel-token-modal]');
    const panelTokenValueNode = panelTokenModal ? panelTokenModal.querySelector('[data-panel-token-value]') : null;
    const panelTokenDismissNodes = panelTokenModal ? Array.from(panelTokenModal.querySelectorAll('[data-panel-token-dismiss]')) : [];
    const handlePanelTokenKeydown = (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closePanelTokenModal();
        }
    };
    const closePanelTokenModal = () => {
        if (!panelTokenModal) {
            return;
        }
        if (!panelTokenModal.hasAttribute('hidden')) {
            panelTokenModal.setAttribute('hidden', '');
            document.removeEventListener('keydown', handlePanelTokenKeydown);
        }
    };
    const openPanelTokenModal = () => {
        if (!panelTokenModal || !panelTokenValueNode || !panelTokenPrefix) {
            if (panelTokenPrefix) {
                window.alert(`Pierwsze 8 znaków tokenu: ${panelTokenPrefix}`);
            }
            return;
        }
        panelTokenValueNode.textContent = panelTokenPrefix;
        panelTokenModal.removeAttribute('hidden');
        document.addEventListener('keydown', handlePanelTokenKeydown);
        window.setTimeout(() => {
            const focusTarget = panelTokenDismissNodes.find((node) => typeof node.focus === 'function');
            if (focusTarget) {
                focusTarget.focus();
            }
        }, 30);
    };
    if (panelTokenButton && panelTokenPrefix) {
        panelTokenButton.addEventListener('click', openPanelTokenModal);
    }
    panelTokenDismissNodes.forEach((node) => {
        node.addEventListener('click', closePanelTokenModal);
    });

    const panelTokenRevokeButton = document.querySelector('[data-panel-token-revoke]');
    if (panelTokenRevokeButton) {
        panelTokenRevokeButton.addEventListener('click', async () => {
            if (!window.confirm('Czy na pewno chcesz wylogować panel i unieważnić token?')) {
                return;
            }
            try {
                panelTokenRevokeButton.disabled = true;
                const response = await fetchJson('API/panel/logout.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ csrf: currentCsrf }),
                    skipRedirectOn401: true,
                });
                if (response?.success && typeof response.command === 'string') {
                    window.location.href = response.command;
                } else {
                    const message = response?.message || 'Nie udało się unieważnić tokenu panelu.';
                    window.alert(message);
                }
            } catch (error) {
                console.error(error);
                const message = error?.payload?.message || error.message || 'Nie udało się unieważnić tokenu panelu.';
                window.alert(message);
            } finally {
                panelTokenRevokeButton.disabled = false;
            }
        });
    }

    const scrollFlashIntoView = () => {
        if (typeof window.scrollTo === 'function') {
            try {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            } catch (error) {
                window.scrollTo(0, 0);
            }
        } else if (typeof window.scroll === 'function') {
            window.scroll(0, 0);
        }
    };

    const scrollSecurityIntoView = () => {
        if (securityFeedbackNode && typeof securityFeedbackNode.scrollIntoView === 'function') {
            securityFeedbackNode.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } else {
            scrollFlashIntoView();
        }
    };

    const dismissFlash = (flash, { immediate = false } = {}) => {
        if (!flash?.node) {
            return 0;
        }
        if (flash.hideTimeout) {
            window.clearTimeout(flash.hideTimeout);
        }
        const { node, key } = flash;
        if (key) {
            flashMessageKeys.delete(key);
        }
        if (activeFlash && activeFlash.node === node) {
            activeFlash = null;
        }
        const cleanup = () => {
            if (node.parentElement) {
                node.parentElement.removeChild(node);
            }
        };
        if (immediate) {
            cleanup();
            flashTransitionUntil = 0;
            return 0;
        }
        node.classList.remove('is-visible');
        node.classList.add('is-hiding');
        const duration = 320;
        flashTransitionUntil = Date.now() + duration;
        window.setTimeout(() => {
            cleanup();
            flashTransitionUntil = 0;
        }, duration);
        return duration;
    };

    const clearActiveFlash = () => {
        if (activeFlash) {
            dismissFlash(activeFlash);
        }
    };

    const presentFlashNode = (node, tone, key, delay = 0) => {
        if (!flashContainer || !node) {
            return;
        }
        const append = () => {
            let className = 'alert is-animated';
            if (tone === 'success') {
                className += ' alert--success';
            } else if (tone === 'info') {
                className += ' alert--info';
            } else {
                className += ' alert--error';
            }
            node.className = className;
            node.dataset.flashType = tone;
            node.setAttribute('role', tone === 'error' ? 'alert' : 'status');
            node.dataset.flashKey = key;
            flashContainer.appendChild(node);
            flashTransitionUntil = 0;
            window.requestAnimationFrame(() => {
                node.classList.add('is-visible');
            });
            const hideTimeout = window.setTimeout(() => {
                if (activeFlash && activeFlash.node === node) {
                    dismissFlash(activeFlash);
                } else {
                    dismissFlash({ node, key });
                }
            }, 4000);
            activeFlash = { node, key, hideTimeout };
            scrollFlashIntoView();
        };
        if (delay > 0) {
            window.setTimeout(append, delay);
        } else {
            append();
        }
    };

    const showFlashMessage = (message, tone = 'info') => {
        if (!flashContainer) {
            return;
        }
        if (!message) {
            clearActiveFlash();
            return;
        }
        const content = message.toString().trim();
        if (!content) {
            return;
        }
        const key = `${tone}|${content}`;
        let delay = 0;
        if (activeFlash) {
            delay = dismissFlash(activeFlash);
        }
        const now = Date.now();
        if (flashTransitionUntil > now) {
            delay = Math.max(delay, flashTransitionUntil - now);
        }
        if (flashMessageKeys.has(key)) {
            return;
        }
        flashMessageKeys.add(key);
        const node = document.createElement('div');
        node.textContent = content;
        presentFlashNode(node, tone, key, delay);
    };

    const registerFlashMessage = (node) => {
        if (!node) {
            return;
        }
        let tone = node.dataset?.flashType || '';
        if (!tone) {
            if (node.classList.contains('alert--success') || node.classList.contains('profile-alert--success')) {
                tone = 'success';
            } else if (node.classList.contains('alert--info') || node.classList.contains('profile-alert--info')) {
                tone = 'info';
            } else if (node.classList.contains('alert--error') || node.classList.contains('profile-alert--error')) {
                tone = 'error';
            }
        }
        tone = tone || 'error';
        const text = node.textContent?.trim() || '';
        node.remove();
        if (!text) {
            return;
        }
        showFlashMessage(text, tone);
    };

    if (flashContainer) {
        Array.from(flashContainer.querySelectorAll('[data-flash-message]')).forEach(registerFlashMessage);
    }

    const setSecurityFeedback = (message, tone = 'info') => {
        if (!securityFeedbackNode) {
            return;
        }
        if (!message) {
            securityFeedbackNode.textContent = '';
            securityFeedbackNode.hidden = true;
            securityFeedbackNode.className = 'profile-alert';
            return;
        }
        let classes = 'profile-alert';
        if (tone === 'success') {
            classes += ' profile-alert--success';
        } else if (tone === 'info') {
            classes += ' profile-alert--info';
        }
        securityFeedbackNode.className = classes;
        securityFeedbackNode.textContent = message;
        securityFeedbackNode.hidden = false;
    };

    const showSecurityMessage = (message, tone = 'info') => {
        setSecurityFeedback(message, tone);
        if (!message) {
            return;
        }
        scrollSecurityIntoView();
    };

    const validSections = sections.map((section) => section.dataset.profileSection);
    let activeSection = sections.find((section) => section.classList.contains('is-active'))?.dataset.profileSection || 'profile';

    try {
        const storedMessage = window.sessionStorage.getItem('profileSecurityMessage');
        if (storedMessage) {
            const storedTone = window.sessionStorage.getItem('profileSecurityTone') || 'info';
            showSecurityMessage(storedMessage, storedTone);
            window.sessionStorage.removeItem('profileSecurityMessage');
            window.sessionStorage.removeItem('profileSecurityTone');
        }
    } catch (error) {
        /* Ignore storage issues. */
    }

    const verificationCard = document.querySelector('[data-verification-card]');
    const verificationStatusNode = document.querySelector('[data-verification-status]');
    const verificationMessageNode = document.querySelector('[data-verification-message]');
    const verificationTargets = Array.from(document.querySelectorAll('[data-verification-target]'));
    const verificationLockedMessages = Array.from(document.querySelectorAll('[data-verification-locked]'));
    const verificationFieldsets = Array.from(document.querySelectorAll('[data-verification-fields]'));
    const verificationToggleNodes = Array.from(document.querySelectorAll('[data-verification-toggle]'));
    const requireVerificationForms = Array.from(document.querySelectorAll('form[data-requires-verification]'));
    const verificationIdentityNode = document.querySelector('[data-verification-identity]');
    const parsePositiveInt = (value) => {
        const parsed = Number.parseInt(value, 10);
        return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
    };
    const updateVerificationRemainingDataset = (seconds) => {
        if (!verificationIdentityNode || !verificationIdentityNode.dataset) {
            return;
        }
        const normalized = Number.isFinite(seconds) ? Math.max(0, Math.floor(seconds)) : 0;
        verificationIdentityNode.dataset.identityRemaining = normalized.toString();
    };
    const verificationIdentityLabel = verificationIdentityNode?.querySelector('[data-identity-label]') || null;
    const verificationLockButton = verificationIdentityNode?.querySelector('[data-verification-lock]') || null;
    const verificationTimerNode = verificationIdentityNode?.querySelector('[data-verification-timer]') || null;
    const identityLockedText = verificationIdentityNode?.dataset?.identityLocked || 'Tożsamość niezweryfikowana';
    const identityUnlockedText = verificationIdentityNode?.dataset?.identityUnlocked || 'Tożsamość zweryfikowana';
    const identityLockMessage = verificationIdentityNode?.dataset?.lockMessage
        || 'Tożsamość została zablokowana. Potwierdź ją ponownie, aby kontynuować.';
    const identityTimeoutMessage = verificationIdentityNode?.dataset?.timeoutMessage
        || 'Sesja potwierdzenia wygasła. Potwierdź tożsamość ponownie, aby kontynuować.';
    const identityLockAriaLabel = verificationIdentityNode?.dataset?.lockAriaLabel
        || 'Zablokuj sekcję zabezpieczeń';
    const identityTimeoutRaw = Number.parseInt(verificationIdentityNode?.dataset?.identityTimeout || '300', 10);
    const verificationTimerDuration = Number.isFinite(identityTimeoutRaw) && identityTimeoutRaw > 0
        ? identityTimeoutRaw
        : 300;
    const identityRemainingInitial = parsePositiveInt(verificationIdentityNode?.dataset?.identityRemaining ?? '');
    let verificationTimerInitialRemaining = identityRemainingInitial > 0
        ? Math.min(identityRemainingInitial, verificationTimerDuration)
        : verificationTimerDuration;
    const defaultVerificationTimerText = (() => {
        const minutes = Math.floor(verificationTimerDuration / 60);
        const seconds = verificationTimerDuration % 60;
        return `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
    })();
    updateVerificationRemainingDataset(identityRemainingInitial);
    let verificationTimerEndsAt = null;
    let verificationTimerHandle = null;
    const passwordOpenButtons = Array.from(document.querySelectorAll('[data-password-open]'));
    const passwordModal = document.querySelector('[data-password-modal]');
    const passwordModalForm = passwordModal ? passwordModal.querySelector('[data-password-form]') : null;
    const passwordModalInput = passwordModal ? passwordModal.querySelector('[data-password-input]') : null;
    const passwordModalDismissNodes = passwordModal ? Array.from(passwordModal.querySelectorAll('[data-password-dismiss]')) : [];
    let passwordVerificationMessageActive = false;

    const handlePasswordKeydown = (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closePasswordModal();
        }
    };

    const closePasswordModal = () => {
        if (!passwordModal) {
            return;
        }
        if (!passwordModal.hasAttribute('hidden')) {
            passwordModal.setAttribute('hidden', '');
            document.removeEventListener('keydown', handlePasswordKeydown);
        }
        if (passwordModalForm) {
            passwordModalForm.reset();
        }
    };

    const openPasswordModal = () => {
        if (!passwordModal) {
            return;
        }
        passwordModal.removeAttribute('hidden');
        document.addEventListener('keydown', handlePasswordKeydown);
        window.setTimeout(() => {
            if (passwordModalInput && typeof passwordModalInput.focus === 'function') {
                passwordModalInput.focus();
            }
        }, 50);
    };

    const formatVerificationTimerValue = (totalSeconds) => {
        const safeSeconds = Number.isFinite(totalSeconds) ? Math.max(0, Math.floor(totalSeconds)) : 0;
        const minutes = Math.floor(safeSeconds / 60);
        const seconds = safeSeconds % 60;
        return `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
    };

    const stopVerificationTimer = ({ hide = true, resetText = true, clearRemaining = true } = {}) => {
        if (verificationTimerHandle) {
            window.clearInterval(verificationTimerHandle);
            verificationTimerHandle = null;
        }
        verificationTimerEndsAt = null;
        if (verificationTimerNode) {
            if (hide) {
                verificationTimerNode.setAttribute('hidden', '');
            }
            if (resetText) {
                verificationTimerNode.textContent = defaultVerificationTimerText;
            }
        }
        if (clearRemaining) {
            verificationTimerInitialRemaining = verificationTimerDuration;
            updateVerificationRemainingDataset(0);
        }
    };

    const handleVerificationTimerTick = () => {
        if (!verificationTimerNode || !verificationTimerEndsAt) {
            return;
        }
        const remainingMs = verificationTimerEndsAt - Date.now();
        if (remainingMs <= 0) {
            verificationTimerNode.textContent = '00:00';
            verificationTimerInitialRemaining = 0;
            updateVerificationRemainingDataset(0);
            stopVerificationTimer({ hide: false, resetText: false });
            if (isVerified) {
                requestVerificationLock({ silent: true });
                lockVerification(identityTimeoutMessage, { fromTimer: true });
            }
            return;
        }
        const remainingSeconds = Math.ceil(remainingMs / 1000);
        verificationTimerInitialRemaining = Math.min(remainingSeconds, verificationTimerDuration);
        verificationTimerNode.textContent = formatVerificationTimerValue(verificationTimerInitialRemaining);
        updateVerificationRemainingDataset(verificationTimerInitialRemaining);
    };

    const startVerificationTimer = (durationSeconds = verificationTimerDuration) => {
        if (!verificationTimerNode) {
            return;
        }
        const normalizedDuration = Number.isFinite(durationSeconds) ? Math.max(0, Math.floor(durationSeconds)) : verificationTimerDuration;
        const safeDuration = Math.min(normalizedDuration, verificationTimerDuration);
        if (safeDuration <= 0) {
            stopVerificationTimer({ hide: false, resetText: false });
            verificationTimerInitialRemaining = 0;
            updateVerificationRemainingDataset(0);
            verificationTimerNode.textContent = '00:00';
            return;
        }
        stopVerificationTimer({ hide: false, resetText: false, clearRemaining: false });
        verificationTimerInitialRemaining = safeDuration;
        updateVerificationRemainingDataset(safeDuration);
        verificationTimerEndsAt = Date.now() + (safeDuration * 1000);
        verificationTimerNode.removeAttribute('hidden');
        verificationTimerNode.textContent = formatVerificationTimerValue(verificationTimerInitialRemaining);
        verificationTimerHandle = window.setInterval(handleVerificationTimerTick, 1000);
    };

    const statusLockedText = verificationStatusNode?.dataset?.statusLocked || 'Wymaga potwierdzenia';
    const statusUnlockedText = verificationStatusNode?.dataset?.statusUnlocked || 'Odblokowano';
    const lockedMessageText = verificationMessageNode?.dataset?.lockedText || 'Aby kontynuować, potwierdź swoją tożsamość hasłem lub PassKey Login.';
    const unlockedMessageText = verificationMessageNode?.dataset?.unlockedText || 'Tożsamość została potwierdzona. Edycja profilu i zabezpieczeń jest odblokowana.';

    let isVerified = body?.dataset?.verified === '1';

    const showVerificationFeedback = (message, tone = 'info') => {
        showSecurityMessage(message, tone);
    };

    const requestVerificationLock = async ({ silent = false } = {}) => {
        try {
            await fetchJson('API/account/lock_verification.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf: currentCsrf }),
            });
            return true;
        } catch (error) {
            console.error(error);
            if (!silent) {
                const message = error?.payload?.message || error.message || 'Nie udało się zablokować tożsamości.';
                showVerificationFeedback(message, 'error');
            }
            return false;
        }
    };

    const updateVerificationUi = () => {
        const verifiedValue = isVerified ? '1' : '0';
        if (body?.dataset) {
            body.dataset.verified = verifiedValue;
        }
        if (verificationCard) {
            if (isVerified) {
                verificationCard.setAttribute('hidden', '');
            } else {
                verificationCard.removeAttribute('hidden');
            }
        }
        verificationTargets.forEach((section) => {
            section.classList.toggle('is-locked', !isVerified);
        });
        verificationLockedMessages.forEach((node) => {
            if (isVerified) {
                node.setAttribute('hidden', '');
            } else {
                node.removeAttribute('hidden');
            }
        });
        verificationFieldsets.forEach((fieldset) => {
            if (isVerified) {
                fieldset.removeAttribute('disabled');
            } else {
                fieldset.setAttribute('disabled', '');
            }
        });
        verificationToggleNodes.forEach((node) => {
            if (isVerified) {
                node.removeAttribute('disabled');
            } else {
                node.setAttribute('disabled', '');
            }
        });
        if (!isVerified) {
            stopVerificationTimer();
        }
        if (verificationIdentityNode) {
            verificationIdentityNode.classList.toggle('profile-status--success', isVerified);
            verificationIdentityNode.classList.toggle('profile-status--danger', !isVerified);
        }
        if (verificationIdentityLabel) {
            verificationIdentityLabel.textContent = isVerified ? identityUnlockedText : identityLockedText;
        }
        if (verificationLockButton) {
            verificationLockButton.disabled = !isVerified;
            if (identityLockAriaLabel) {
                verificationLockButton.setAttribute('aria-label', identityLockAriaLabel);
                verificationLockButton.setAttribute('title', identityLockAriaLabel);
            }
            verificationLockButton.setAttribute('aria-disabled', isVerified ? 'false' : 'true');
        }
        if (verificationTimerNode) {
            if (isVerified) {
                verificationTimerNode.removeAttribute('hidden');
                if (verificationTimerEndsAt) {
                    handleVerificationTimerTick();
                } else {
                    verificationTimerNode.textContent = formatVerificationTimerValue(verificationTimerInitialRemaining);
                    updateVerificationRemainingDataset(verificationTimerInitialRemaining);
                }
            } else {
                verificationTimerNode.setAttribute('hidden', '');
                verificationTimerNode.textContent = defaultVerificationTimerText;
                verificationTimerInitialRemaining = verificationTimerDuration;
                updateVerificationRemainingDataset(0);
            }
        }
        if (verificationStatusNode) {
            verificationStatusNode.textContent = isVerified ? statusUnlockedText : statusLockedText;
            verificationStatusNode.classList.toggle('profile-status--success', isVerified);
        }
        if (verificationMessageNode) {
            if (isVerified) {
                verificationMessageNode.setAttribute('hidden', '');
            } else {
                verificationMessageNode.removeAttribute('hidden');
            }
            verificationMessageNode.textContent = isVerified ? unlockedMessageText : lockedMessageText;
        }
    };

    const focusVerification = () => {
        window.setTimeout(() => {
            let target = null;
            if (!isVerified && verificationCard && !verificationCard.hasAttribute('hidden')) {
                target = verificationCard;
            } else if (securityFeedbackNode && !securityFeedbackNode.hidden) {
                target = securityFeedbackNode;
            } else if (verificationIdentityNode) {
                target = verificationIdentityNode;
            } else if (verificationCard) {
                target = verificationCard;
            }
            if (target && typeof target.scrollIntoView === 'function') {
                target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            } else {
                scrollSecurityIntoView();
            }
        }, 50);
    };

    const lockVerification = (message, { tone = 'info', focus = true, fromTimer = false } = {}) => {
        const shouldFocus = typeof focus === 'boolean' ? focus : true;
        const feedbackTone = tone || 'info';
        if (!isVerified) {
            stopVerificationTimer();
            updateVerificationUi();
            if (shouldFocus || fromTimer) {
                focusVerification();
            }
            return;
        }
        isVerified = false;
        stopVerificationTimer();
        updateVerificationUi();
        const feedbackMessage = typeof message === 'string' ? message : '';
        showSecurityMessage(feedbackMessage, feedbackTone);
        if (shouldFocus || fromTimer) {
            focusVerification();
        }
    };

    const handleVerificationSuccess = () => {
        isVerified = true;
        updateVerificationUi();
        showSecurityMessage('Tożsamość została potwierdzona. Ustawienia zabezpieczeń są odblokowane.', 'success');
        startVerificationTimer(verificationTimerDuration);
        focusVerification();
    };

    updateVerificationUi();

    if (isVerified) {
        startVerificationTimer(verificationTimerInitialRemaining);
    }

    requireVerificationForms.forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!isVerified) {
                event.preventDefault();
                showVerificationFeedback('Najpierw potwierdź swoją tożsamość w sekcji powyżej.', 'info');
                focusVerification();
            }
        });
    });

    if (verificationLockButton) {
        verificationLockButton.addEventListener('click', async (event) => {
            event.preventDefault();
            if (verificationLockButton.disabled) {
                return;
            }
            verificationLockButton.disabled = true;
            verificationLockButton.setAttribute('aria-disabled', 'true');
            const locked = await requestVerificationLock();
            if (locked) {
                lockVerification(identityLockMessage, { tone: 'info', focus: true });
            } else {
                verificationLockButton.disabled = false;
                verificationLockButton.setAttribute('aria-disabled', isVerified ? 'false' : 'true');
                focusVerification();
            }
        });
    }

    if (passwordOpenButtons.length) {
        passwordOpenButtons.forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                openPasswordModal();
            });
        });
    }

    if (passwordModalDismissNodes.length) {
        passwordModalDismissNodes.forEach((node) => {
            node.addEventListener('click', (event) => {
                event.preventDefault();
                closePasswordModal();
            });
        });
    }

    if (passwordModalForm) {
        passwordModalForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const submitButton = passwordModalForm.querySelector('button[type="submit"]');
            const formData = new FormData(passwordModalForm);
            const passwordValue = (formData.get('verification_password') || '').toString().trim();
            if (!passwordValue) {
                showVerificationFeedback('Wprowadź hasło, aby kontynuować.', 'error');
                if (passwordModalInput && typeof passwordModalInput.focus === 'function') {
                    passwordModalInput.focus();
                }
                return;
            }
            try {
                if (submitButton) {
                    submitButton.disabled = true;
                }
                showSecurityMessage('Sprawdzanie hasła…', 'info');
                passwordVerificationMessageActive = true;
                const response = await fetchJson('API/account/verify_password.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ password: passwordValue, csrf: currentCsrf }),
                });
                if (!response) {
                    return;
                }
                closePasswordModal();
                if (passwordVerificationMessageActive) {
                    showSecurityMessage('');
                    passwordVerificationMessageActive = false;
                }
                handleVerificationSuccess();
            } catch (error) {
                console.error(error);
                const message = error?.payload?.message || error.message || 'Nie udało się potwierdzić hasła.';
                closePasswordModal();
                if (passwordVerificationMessageActive) {
                    showSecurityMessage('');
                    passwordVerificationMessageActive = false;
                }
                showVerificationFeedback(message);
                focusVerification();
            } finally {
                if (submitButton) {
                    submitButton.disabled = false;
                }
                passwordVerificationMessageActive = false;
            }
        });
    }

    const qrModal = document.querySelector('[data-qr-modal]');
    const qrModalCanvas = qrModal?.querySelector('[data-qr-modal-render]');
    const qrModalDismissNodes = qrModal ? Array.from(qrModal.querySelectorAll('[data-qr-dismiss]')) : [];

    const handleQrKeydown = (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeQrModal();
        }
    };

    const closeQrModal = () => {
        if (!qrModal) {
            return;
        }
        if (!qrModal.hasAttribute('hidden')) {
            qrModal.setAttribute('hidden', '');
            document.removeEventListener('keydown', handleQrKeydown);
        }
    };

    const openQrModal = (value) => {
        if (!qrModal || !qrModalCanvas || typeof window.QRCode === 'undefined' || !value) {
            return;
        }
        qrModalCanvas.innerHTML = '';
        /* eslint-disable-next-line no-new */
        new window.QRCode(qrModalCanvas, {
            text: value,
            width: 280,
            height: 280,
            colorDark: '#0f172a',
            colorLight: '#ffffff',
            correctLevel: window.QRCode.CorrectLevel.M,
        });
        qrModal.removeAttribute('hidden');
        document.addEventListener('keydown', handleQrKeydown);
        const defaultFocus = qrModal.querySelector('[data-qr-dismiss-button]') || qrModal.querySelector('button');
        if (defaultFocus && typeof defaultFocus.focus === 'function') {
            defaultFocus.focus();
        }
    };

    if (qrModalDismissNodes.length) {
        qrModalDismissNodes.forEach((node) => {
            node.addEventListener('click', (event) => {
                event.preventDefault();
                closeQrModal();
            });
        });
    }

    const qrContainers = Array.from(document.querySelectorAll('[data-qr-code]'));
    if (qrContainers.length && typeof window.QRCode !== 'undefined') {
        qrContainers.forEach((container) => {
            const value = container.dataset.qrCode || '';
            const canvasHost = container.querySelector('[data-qr-render]');
            if (!value || !canvasHost) {
                return;
            }
            const toggleButton = container.querySelector('[data-qr-toggle]');
            const baseSize = 180;

            const renderQr = () => {
                canvasHost.innerHTML = '';
                /* eslint-disable-next-line no-new */
                new window.QRCode(canvasHost, {
                    text: value,
                    width: baseSize,
                    height: baseSize,
                    colorDark: '#0f172a',
                    colorLight: '#ffffff',
                    correctLevel: window.QRCode.CorrectLevel.M,
                });
            };

            renderQr();

            if (toggleButton) {
                toggleButton.addEventListener('click', () => {
                    openQrModal(value);
                });
            }
        });
    } else if (qrContainers.length) {
        qrContainers.forEach((container) => {
            const canvasHost = container.querySelector('[data-qr-render]');
            if (canvasHost) {
                canvasHost.textContent = 'Podgląd kodu QR jest niedostępny w tej przeglądarce.';
                canvasHost.classList.add('profile-qr__fallback');
            }
            const toggleButton = container.querySelector('[data-qr-toggle]');
            if (toggleButton) {
                toggleButton.disabled = true;
                toggleButton.setAttribute('aria-disabled', 'true');
            }
        });
    }

    const totpModal = document.querySelector('[data-totp-modal]');
    const totpOpenButtons = Array.from(document.querySelectorAll('[data-totp-open]'));
    const totpDismissNodes = totpModal ? Array.from(totpModal.querySelectorAll('[data-totp-dismiss]')) : [];
    const totpFeedbackNode = totpModal ? totpModal.querySelector('[data-totp-feedback]') : null;
    let pendingTotpFeedbackMessage = body?.dataset?.totpFeedback || '';
    let pendingTotpFeedbackTone = body?.dataset?.totpFeedbackTone || 'info';
    const shouldAutoOpenTotp = body?.dataset?.totpAutoOpen === '1';
    let totpSkipAutoCancel = false;
    let totpCancelling = false;

    const showTotpFeedback = (message, tone = 'info') => {
        if (!totpFeedbackNode) {
            return;
        }
        if (!message) {
            totpFeedbackNode.hidden = true;
            totpFeedbackNode.textContent = '';
            totpFeedbackNode.className = 'profile-alert';
            return;
        }
        let classes = 'profile-alert';
        if (tone === 'success') {
            classes += ' profile-alert--success';
        } else if (tone === 'info') {
            classes += ' profile-alert--info';
        }
        totpFeedbackNode.className = classes;
        totpFeedbackNode.textContent = message;
        totpFeedbackNode.hidden = false;
    };

    const cancelTotpSetup = async () => {
        if (totpCancelling) {
            return;
        }
        totpCancelling = true;
        let cancelFailed = false;
        try {
            await fetchJson('API/account/cancel_totp.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf: currentCsrf }),
            });
        } catch (error) {
            console.error(error);
            cancelFailed = true;
        } finally {
            try {
                if (cancelFailed) {
                    window.sessionStorage.setItem('profileSecurityMessage', 'Nie udało się anulować konfiguracji 2FA. Spróbuj ponownie.');
                    window.sessionStorage.setItem('profileSecurityTone', 'error');
                } else {
                    window.sessionStorage.setItem('profileSecurityMessage', 'Konfiguracja 2FA została anulowana.');
                    window.sessionStorage.setItem('profileSecurityTone', 'info');
                }
            } catch (storageError) {
                /* Ignore storage issues. */
            }
            window.location.href = `${toUrl('profile.php')}#security`;
        }
    };

    const handleTotpKeydown = (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeTotpModal();
        }
    };

    const closeTotpModal = (options = {}) => {
        if (!totpModal || totpModal.hasAttribute('hidden')) {
            return;
        }
        const { skipCancel = false } = options;
        totpModal.setAttribute('hidden', '');
        document.removeEventListener('keydown', handleTotpKeydown);
        const shouldCancel = !skipCancel && !totpSkipAutoCancel && body?.dataset?.totpPending === '1';
        totpSkipAutoCancel = false;
        if (shouldCancel) {
            cancelTotpSetup();
        }
    };

    const openTotpModal = () => {
        if (!totpModal) {
            return;
        }
        totpSkipAutoCancel = false;
        totpModal.removeAttribute('hidden');
        document.addEventListener('keydown', handleTotpKeydown);
        if (pendingTotpFeedbackMessage) {
            showTotpFeedback(pendingTotpFeedbackMessage, pendingTotpFeedbackTone);
        } else {
            showTotpFeedback('');
        }
        if (body?.dataset) {
            body.dataset.totpFeedback = '';
            body.dataset.totpFeedbackTone = '';
            body.dataset.totpAutoOpen = '0';
        }
        pendingTotpFeedbackMessage = '';
        pendingTotpFeedbackTone = 'info';
        const focusTarget = totpModal.querySelector('input:not([type="hidden"])')
            || totpModal.querySelector('button:not([data-totp-dismiss])');
        if (focusTarget && typeof focusTarget.focus === 'function') {
            focusTarget.focus();
        }
    };

    if (totpModal) {
        const totpForms = Array.from(totpModal.querySelectorAll('form'));
        totpForms.forEach((form) => {
            form.addEventListener('submit', () => {
                totpSkipAutoCancel = true;
            });
        });
    }

    totpOpenButtons.forEach((button) => {
        button.addEventListener('click', () => {
            if (button.disabled) {
                return;
            }
            openTotpModal();
        });
    });

    totpDismissNodes.forEach((node) => {
        node.addEventListener('click', (event) => {
            event.preventDefault();
            closeTotpModal();
        });
    });

    if (shouldAutoOpenTotp && body?.dataset?.totpPending === '1') {
        openTotpModal();
    }

    const recoveryModal = document.querySelector('[data-recovery-modal]');
    const recoveryTriggers = Array.from(document.querySelectorAll('[data-recovery-trigger]'));
    const recoveryDismissNodes = recoveryModal ? Array.from(recoveryModal.querySelectorAll('[data-recovery-dismiss]')) : [];
    const recoveryDownloadButton = recoveryModal ? recoveryModal.querySelector('[data-recovery-download]') : null;
    const recoveryAutoOpen = body?.dataset?.recoveryOpen === '1';
    const recoveryCodes = recoveryModal
        ? Array.from(recoveryModal.querySelectorAll('[data-recovery-code]')).map((node) => node.textContent.trim()).filter(Boolean)
        : [];
    const recoveryGeneratedLabel = recoveryModal?.dataset?.generatedLabel || '';
    const recoveryGeneratedAt = recoveryModal?.dataset?.generatedAt || '';
    const recoveryFilename = recoveryModal?.dataset?.generatedFilename || 'kody-zapasowe';
    const recoveryStorageKey = 'profileRecoveryHidden';
    let recoveryUiRemoved = false;

    const removeRecoveryUi = () => {
        if (recoveryUiRemoved) {
            return;
        }
        recoveryUiRemoved = true;
        if (body?.dataset) {
            delete body.dataset.recoveryOpen;
        }
        document.querySelectorAll('[data-recovery-note]').forEach((node) => node.remove());
        document.querySelectorAll('[data-recovery-hint]').forEach((node) => node.remove());
        document.querySelectorAll('[data-recovery-actions]').forEach((node) => node.remove());
        if (recoveryModal) {
            recoveryModal.remove();
        }
        recoveryCodes.splice(0, recoveryCodes.length);
    };

    try {
        if (sessionStorage.getItem(recoveryStorageKey) === '1' && recoveryCodes.length) {
            removeRecoveryUi();
            sessionStorage.removeItem(recoveryStorageKey);
        } else if (recoveryCodes.length) {
            sessionStorage.removeItem(recoveryStorageKey);
        }
    } catch (error) {
        /* Ignore storage errors. */
    }

    const handleRecoveryKeydown = (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeRecoveryModal();
        }
    };

    const closeRecoveryModal = () => {
        if (!recoveryModal || recoveryModal.hasAttribute('hidden')) {
            return;
        }
        recoveryModal.setAttribute('hidden', '');
        document.removeEventListener('keydown', handleRecoveryKeydown);
    };

    const openRecoveryModal = () => {
        if (!recoveryModal) {
            return;
        }
        recoveryModal.removeAttribute('hidden');
        document.addEventListener('keydown', handleRecoveryKeydown);
        if (body?.dataset) {
            body.dataset.recoveryOpen = '0';
        }
        const focusTarget = recoveryModal.querySelector('[data-recovery-download]')
            || recoveryModal.querySelector('button:not([data-recovery-dismiss])');
        if (focusTarget && typeof focusTarget.focus === 'function') {
            focusTarget.focus();
        }
    };

    if (!recoveryUiRemoved) {
        recoveryTriggers.forEach((button) => {
            button.addEventListener('click', () => {
                if (button.disabled) {
                    return;
                }
                openRecoveryModal();
            });
        });

        recoveryDismissNodes.forEach((node) => {
            node.addEventListener('click', (event) => {
                event.preventDefault();
                closeRecoveryModal();
            });
        });

        if (recoveryDownloadButton) {
            recoveryDownloadButton.addEventListener('click', () => {
                if (!recoveryCodes.length) {
                    return;
                }
                let generatedLabel = recoveryGeneratedLabel;
                if (!generatedLabel) {
                    try {
                        generatedLabel = recoveryGeneratedAt ? new Date(recoveryGeneratedAt).toLocaleString('pl-PL') : '';
                    } catch (error) {
                        generatedLabel = '';
                    }
                }
                const lines = [
                    'Kody zapasowe 2FA - RemoteAccessor',
                    generatedLabel ? `Wygenerowano: ${generatedLabel}` : 'Wygenerowano: --',
                    '',
                    ...recoveryCodes,
                    '',
                    'Każdy kod można wykorzystać tylko raz.',
                ];
                const blob = new Blob([lines.join('\r\n')], { type: 'text/plain;charset=utf-8' });
                const downloadUrl = URL.createObjectURL(blob);
                const link = document.createElement('a');
                let safeName = `${recoveryFilename}`.replace(/\s+/g, '-').replace(/[^0-9A-Za-z._-]/g, '-');
                if (!safeName) {
                    safeName = 'kody-zapasowe';
                }
                link.href = downloadUrl;
                link.download = safeName.endsWith('.txt') ? safeName : `${safeName}.txt`;
                document.body.appendChild(link);
                link.click();
                setTimeout(() => {
                    document.body.removeChild(link);
                    URL.revokeObjectURL(downloadUrl);
                }, 0);
            });
        }

        if (recoveryAutoOpen && recoveryModal) {
            openRecoveryModal();
        }

        window.addEventListener('beforeunload', () => {
            if (!recoveryCodes.length) {
                return;
            }
            try {
                sessionStorage.setItem(recoveryStorageKey, '1');
            } catch (error) {
                /* Ignore storage errors. */
            }
        });
    }

    const setActiveSection = (sectionName, updateHash = true) => {
        if (!sectionName || !validSections.includes(sectionName)) {
            return;
        }
        activeSection = sectionName;
        sections.forEach((section) => {
            section.classList.toggle('is-active', section.dataset.profileSection === sectionName);
        });
        navButtons.forEach((button) => {
            const target = button.dataset.profileNav;
            button.classList.toggle('is-active', target === sectionName);
        });
        if (updateHash) {
            window.history.replaceState(null, '', `#${sectionName}`);
        }
    };

    if (window.location.hash) {
        const hashSection = window.location.hash.replace('#', '').toLowerCase();
        if (validSections.includes(hashSection)) {
            setActiveSection(hashSection, false);
        }
    }

    navButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const target = button.dataset.profileNav;
            if (target) {
                setActiveSection(target);
            }
        });
    });

    window.addEventListener('hashchange', () => {
        const hash = window.location.hash.replace('#', '').toLowerCase();
        if (validSections.includes(hash)) {
            setActiveSection(hash, false);
        }
    });

    const copyToClipboard = async (value) => {
        if (!value) {
            return false;
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            try {
                await navigator.clipboard.writeText(value);
                return true;
            } catch (error) {
                /* Ignore fallback. */
            }
        }
        try {
            const textarea = document.createElement('textarea');
            textarea.value = value;
            textarea.setAttribute('readonly', 'true');
            textarea.style.position = 'absolute';
            textarea.style.left = '-9999px';
            document.body.appendChild(textarea);
            textarea.select();
            document.execCommand('copy');
            document.body.removeChild(textarea);
            return true;
        } catch (error) {
            return false;
        }
    };

    const handleCopyButton = (button) => {
        const original = button.textContent;
        button.classList.add('is-active');
        button.textContent = 'Skopiowano';
        window.setTimeout(() => {
            button.textContent = original;
            button.classList.remove('is-active');
        }, 1600);
    };

    document.querySelectorAll('[data-copy-target]').forEach((button) => {
        button.addEventListener('click', async () => {
            const explicit = button.getAttribute('data-copy-value');
            let value = explicit || '';
            if (!value) {
                const target = button.getAttribute('data-copy-target');
                if (target) {
                    const node = document.getElementById(target) || document.querySelector(`[data-copy-source="${target}"]`);
                    value = node?.textContent?.trim() || '';
                }
            }
            if (value) {
                const success = await copyToClipboard(value);
                if (success) {
                    handleCopyButton(button);
                }
            }
        });
    });

    const loginCodeSection = document.querySelector('[data-login-code-section]');
    const loginCodeValueNode = document.querySelector('[data-login-code-value]');
    const loginCodeCountdownNode = document.querySelector('[data-login-code-countdown]');
    const loginCodeRefreshButton = document.querySelector('[data-login-code-refresh]');
    const loginCodeCopyButton = document.querySelector('[data-login-code-copy]');
    const loginCodeFeedback = document.querySelector('[data-login-code-feedback]');
    let loginCodeExpiresAt = null;
    let loginCodeTimerId = null;
    let loginCodeLoading = false;

    const setLoginCodeLoading = (state) => {
        loginCodeLoading = state;
        [loginCodeRefreshButton, loginCodeCopyButton].forEach((node) => {
            if (node) {
                // eslint-disable-next-line no-param-reassign
                node.disabled = state;
            }
        });
    };

    const showLoginCodeFeedback = (message, tone = 'info') => {
        if (!loginCodeFeedback) {
            return;
        }
        loginCodeFeedback.textContent = message || '';
        loginCodeFeedback.className = 'profile-inline-hint';
        if (tone === 'success') {
            loginCodeFeedback.classList.add('profile-inline-hint--success');
        } else if (tone === 'error') {
            loginCodeFeedback.classList.add('profile-inline-hint--error');
        }
    };

    const updateLoginCodeCountdown = () => {
        if (!loginCodeCountdownNode) {
            return;
        }
        if (!loginCodeExpiresAt) {
            loginCodeCountdownNode.textContent = '--:--';
            return;
        }
        const now = new Date();
        const diffSeconds = Math.max(0, Math.floor((loginCodeExpiresAt.getTime() - now.getTime()) / 1000));
        const minutes = String(Math.floor(diffSeconds / 60)).padStart(2, '0');
        const seconds = String(diffSeconds % 60).padStart(2, '0');
        loginCodeCountdownNode.textContent = `${minutes}:${seconds}`;
        if (diffSeconds <= 0 && !loginCodeLoading) {
            void fetchLoginCode(true);
        }
    };

    const startLoginCodeTimer = () => {
        if (loginCodeTimerId) {
            window.clearInterval(loginCodeTimerId);
        }
        loginCodeTimerId = window.setInterval(updateLoginCodeCountdown, 1000);
        updateLoginCodeCountdown();
    };

    const applyLoginCodePayload = (payload) => {
        if (!loginCodeValueNode) {
            return;
        }
        loginCodeExpiresAt = null;
        if (payload?.code) {
            loginCodeValueNode.textContent = payload.code;
        }
        if (payload?.expires_at) {
            const date = new Date(payload.expires_at);
            if (!Number.isNaN(date.getTime())) {
                loginCodeExpiresAt = date;
            }
        }
        if (!loginCodeExpiresAt && typeof payload?.valid_for === 'number') {
            loginCodeExpiresAt = new Date(Date.now() + (payload.valid_for * 1000));
        }
        startLoginCodeTimer();
    };

    const fetchLoginCode = async (autoRefresh = false) => {
        if (!loginCodeSection) {
            return;
        }
        setLoginCodeLoading(true);
        try {
            const response = await fetchJson('API/account/login_code.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf: currentCsrf }),
            });
            if (response) {
                applyLoginCodePayload(response);
                const tone = autoRefresh ? 'info' : 'success';
                const message = autoRefresh
                    ? 'Kod został automatycznie odświeżony.'
                    : (response.message || 'Wygenerowano nowy kod logowania.');
                showLoginCodeFeedback(message, tone);
            }
        } catch (error) {
            console.error(error);
            const message = error?.payload?.message || error.message || 'Nie udało się pobrać kodu logowania.';
            showLoginCodeFeedback(message, 'error');
        } finally {
            setLoginCodeLoading(false);
        }
    };

    if (loginCodeSection) {
        fetchLoginCode();

        if (loginCodeRefreshButton) {
            loginCodeRefreshButton.addEventListener('click', () => fetchLoginCode());
        }

        if (loginCodeCopyButton) {
            loginCodeCopyButton.addEventListener('click', async () => {
                const value = loginCodeValueNode?.textContent?.trim();
                if (!value || value.includes('-')) {
                    showLoginCodeFeedback('Wygeneruj kod przed skopiowaniem.', 'error');
                    return;
                }
                const success = await copyToClipboard(value);
                if (success) {
                    handleCopyButton(loginCodeCopyButton);
                    showLoginCodeFeedback('Kod skopiowany do schowka.', 'success');
                } else {
                    showLoginCodeFeedback('Nie udało się skopiować kodu.', 'error');
                }
            });
        }
    }

    const bufferDecode = (value) => {
        if (!value) {
            return new ArrayBuffer(0);
        }
        const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
        const padded = normalized.padEnd(Math.ceil(normalized.length / 4) * 4, '=');
        const binary = window.atob(padded);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    };

    const bufferEncode = (buffer) => {
        const bytes = new Uint8Array(buffer);
        let string = '';
        bytes.forEach((byte) => {
            string += String.fromCharCode(byte);
        });
        return window.btoa(string).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/u, '');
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

    const prepareRequestOptions = (options) => {
        const prepared = JSON.parse(JSON.stringify(options));
        if (prepared.publicKey) {
            prepared.publicKey.challenge = bufferDecode(prepared.publicKey.challenge);
            if (Array.isArray(prepared.publicKey.allowCredentials)) {
                prepared.publicKey.allowCredentials = prepared.publicKey.allowCredentials.map((credential) => ({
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
        csrf: currentCsrf,
        ...extra,
    });

    const authenticationPayload = (assertion, extra = {}) => ({
        id: assertion.id,
        rawId: bufferEncode(assertion.rawId),
        type: assertion.type,
        response: {
            clientDataJSON: bufferEncode(assertion.response.clientDataJSON),
            authenticatorData: bufferEncode(assertion.response.authenticatorData),
            signature: bufferEncode(assertion.response.signature),
            userHandle: assertion.response.userHandle ? bufferEncode(assertion.response.userHandle) : null,
        },
        csrf: currentCsrf,
        ...extra,
    });

    const isWebAuthnSupported = typeof window.PublicKeyCredential !== 'undefined';

    const verifyButton = document.querySelector('[data-webauthn-verify]');
    if (verifyButton && !isWebAuthnSupported) {
        verifyButton.disabled = true;
        verifyButton.title = 'PassKey Login jest niedostępne w tej przeglądarce.';
    }

    if (verifyButton && isWebAuthnSupported) {
        verifyButton.addEventListener('click', async () => {
            try {
                verifyButton.disabled = true;
                showSecurityMessage('Uruchamianie PassKey Login…', 'info');
                const start = await fetchJson('API/account/start_assertion.php', { method: 'POST' });
                if (!start) {
                    return;
                }
                const options = prepareRequestOptions(start.options);
                const assertion = await navigator.credentials.get({ publicKey: options.publicKey });
                if (!assertion) {
                    throw new Error('Logowanie zostało przerwane.');
                }
                const payload = JSON.stringify(authenticationPayload(assertion));
                const finish = await fetchJson('API/account/finish_assertion.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: payload,
                });
                if (!finish) {
                    return;
                }
                handleVerificationSuccess();
                showSecurityMessage('');
            } catch (error) {
                console.error(error);
                if (error?.name === 'NotAllowedError' || error?.name === 'AbortError') {
                    showSecurityMessage('Weryfikacja PassKey Login została anulowana.', 'info');
                } else {
                    const message = error?.payload?.message || error.message || 'Nie udało się potwierdzić tożsamości.';
                    showSecurityMessage(message);
                }
                focusVerification();
            } finally {
                verifyButton.disabled = false;
            }
        });
    }

    const keyNameModal = document.querySelector('[data-key-name-modal]');
    const keyNameForm = keyNameModal ? keyNameModal.querySelector('[data-key-name-form]') : null;
    const keyNameInput = keyNameForm ? keyNameForm.querySelector('input[name="key_name"]') : null;
    const keyNameDismissNodes = keyNameModal ? Array.from(keyNameModal.querySelectorAll('[data-key-name-dismiss]')) : [];
    const keyRenameModal = document.querySelector('[data-key-rename-modal]');
    const keyRenameForm = keyRenameModal ? keyRenameModal.querySelector('[data-key-rename-form]') : null;
    const keyRenameInput = keyRenameForm ? keyRenameForm.querySelector('input[name="rename_name"]') : null;
    const keyRenameDismissNodes = keyRenameModal ? Array.from(keyRenameModal.querySelectorAll('[data-key-rename-dismiss]')) : [];

    const requestKeyName = () => new Promise((resolve) => {
        if (!keyNameModal || !keyNameForm) {
            resolve('');
            return;
        }

        const close = (value) => {
            keyNameModal.setAttribute('hidden', '');
            keyNameForm.removeEventListener('submit', handleSubmit);
            keyNameDismissNodes.forEach((node) => node.removeEventListener('click', handleCancel));
            document.removeEventListener('keydown', handleKeydown);
            resolve(value);
        };

        const handleCancel = (event) => {
            event.preventDefault();
            close(null);
        };

        const handleSubmit = (event) => {
            event.preventDefault();
            const value = keyNameInput ? keyNameInput.value.trim() : '';
            close(value);
        };

        const handleKeydown = (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                close(null);
            }
        };

        if (keyNameInput) {
            keyNameInput.value = '';
        }

        keyNameModal.removeAttribute('hidden');
        document.addEventListener('keydown', handleKeydown);
        keyNameForm.addEventListener('submit', handleSubmit);
        keyNameDismissNodes.forEach((node) => node.addEventListener('click', handleCancel));

        window.requestAnimationFrame(() => {
            if (keyNameInput) {
                keyNameInput.focus();
            }
        });
    });

    const requestRenameName = (currentName) => new Promise((resolve) => {
        if (!keyRenameModal || !keyRenameForm) {
            resolve(currentName || '');
            return;
        }

        const close = (value) => {
            keyRenameModal.setAttribute('hidden', '');
            keyRenameForm.removeEventListener('submit', handleSubmit);
            keyRenameDismissNodes.forEach((node) => node.removeEventListener('click', handleCancel));
            document.removeEventListener('keydown', handleKeydown);
            resolve(value);
        };

        const handleCancel = (event) => {
            event.preventDefault();
            close(null);
        };

        const handleSubmit = (event) => {
            event.preventDefault();
            const value = keyRenameInput ? keyRenameInput.value.trim() : '';
            close(value);
        };

        const handleKeydown = (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                close(null);
            }
        };

        if (keyRenameInput) {
            keyRenameInput.value = currentName || '';
            keyRenameInput.select();
        }

        keyRenameModal.removeAttribute('hidden');
        document.addEventListener('keydown', handleKeydown);
        keyRenameForm.addEventListener('submit', handleSubmit);
        keyRenameDismissNodes.forEach((node) => node.addEventListener('click', handleCancel));

        window.requestAnimationFrame(() => {
            if (keyRenameInput) {
                keyRenameInput.focus();
            }
        });
    });

    const addKeyButton = document.querySelector('[data-webauthn-add]');
    if (addKeyButton && !isWebAuthnSupported) {
        addKeyButton.disabled = true;
        addKeyButton.title = 'Dodawanie kluczy PassKey Login nie jest obsługiwane w tej przeglądarce.';
    }

    if (addKeyButton && isWebAuthnSupported) {
        addKeyButton.addEventListener('click', async () => {
            try {
                const desiredName = await requestKeyName();
                if (desiredName === null) {
                    return;
                }
                addKeyButton.disabled = true;
                showSecurityMessage('Rozpoczynanie rejestracji nowego klucza…', 'info');
                const startPayload = desiredName ? JSON.stringify({ displayName: desiredName }) : JSON.stringify({});
                const start = await fetchJson('API/account/start_webauthn_registration.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: startPayload,
                });
                if (!start) {
                    return;
                }
                const options = prepareCreateOptions(start.options);
                const credential = await navigator.credentials.create({ publicKey: options.publicKey });
                if (!credential) {
                    throw new Error('Rejestracja klucza została przerwana.');
                }
                const payload = registrationPayload(credential, desiredName ? { name: desiredName } : {});
                await fetchJson('API/account/finish_webauthn_registration.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                });
                showSecurityMessage('Dodano nowy klucz bezpieczeństwa. Odświeżanie…', 'success');
                window.setTimeout(() => {
                    window.location.reload();
                }, 800);
            } catch (error) {
                console.error(error);
                if (error?.name === 'NotAllowedError' || error?.name === 'AbortError') {
                    showSecurityMessage('Rejestracja PassKey Login została anulowana.', 'info');
                } else {
                    const message = error?.payload?.message || error.message || 'Nie udało się dodać klucza bezpieczeństwa.';
                    showSecurityMessage(message);
                }
            } finally {
                addKeyButton.disabled = false;
            }
        });
    }

    const credentialsList = document.querySelector('[data-webauthn-list]');
    if (credentialsList) {
        credentialsList.addEventListener('click', async (event) => {
            const actionButton = event.target.closest('[data-credential-action]');
            if (!actionButton) {
                return;
            }
            const container = actionButton.closest('[data-credential-id]');
            if (!container) {
                return;
            }
            const credentialId = Number(container.dataset.credentialId);
            const action = actionButton.dataset.credentialAction;
            if (!credentialId || !action) {
                return;
            }

            if (action === 'remove') {
                if (!isVerified) {
                    showVerificationFeedback('Najpierw potwierdź swoją tożsamość w sekcji powyżej.', 'info');
                    focusVerification();
                    return;
                }
                try {
                    actionButton.disabled = true;
                    showSecurityMessage('Usuwanie klucza…', 'info');
                    await fetchJson('API/account/remove_webauthn_credential.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ credential_id: credentialId, csrf: currentCsrf }),
                    });
                    showSecurityMessage('Klucz został usunięty. Odświeżanie…', 'success');
                    window.setTimeout(() => {
                        window.location.reload();
                    }, 600);
                } catch (error) {
                    console.error(error);
                    const message = error?.payload?.message || error.message || 'Nie udało się usunąć klucza.';
                    showSecurityMessage(message);
                } finally {
                    actionButton.disabled = false;
                }
            } else if (action === 'rename') {
                const currentName = container.querySelector('h3')?.textContent.trim() || '';
                const newName = await requestRenameName(currentName);
                if (newName === null) {
                    return;
                }
                try {
                    actionButton.disabled = true;
                    showSecurityMessage('Aktualizowanie nazwy klucza…', 'info');
                    await fetchJson('API/account/rename_webauthn_credential.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ credential_id: credentialId, name: newName, csrf: currentCsrf }),
                    });
                    if (newName) {
                        const header = container.querySelector('h3');
                        if (header) {
                            header.textContent = newName;
                        }
                    }
                    showSecurityMessage('Nazwa klucza została zaktualizowana.', 'success');
                } catch (error) {
                    console.error(error);
                    const message = error?.payload?.message || error.message || 'Nie udało się zaktualizować nazwy klucza.';
                    showSecurityMessage(message);
                } finally {
                    actionButton.disabled = false;
                }
            }
        });
    }
})();

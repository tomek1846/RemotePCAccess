(function () {
    const LOCKDOWN_KEY = 'global_lockdown';
    const VISIBILITY_KEY = 'is_visible';

    const ready = (callback) => {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', callback, { once: true });
        } else {
            callback();
        }
    };

    function parseRequires(input) {
        if (!input) {
            return [];
        }
        const raw = input.getAttribute('data-requires');
        if (!raw) {
            return [];
        }
        return raw
            .split(',')
            .map((value) => value.trim())
            .filter(Boolean);
    }

    function findPermissionRow(card, key) {
        return card.querySelector(`[data-permission-row][data-permission-key="${key}"]`);
    }

    function getInputKey(input) {
        if (!input) {
            return null;
        }
        const explicit = input.getAttribute('data-permission-input-key');
        if (explicit) {
            return explicit;
        }
        const row = input.closest('[data-permission-row]');
        if (row) {
            const rowKey = row.getAttribute('data-permission-key');
            if (rowKey) {
                return rowKey;
            }
        }
        return null;
    }

    function isQuickActionExempt(input) {
        return Boolean(input && input.hasAttribute('data-quick-exempt'));
    }

    function showAlert(card, message, tone = 'warning') {
        const alertBox = card.querySelector('[data-permission-alert]');
        if (!alertBox) {
            return;
        }
        alertBox.textContent = message;
        alertBox.hidden = false;
        alertBox.classList.remove(
            'admin-card__alert--success',
            'admin-card__alert--error',
            'admin-card__alert--info',
            'admin-card__alert--warning',
        );
        alertBox.classList.add(`admin-card__alert--${tone}`);
    }

    function clearAlert(card) {
        const alertBox = card.querySelector('[data-permission-alert]');
        if (!alertBox) {
            return;
        }
        alertBox.hidden = true;
        alertBox.textContent = '';
        alertBox.classList.remove(
            'admin-card__alert--success',
            'admin-card__alert--error',
            'admin-card__alert--info',
            'admin-card__alert--warning',
        );
    }

    function syncGroupCounters(card) {
        card.querySelectorAll('[data-permission-group]').forEach((group) => {
            const counter = group.querySelector('[data-group-counter]');
            if (!counter) {
                return;
            }
            const inputs = group.querySelectorAll('[data-permission-input][data-permission-role="primary"]:not([disabled])');
            let enabled = 0;
            inputs.forEach((input) => {
                if (input.checked) {
                    enabled += 1;
                }
            });
            counter.textContent = `${enabled} / ${inputs.length}`;
        });
    }

    function refreshDependencyState(card, state) {
        card.querySelectorAll('[data-permission-row]').forEach((row) => {
            const input = row.querySelector('[data-permission-input][data-permission-role="primary"]');
            if (!input || input.disabled) {
                row.classList.remove('is-blocked');
                return;
            }
            const requires = parseRequires(input);
            const blocked = requires.some((key) => !state[key]);
            row.classList.toggle('is-blocked', blocked);
        });
    }

    function updateRowState(row, isActive) {
        if (!row) {
            return;
        }
        row.classList.toggle('is-active', Boolean(isActive));
    }

    function syncTriStateRow(row, store) {
        if (!row) {
            return;
        }
        const visibilityKey = row.getAttribute('data-visibility-key');
        if (!visibilityKey) {
            return;
        }
        const primaryKey = row.getAttribute('data-permission-key');
        const state = store.state || {};
        const isEnabled = Boolean(state[primaryKey]);
        const isVisible = Boolean(state[visibilityKey]);
        let mode = 'deny';
        if (isEnabled && isVisible) {
            mode = 'allow';
        } else if (!isEnabled && !isVisible) {
            mode = 'hide';
        }
        const triSwitch = row.querySelector('[data-tristate-switch]');
        if (triSwitch) {
            triSwitch.setAttribute('data-tristate-mode', mode);
        }
        row.querySelectorAll('[data-tristate-option]').forEach((button) => {
            const value = button.getAttribute('data-tristate-value');
            const selected = value === mode;
            button.classList.toggle('is-selected', selected);
            button.setAttribute('aria-pressed', selected ? 'true' : 'false');
        });
    }

    function updateCardVisualState(card, store) {
        const state = store.state;
        const isLockdown = Boolean(state[LOCKDOWN_KEY]);
        const isVisible = Boolean(state[VISIBILITY_KEY]);

        card.classList.toggle('admin-card--lockdown', isLockdown);
        card.classList.toggle('admin-card--suspended', isLockdown || !isVisible);

        const hiddenChip = card.querySelector('[data-suspended-chip]');
        if (hiddenChip) {
            hiddenChip.hidden = isVisible;
        }

        const lockdownChip = card.querySelector('[data-lockdown-chip]');
        if (lockdownChip) {
            lockdownChip.hidden = !isLockdown;
        }

        const statusChip = card.querySelector('[data-status-chip]');
        if (statusChip) {
            const defaultLabel = statusChip.getAttribute('data-default-label') || statusChip.textContent || '';
            const defaultClass = statusChip.getAttribute('data-default-class') || 'status-chip--unknown';
            statusChip.classList.forEach((cls) => {
                if (cls.startsWith('status-chip--') && cls !== 'status-chip') {
                    statusChip.classList.remove(cls);
                }
            });

            if (isLockdown) {
                const savedLockdown = Boolean(store.saved.permissions[LOCKDOWN_KEY]);
                statusChip.classList.add('status-chip--lockdown');
                statusChip.textContent = savedLockdown
                    ? 'Całkowita blokada aktywna'
                    : 'Całkowita blokada (czeka na zapis)';
            } else if (!isVisible) {
                const savedVisible = Boolean(store.saved.permissions[VISIBILITY_KEY]);
                statusChip.classList.add('status-chip--suspended');
                statusChip.textContent = savedVisible
                    ? 'Ukrycie (czeka na zapis)'
                    : 'Ukryty w panelu użytkownika';
            } else {
                statusChip.classList.add(defaultClass);
                statusChip.textContent = defaultLabel;
            }
        }
    }

    function updateStatusNote(card, store) {
        const note = card.querySelector('[data-suspension-note]');
        if (!note) {
            return;
        }

        const savedLockdown = Boolean(store.saved.permissions[LOCKDOWN_KEY]);
        const savedVisible = Boolean(store.saved.permissions[VISIBILITY_KEY]);
        const isLockdown = Boolean(store.state[LOCKDOWN_KEY]);
        const isVisible = Boolean(store.state[VISIBILITY_KEY]);
        const savedName = store.saved.customName ?? '';
        const currentName = store.customName ?? '';

        let message = '';
        if (isLockdown !== savedLockdown) {
            message = isLockdown
                ? 'Po zapisaniu komputer będzie całkowicie zablokowany. Użytkownik zobaczy komunikat o blokadzie.'
                : 'Po zapisaniu blokada zostanie zdjęta.';
        } else if (isVisible !== savedVisible) {
            message = isVisible
                ? 'Po zapisaniu komputer ponownie pojawi się na liście głównej.'
                : 'Po zapisaniu komputer zniknie z listy, ale pozostanie dostępny z linku.';
        } else if (currentName !== savedName) {
            message = currentName === ''
                ? 'Po zapisaniu przywrócisz nazwę systemową.'
                : 'Po zapisaniu nowa nazwa pojawi się w panelu użytkownika.';
        }

        if (message) {
            note.textContent = message;
            note.hidden = false;
        } else {
            note.textContent = '';
            note.hidden = true;
        }
    }

    function setCardErrors(card, errors) {
        const container = card.querySelector('[data-form-errors]');
        if (!container) {
            return;
        }
        const list = container.querySelector('[data-error-list]');
        if (!Array.isArray(errors) || errors.length === 0) {
            if (list) {
                list.innerHTML = '';
            }
            container.hidden = true;
            return;
        }

        if (list) {
            list.innerHTML = '';
            errors.forEach((error) => {
                const item = document.createElement('li');
                item.textContent = error;
                list.appendChild(item);
            });
        }
        container.hidden = false;
    }

    const statusClasses = ['admin-header__status--success', 'admin-header__status--error', 'admin-header__status--info'];
    let statusHideTimer = null;

    function getStatusBar() {
        return document.querySelector('[data-global-status]');
    }

    function hideGlobalStatus() {
        const bar = getStatusBar();
        if (!bar) {
            return;
        }
        bar.hidden = true;
        bar.textContent = '';
        statusClasses.forEach((cls) => bar.classList.remove(cls));
    }

    function showGlobalStatus(message, tone = 'info', options = {}) {
        const bar = getStatusBar();
        if (!bar) {
            return;
        }
        if (statusHideTimer) {
            window.clearTimeout(statusHideTimer);
            statusHideTimer = null;
        }
        statusClasses.forEach((cls) => bar.classList.remove(cls));
        bar.classList.add(`admin-header__status--${tone}`);
        bar.textContent = message;
        bar.hidden = false;

        if (!options.persist) {
            const duration = typeof options.duration === 'number' ? options.duration : 3500;
            statusHideTimer = window.setTimeout(() => {
                hideGlobalStatus();
            }, duration);
        }
    }

    function hasPendingChanges(store) {
        const savedPermissions = store.saved.permissions || {};
        const permissionsChanged = Object.keys(store.state).some(
            (key) => Boolean(store.state[key]) !== Boolean(savedPermissions[key]),
        );
        const savedName = store.saved.customName ?? '';
        const currentName = store.customName ?? '';
        return permissionsChanged || savedName !== currentName;
    }

    function refreshOverviewStats() {
        const cards = Array.from(document.querySelectorAll('[data-admin-card]'));
        const total = cards.length;
        let visible = 0;
        let lockdown = 0;

        cards.forEach((card) => {
            const store = card.__store;
            if (store && store.saved && store.saved.permissions) {
                if (store.saved.permissions[VISIBILITY_KEY]) {
                    visible += 1;
                }
                if (store.saved.permissions[LOCKDOWN_KEY]) {
                    lockdown += 1;
                }
                return;
            }

            const attrVisible = card.getAttribute('data-current-visibility') === '1';
            const attrLockdown = card.getAttribute('data-current-lockdown') === '1';
            if (attrVisible) {
                visible += 1;
            }
            if (attrLockdown) {
                lockdown += 1;
            }
        });

        const totalEl = document.querySelector('[data-overview="total"]');
        if (totalEl) {
            totalEl.textContent = String(total);
        }
        const visibleEl = document.querySelector('[data-overview="visible"]');
        if (visibleEl) {
            visibleEl.textContent = String(visible);
        }
        const lockdownEl = document.querySelector('[data-overview="lockdown"]');
        if (lockdownEl) {
            lockdownEl.textContent = String(lockdown);
        }
    }

    function applyCardState(card, store) {
        card.querySelectorAll('[data-permission-row]').forEach((row) => {
            const primaryKey = row.getAttribute('data-permission-key');
            const primaryInput = row.querySelector('[data-permission-input][data-permission-role="primary"]');
            if (primaryInput && primaryKey) {
                const value = Boolean(store.state[primaryKey]);
                primaryInput.checked = value;
                updateRowState(row, value);
            }
            row.querySelectorAll('[data-permission-input]:not([data-permission-role="primary"])').forEach((input) => {
                const key = getInputKey(input);
                if (!key) {
                    return;
                }
                input.checked = Boolean(store.state[key]);
            });
            syncTriStateRow(row, store);
        });
        refreshDependencyState(card, store.state);
        syncGroupCounters(card);
        updateCardVisualState(card, store);
    }

    function scheduleSave(card, store, options = {}) {
        if (store.saveTimer) {
            window.clearTimeout(store.saveTimer);
        }
        const delay = options.immediate ? 0 : 350;
        const attemptSave = () => {
            if (store.saving) {
                store.saveTimer = window.setTimeout(attemptSave, 200);
                return;
            }
            store.saveTimer = null;
            performSave(card, store);
        };
        store.saveTimer = window.setTimeout(attemptSave, delay);
    }

    function markDirty(card, store, options = {}) {
        const hasChanges = hasPendingChanges(store);
        if (!hasChanges) {
            store.dirty = false;
            card.classList.remove('is-dirty');
            if (store.saveTimer) {
                window.clearTimeout(store.saveTimer);
                store.saveTimer = null;
            }
            updateStatusNote(card, store);
            return;
        }

        store.dirty = true;
        card.classList.add('is-dirty');
        updateStatusNote(card, store);
        if (store.saving && store.currentRequest) {
            try {
                store.currentRequest.abort();
            } catch (error) {
                /* Ignore abort errors from already completed requests. */
            }
        }
        scheduleSave(card, store, options);
    }

    function setPermission(card, store, input, value, options = {}) {
        if (!input || input.disabled) {
            return false;
        }
        const row = input.closest('[data-permission-row]');
        const key = getInputKey(input);
        if (!row || !key) {
            return false;
        }
        const rowKey = row.getAttribute('data-permission-key');
        const boolValue = Boolean(value);
        const visited = options.visited || new Set();
        if (visited.has(key) && store.state[key] === boolValue) {
            return true;
        }
        visited.add(key);
        const nextOptions = Object.assign({}, options, { visited });

        if (boolValue && !options.skipDependencies) {
            const requirements = parseRequires(input);
            requirements.forEach((requiredKey) => {
                if (store.state[requiredKey]) {
                    return;
                }
                const requiredRow = findPermissionRow(card, requiredKey);
                if (!requiredRow) {
                    store.state[requiredKey] = true;
                    return;
                }
                if (requiredRow.hasAttribute('data-temporary-disabled')) {
                    return;
                }
                if (requiredRow.hasAttribute('data-visibility-key')) {
                    setTriState(card, store, requiredRow, 'allow', Object.assign({}, nextOptions, { skipValidation: false }));
                } else {
                    const requiredInput = requiredRow.querySelector('[data-permission-input][data-permission-role="primary"]');
                    if (requiredInput && !requiredInput.disabled) {
                        setPermission(card, store, requiredInput, true, Object.assign({}, nextOptions));
                    }
                }
            });
        }

        const requires = parseRequires(input);
        const missing = boolValue ? requires.filter((requiredKey) => !store.state[requiredKey]) : [];
        if (missing.length > 0 && !options.skipValidation) {
            const missingLabels = missing.map((requiredKey) => {
                const requiredRow = findPermissionRow(card, requiredKey);
                const labelText = requiredRow
                    ? requiredRow.getAttribute('data-permission-label') || requiredKey
                    : requiredKey;
                return `„${labelText}”`;
            });
            const label = row.getAttribute('data-permission-label') || key;
            showAlert(card, `Aby aktywować „${label}” włącz ${missingLabels.join(', ')}.`, 'warning');
            input.checked = Boolean(store.state[key]);
            if (rowKey === key) {
                updateRowState(row, store.state[key]);
            }
            return false;
        }

        store.state[key] = boolValue;
        input.checked = boolValue;
        if (rowKey === key) {
            updateRowState(row, boolValue);
        }
        clearAlert(card);
        applyCardState(card, store);
        markDirty(card, store, options);
        return true;
    }

    function setTriState(card, store, row, mode, options = {}) {
        if (!row) {
            return;
        }
        const primaryInput = row.querySelector('[data-permission-input][data-permission-role="primary"]');
        const visibilityKey = row.getAttribute('data-visibility-key');
        if (!primaryInput || !visibilityKey) {
            return;
        }
        const visibilityInput = row.querySelector(`[data-permission-input][data-permission-input-key="${visibilityKey}"]`);

        let allow = false;
        let visible = true;
        switch (mode) {
            case 'allow':
                allow = true;
                visible = true;
                break;
            case 'hide':
                allow = false;
                visible = false;
                break;
            default:
                allow = false;
                visible = true;
                break;
        }

        setPermission(card, store, primaryInput, allow, Object.assign({}, options));
        if (visibilityInput) {
            setPermission(card, store, visibilityInput, visible, Object.assign({}, options, { skipValidation: true }));
        } else {
            store.state[visibilityKey] = visible;
            markDirty(card, store, options);
        }
        syncTriStateRow(row, store);
    }

    async function performSave(card, store) {
        if (!store.dirty || store.saving) {
            return;
        }

        const form = card.querySelector('.admin-card__form');
        if (!form) {
            return;
        }

        if (store.currentRequest) {
            store.currentRequest.abort();
        }

        const controller = new AbortController();
        store.currentRequest = controller;
        store.saving = true;
        card.classList.add('is-saving');
        showGlobalStatus('Zapisywanie…', 'info', { persist: true });

        const formData = new FormData();
        const csrfInput = form.querySelector('input[name="csrf"]');
        if (csrfInput) {
            formData.append('csrf', csrfInput.value);
        }
        const applicationInput = form.querySelector('input[name="application_id"]');
        formData.append('application_id', applicationInput ? applicationInput.value : '');
        formData.append('action', 'save');
        formData.append('custom_display_name', store.customName ?? '');

        Object.keys(store.state).forEach((key) => {
            formData.append(`permissions[${key}]`, store.state[key] ? '1' : '0');
        });

        try {
            const response = await fetch(form.getAttribute('action') || window.location.href, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'fetch',
                },
                body: formData,
                signal: controller.signal,
            });

            let payload;
            try {
                payload = await response.json();
            } catch (parseError) {
                if (!response.ok) {
                    throw new Error('Nie udało się zapisać zmian.');
                }
                throw parseError;
            }

            if (!response.ok || !payload || payload.success === false) {
                const errors = payload && Array.isArray(payload.errors)
                    ? payload.errors
                    : ['Nie udało się zapisać zmian.'];
                setCardErrors(card, errors);
                showGlobalStatus((payload && payload.message) || 'Nie udało się zapisać zmian.', 'error', { persist: true });
                return;
            }

            setCardErrors(card, []);

            const normalizedPermissions = {};
            const payloadPermissions = payload.permissions || {};
            Object.keys(store.state).forEach((key) => {
                if (Object.prototype.hasOwnProperty.call(payloadPermissions, key)) {
                    normalizedPermissions[key] = Boolean(payloadPermissions[key]);
                } else {
                    normalizedPermissions[key] = Boolean(store.state[key]);
                }
            });
            store.saved.permissions = normalizedPermissions;
            store.state = Object.assign({}, normalizedPermissions);

            const savedName = payload.custom_display_name !== undefined && payload.custom_display_name !== null
                ? String(payload.custom_display_name)
                : '';
            store.saved.customName = savedName;
            store.customName = savedName;
            if (store.nameInput) {
                store.nameInput.value = savedName;
            }

            store.dirty = false;
            card.classList.remove('is-dirty');
            card.setAttribute('data-current-lockdown', store.saved.permissions[LOCKDOWN_KEY] ? '1' : '0');
            card.setAttribute('data-current-visibility', store.saved.permissions[VISIBILITY_KEY] ? '1' : '0');
            applyCardState(card, store);
            updateStatusNote(card, store);
            clearAlert(card);
            showGlobalStatus(payload.message || 'Zmiany zostały zapisane.', 'success');
            refreshOverviewStats();
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }
            const message = error.message || 'Nie udało się zapisać zmian.';
            setCardErrors(card, [message]);
            showGlobalStatus(message, 'error', { persist: true });
        } finally {
            if (store.currentRequest === controller) {
                store.currentRequest = null;
            }
            store.saving = false;
            card.classList.remove('is-saving');
        }
    }

    ready(() => {
        document.querySelectorAll('[data-admin-card]').forEach((card) => {
            const inputs = Array.from(card.querySelectorAll('[data-permission-input]'));
            const state = {};
            inputs.forEach((input) => {
                const key = getInputKey(input);
                if (!key) {
                    return;
                }
                state[key] = input.checked;
                const row = input.closest('[data-permission-row]');
                if (row) {
                    const rowKey = row.getAttribute('data-permission-key');
                    if (rowKey && rowKey === key) {
                        updateRowState(row, input.checked);
                    }
                }
            });

            const nameInput = card.querySelector('input[name="custom_display_name"]');
            const initialName = nameInput ? nameInput.value : '';

            const store = {
                state,
                saved: {
                    permissions: Object.assign({}, state),
                    customName: initialName,
                },
                customName: initialName,
                dirty: false,
                saveTimer: null,
                saving: false,
                currentRequest: null,
                nameInput,
            };
            card.__store = store;

            applyCardState(card, store);
            updateStatusNote(card, store);

            inputs.forEach((input) => {
                input.addEventListener('change', () => {
                    setPermission(card, store, input, input.checked);
                });
            });

            card.querySelectorAll('[data-permission-row][data-visibility-key]').forEach((row) => {
                row.querySelectorAll('[data-tristate-option]').forEach((button) => {
                    button.addEventListener('click', () => {
                        if (button.disabled) {
                            return;
                        }
                        const value = button.getAttribute('data-tristate-value') || 'deny';
                        setTriState(card, store, row, value);
                    });
                });
            });

            card.querySelectorAll('[data-permission-group]').forEach((group) => {
                const buttons = group.querySelectorAll('[data-group-action]');
                if (!buttons.length) {
                    return;
                }
                buttons.forEach((button) => {
                    button.addEventListener('click', () => {
                        if (button.disabled) {
                            return;
                        }
                        const action = button.getAttribute('data-group-action');
                        group.querySelectorAll('[data-permission-row]').forEach((row) => {
                            if (row.hasAttribute('data-temporary-disabled')) {
                                return;
                            }
                            const primaryInput = row.querySelector('[data-permission-input][data-permission-role="primary"]');
                            if (!primaryInput || primaryInput.disabled || isQuickActionExempt(primaryInput)) {
                                return;
                            }
                            if (action === 'select-all') {
                                if (row.hasAttribute('data-visibility-key')) {
                                    setTriState(card, store, row, 'allow', { skipValidation: true });
                                } else {
                                    setPermission(card, store, primaryInput, true, { skipValidation: true });
                                }
                            } else if (action === 'hide-all') {
                                if (row.hasAttribute('data-visibility-key')) {
                                    setTriState(card, store, row, 'hide', { skipValidation: true });
                                } else {
                                    setPermission(card, store, primaryInput, false, { skipValidation: true });
                                }
                            } else if (action === 'clear-all') {
                                if (row.hasAttribute('data-visibility-key')) {
                                    setTriState(card, store, row, 'deny', { skipValidation: true });
                                } else {
                                    setPermission(card, store, primaryInput, false, { skipValidation: true });
                                }
                            }
                        });
                    });
                });
            });

            card.querySelectorAll('[data-card-action]').forEach((button) => {
                button.addEventListener('click', () => {
                    if (button.disabled) {
                        return;
                    }
                    const action = button.getAttribute('data-card-action');
                    if (action === 'expand') {
                        card.querySelectorAll('[data-permission-group]').forEach((group) => {
                            group.open = true;
                        });
                    } else if (action === 'collapse') {
                        card.querySelectorAll('[data-permission-group]').forEach((group) => {
                            group.open = false;
                        });
                    }
                });
            });

            if (nameInput) {
                nameInput.addEventListener('input', () => {
                    store.customName = nameInput.value;
                    markDirty(card, store);
                });
                nameInput.addEventListener('change', () => {
                    store.customName = nameInput.value;
                    markDirty(card, store, { immediate: true });
                });
                nameInput.addEventListener('blur', () => {
                    store.customName = nameInput.value;
                    markDirty(card, store, { immediate: true });
                });
            }

            const form = card.querySelector('.admin-card__form');
            if (form) {
                form.addEventListener('submit', (event) => {
                    event.preventDefault();
                    markDirty(card, store, { immediate: true });
                });
            }
        });

        document.querySelectorAll('form[data-confirm]').forEach((form) => {
            form.addEventListener('submit', (event) => {
                const message = form.getAttribute('data-confirm');
                if (message && !window.confirm(message)) {
                    event.preventDefault();
                }
            });
        });

        refreshOverviewStats();
    });
})();

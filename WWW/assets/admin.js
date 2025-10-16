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

    const parseRequires = (input) => {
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
    };

    const findPermissionRow = (card, key) => card.querySelector(`[data-permission-row][data-permission-key="${key}"]`);
    const isQuickActionExempt = (input) => Boolean(input && input.hasAttribute('data-quick-exempt'));

    const showAlert = (card, message, tone = 'warning') => {
        const alertBox = card.querySelector('[data-permission-alert]');
        if (!alertBox) {
            return;
        }
        alertBox.textContent = message;
        alertBox.hidden = false;
        alertBox.classList.remove('admin-card__alert--success', 'admin-card__alert--error', 'admin-card__alert--info', 'admin-card__alert--warning');
        alertBox.classList.add(`admin-card__alert--${tone}`);
    };

    const clearAlert = (card) => {
        const alertBox = card.querySelector('[data-permission-alert]');
        if (!alertBox) {
            return;
        }
        alertBox.hidden = true;
        alertBox.textContent = '';
        alertBox.classList.remove('admin-card__alert--success', 'admin-card__alert--error', 'admin-card__alert--info', 'admin-card__alert--warning');
    };

    const syncGroupCounters = (card) => {
        card.querySelectorAll('[data-permission-group]').forEach((group) => {
            const counter = group.querySelector('[data-group-counter]');
            if (!counter) {
                return;
            }
            const inputs = group.querySelectorAll('[data-permission-input]:not([disabled])');
            let enabled = 0;
            inputs.forEach((input) => {
                if (input.checked) {
                    enabled += 1;
                }
            });
            counter.textContent = `${enabled} / ${inputs.length}`;
        });
    };

    const refreshDependencyState = (card, state) => {
        card.querySelectorAll('[data-permission-row]').forEach((row) => {
            const input = row.querySelector('[data-permission-input]');
            if (!input || input.disabled) {
                row.classList.remove('is-blocked');
                return;
            }
            const requires = parseRequires(input);
            const blocked = requires.some((key) => !state[key]);
            if (blocked) {
                row.classList.add('is-blocked');
            } else {
                row.classList.remove('is-blocked');
            }
        });
    };

    const updateRowState = (row, isActive) => {
        if (!row) {
            return;
        }
        row.classList.toggle('is-active', Boolean(isActive));
    };

    const updateStatusNote = (card, state) => {
        const note = card.querySelector('[data-suspension-note]');
        if (!note) {
            return;
        }

        const defaultSuspended = card.getAttribute('data-current-suspension') === '1';
        const defaultLockdown = card.getAttribute('data-current-lockdown') === '1';
        const isLockdown = Boolean(state[LOCKDOWN_KEY]);
        const isVisible = Boolean(state[VISIBILITY_KEY]);
        const willBeSuspended = !isVisible || isLockdown;

        let message = '';
        if (isLockdown && !defaultLockdown) {
            message = 'Po zapisaniu komputer zostanie całkowicie zablokowany i ukryty dla użytkowników.';
        } else if (!isLockdown && defaultLockdown) {
            message = 'Całkowita blokada zostanie zdjęta po zapisaniu zmian.';
        } else if (willBeSuspended && !defaultSuspended) {
            message = 'Po zapisaniu komputer stanie się niewidoczny dla użytkowników.';
        } else if (!willBeSuspended && defaultSuspended) {
            message = 'Po zapisaniu komputer wróci do panelu użytkowników.';
        }

        if (message) {
            note.textContent = message;
            note.hidden = false;
        } else {
            note.textContent = '';
            note.hidden = true;
        }
    };

    const applyLockdownState = (card, state) => {
        const isLockdown = Boolean(state[LOCKDOWN_KEY]);
        card.classList.toggle('admin-card--lockdown', isLockdown);
        card.querySelectorAll('[data-permission-row]').forEach((row) => {
            const key = row.getAttribute('data-permission-key');
            if (!key || key === LOCKDOWN_KEY) {
                return;
            }
            const input = row.querySelector('[data-permission-input]');
            if (!input) {
                return;
            }
            const isTemporarilyDisabled = row.hasAttribute('data-temporary-disabled');
            if (isTemporarilyDisabled) {
                return;
            }
            if (isLockdown) {
                input.disabled = true;
                row.classList.add('is-disabled');
                row.setAttribute('data-lockdown-disabled', '1');
            } else if (row.hasAttribute('data-lockdown-disabled')) {
                input.disabled = false;
                row.classList.remove('is-disabled');
                row.removeAttribute('data-lockdown-disabled');
            }
        });

        card.querySelectorAll('[data-quick-action]').forEach((button) => {
            button.disabled = isLockdown;
            button.classList.toggle('is-disabled', isLockdown);
        });
    };

    const updateSuspensionState = (card, state) => {
        const isVisible = Boolean(state[VISIBILITY_KEY]);
        const isLockdown = Boolean(state[LOCKDOWN_KEY]);
        const isSuspended = !isVisible || isLockdown;
        card.classList.toggle('admin-card--suspended', isSuspended);
        const suspendedChip = card.querySelector('[data-suspended-chip]');
        if (suspendedChip) {
            suspendedChip.hidden = !isSuspended;
        }
        const lockdownChip = card.querySelector('[data-lockdown-chip]');
        if (lockdownChip) {
            lockdownChip.hidden = !isLockdown;
        }
        const defaultLockdown = card.getAttribute('data-current-lockdown') === '1';
        const defaultSuspended = card.getAttribute('data-current-suspension') === '1';
        const statusChip = card.querySelector('[data-status-chip]');
        if (statusChip) {
            const defaultLabel = statusChip.getAttribute('data-default-label') || statusChip.textContent || '';
            const defaultClass = statusChip.getAttribute('data-default-class') || 'status-chip--unknown';
            const resetStatusClasses = () => {
                statusChip.classList.forEach((cls) => {
                    if (cls.startsWith('status-chip--') && cls !== 'status-chip') {
                        statusChip.classList.remove(cls);
                    }
                });
            };
            if (!isSuspended) {
                resetStatusClasses();
                statusChip.classList.add(defaultClass);
                statusChip.textContent = defaultLabel;
                statusChip.classList.remove('status-chip--suspended');
                statusChip.classList.remove('status-chip--lockdown');
            } else {
                resetStatusClasses();
                if (isLockdown) {
                    const label = defaultLockdown ? defaultLabel : 'Całkowita blokada (do zapisu)';
                    statusChip.textContent = label;
                    statusChip.classList.add('status-chip--lockdown');
                } else {
                    const label = defaultSuspended ? defaultLabel : 'Zawieszony';
                    statusChip.textContent = label;
                    statusChip.classList.add('status-chip--suspended');
                }
            }
        }
        updateStatusNote(card, state);
        applyLockdownState(card, state);
    };

    const findInputByKey = (card, key) => card.querySelector(`[data-permission-input][name="permissions[${key}]"]`);

    const setPermission = (card, state, input, value, options = {}) => {
        if (!input || input.disabled) {
            return false;
        }
        const row = input.closest('[data-permission-row]');
        const key = row ? row.getAttribute('data-permission-key') : null;
        if (!key) {
            return false;
        }

        const boolValue = Boolean(value);

        if (state[LOCKDOWN_KEY] && key !== LOCKDOWN_KEY && boolValue && !options.skipLockdownCascade) {
            return false;
        }

        const requires = parseRequires(input);
        if (boolValue && !options.skipValidation) {
            const missing = requires.filter((requiredKey) => !state[requiredKey]);
            if (missing.length > 0) {
                const missingLabels = missing.map((missingKey) => {
                    const missingRow = findPermissionRow(card, missingKey);
                    const labelText = missingRow ? missingRow.getAttribute('data-permission-label') || missingKey : missingKey;
                    return `„${labelText}”`;
                });
                const label = row.getAttribute('data-permission-label') || key;
                showAlert(card, `Do tego komputera jest zablokowane uprawnienie ${missingLabels.join(', ')}. Włącz je, aby aktywować „${label}”.`, 'warning');
                card.scrollIntoView({ behavior: 'smooth', block: 'start' });
                input.checked = false;
                return false;
            }
        }

        if (boolValue && options.skipValidation) {
            requires.forEach((requiredKey) => {
                if (!state[requiredKey]) {
                    const requiredInput = findInputByKey(card, requiredKey);
                    if (requiredInput && requiredInput !== input) {
                        setPermission(card, state, requiredInput, true, { skipValidation: true });
                    } else {
                        state[requiredKey] = true;
                    }
                }
            });
        }

        state[key] = boolValue;
        input.checked = boolValue;
        updateRowState(row, state[key]);

        if (key === LOCKDOWN_KEY && state[key] && !options.skipLockdownCascade) {
            const visibilityInput = findInputByKey(card, VISIBILITY_KEY);
            if (visibilityInput) {
                setPermission(card, state, visibilityInput, false, { skipValidation: true, skipLockdownCascade: true });
            } else {
                state[VISIBILITY_KEY] = false;
            }

            card.querySelectorAll('[data-permission-input]').forEach((otherInput) => {
                if (otherInput === input) {
                    return;
                }
                const otherRow = otherInput.closest('[data-permission-row]');
                if (!otherRow) {
                    return;
                }
                const otherKey = otherRow.getAttribute('data-permission-key');
                if (!otherKey || otherKey === LOCKDOWN_KEY) {
                    return;
                }
                if (state[otherKey]) {
                    setPermission(card, state, otherInput, false, { skipValidation: true, skipLockdownCascade: true });
                }
            });
        }

        if (!state[key]) {
            const dependents = card.querySelectorAll('[data-permission-input]');
            dependents.forEach((dependentInput) => {
                const dependentRow = dependentInput.closest('[data-permission-row]');
                if (!dependentRow) {
                    return;
                }
                const dependentKey = dependentRow.getAttribute('data-permission-key');
                if (!dependentKey || dependentKey === key) {
                    return;
                }
                const dependentRequires = parseRequires(dependentInput);
                if (dependentRequires.includes(key) && state[dependentKey]) {
                    setPermission(card, state, dependentInput, false, { skipValidation: true });
                }
            });
        }

        refreshDependencyState(card, state);
        syncGroupCounters(card);
        updateSuspensionState(card, state);
        return true;
    };

    ready(() => {
        document.querySelectorAll('[data-admin-card]').forEach((card) => {
            const state = {};
            const inputs = Array.from(card.querySelectorAll('[data-permission-input]'));
            inputs.forEach((input) => {
                const row = input.closest('[data-permission-row]');
                if (!row) {
                    return;
                }
                const key = row.getAttribute('data-permission-key');
                if (!key) {
                    return;
                }
                state[key] = input.checked;
                updateRowState(row, input.checked);
            });

            refreshDependencyState(card, state);
            syncGroupCounters(card);
            updateSuspensionState(card, state);

            inputs.forEach((input) => {
                input.addEventListener('change', () => {
                    if (!setPermission(card, state, input, input.checked)) {
                        input.checked = false;
                        const row = input.closest('[data-permission-row]');
                        if (row) {
                            updateRowState(row, false);
                        }
                    } else {
                        clearAlert(card);
                    }
                });
            });

            card.querySelectorAll('[data-card-action]').forEach((button) => {
                button.addEventListener('click', () => {
                    if (button.disabled) {
                        return;
                    }
                    const action = button.getAttribute('data-card-action');
                    if (action === 'select-all') {
                        inputs.forEach((input) => {
                            if (input.disabled || isQuickActionExempt(input)) {
                                return;
                            }
                            setPermission(card, state, input, true, { skipValidation: true });
                        });
                        clearAlert(card);
                    } else if (action === 'clear-all') {
                        inputs.forEach((input) => {
                            if (input.disabled || isQuickActionExempt(input)) {
                                return;
                            }
                            setPermission(card, state, input, false, { skipValidation: true });
                        });
                        clearAlert(card);
                    } else if (action === 'expand') {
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
        });

        document.querySelectorAll('form[data-confirm]').forEach((form) => {
            form.addEventListener('submit', (event) => {
                const message = form.getAttribute('data-confirm');
                if (message && !window.confirm(message)) {
                    event.preventDefault();
                }
            });
        });
    });
})();

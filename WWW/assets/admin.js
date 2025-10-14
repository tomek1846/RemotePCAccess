(function () {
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
            const inputs = group.querySelectorAll('[data-permission-input]');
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
            if (!input) {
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

    const updateSuspensionState = (card, state) => {
        const isVisible = Boolean(state.is_visible);
        card.classList.toggle('admin-card--suspended', !isVisible);
        const suspendedChip = card.querySelector('[data-suspended-chip]');
        if (suspendedChip) {
            suspendedChip.hidden = isVisible;
        }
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
            if (isVisible) {
                resetStatusClasses();
                statusChip.classList.add(defaultClass);
                statusChip.textContent = defaultLabel;
                statusChip.classList.remove('status-chip--suspended');
            } else {
                resetStatusClasses();
                statusChip.textContent = 'Zawieszony';
                statusChip.classList.add('status-chip--suspended');
            }
        }
    };

    const findInputByKey = (card, key) => card.querySelector(`[data-permission-input][name="permissions[${key}]"]`);

    const setPermission = (card, state, input, value, options = {}) => {
        if (!input) {
            return false;
        }
        const row = input.closest('[data-permission-row]');
        const key = row ? row.getAttribute('data-permission-key') : null;
        if (!key) {
            return false;
        }

        const requires = parseRequires(input);
        if (value && !options.skipValidation) {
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

        if (value && options.skipValidation) {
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

        state[key] = Boolean(value);
        input.checked = Boolean(value);
        updateRowState(row, state[key]);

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
                    const action = button.getAttribute('data-card-action');
                    if (action === 'select-all') {
                        inputs.forEach((input) => {
                            setPermission(card, state, input, true, { skipValidation: true });
                        });
                        clearAlert(card);
                    } else if (action === 'clear-all') {
                        inputs.forEach((input) => {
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
    });
})();

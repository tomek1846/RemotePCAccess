(() => {
    const root = document.querySelector('[data-internet-root]');
    if (!root) {
        return;
    }

    const parseJson = (value) => {
        if (!value) {
            return null;
        }
        try {
            return JSON.parse(value);
        } catch (error) {
            return null;
        }
    };

    const modeIcons = parseJson(root.dataset.modeIcons) || {};
    const existingConfig = parseJson(root.dataset.customConfig) || {};
    const safeHomeDefault = root.dataset.safeHome || '';

    const modal = root.querySelector('[data-custom-modal]');
    if (!modal) {
        return;
    }

    const form = modal.querySelector('form');
    if (!form) {
        return;
    }

    const nameField = form.querySelector('[data-field="name"]');
    const baseField = form.querySelector('[data-field="base"]');
    const blockedField = form.querySelector('[data-field="blocked"]');
    const allowedField = form.querySelector('[data-field="allowed"]');
    const unblockedField = form.querySelector('[data-field="unblocked"]');
    const safeHomeField = form.querySelector('[data-field="safe-home"]');
    const iconOptions = Array.from(form.querySelectorAll('[data-icon-option]'));
    const iconInputs = Array.from(form.querySelectorAll('input[name="custom_icon"]'));

    const toTextareaValue = (value) => {
        if (Array.isArray(value)) {
            return value.join('\n');
        }
        return typeof value === 'string' ? value : '';
    };

    const applyIconSelection = (iconValue) => {
        let activeInput = null;
        iconInputs.forEach((input) => {
            if (input.value === iconValue) {
                input.checked = true;
                activeInput = input;
            }
        });
        if (!activeInput && iconInputs.length > 0) {
            activeInput = iconInputs[0];
            activeInput.checked = true;
            iconValue = activeInput.value;
        }
        iconOptions.forEach((option) => {
            const input = option.querySelector('input[name="custom_icon"]');
            option.classList.toggle('is-selected', !!input && input.checked);
        });
        return iconValue;
    };

    const fillForm = (payload) => {
        const baseMode = typeof payload.base_mode === 'string' && payload.base_mode !== ''
            ? payload.base_mode
            : 'Dostęp do internetu';
        const modeIcon = applyIconSelection(payload.icon || modeIcons[baseMode] || '⬜');
        if (nameField) {
            nameField.value = payload.name || '';
        }
        if (baseField) {
            baseField.value = baseMode;
        }
        if (blockedField) {
            blockedField.value = toTextareaValue(payload.blocked);
        }
        if (allowedField) {
            allowedField.value = toTextareaValue(payload.allowed);
        }
        if (unblockedField) {
            unblockedField.value = toTextareaValue(payload.unblocked);
        }
        if (safeHomeField) {
            safeHomeField.value = payload.safe_home || safeHomeDefault;
        }
        applyIconSelection(modeIcon);
    };

    const openModal = (payload) => {
        fillForm(payload);
        if (typeof modal.showModal === 'function') {
            modal.showModal();
        } else {
            modal.setAttribute('open', 'open');
        }
    };

    const triggers = root.querySelectorAll('[data-custom-trigger]');
    triggers.forEach((trigger) => {
        trigger.addEventListener('click', () => {
            const payload = {
                base_mode: 'Dostęp do internetu',
                name: '',
                icon: '⬜',
                blocked: [],
                allowed: [],
                unblocked: [],
                safe_home: safeHomeDefault,
            };

            if (trigger.dataset.customExisting === 'true') {
                payload.base_mode = typeof existingConfig.base_mode === 'string' && existingConfig.base_mode !== ''
                    ? existingConfig.base_mode
                    : payload.base_mode;
                payload.name = typeof existingConfig.name === 'string' && existingConfig.name !== ''
                    ? existingConfig.name
                    : payload.name;
                payload.icon = typeof existingConfig.icon === 'string' && existingConfig.icon !== ''
                    ? existingConfig.icon
                    : (modeIcons[payload.base_mode] || payload.icon);
                payload.blocked = Array.isArray(existingConfig.blocked) ? existingConfig.blocked.slice() : [];
                payload.allowed = Array.isArray(existingConfig.allowed) ? existingConfig.allowed.slice() : [];
                payload.unblocked = Array.isArray(existingConfig.unblocked) ? existingConfig.unblocked.slice() : [];
                payload.safe_home = typeof existingConfig.safe_home === 'string' && existingConfig.safe_home !== ''
                    ? existingConfig.safe_home
                    : safeHomeDefault;
            } else {
                if (trigger.dataset.customBase) {
                    payload.base_mode = trigger.dataset.customBase;
                }
                if (trigger.dataset.customIcon) {
                    payload.icon = trigger.dataset.customIcon;
                } else if (modeIcons[payload.base_mode]) {
                    payload.icon = modeIcons[payload.base_mode];
                }
                if (trigger.dataset.customName) {
                    payload.name = trigger.dataset.customName;
                }
            }

            if (!payload.name) {
                payload.name = 'Mój tryb internetu';
            }

            openModal(payload);
        });
    });

    const closeModal = () => {
        if (typeof modal.close === 'function') {
            modal.close();
        } else {
            modal.removeAttribute('open');
        }
    };

    modal.querySelectorAll('[data-close-modal]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            closeModal();
        });
    });

    modal.addEventListener('cancel', (event) => {
        event.preventDefault();
        closeModal();
    });

    form.addEventListener('change', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.name === 'custom_icon') {
            applyIconSelection(event.target.value);
        }
    });

    const initialIcon = form.querySelector('input[name="custom_icon"]:checked');
    if (initialIcon) {
        applyIconSelection(initialIcon.value);
    } else if (iconInputs.length > 0) {
        applyIconSelection(iconInputs[0].value);
    }
})();

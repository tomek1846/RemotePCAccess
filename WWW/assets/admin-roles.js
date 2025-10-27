(() => {
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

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

    ready(() => {
        const modal = document.querySelector('[data-role-modal]');
        const body = document.body;
        const form = modal?.querySelector('[data-role-form]') ?? null;
        if (!modal || !form) {
            return;
        }

        const actionField = form.querySelector('[data-role-action]');
        const idField = form.querySelector('[data-role-id]');
        const nameField = form.querySelector('#role-name');
        const displayNameField = form.querySelector('#role-display-name');
        const descriptionField = form.querySelector('#role-description');
        const displayProfileField = form.querySelector('input[name="role_display_in_profile"]');
        const colorTypeSelect = form.querySelector('[data-role-color-type]');
        const borderTypeSelect = form.querySelector('[data-role-border-type]');
        const borderColorSelect = form.querySelector('[data-role-border-color-type]');
        const glowSelect = form.querySelector('[data-role-glow-type]');
        const previewWrapper = form.querySelector('[data-role-preview]');
        const previewBadge = form.querySelector('[data-role-preview-badge]');
        const modalTitle = modal.querySelector('[data-role-modal-title]');
        const submitButton = form.querySelector('[data-role-submit]');

        const updateColorGroup = (target, select) => {
            if (!select) {
                return;
            }
            const value = select.value;
            form
                .querySelectorAll(`[data-role-color-group][data-role-color-for="${target}"]`)
                .forEach((group) => {
                    const active = group.getAttribute('data-role-color-group') === value;
                    group.hidden = !active;
                    group.querySelectorAll('input[type="color"]').forEach((input) => {
                        input.disabled = !active;
                    });
                });
        };

        const updateAllColorGroups = () => {
            updateColorGroup('role', colorTypeSelect);
            updateColorGroup('border', borderColorSelect);
            updateColorGroup('glow', glowSelect);
        };

        const collectColors = (target, type) => {
            if (!type || type === 'none') {
                return [];
            }
            const group = form.querySelector(
                `[data-role-color-group][data-role-color-for="${target}"][data-role-color-group="${type}"]`
            );
            if (!group) {
                return [];
            }
            return Array.from(group.querySelectorAll('input[type="color"]')).map((input) => {
                const fallback = input.getAttribute('data-role-default-color') || '#38bdf8';
                return input.value || fallback;
            });
        };

        const computeBackground = (target, type) => {
            if (type === 'none') {
                return target === 'border' ? 'transparent' : '#38bdf8';
            }
            const colors = collectColors(target, type);
            if (!colors.length) {
                if (type === 'static') {
                    return '#38bdf8';
                }
                return 'linear-gradient(135deg, #38bdf8, #6366f1)';
            }
            if (type === 'static') {
                return colors[0];
            }
            return `linear-gradient(135deg, ${colors.join(', ')})`;
        };

        const computeGlow = (type) => {
            if (type === 'none') {
                return 'none';
            }
            const colors = collectColors('glow', type);
            if (!colors.length) {
                return 'none';
            }
            return colors
                .map((color, index) => {
                    const distance = 6 + index * 6;
                    return `0 0 ${distance}px ${color}`;
                })
                .join(', ');
        };

        const borderRadiusForType = (type) => {
            switch (type) {
                case 'pill':
                    return '999px';
                case 'square':
                    return '0.8rem';
                default:
                    return '0.9rem';
            }
        };

        const borderSizeForType = (type) => (type === 'none' ? '0' : '0.18rem');

        const applyPreview = () => {
            if (!previewWrapper || !previewBadge) {
                return;
            }
            const displayName = displayNameField?.value?.trim() || nameField?.value?.trim() || 'Nowa rola';
            previewBadge.textContent = displayName;
            const colorType = colorTypeSelect?.value || 'static';
            const borderType = borderTypeSelect?.value || 'none';
            const borderColorType = borderColorSelect?.value || 'none';
            const glowType = glowSelect?.value || 'none';
            const background = computeBackground('role', colorType);
            const borderBackground = borderType === 'none' ? 'transparent' : computeBackground('border', borderColorType);
            const borderSize = borderSizeForType(borderType);
            const radius = borderRadiusForType(borderType);
            const glow = computeGlow(glowType);
            previewWrapper.style.setProperty('--role-background', background);
            previewWrapper.style.setProperty('--role-border-background', borderBackground);
            previewWrapper.style.setProperty('--role-border-size', borderSize);
            previewWrapper.style.setProperty('--role-radius', radius);
            previewWrapper.style.setProperty('--role-glow', glow);
        };

        const resetPermissions = () => {
            form.querySelectorAll('input[type="checkbox"][name^="role_permissions_default"]').forEach((input) => {
                input.checked = false;
            });
            form.querySelectorAll('select[name^="role_permissions_existing"]').forEach((select) => {
                select.value = 'inherit';
            });
        };

        const closeModal = () => {
            modal.setAttribute('hidden', '');
            body.classList.remove('has-modal-open');
        };

        const openModal = () => {
            modal.removeAttribute('hidden');
            body.classList.add('has-modal-open');
        };

        const setMode = (mode) => {
            if (mode === 'edit') {
                if (modalTitle) {
                    modalTitle.textContent = 'Edytuj rolę';
                }
                if (submitButton) {
                    submitButton.textContent = 'Zapisz zmiany';
                }
                if (actionField) {
                    actionField.value = 'update_role';
                }
                if (nameField) {
                    nameField.readOnly = true;
                }
            } else {
                if (modalTitle) {
                    modalTitle.textContent = 'Dodaj nową rolę';
                }
                if (submitButton) {
                    submitButton.textContent = 'Dodaj rolę';
                }
                if (actionField) {
                    actionField.value = 'create_role';
                }
                if (nameField) {
                    nameField.readOnly = false;
                }
            }
        };

        const resetForm = () => {
            form.reset();
            if (displayProfileField) {
                displayProfileField.checked = true;
            }
            if (idField) {
                idField.value = '';
            }
            resetPermissions();
            updateAllColorGroups();
            applyPreview();
        };

        document.querySelectorAll('[data-role-modal-dismiss]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                closeModal();
                resetForm();
                setMode('create');
            });
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !modal.hasAttribute('hidden')) {
                closeModal();
                resetForm();
                setMode('create');
            }
        });

        const handleCreate = () => {
            resetForm();
            setMode('create');
            openModal();
        };

        const handleEdit = (button) => {
            resetForm();
            setMode('edit');
            const roleId = button.getAttribute('data-role-id') || '';
            const nameValue = button.getAttribute('data-role-name') || '';
            const displayValue = button.getAttribute('data-role-display') || '';
            const descriptionValue = button.getAttribute('data-role-description') || '';
            const displayProfileValue = button.getAttribute('data-role-display-profile') === '1';
            if (idField) {
                idField.value = roleId;
            }
            if (nameField) {
                nameField.value = nameValue;
            }
            if (displayNameField) {
                displayNameField.value = displayValue;
            }
            if (descriptionField) {
                descriptionField.value = descriptionValue;
            }
            if (displayProfileField) {
                displayProfileField.checked = displayProfileValue;
            }

            if (colorTypeSelect) {
                colorTypeSelect.value = button.getAttribute('data-role-color-type') || 'static';
            }
            if (borderTypeSelect) {
                borderTypeSelect.value = button.getAttribute('data-role-border-type') || 'none';
            }
            if (borderColorSelect) {
                borderColorSelect.value = button.getAttribute('data-role-border-color-type') || 'none';
            }
            if (glowSelect) {
                glowSelect.value = button.getAttribute('data-role-glow-type') || 'none';
            }

            updateAllColorGroups();

            const applyColors = (target, type, dataset) => {
                const group = form.querySelector(
                    `[data-role-color-group][data-role-color-for="${target}"][data-role-color-group="${type}"]`
                );
                if (!group) {
                    return;
                }
                const values = Array.isArray(dataset) ? dataset : [];
                group.querySelectorAll('input[type="color"]').forEach((input, index) => {
                    const fallback = input.getAttribute('data-role-default-color') || input.value;
                    input.value = values[index] || fallback;
                });
            };

            const colorDataset = parseJson(button.getAttribute('data-role-colors')) || [];
            applyColors('role', colorTypeSelect?.value || 'static', colorDataset);

            const borderDataset = parseJson(button.getAttribute('data-role-border-colors')) || [];
            applyColors('border', borderColorSelect?.value || 'none', borderDataset);

            const glowDataset = parseJson(button.getAttribute('data-role-glow-colors')) || [];
            applyColors('glow', glowSelect?.value || 'none', glowDataset);

            resetPermissions();
            const defaultPermissions = parseJson(button.getAttribute('data-role-permissions-default')) || {};
            form.querySelectorAll('input[type="checkbox"][name^="role_permissions_default"]').forEach((input) => {
                const key = input.name.replace('role_permissions_default[', '').replace(']', '');
                input.checked = !!defaultPermissions[key];
            });
            const existingPermissions = parseJson(button.getAttribute('data-role-permissions-existing')) || {};
            form.querySelectorAll('select[name^="role_permissions_existing"]').forEach((select) => {
                const key = select.name.replace('role_permissions_existing[', '').replace(']', '');
                const value = existingPermissions[key];
                if (value === 'enable' || value === 'disable') {
                    select.value = value;
                } else {
                    select.value = 'inherit';
                }
            });

            if (modalTitle) {
                const label = displayValue || nameValue || 'Wybrana rola';
                modalTitle.textContent = `Edytuj rolę ${label}`;
            }

            openModal();
            applyPreview();
        };

        document.querySelectorAll('[data-role-create-open]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                handleCreate();
            });
        });

        document.querySelectorAll('[data-role-edit]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                handleEdit(button);
            });
        });

        if (displayNameField) {
            displayNameField.addEventListener('input', applyPreview);
        }
        if (colorTypeSelect) {
            colorTypeSelect.addEventListener('change', () => {
                updateColorGroup('role', colorTypeSelect);
                applyPreview();
            });
        }
        if (borderTypeSelect) {
            borderTypeSelect.addEventListener('change', applyPreview);
        }
        if (borderColorSelect) {
            borderColorSelect.addEventListener('change', () => {
                updateColorGroup('border', borderColorSelect);
                applyPreview();
            });
        }
        if (glowSelect) {
            glowSelect.addEventListener('change', () => {
                updateColorGroup('glow', glowSelect);
                applyPreview();
            });
        }
        form.querySelectorAll('input[type="color"]').forEach((input) => {
            input.addEventListener('input', applyPreview);
        });

        updateAllColorGroups();
        applyPreview();
    });
})();

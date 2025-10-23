(() => {
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const parseColorList = (value) => {
        if (!value) {
            return [];
        }
        try {
            const parsed = JSON.parse(value);
            if (Array.isArray(parsed)) {
                return parsed.map((entry) => String(entry));
            }
        } catch (error) {
            // Ignore malformed JSON strings.
        }
        if (typeof value === 'string') {
            return value
                .split(',')
                .map((item) => item.trim())
                .filter(Boolean);
        }
        return [];
    };

    ready(() => {
        const body = document.body;
        const globalStatus = document.querySelector('[data-global-status]');
        let statusTimeout = null;

        const showStatus = (message, tone = 'info') => {
            if (!globalStatus) {
                return;
            }
            globalStatus.textContent = message;
            globalStatus.dataset.tone = tone;
            globalStatus.hidden = false;
            if (statusTimeout !== null) {
                window.clearTimeout(statusTimeout);
            }
            statusTimeout = window.setTimeout(() => {
                globalStatus.hidden = true;
            }, 5000);
        };

        const createModal = document.querySelector('[data-role-create-modal]');
        const assignModal = document.querySelector('[data-role-assign-modal]');
        const form = createModal?.querySelector('[data-role-form]') ?? null;
        const modeField = form?.querySelector('[data-role-mode]') ?? null;
        const modalTitle = createModal?.querySelector('[data-role-modal-title]') ?? null;
        const submitButton = createModal?.querySelector('[data-role-submit]') ?? null;
        const nameField = form?.querySelector('[name="role_name"]') ?? null;
        const displayNameField = form?.querySelector('[name="role_display_name"]') ?? null;
        const colorTypeSelect = form?.querySelector('[data-role-color-type]') ?? null;
        const borderTypeSelect = form?.querySelector('[data-role-border-type]') ?? null;
        const borderColorSelect = form?.querySelector('[data-role-border-color-type]') ?? null;
        const glowSelect = form?.querySelector('[data-role-glow-type]') ?? null;
        const previewWrapper = form?.querySelector('[data-role-preview-wrapper]') ?? null;
        const previewBadge = form?.querySelector('[data-role-preview-badge]') ?? null;
        const assignForm = assignModal?.querySelector('[data-role-assign-form]') ?? null;
        const assignRoleName = assignModal?.querySelector('[data-role-assign-role]') ?? null;
        const assignBadgeWrapper = assignModal?.querySelector('[data-role-assign-badge-wrapper]') ?? null;
        const assignBadge = assignModal?.querySelector('[data-role-assign-badge]') ?? null;
        const assignCount = assignModal?.querySelector('[data-role-assign-count]') ?? null;

        const modalStack = [];
        const activeModals = new Set();

        const applyRoleStyle = (element, tokens = {}) => {
            if (!element) {
                return;
            }
            const background = tokens.background ?? '';
            const borderBackground = tokens.borderBackground ?? '';
            const borderSize = tokens.borderSize ?? '';
            const radius = tokens.radius ?? '';
            const glow = tokens.glow ?? '';

            element.style.setProperty('--role-background', background || 'linear-gradient(135deg, #38bdf8, #6366f1)');
            element.style.setProperty('--role-border-background', borderBackground || 'transparent');
            element.style.setProperty('--role-border-size', borderSize || '0');
            element.style.setProperty('--role-radius', radius || '0.9rem');
            element.style.setProperty('--role-glow', glow || 'none');
        };

        const updateColorGroup = (target, select) => {
            if (!form || !select) {
                return;
            }
            const value = select.value;
            form
                .querySelectorAll(`[data-role-color-group][data-role-color-for="${target}"]`)
                .forEach((group) => {
                    const isActive = group.getAttribute('data-role-color-group') === value;
                    group.hidden = !isActive;
                    group.querySelectorAll('input[type="color"]').forEach((input) => {
                        input.disabled = !isActive;
                    });
                });
        };

        const updateAllColorGroups = () => {
            updateColorGroup('role', colorTypeSelect);
            updateColorGroup('border', borderColorSelect);
            updateColorGroup('glow', glowSelect);
        };

        const getColors = (target, type) => {
            if (!form || !type || type === 'none') {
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
            const colors = getColors(target, type);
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
            const colors = getColors('glow', type);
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

        const radiusForType = (type) => {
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

        const setColorInputs = (target, type, serialized) => {
            if (!form || !type || type === 'none') {
                return;
            }
            const group = form.querySelector(
                `[data-role-color-group][data-role-color-for="${target}"][data-role-color-group="${type}"]`
            );
            if (!group) {
                return;
            }
            const colors = parseColorList(serialized);
            const inputs = Array.from(group.querySelectorAll('input[type="color"]'));
            inputs.forEach((input, index) => {
                const fallback = input.getAttribute('data-role-default-color') || input.value || '#38bdf8';
                input.value = colors[index] || fallback;
            });
        };

        const updatePreview = () => {
            if (!form || !previewWrapper || !previewBadge) {
                return;
            }
            const displayName = (displayNameField?.value || '').trim() || 'Nowa rola';
            previewBadge.textContent = displayName;
            const colorType = colorTypeSelect?.value || 'static';
            const borderType = borderTypeSelect?.value || 'none';
            const borderColorType = borderColorSelect?.value || 'none';
            const glowType = glowSelect?.value || 'none';
            const tokens = {
                background: computeBackground('role', colorType),
                borderBackground:
                    borderType === 'none' ? 'transparent' : computeBackground('border', borderColorType),
                borderSize: borderSizeForType(borderType),
                radius: radiusForType(borderType),
                glow: computeGlow(glowType),
            };
            applyRoleStyle(previewWrapper, tokens);
        };

        const resetForm = (mode = 'create') => {
            if (!form) {
                return;
            }
            form.reset();
            if (modeField) {
                modeField.value = mode;
            }
            if (mode === 'create') {
                if (modalTitle) {
                    modalTitle.textContent = 'Dodaj nową rolę';
                }
                if (submitButton) {
                    submitButton.textContent = 'Dodaj rolę';
                }
            }
            updateAllColorGroups();
            updatePreview();
        };

        const openModal = (modal) => {
            if (!modal || activeModals.has(modal)) {
                return;
            }
            modal.removeAttribute('hidden');
            window.requestAnimationFrame(() => {
                modal.classList.add('is-open');
            });
            activeModals.add(modal);
            modalStack.push(modal);
            body.classList.add('has-modal-open');
        };

        const closeModal = (modal) => {
            if (!modal || !activeModals.has(modal)) {
                return;
            }
            modal.classList.remove('is-open');
            window.setTimeout(() => {
                modal.setAttribute('hidden', '');
            }, 200);
            activeModals.delete(modal);
            const index = modalStack.lastIndexOf(modal);
            if (index >= 0) {
                modalStack.splice(index, 1);
            }
            if (modal === createModal) {
                resetForm('create');
            }
            if (modal === assignModal && assignForm) {
                assignForm.reset();
            }
            if (!activeModals.size) {
                body.classList.remove('has-modal-open');
            }
        };

        const registerModal = (modal) => {
            modal.querySelectorAll('[data-role-modal-dismiss]').forEach((trigger) => {
                trigger.addEventListener('click', (event) => {
                    event.preventDefault();
                    closeModal(modal);
                });
            });
        };

        document.querySelectorAll('[data-role-modal]').forEach((modal) => {
            registerModal(modal);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && modalStack.length) {
                const modal = modalStack[modalStack.length - 1];
                closeModal(modal);
            }
        });

        if (form) {
            updateAllColorGroups();
            updatePreview();

            if (displayNameField) {
                displayNameField.addEventListener('input', updatePreview);
            }
            if (colorTypeSelect) {
                colorTypeSelect.addEventListener('change', () => {
                    updateColorGroup('role', colorTypeSelect);
                    updatePreview();
                });
            }
            if (borderTypeSelect) {
                borderTypeSelect.addEventListener('change', updatePreview);
            }
            if (borderColorSelect) {
                borderColorSelect.addEventListener('change', () => {
                    updateColorGroup('border', borderColorSelect);
                    updatePreview();
                });
            }
            if (glowSelect) {
                glowSelect.addEventListener('change', () => {
                    updateColorGroup('glow', glowSelect);
                    updatePreview();
                });
            }
            form.querySelectorAll('input[type="color"]').forEach((input) => {
                input.addEventListener('input', updatePreview);
            });

            form.addEventListener('submit', (event) => {
                event.preventDefault();
                const mode = modeField?.value === 'edit' ? 'edit' : 'create';
                const displayName = (displayNameField?.value || '').trim() || (nameField?.value || '').trim() || 'nowa rola';
                const actionMessage =
                    mode === 'edit'
                        ? `Rola ${displayName} została zaktualizowana (podgląd).`
                        : `Rola ${displayName} została utworzona (podgląd).`;
                showStatus(actionMessage, 'success');
                closeModal(createModal);
            });
        }

        const handleCreateOpen = (button) => {
            resetForm('create');
            if (button?.hasAttribute('data-role-open-template')) {
                const templateName = button.getAttribute('data-role-open-template');
                if (templateName) {
                    const templateButton = document.querySelector(
                        `[data-role-edit][data-role-edit-name="${templateName}"]`
                    );
                    if (templateButton) {
                        if (colorTypeSelect) {
                            colorTypeSelect.value = templateButton.getAttribute('data-role-edit-color-type') || 'static';
                        }
                        if (borderTypeSelect) {
                            borderTypeSelect.value = templateButton.getAttribute('data-role-edit-border-type') || 'none';
                        }
                        if (borderColorSelect) {
                            borderColorSelect.value =
                                templateButton.getAttribute('data-role-edit-border-color-type') || 'none';
                        }
                        if (glowSelect) {
                            glowSelect.value = templateButton.getAttribute('data-role-edit-glow-type') || 'none';
                        }
                        updateAllColorGroups();
                        setColorInputs('role', colorTypeSelect?.value || 'static', templateButton.getAttribute('data-role-edit-colors'));
                        setColorInputs(
                            'border',
                            borderColorSelect?.value || 'none',
                            templateButton.getAttribute('data-role-edit-border-colors')
                        );
                        setColorInputs('glow', glowSelect?.value || 'none', templateButton.getAttribute('data-role-edit-glow-colors'));
                    }
                }
            }
            openModal(createModal);
            updatePreview();
        };

        document.querySelectorAll('[data-role-create-open]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                handleCreateOpen(button);
            });
        });

        document.querySelectorAll('[data-role-edit]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                resetForm('edit');
                if (modeField) {
                    modeField.value = 'edit';
                }
                const nameValue = button.getAttribute('data-role-edit-name') || '';
                const displayValue = button.getAttribute('data-role-edit-display') || '';
                if (nameField) {
                    nameField.value = nameValue;
                }
                if (displayNameField) {
                    displayNameField.value = displayValue;
                }
                if (colorTypeSelect) {
                    colorTypeSelect.value = button.getAttribute('data-role-edit-color-type') || 'static';
                }
                if (borderTypeSelect) {
                    borderTypeSelect.value = button.getAttribute('data-role-edit-border-type') || 'none';
                }
                if (borderColorSelect) {
                    borderColorSelect.value = button.getAttribute('data-role-edit-border-color-type') || 'none';
                }
                if (glowSelect) {
                    glowSelect.value = button.getAttribute('data-role-edit-glow-type') || 'none';
                }
                updateAllColorGroups();
                setColorInputs('role', colorTypeSelect?.value || 'static', button.getAttribute('data-role-edit-colors'));
                setColorInputs(
                    'border',
                    borderColorSelect?.value || 'none',
                    button.getAttribute('data-role-edit-border-colors')
                );
                setColorInputs('glow', glowSelect?.value || 'none', button.getAttribute('data-role-edit-glow-colors'));
                if (modalTitle) {
                    const label = displayValue || nameValue || 'Wybrana rola';
                    modalTitle.textContent = `Edytuj rolę ${label}`;
                }
                if (submitButton) {
                    submitButton.textContent = 'Zapisz zmiany';
                }
                openModal(createModal);
                updatePreview();
            });
        });

        document.querySelectorAll('[data-role-delete]').forEach((button) => {
            button.addEventListener('click', () => {
                const roleName = button.getAttribute('data-role-delete-name') || 'wybraną rolę';
                const confirmed = window.confirm(`Czy na pewno chcesz usunąć rolę ${roleName}?`);
                if (confirmed) {
                    showStatus(`Rola ${roleName} została oznaczona do usunięcia (podgląd).`, 'warning');
                }
            });
        });

        if (assignModal) {
            document.querySelectorAll('[data-role-assign-open]').forEach((button) => {
                button.addEventListener('click', (event) => {
                    event.preventDefault();
                    const displayValue = button.getAttribute('data-role-assign-name') || 'Wybrana rola';
                    const memberValue = button.getAttribute('data-role-assign-members') || '0';
                    if (assignRoleName) {
                        assignRoleName.textContent = displayValue;
                    }
                    if (assignBadge) {
                        assignBadge.textContent = displayValue;
                    }
                    if (assignCount) {
                        assignCount.textContent = memberValue;
                    }
                    applyRoleStyle(assignBadgeWrapper, {
                        background: button.getAttribute('data-role-style-background') || '',
                        borderBackground: button.getAttribute('data-role-style-border-background') || '',
                        borderSize: button.getAttribute('data-role-style-border-size') || '',
                        radius: button.getAttribute('data-role-style-radius') || '',
                        glow: button.getAttribute('data-role-style-glow') || '',
                    });
                    openModal(assignModal);
                });
            });

            assignForm?.addEventListener('submit', (event) => {
                event.preventDefault();
                const roleName = assignRoleName?.textContent?.trim() || 'rola';
                const target = assignForm.querySelector('input[name="role_search"]')?.value.trim() || 'wybranych użytkowników';
                showStatus(`Rola ${roleName} została przypisana do ${target} (podgląd).`, 'success');
                closeModal(assignModal);
            });
        }
    });
})();

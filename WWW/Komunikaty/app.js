(() => {
    const root = document.querySelector('[data-notifications-root]');
    if (!root) {
        return;
    }

    const form = root.querySelector('[data-message-form]');
    if (!form) {
        return;
    }

    const parseJson = (value, fallback) => {
        if (!value) {
            return fallback;
        }
        try {
            const parsed = JSON.parse(value);
            return parsed ?? fallback;
        } catch (error) {
            console.warn('Nie udało się zdekodować wartości JSON:', error);
            return fallback;
        }
    };

    const clone = (value) => parseJson(JSON.stringify(value ?? null), null);

    const initialState = parseJson(root.getAttribute('data-initial-state'), {});
    const monitorsRaw = parseJson(root.getAttribute('data-monitors'), []);
    const placementRaw = parseJson(root.getAttribute('data-placement'), {});
    const savedThemes = parseJson(root.getAttribute('data-saved-themes'), []);
    const defaultMonitorId = root.getAttribute('data-default-monitor') || (monitorsRaw[0]?.id ?? null);

    const monitorIndex = new Map();
    monitorsRaw.forEach((monitor) => {
        if (monitor && typeof monitor.id === 'string') {
            monitorIndex.set(monitor.id, monitor);
        }
    });

    const positionInput = form.querySelector('[data-position-input]');
    const screenInput = form.querySelector('[data-screen-input]');
    const placementInput = form.querySelector('[data-placement-input]');
    const messageCountInput = form.querySelector('[data-message-count]');
    const countIncrementBtn = form.querySelector('[data-count-increment]');
    const countDecrementBtn = form.querySelector('[data-count-decrement]');
    const layoutPresetButtons = Array.from(form.querySelectorAll('[data-layout-preset]'));

    const locationPanel = form.querySelector('[data-location-panel]');
    const monitorButtonsContainer = locationPanel?.querySelector('.location__monitors') ?? null;
    const messageList = locationPanel?.querySelector('[data-message-list]') ?? null;
    const monitorCanvas = locationPanel?.querySelector('[data-monitor-canvas]') ?? null;

    const modeRadios = Array.from(form.querySelectorAll('input[name="notification_mode"]'));
    const modePanels = Array.from(form.querySelectorAll('[data-mode-panel]'));
    const customOnlyElements = Array.from(form.querySelectorAll('[data-custom-only]'));

    const titleInput = form.querySelector('#title');
    const messageInput = form.querySelector('#message');
    const typeSelect = form.querySelector('#type');
    const themeSelect = form.querySelector('#theme');
    const themeCustomWrapper = form.querySelector('[data-theme-custom]');
    const layerSelect = form.querySelector('#layer');
    const widthInput = form.querySelector('#width');
    const heightInput = form.querySelector('#height');
    const closableInput = form.querySelector('#closable');
    const imageInput = form.querySelector('#image_url');
    const imageUploadInput = form.querySelector('#image_upload');

    const customThemeInputs = {
        background: form.querySelector('input[name="custom_theme_background"]'),
        text: form.querySelector('input[name="custom_theme_text"]'),
        accent: form.querySelector('input[name="custom_theme_accent"]'),
        radius: form.querySelector('input[name="custom_theme_radius"]'),
        shape: form.querySelector('select[name="custom_theme_shape"]'),
        shadow: form.querySelector('select[name="custom_theme_shadow"]'),
        border: form.querySelector('select[name="custom_theme_border"]'),
    };
    const radiusOutput = form.querySelector('[data-radius-output]');

    const previewWindow = root.querySelector('[data-preview-window]');
    const previewWindows = root.querySelector('[data-preview-window-windows]');
    const previewTitlebar = root.querySelector('[data-preview-titlebar]');
    const previewTitle = root.querySelector('[data-preview-title]');
    const previewMessage = root.querySelector('[data-preview-message]');
    const previewButtons = root.querySelector('[data-preview-buttons]');
    const previewLayer = root.querySelector('[data-preview-layer]');
    const previewSize = root.querySelector('[data-preview-size]');
    const previewScreen = root.querySelector('[data-preview-screen]');
    const previewLocation = root.querySelector('[data-preview-location]');
    const previewImage = root.querySelector('[data-preview-image]');
    const previewIcon = root.querySelector('.preview__icon');

    const previewWindowsTitle = root.querySelector('[data-preview-windows-title]');
    const previewWindowsMessage = root.querySelector('[data-preview-windows-message]');
    const previewWindowsButtons = root.querySelector('[data-preview-windows-buttons]');
    const previewWindowsIcon = root.querySelector('[data-preview-windows-icon]');

    const buttonsSummary = form.querySelector('[data-button-summary]');
    const buttonHiddenContainer = form.querySelector('[data-button-hidden]');
    const buttonsModal = document.querySelector('[data-buttons-modal]');
    const buttonsContainer = buttonsModal?.querySelector('[data-buttons-container]') ?? null;
    const buttonTemplate = buttonsModal?.querySelector('#button-template') ?? null;
    const openButtonsButton = form.querySelector('[data-open-buttons]');
    const closeButtonsButtons = buttonsModal ? Array.from(buttonsModal.querySelectorAll('[data-close-buttons]')) : [];
    const applyButtonsButton = buttonsModal?.querySelector('[data-apply-buttons]') ?? null;

    const themeSaveForm = document.querySelector('[data-theme-save-form]');
    const savedThemeList = document.querySelector('[data-saved-theme-list]');

    const resizeHandles = Array.from(root.querySelectorAll('.grid-resize-handle'));

    const placementState = (placementRaw && typeof placementRaw === 'object') ? clone(placementRaw) : {};
    const initialButtons = Array.isArray(initialState.buttons) ? clone(initialState.buttons) : [];
    const initialMode = initialState.mode === 'windows' ? 'windows' : 'custom';
    const initialMessageCount = typeof initialState.message_count === 'number' ? Math.max(1, initialState.message_count) : 1;
    const initialMonitor = (initialState.monitor && monitorIndex.has(initialState.monitor)) ? initialState.monitor : (defaultMonitorId || null);

    const state = {
        mode: initialMode,
        activeMonitor: initialMonitor,
        placements: placementState ?? {},
        activeMessage: 1,
        buttons: initialButtons ?? [],
        messageCount: initialMessageCount,
    };

    let uploadPreviewUrl = null;
    let buttonIndex = 0;

    const BUILTIN_THEMES = {
        aurora: { radius: 18, shadow: 'medium', border: 'none' },
        glass: { radius: 20, shadow: 'soft', border: 'accent' },
        terminal: { radius: 6, shadow: 'none', border: 'accent' },
        sunset: { radius: 22, shadow: 'deep', border: 'glow' },
        midnight: { radius: 16, shadow: 'deep', border: 'accent' },
        neon: { radius: 24, shadow: 'deep', border: 'glow' },
        forest: { radius: 18, shadow: 'soft', border: 'accent' },
    };

    const WINDOW_ICONS = {
        INFO: 'ℹ️',
        WARNING: '⚠️',
        ERROR: '⛔',
    };

    const ensurePlacementIntegrity = (messageCount) => {
        const safeCount = Math.max(1, messageCount);
        monitorsRaw.forEach((monitor) => {
            if (!monitor || !monitor.id) {
                return;
            }
            const layout = monitorIndex.get(monitor.id) || { rows: 5, cols: 7, center: { row: 3, col: 4 } };
            const placements = state.placements[monitor.id] && typeof state.placements[monitor.id] === 'object'
                ? clone(state.placements[monitor.id])
                : {};
            for (let index = 1; index <= safeCount; index += 1) {
                if (!placements[index]) {
                    placements[index] = {
                        row: layout.center?.row || Math.ceil(layout.rows / 2),
                        col: layout.center?.col || Math.ceil(layout.cols / 2),
                    };
                }
            }
            Object.keys(placements).forEach((key) => {
                const numeric = Number.parseInt(key, 10);
                if (Number.isNaN(numeric) || numeric < 1 || numeric > safeCount) {
                    delete placements[key];
                }
            });
            state.placements[monitor.id] = placements;
        });
    };

    const getMonitorLayout = (monitorId) => {
        if (monitorIndex.has(monitorId)) {
            return monitorIndex.get(monitorId);
        }
        if (monitorIndex.size > 0) {
            return monitorIndex.values().next().value;
        }
        return { id: 'display-1', rows: 5, cols: 7, center: { row: 3, col: 4 }, label: 'Monitor 1' };
    };

    const labelForMonitor = (monitorId) => {
        const monitor = getMonitorLayout(monitorId);
        return monitor?.label || `Monitor ${monitorId}`;
    };

    const updatePlacementInput = () => {
        if (!placementInput) {
            return;
        }
        placementInput.value = JSON.stringify(state.placements);
    };

    const findPrimaryPlacement = () => {
        if (state.placements[state.activeMonitor] && state.placements[state.activeMonitor]['1']) {
            const coords = state.placements[state.activeMonitor]['1'];
            return { monitorId: state.activeMonitor, row: coords.row, col: coords.col };
        }
        for (const monitor of monitorsRaw) {
            if (monitor && state.placements[monitor.id] && state.placements[monitor.id]['1']) {
                const coords = state.placements[monitor.id]['1'];
                return { monitorId: monitor.id, row: coords.row, col: coords.col };
            }
        }
        return null;
    };

    const updatePositionInputs = () => {
        const primary = findPrimaryPlacement();
        if (!primary) {
            return;
        }
        if (screenInput) {
            screenInput.value = primary.monitorId;
        }
        if (positionInput) {
            positionInput.value = `grid:${primary.monitorId}:r${primary.row}:c${primary.col}`;
        }
    };

    const buildScreenLabel = (value) => {
        if (!value || value === 'auto') {
            return 'Automatycznie';
        }
        return labelForMonitor(value);
    };

    const buildLocationLabel = () => {
        const primary = findPrimaryPlacement();
        if (!primary) {
            return 'Brak wskazanego miejsca';
        }
        const monitorLabel = labelForMonitor(primary.monitorId);
        return `${monitorLabel} – wiersz ${primary.row}, kolumna ${primary.col}`;
    };

    const renderMonitorButtons = () => {
        if (!monitorButtonsContainer) {
            return;
        }
        Array.from(monitorButtonsContainer.querySelectorAll('[data-monitor-button]')).forEach((button) => {
            const id = button.getAttribute('data-monitor-button');
            button.classList.toggle('is-active', id === state.activeMonitor);
        });
    };

    const renderMessageButtons = () => {
        if (!messageList) {
            return;
        }
        messageList.innerHTML = '';
        for (let index = 1; index <= state.messageCount; index += 1) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `location__message${index === state.activeMessage ? ' is-active' : ''}`;
            button.dataset.messageTarget = String(index);
            button.textContent = `Komunikat ${index}`;
            const placement = state.placements[state.activeMonitor]?.[index];
            if (!placement) {
                button.classList.add('is-missing');
            }
            button.addEventListener('click', () => {
                state.activeMessage = index;
                renderMessageButtons();
                renderGrid();
                updatePreview();
            });
            messageList.appendChild(button);
        }
    };

    const renderGrid = () => {
        if (!monitorCanvas) {
            return;
        }
        const layout = getMonitorLayout(state.activeMonitor);
        const { rows = 5, cols = 7 } = layout;
        const placements = state.placements[state.activeMonitor] || {};
        monitorCanvas.innerHTML = '';
        monitorCanvas.style.setProperty('--cols', String(cols));
        monitorCanvas.style.setProperty('--rows', String(rows));
        monitorCanvas.style.setProperty('--aspect', `${cols} / ${rows}`);

        for (let row = 1; row <= rows; row += 1) {
            for (let col = 1; col <= cols; col += 1) {
                const cell = document.createElement('button');
                cell.type = 'button';
                cell.className = 'monitor-map__cell';
                cell.dataset.row = String(row);
                cell.dataset.col = String(col);
                const isCenter = layout?.center && layout.center.row === row && layout.center.col === col;
                if (isCenter) {
                    cell.dataset.center = 'true';
                }
                const baseLabel = `Wiersz ${row}, kolumna ${col}${isCenter ? ' (środek)' : ''}`;
                cell.title = baseLabel;
                cell.setAttribute('aria-label', baseLabel);

                const activePlacement = placements[state.activeMessage];
                if (activePlacement && activePlacement.row === row && activePlacement.col === col) {
                    cell.dataset.active = 'true';
                    cell.setAttribute('aria-pressed', 'true');
                } else {
                    cell.setAttribute('aria-pressed', 'false');
                }

                const assignedEntry = Object.entries(placements).find(([, coords]) => coords && coords.row === row && coords.col === col);
                if (assignedEntry) {
                    const [messageKey] = assignedEntry;
                    cell.dataset.assignment = messageKey;
                    cell.dataset.label = messageKey;
                }

                cell.addEventListener('click', () => {
                    const safeRow = Math.max(1, Math.min(rows, row));
                    const safeCol = Math.max(1, Math.min(cols, col));
                    if (!state.placements[state.activeMonitor]) {
                        state.placements[state.activeMonitor] = {};
                    }
                    state.placements[state.activeMonitor][state.activeMessage] = { row: safeRow, col: safeCol };
                    updatePlacementInput();
                    updatePositionInputs();
                    renderGrid();
                    renderMessageButtons();
                    updatePreview();
                });

                monitorCanvas.appendChild(cell);
            }
        }
    };

    const updateRadiusOutput = () => {
        if (radiusOutput && customThemeInputs.radius) {
            radiusOutput.textContent = String(customThemeInputs.radius.value || 0);
        }
    };

    const clearPreviewThemeClasses = () => {
        if (!previewWindow) {
            return;
        }
        previewWindow.classList.remove(
            'preview__window--aurora',
            'preview__window--glass',
            'preview__window--terminal',
            'preview__window--sunset',
            'preview__window--custom',
            'preview__window--windows',
            'preview__window--midnight',
            'preview__window--neon',
            'preview__window--forest',
        );
        previewWindow.style.removeProperty('--preview-accent');
        previewWindow.style.removeProperty('--preview-text');
        previewWindow.style.removeProperty('--preview-background');
        previewWindow.style.removeProperty('--preview-radius');
    };

    const updateThemeUI = () => {
        if (!themeSelect) {
            return;
        }
        const value = themeSelect.value;
        if (themeCustomWrapper) {
            themeCustomWrapper.style.display = value === 'custom' || value.startsWith('saved:') ? 'grid' : 'none';
        }
        if (value.startsWith('saved:')) {
            const themeId = value.slice(6);
            const saved = savedThemes.find((item) => (item.id ?? '') === themeId);
            if (saved && saved.data && typeof saved.data === 'object') {
                Object.entries(customThemeInputs).forEach(([key, input]) => {
                    if (!input) {
                        return;
                    }
                    const themeKey = key === 'radius' ? 'radius' : key;
                    const savedValue = saved.data[themeKey];
                    if (savedValue !== undefined && savedValue !== null) {
                        input.value = savedValue;
                    }
                });
                updateRadiusOutput();
            }
        }
    };

    const buildButtonSummaryLabel = (button) => {
        switch (button.behavior) {
            case 'noop':
                return 'Bez akcji';
            case 'dismiss':
                return 'Zamyka komunikat';
            case 'cmd':
                return button.command ? `Polecenie: ${button.command}` : 'Polecenie CMD';
            case 'shutdown':
                return 'Wyłącza komputer';
            default:
                return button.href ? button.href : 'Otwiera stronę';
        }
    };

    const syncHiddenButtonFields = () => {
        if (!buttonHiddenContainer) {
            return;
        }
        buttonHiddenContainer.innerHTML = '';
        state.buttons.forEach((button, index) => {
            const baseName = `buttons[${index}]`;
            const entries = {
                label: button.label ?? '',
                behavior: button.behavior ?? 'link',
                style: button.style ?? 'primary',
            };
            if (button.href) {
                entries.href = button.href;
            }
            if (button.command) {
                entries.command = button.command;
            }
            Object.entries(entries).forEach(([key, value]) => {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = `${baseName}[${key}]`;
                hidden.value = value;
                buttonHiddenContainer.appendChild(hidden);
            });
        });
    };

    const renderButtonSummary = () => {
        if (!buttonsSummary) {
            return;
        }
        buttonsSummary.innerHTML = '';
        if (!state.buttons || state.buttons.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'button-summary__empty';
            empty.textContent = 'Brak zdefiniowanych przycisków.';
            buttonsSummary.appendChild(empty);
            return;
        }
        state.buttons.forEach((button) => {
            const item = document.createElement('li');
            item.className = 'button-summary__item';
            const label = document.createElement('strong');
            label.textContent = button.label;
            const description = document.createElement('span');
            description.textContent = buildButtonSummaryLabel(button);
            item.appendChild(label);
            item.appendChild(description);
            buttonsSummary.appendChild(item);
        });
    };

    const updatePreviewButtons = () => {
        if (!previewButtons) {
            return;
        }
        previewButtons.innerHTML = '';
        (state.buttons || []).forEach((button) => {
            const element = document.createElement('span');
            const style = ['primary', 'ghost', 'danger'].includes(button.style) ? button.style : 'primary';
            element.className = `preview-button preview-button--${style}`;
            element.textContent = button.label;
            if (button.behavior === 'link' && button.href) {
                const hint = document.createElement('small');
                hint.textContent = '↗';
                element.appendChild(hint);
            }
            if (button.behavior === 'dismiss') {
                const hint = document.createElement('small');
                hint.textContent = 'zamyka';
                element.appendChild(hint);
            }
            if (button.behavior === 'cmd') {
                const hint = document.createElement('small');
                hint.textContent = 'CMD';
                element.appendChild(hint);
            }
            if (button.behavior === 'shutdown') {
                const hint = document.createElement('small');
                hint.textContent = 'power';
                element.appendChild(hint);
            }
            previewButtons.appendChild(element);
        });
    };

    const getPreviewImageUrl = () => {
        if (uploadPreviewUrl) {
            return uploadPreviewUrl;
        }
        return imageInput?.value?.trim() || '';
    };

    const applyPreviewTheme = (mode, themeValue) => {
        if (!previewWindow) {
            return;
        }
        clearPreviewThemeClasses();
        if (mode === 'windows') {
            return;
        }
        const isCustom = themeValue === 'custom' || themeValue.startsWith('saved:');
        const themeKey = themeValue.startsWith('saved:') ? 'custom' : themeValue;
        const className = `preview__window--${themeKey}`;
        previewWindow.classList.add(className);
        if (isCustom) {
            if (customThemeInputs.background) {
                previewWindow.style.setProperty('--preview-background', customThemeInputs.background.value || '#101b33');
            }
            if (customThemeInputs.text) {
                previewWindow.style.setProperty('--preview-text', customThemeInputs.text.value || '#f8fafc');
            }
            if (customThemeInputs.accent) {
                previewWindow.style.setProperty('--preview-accent', customThemeInputs.accent.value || '#60a5fa');
            }
        }
        const sliderRadius = customThemeInputs.radius ? Number.parseInt(customThemeInputs.radius.value, 10) || 0 : 0;
        let radius = isCustom ? sliderRadius : (BUILTIN_THEMES[themeKey]?.radius ?? 18);
        let shape = customThemeInputs.shape?.value || 'rounded';
        if (!isCustom && BUILTIN_THEMES[themeKey]?.shape) {
            shape = BUILTIN_THEMES[themeKey].shape;
        }
        if (shape === 'pill') {
            radius = 999;
        }
        if (shape === 'square') {
            radius = 0;
        }
        previewWindow.dataset.shape = shape;
        previewWindow.style.setProperty('--preview-radius', `${radius}px`);
        const shadow = isCustom ? (customThemeInputs.shadow?.value || 'medium') : (BUILTIN_THEMES[themeKey]?.shadow ?? 'medium');
        const border = isCustom ? (customThemeInputs.border?.value || 'none') : (BUILTIN_THEMES[themeKey]?.border ?? 'none');
        previewWindow.dataset.shadow = shadow;
        previewWindow.dataset.border = border;
    };

    const updatePreview = () => {
        if (!previewWindow || !previewLayer || !previewSize) {
            return;
        }
        const mode = modeRadios.find((radio) => radio.checked)?.value || state.mode;
        const title = titleInput?.value?.trim() || 'Przykładowy tytuł';
        const body = messageInput?.value?.trim() || 'Tu zobaczysz treść komunikatu.';
        const themeValue = themeSelect?.value || 'aurora';
        const layerValue = layerSelect?.value || 'front';
        const closable = !!(closableInput && closableInput.checked);
        const widthValue = widthInput?.value ? Number.parseInt(widthInput.value, 10) : null;
        const heightValue = heightInput?.value ? Number.parseInt(heightInput.value, 10) : null;
        const monitorId = screenInput?.value || state.activeMonitor || 'auto';
        const imageUrl = getPreviewImageUrl();

        state.mode = mode;

        if (previewWindow && previewWindows) {
            previewWindow.hidden = mode === 'windows';
            previewWindows.hidden = mode !== 'windows';
        }

        if (mode === 'windows') {
            const type = typeSelect?.value || 'INFO';
            if (previewWindowsTitle) {
                previewWindowsTitle.textContent = title;
            }
            if (previewWindowsMessage) {
                previewWindowsMessage.textContent = body;
            }
            if (previewWindowsButtons) {
                previewWindowsButtons.innerHTML = '';
                const okButton = document.createElement('button');
                okButton.type = 'button';
                okButton.textContent = 'OK';
                previewWindowsButtons.appendChild(okButton);
                if (!closable) {
                    const info = document.createElement('span');
                    info.className = 'preview__windows-note';
                    info.textContent = 'Zamknięcie tylko z panelu';
                    previewWindowsButtons.appendChild(info);
                }
            }
            if (previewWindowsIcon) {
                previewWindowsIcon.textContent = WINDOW_ICONS[type] || WINDOW_ICONS.INFO;
            }
            previewLayer.textContent = 'Okno systemowe';
            previewSize.textContent = 'Auto';
            previewScreen.textContent = buildScreenLabel(monitorId);
            previewLocation.textContent = 'Środek ekranu';
            return;
        }

        if (previewTitle) {
            previewTitle.textContent = title;
        }
        if (previewMessage) {
            previewMessage.textContent = body;
        }
        if (previewIcon) {
            previewIcon.textContent = '🔔';
        }

        applyPreviewTheme(mode, themeValue);

        previewLayer.textContent = `${layerValue === 'front' ? 'Nad aplikacjami' : 'Pod aplikacjami'} • ${closable ? 'Zamykalne' : 'Zdalne zamykanie'}`;
        const widthLabel = widthValue ? `${widthValue}px` : 'auto';
        const heightLabel = heightValue ? `${heightValue}px` : 'auto';
        previewSize.textContent = `${widthLabel} × ${heightLabel}`;
        previewScreen.textContent = buildScreenLabel(monitorId);
        previewLocation.textContent = buildLocationLabel();

        if (previewImage) {
            if (imageUrl) {
                previewImage.hidden = false;
                previewImage.style.backgroundImage = `url("${imageUrl}")`;
            } else {
                previewImage.hidden = true;
                previewImage.style.backgroundImage = '';
            }
        }

        updatePreviewButtons();
    };

    const getBehaviorInputs = (row) => {
        const behaviorField = row.querySelector('[data-button-behavior]');
        const linkField = row.querySelector('[data-button-link]');
        const commandField = row.querySelector('[data-button-command]');
        return { behaviorField, linkField, commandField };
    };

    const toggleBehaviorFields = (row) => {
        const { behaviorField, linkField, commandField } = getBehaviorInputs(row);
        if (!behaviorField) {
            return;
        }
        const behavior = behaviorField.value;
        if (linkField) {
            linkField.hidden = behavior !== 'link';
            linkField.disabled = behavior !== 'link';
            linkField.placeholder = behavior === 'link' ? 'https://...'
                : 'Adres nieaktywny';
        }
        if (commandField) {
            commandField.hidden = behavior !== 'cmd';
            commandField.disabled = behavior !== 'cmd';
        }
    };

    const createButtonRow = (data = {}) => {
        if (!buttonsContainer || !buttonTemplate) {
            return null;
        }
        const wrapper = document.createElement('div');
        wrapper.innerHTML = buttonTemplate.innerHTML.replace(/__INDEX__/g, String(buttonIndex));
        const row = wrapper.firstElementChild;
        if (!row) {
            return null;
        }
        row.setAttribute('data-button-row', '');
        row.setAttribute('data-index', String(buttonIndex));
        buttonIndex += 1;

        const labelField = row.querySelector(`input[name="buttons[${row.dataset.index}][label]"]`);
        const hrefField = row.querySelector(`input[name="buttons[${row.dataset.index}][href]"]`);
        const styleField = row.querySelector(`select[name="buttons[${row.dataset.index}][style]"]`);
        const behaviorField = row.querySelector(`select[name="buttons[${row.dataset.index}][behavior]"]`);
        const commandField = row.querySelector(`input[name="buttons[${row.dataset.index}][command]"]`);

        if (labelField) {
            labelField.value = data.label || '';
        }
        if (hrefField) {
            hrefField.value = data.href || '';
        }
        if (styleField && data.style) {
            styleField.value = data.style;
        }
        if (behaviorField && data.behavior) {
            behaviorField.value = data.behavior;
        }
        if (commandField && data.command) {
            commandField.value = data.command;
        }

        row.querySelectorAll('input, select').forEach((input) => {
            const event = input.tagName === 'SELECT' ? 'change' : 'input';
            input.addEventListener(event, () => {
                toggleBehaviorFields(row);
            });
        });

        const removeButton = row.querySelector('[data-remove-button]');
        if (removeButton) {
            removeButton.addEventListener('click', () => {
                row.remove();
            });
        }

        const duplicateButton = row.querySelector('[data-duplicate-button]');
        if (duplicateButton) {
            duplicateButton.addEventListener('click', () => {
                const snapshot = collectButtonsFromModal();
                snapshot.push({
                    label: labelField?.value || 'Nowy przycisk',
                    href: hrefField?.value || '',
                    style: styleField?.value || 'primary',
                    behavior: behaviorField?.value || 'link',
                    command: commandField?.value || '',
                });
                populateButtonsModal(snapshot);
            });
        }

        toggleBehaviorFields(row);
        buttonsContainer.appendChild(row);
        return row;
    };

    const populateButtonsModal = (buttons) => {
        if (!buttonsContainer) {
            return;
        }
        buttonsContainer.innerHTML = '';
        buttonIndex = 0;
        if (Array.isArray(buttons) && buttons.length > 0) {
            buttons.forEach((button) => createButtonRow(button));
        } else {
            createButtonRow();
        }
    };

    const collectButtonsFromModal = () => {
        if (!buttonsContainer) {
            return [];
        }
        return Array.from(buttonsContainer.querySelectorAll('[data-button-row]')).map((row) => {
            const index = row.getAttribute('data-index');
            const labelField = row.querySelector(`input[name="buttons[${index}][label]"]`);
            const hrefField = row.querySelector(`input[name="buttons[${index}][href]"]`);
            const styleField = row.querySelector(`select[name="buttons[${index}][style]"]`);
            const behaviorField = row.querySelector(`select[name="buttons[${index}][behavior]"]`);
            const commandField = row.querySelector(`input[name="buttons[${index}][command]"]`);
            return {
                label: labelField?.value?.trim() || '',
                href: hrefField?.value?.trim() || '',
                style: styleField?.value || 'primary',
                behavior: behaviorField?.value || 'link',
                command: commandField?.value?.trim() || '',
            };
        }).filter((button) => button.label !== '');
    };

    const openButtonsModal = () => {
        if (!buttonsModal) {
            return;
        }
        populateButtonsModal(state.buttons);
        buttonsModal.hidden = false;
        buttonsModal.classList.add('is-open');
        buttonsModal.focus();
    };

    const closeButtonsModal = () => {
        if (!buttonsModal) {
            return;
        }
        buttonsModal.hidden = true;
        buttonsModal.classList.remove('is-open');
    };

    const applyButtonsModal = () => {
        const buttons = collectButtonsFromModal();
        state.buttons = buttons;
        renderButtonSummary();
        syncHiddenButtonFields();
        updatePreview();
        closeButtonsModal();
    };

    const getActiveMode = () => modeRadios.find((radio) => radio.checked)?.value || state.mode;

    const applyLayoutPreset = (preset) => {
        const layout = getMonitorLayout(state.activeMonitor);
        const { rows = 5, cols = 7 } = layout;
        const placements = {};
        const count = state.messageCount;
        if (preset === 'vertical') {
            const startRow = Math.max(1, Math.floor((rows - count) / 2) + 1);
            for (let index = 1; index <= count; index += 1) {
                placements[index] = { row: Math.min(rows, startRow + index - 1), col: layout.center?.col || Math.ceil(cols / 2) };
            }
        } else if (preset === 'horizontal') {
            const startCol = Math.max(1, Math.floor((cols - count) / 2) + 1);
            for (let index = 1; index <= count; index += 1) {
                placements[index] = { row: layout.center?.row || Math.ceil(rows / 2), col: Math.min(cols, startCol + index - 1) };
            }
        } else if (preset === 'corner') {
            const corners = [
                { row: 1, col: 1 },
                { row: 1, col: cols },
                { row: rows, col: 1 },
                { row: rows, col: cols },
            ];
            for (let index = 1; index <= count; index += 1) {
                const corner = corners[(index - 1) % corners.length];
                placements[index] = { row: corner.row, col: corner.col };
            }
        } else {
            const gridCols = Math.ceil(Math.sqrt(count));
            const gridRows = Math.ceil(count / gridCols);
            const startRow = Math.max(1, Math.floor((rows - gridRows) / 2) + 1);
            const startCol = Math.max(1, Math.floor((cols - gridCols) / 2) + 1);
            let counter = 1;
            for (let r = 0; r < gridRows; r += 1) {
                for (let c = 0; c < gridCols; c += 1) {
                    if (counter > count) {
                        break;
                    }
                    placements[counter] = {
                        row: Math.min(rows, startRow + r),
                        col: Math.min(cols, startCol + c),
                    };
                    counter += 1;
                }
            }
        }
        state.placements[state.activeMonitor] = placements;
        updatePlacementInput();
        updatePositionInputs();
        renderGrid();
        renderMessageButtons();
        updatePreview();
    };

    const updateModeUI = () => {
        const mode = getActiveMode();
        state.mode = mode;
        modePanels.forEach((panel) => {
            const panelMode = panel.getAttribute('data-mode-panel');
            panel.classList.toggle('is-hidden', panelMode !== mode);
        });
        customOnlyElements.forEach((element) => {
            element.classList.toggle('is-hidden', mode !== 'custom');
        });
        if (messageCountInput) {
            messageCountInput.disabled = mode !== 'custom';
        }
        if (countIncrementBtn) {
            countIncrementBtn.disabled = mode !== 'custom';
        }
        if (countDecrementBtn) {
            countDecrementBtn.disabled = mode !== 'custom';
        }
        if (widthInput) {
            widthInput.disabled = mode === 'windows';
        }
        if (heightInput) {
            heightInput.disabled = mode === 'windows';
        }
        if (imageInput) {
            imageInput.disabled = mode === 'windows';
        }
        if (imageUploadInput) {
            imageUploadInput.disabled = mode === 'windows';
        }

        if (mode === 'windows') {
            state.messageCount = 1;
            if (messageCountInput) {
                messageCountInput.value = '1';
            }
            state.activeMessage = 1;
            ensurePlacementIntegrity(1);
        } else {
            const count = messageCountInput ? Number.parseInt(messageCountInput.value, 10) || state.messageCount : state.messageCount;
            state.messageCount = Math.max(1, Math.min(8, count));
            ensurePlacementIntegrity(state.messageCount);
        }
        renderMessageButtons();
        renderGrid();
        updatePlacementInput();
        updatePositionInputs();
        updateThemeUI();
        updatePreview();
    };

    const handleMessageCountChange = (direction = 0) => {
        if (!messageCountInput) {
            return;
        }
        let value = Number.parseInt(messageCountInput.value, 10) || state.messageCount || 1;
        value += direction;
        value = Math.max(1, Math.min(8, value));
        state.messageCount = value;
        messageCountInput.value = String(value);
        ensurePlacementIntegrity(value);
        if (state.activeMessage > value) {
            state.activeMessage = value;
        }
        renderMessageButtons();
        renderGrid();
        updatePlacementInput();
        updatePositionInputs();
        updatePreview();
    };

    const handleImageUpload = () => {
        if (!imageUploadInput || !imageUploadInput.files || imageUploadInput.files.length === 0) {
            if (uploadPreviewUrl) {
                URL.revokeObjectURL(uploadPreviewUrl);
                uploadPreviewUrl = null;
            }
            updatePreview();
            return;
        }
        if (uploadPreviewUrl) {
            URL.revokeObjectURL(uploadPreviewUrl);
            uploadPreviewUrl = null;
        }
        const file = imageUploadInput.files[0];
        if (file) {
            uploadPreviewUrl = URL.createObjectURL(file);
            if (imageInput) {
                imageInput.value = '';
            }
        }
        updatePreview();
    };

    const handleThemeSaveSubmit = (event) => {
        if (!themeSaveForm) {
            return;
        }
        themeSaveForm.querySelectorAll('[data-theme-save-field]').forEach((input) => input.remove());
        const appendField = (name, value) => {
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = name;
            hidden.value = value;
            hidden.dataset.themeSaveField = 'true';
            themeSaveForm.appendChild(hidden);
        };
        Object.entries(customThemeInputs).forEach(([key, input]) => {
            if (!input) {
                return;
            }
            const name = `custom_theme_${key}`;
            appendField(name, input.value);
        });
        appendField('theme', themeSelect?.value || 'custom');
    };

    const handleSavedThemeClick = (event) => {
        const button = event.target.closest('[data-load-theme]');
        if (!button) {
            return;
        }
        const themeId = button.getAttribute('data-load-theme');
        if (!themeId) {
            return;
        }
        const saved = savedThemes.find((item) => (item.id ?? '') === themeId);
        if (!saved) {
            return;
        }
        if (themeSelect) {
            themeSelect.value = `saved:${themeId}`;
        }
        Object.entries(customThemeInputs).forEach(([key, input]) => {
            if (!input) {
                return;
            }
            const savedValue = saved.data?.[key === 'radius' ? 'radius' : key];
            if (savedValue !== undefined && savedValue !== null) {
                input.value = savedValue;
            }
        });
        updateRadiusOutput();
        updateThemeUI();
        updatePreview();
    };

    const handleResizeDrag = (config) => {
        const { grid, leftIndex, rightIndex } = config;
        const panels = Array.from(grid.querySelectorAll(':scope > .panel'));
        if (panels.length < Math.max(leftIndex, rightIndex) + 1) {
            return;
        }
        const initialRects = panels.map((panel) => panel.getBoundingClientRect());
        const initialWidths = initialRects.map((rect) => rect.width);
        const minWidth = 260;
        const handleWidth = '12px';
        const handleMove = (event) => {
            const delta = event.clientX - config.startX;
            let leftWidth = initialWidths[leftIndex] + delta;
            let rightWidth = initialWidths[rightIndex] - delta;
            const totalWidth = initialWidths.reduce((sum, width, index) => {
                if (index === leftIndex) {
                    return sum + leftWidth;
                }
                if (index === rightIndex) {
                    return sum + rightWidth;
                }
                return sum + width;
            }, 0);
            if (leftWidth < minWidth) {
                leftWidth = minWidth;
                rightWidth = totalWidth - panels.reduce((sum, _, index) => {
                    if (index === leftIndex) {
                        return sum + minWidth;
                    }
                    if (index === rightIndex) {
                        return sum;
                    }
                    return sum + initialWidths[index];
                }, 0);
            }
            if (rightWidth < minWidth) {
                rightWidth = minWidth;
                leftWidth = totalWidth - panels.reduce((sum, _, index) => {
                    if (index === rightIndex) {
                        return sum + minWidth;
                    }
                    if (index === leftIndex) {
                        return sum;
                    }
                    return sum + initialWidths[index];
                }, 0);
            }
            const widths = initialWidths.map((width, index) => {
                if (index === leftIndex) {
                    return leftWidth;
                }
                if (index === rightIndex) {
                    return rightWidth;
                }
                return width;
            });
            const template = widths.reduce((acc, width, index) => {
                acc.push(`${Math.max(minWidth, width)}px`);
                if (index < widths.length - 1) {
                    acc.push(handleWidth);
                }
                return acc;
            }, []).join(' ');
            grid.style.gridTemplateColumns = template;
        };
        const handleUp = () => {
            window.removeEventListener('pointermove', handleMove);
            window.removeEventListener('pointerup', handleUp);
        };
        window.addEventListener('pointermove', handleMove);
        window.addEventListener('pointerup', handleUp);
    };

    const initializeResizeHandles = () => {
        resizeHandles.forEach((handle) => {
            handle.addEventListener('pointerdown', (event) => {
                event.preventDefault();
                const grid = handle.closest('[data-resizable-grid]');
                if (!grid) {
                    return;
                }
                const panels = Array.from(grid.querySelectorAll(':scope > .panel'));
                if (panels.length < 2) {
                    return;
                }
                const configMap = {
                    'main-left': { grid, leftIndex: 0, rightIndex: 1 },
                    primary: { grid, leftIndex: 1, rightIndex: 2 },
                    secondary: { grid, leftIndex: 0, rightIndex: 1 },
                    'secondary-right': { grid, leftIndex: 1, rightIndex: 2 },
                };
                const key = handle.getAttribute('data-resize-handle');
                if (!key || !configMap[key]) {
                    return;
                }
                const config = configMap[key];
                config.startX = event.clientX;
                handleResizeDrag(config);
            });
        });
    };

    const bindEvents = () => {
        modeRadios.forEach((radio) => {
            radio.addEventListener('change', updateModeUI);
        });

        if (themeSelect) {
            themeSelect.addEventListener('change', () => {
                updateThemeUI();
                updatePreview();
            });
        }

        Object.values(customThemeInputs).forEach((input) => {
            if (!input) {
                return;
            }
            const eventName = input.tagName === 'SELECT' ? 'change' : 'input';
            input.addEventListener(eventName, () => {
                if (input === customThemeInputs.radius) {
                    updateRadiusOutput();
                }
                updatePreview();
            });
        });

        [titleInput, messageInput, layerSelect, widthInput, heightInput, closableInput, imageInput, typeSelect].forEach((field) => {
            if (!field) {
                return;
            }
            const eventName = field.tagName === 'SELECT' || field.type === 'checkbox' ? 'change' : 'input';
            field.addEventListener(eventName, updatePreview);
        });

        if (messageCountInput) {
            messageCountInput.addEventListener('input', () => handleMessageCountChange());
            messageCountInput.addEventListener('change', () => handleMessageCountChange());
        }
        if (countIncrementBtn) {
            countIncrementBtn.addEventListener('click', () => handleMessageCountChange(1));
        }
        if (countDecrementBtn) {
            countDecrementBtn.addEventListener('click', () => handleMessageCountChange(-1));
        }

        if (monitorButtonsContainer) {
            monitorButtonsContainer.querySelectorAll('[data-monitor-button]').forEach((button) => {
                button.addEventListener('click', () => {
                    const monitorId = button.getAttribute('data-monitor-button');
                    if (!monitorId || !monitorIndex.has(monitorId)) {
                        return;
                    }
                    state.activeMonitor = monitorId;
                    renderMonitorButtons();
                    renderGrid();
                    updatePositionInputs();
                    updatePreview();
                });
            });
        }

        layoutPresetButtons.forEach((button) => {
            button.addEventListener('click', () => {
                const preset = button.getAttribute('data-layout-preset');
                if (!preset) {
                    return;
                }
                applyLayoutPreset(preset);
            });
        });

        if (openButtonsButton) {
            openButtonsButton.addEventListener('click', openButtonsModal);
        }
        closeButtonsButtons.forEach((button) => {
            button.addEventListener('click', closeButtonsModal);
        });
        if (applyButtonsButton) {
            applyButtonsButton.addEventListener('click', applyButtonsModal);
        }
        if (buttonsModal) {
            buttonsModal.addEventListener('click', (event) => {
                if (event.target === buttonsModal) {
                    closeButtonsModal();
                }
            });
            window.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && !buttonsModal.hidden) {
                    closeButtonsModal();
                }
            });
        }

        if (imageUploadInput) {
            imageUploadInput.addEventListener('change', handleImageUpload);
        }
        if (themeSaveForm) {
            themeSaveForm.addEventListener('submit', handleThemeSaveSubmit);
        }
        if (savedThemeList) {
            savedThemeList.addEventListener('click', handleSavedThemeClick);
        }

        form.addEventListener('reset', () => {
            window.setTimeout(() => {
                if (uploadPreviewUrl) {
                    URL.revokeObjectURL(uploadPreviewUrl);
                    uploadPreviewUrl = null;
                }
                state.mode = initialMode;
                state.activeMonitor = initialMonitor;
                state.activeMessage = 1;
                state.buttons = initialButtons ? clone(initialButtons) : [];
                state.messageCount = initialMessageCount;
                state.placements = placementState ? clone(placementState) : {};
                ensurePlacementIntegrity(state.messageCount);
                if (messageCountInput) {
                    messageCountInput.value = String(state.messageCount);
                }
                renderMonitorButtons();
                renderMessageButtons();
                renderGrid();
                updatePlacementInput();
                updatePositionInputs();
                renderButtonSummary();
                syncHiddenButtonFields();
                updateRadiusOutput();
                updateThemeUI();
                updateModeUI();
                updatePreview();
            }, 60);
        });
    };

    ensurePlacementIntegrity(state.messageCount);
    renderMonitorButtons();
    renderMessageButtons();
    renderGrid();
    renderButtonSummary();
    syncHiddenButtonFields();
    updatePlacementInput();
    updatePositionInputs();
    updateRadiusOutput();
    updateThemeUI();
    updateModeUI();
    updatePreview();
    initializeResizeHandles();
    bindEvents();
})();

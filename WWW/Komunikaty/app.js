(() => {
    const root = document.querySelector('[data-notifications-root]');
    if (!root) {
        return;
    }

    const form = root.querySelector('[data-message-form]');
    if (!form) {
        return;
    }

    const initialStateRaw = root.getAttribute('data-initial-state');
    const monitorsRaw = root.getAttribute('data-monitors');
    const placementRaw = root.getAttribute('data-placement');
    const defaultMonitorId = root.getAttribute('data-default-monitor') || null;

    let initialState = {};
    try {
        if (initialStateRaw) {
            initialState = JSON.parse(initialStateRaw);
        }
    } catch (error) {
        console.warn('Nie udało się odczytać stanu początkowego formularza:', error);
        initialState = {};
    }

    let monitorLayouts = [];
    try {
        if (monitorsRaw) {
            const parsed = JSON.parse(monitorsRaw);
            if (Array.isArray(parsed)) {
                monitorLayouts = parsed;
            }
        }
    } catch (error) {
        console.warn('Nie udało się odczytać konfiguracji monitorów:', error);
    }

    const monitorIndex = new Map();
    monitorLayouts.forEach((monitor) => {
        if (monitor && typeof monitor.id === 'string') {
            monitorIndex.set(monitor.id, monitor);
        }
    });

    let placementState = {};
    try {
        if (placementRaw) {
            const parsed = JSON.parse(placementRaw);
            if (parsed && typeof parsed === 'object') {
                placementState = parsed;
            }
        }
    } catch (error) {
        console.warn('Nie udało się odczytać konfiguracji siatki:', error);
    }

    const positionInput = form.querySelector('[data-position-input]');
    const screenInput = form.querySelector('[data-screen-input]');
    const placementInput = form.querySelector('[data-placement-input]');
    const messageCountInput = form.querySelector('[data-message-count]');

    const locationPanel = form.querySelector('[data-location-panel]');
    const monitorButtonsContainer = locationPanel?.querySelector('.location__monitors');
    const messageList = locationPanel?.querySelector('[data-message-list]');
    const monitorCanvas = locationPanel?.querySelector('[data-monitor-canvas]');
    const customCountWrapper = locationPanel?.querySelector('[data-custom-only]');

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
    const closableInput = form.querySelector('input[name="closable"]');
    const imageInput = form.querySelector('#image_url');

    const customThemeInputs = {
        background: form.querySelector('input[name="custom_theme_background"]'),
        text: form.querySelector('input[name="custom_theme_text"]'),
        accent: form.querySelector('input[name="custom_theme_accent"]'),
    };

    const addButtonButton = form.querySelector('[data-add-button]');
    const buttonsContainer = form.querySelector('[data-buttons-container]');
    const buttonTemplate = document.getElementById('button-template');

    const previewWindow = root.querySelector('[data-preview-window]');
    const previewTitle = root.querySelector('[data-preview-title]');
    const previewMessage = root.querySelector('[data-preview-message]');
    const previewButtons = root.querySelector('[data-preview-buttons]');
    const previewLayer = root.querySelector('[data-preview-layer]');
    const previewSize = root.querySelector('[data-preview-size]');
    const previewScreen = root.querySelector('[data-preview-screen]');
    const previewLocation = root.querySelector('[data-preview-location]');
    const previewImage = root.querySelector('[data-preview-image]');
    const previewIcon = root.querySelector('.preview__icon');

    const state = {
        mode: initialState.mode === 'windows' ? 'windows' : 'custom',
        activeMonitor: initialState.monitor && monitorIndex.has(initialState.monitor) ? initialState.monitor : (defaultMonitorId && monitorIndex.has(defaultMonitorId) ? defaultMonitorId : monitorLayouts[0]?.id || null),
        activeMessage: 1,
        placements: placementState && typeof placementState === 'object' ? structuredClone(placementState) : {},
        buttons: Array.isArray(initialState.buttons) ? [...initialState.buttons] : [],
    };

    const messageCountInitial = typeof initialState.message_count === 'number' && initialState.message_count > 0 ? initialState.message_count : 1;

    function structuredClone(value) {
        return JSON.parse(JSON.stringify(value));
    }

    function getMonitorLayout(monitorId) {
        return monitorIndex.get(monitorId) || monitorLayouts[0] || {
            id: 'display-1',
            label: 'Monitor 1',
            rows: 5,
            cols: 7,
            center: { row: 3, col: 4 },
        };
    }

    function ensurePlacementIntegrity(messageCount) {
        const count = Math.max(1, messageCount);
        monitorLayouts.forEach((monitor) => {
            if (!monitor || !monitor.id) {
                return;
            }
            const layout = getMonitorLayout(monitor.id);
            const entries = state.placements[monitor.id] && typeof state.placements[monitor.id] === 'object'
                ? structuredClone(state.placements[monitor.id])
                : {};
            for (let index = 1; index <= count; index += 1) {
                if (!entries[index]) {
                    entries[index] = {
                        row: layout.center?.row || Math.ceil(layout.rows / 2),
                        col: layout.center?.col || Math.ceil(layout.cols / 2),
                    };
                }
            }
            Object.keys(entries).forEach((key) => {
                const numeric = Number.parseInt(key, 10);
                if (Number.isNaN(numeric) || numeric < 1 || numeric > count) {
                    delete entries[key];
                }
            });
            state.placements[monitor.id] = entries;
        });
    }

    function findPrimaryPlacement() {
        if (!state.placements || typeof state.placements !== 'object') {
            return null;
        }
        if (state.placements[state.activeMonitor] && state.placements[state.activeMonitor]['1']) {
            return {
                monitorId: state.activeMonitor,
                row: state.placements[state.activeMonitor]['1'].row,
                col: state.placements[state.activeMonitor]['1'].col,
            };
        }
        for (const monitor of monitorLayouts) {
            if (monitor && state.placements[monitor.id] && state.placements[monitor.id]['1']) {
                return {
                    monitorId: monitor.id,
                    row: state.placements[monitor.id]['1'].row,
                    col: state.placements[monitor.id]['1'].col,
                };
            }
        }
        return null;
    }

    function labelForMonitor(monitorId) {
        const monitor = getMonitorLayout(monitorId);
        return monitor?.label || `Monitor ${monitorId}`;
    }

    function updatePositionInputs() {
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
    }

    function updatePlacementInput() {
        if (!placementInput) {
            return;
        }
        placementInput.value = JSON.stringify(state.placements);
    }

    function renderMonitorButtons() {
        if (!monitorButtonsContainer) {
            return;
        }
        Array.from(monitorButtonsContainer.children).forEach((child) => {
            const id = child.getAttribute('data-monitor-button');
            if (id === state.activeMonitor) {
                child.classList.add('is-active');
            } else {
                child.classList.remove('is-active');
            }
        });
    }

    function renderMessageButtons(messageCount) {
        if (!messageList) {
            return;
        }
        const count = Math.max(1, messageCount);
        messageList.innerHTML = '';
        for (let index = 1; index <= count; index += 1) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `location__message${index === state.activeMessage ? ' is-active' : ''}`;
            button.dataset.messageTarget = String(index);
            button.textContent = `Komunikat ${index}`;
            button.addEventListener('click', () => {
                state.activeMessage = index;
                renderMessageButtons(count);
                renderGrid();
                updatePreview();
            });
            messageList.appendChild(button);
        }
    }

    function renderGrid() {
        if (!monitorCanvas) {
            return;
        }
        const layout = getMonitorLayout(state.activeMonitor);
        const { rows = 5, cols = 7 } = layout;
        const entries = state.placements[state.activeMonitor] || {};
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
                cell.setAttribute('aria-label', baseLabel);
                cell.title = baseLabel;

                const assignedEntry = Object.entries(entries).find(([, coords]) => coords && coords.row === row && coords.col === col);
                if (assignedEntry) {
                    const [messageKey] = assignedEntry;
                    cell.dataset.assignment = messageKey;
                    cell.dataset.label = messageKey;
                    cell.title = `${baseLabel} — Komunikat ${messageKey}`;
                }

                if (entries[String(state.activeMessage)] && entries[String(state.activeMessage)].row === row && entries[String(state.activeMessage)].col === col) {
                    cell.dataset.active = 'true';
                    cell.setAttribute('aria-pressed', 'true');
                } else {
                    cell.setAttribute('aria-pressed', 'false');
                }

                cell.addEventListener('click', () => {
                    const safeRow = Math.max(1, Math.min(rows, row));
                    const safeCol = Math.max(1, Math.min(cols, col));
                    const monitorPlacements = state.placements[state.activeMonitor] || {};
                    monitorPlacements[String(state.activeMessage)] = { row: safeRow, col: safeCol };
                    state.placements[state.activeMonitor] = monitorPlacements;
                    updatePlacementInput();
                    updatePositionInputs();
                    renderGrid();
                    updatePreview();
                });

                monitorCanvas.appendChild(cell);
            }
        }
    }

    function getSelectedMode() {
        const checked = modeRadios.find((radio) => radio.checked);
        return checked ? checked.value : state.mode;
    }

    function updateModeUI() {
        const mode = getSelectedMode();
        state.mode = mode;
        modePanels.forEach((panel) => {
            const panelMode = panel.getAttribute('data-mode-panel');
            if (!panelMode) {
                return;
            }
            panel.classList.toggle('is-hidden', panelMode !== mode);
        });
        customOnlyElements.forEach((element) => {
            element.classList.toggle('is-hidden', mode !== 'custom');
        });
        if (messageCountInput) {
            messageCountInput.disabled = mode !== 'custom';
        }
        if (mode === 'windows') {
            state.activeMessage = 1;
            if (messageCountInput) {
                messageCountInput.value = '1';
            }
            ensurePlacementIntegrity(1);
            renderMessageButtons(1);
            renderGrid();
        } else {
            const count = messageCountInput ? Number.parseInt(messageCountInput.value, 10) || messageCountInitial : messageCountInitial;
            ensurePlacementIntegrity(count);
            renderMessageButtons(count);
            renderGrid();
        }
        updatePlacementInput();
        updatePositionInputs();
        updateThemeUI();
        updatePreview();
    }

    function updateThemeUI() {
        if (!themeSelect) {
            return;
        }
        const theme = themeSelect.value;
        if (themeCustomWrapper) {
            themeCustomWrapper.style.display = theme === 'custom' && state.mode === 'custom' ? 'grid' : 'none';
        }
    }

    function normalizeSizeLabel(width, height) {
        const widthLabel = width ? `${width}px` : 'auto';
        const heightLabel = height ? `${height}px` : 'auto';
        return `${widthLabel} × ${heightLabel}`;
    }

    function buildScreenLabel(screenValue) {
        if (!screenValue || screenValue === 'auto') {
            return 'Automatycznie';
        }
        const monitor = getMonitorLayout(screenValue);
        return monitor?.label || screenValue;
    }

    function buildLocationLabel() {
        const primary = findPrimaryPlacement();
        if (!primary) {
            return 'Brak wskazanego miejsca';
        }
        const monitorLabel = labelForMonitor(primary.monitorId);
        return `${monitorLabel} – wiersz ${primary.row}, kolumna ${primary.col}`;
    }

    const THEME_CLASS_MAP = {
        aurora: 'preview__window--aurora',
        glass: 'preview__window--glass',
        terminal: 'preview__window--terminal',
        sunset: 'preview__window--sunset',
        custom: 'preview__window--custom',
        'windows-classic': 'preview__window--windows',
    };

    function clearPreviewThemeClasses() {
        if (!previewWindow) {
            return;
        }
        Object.values(THEME_CLASS_MAP).forEach((className) => {
            previewWindow.classList.remove(className);
        });
        previewWindow.style.removeProperty('--preview-accent');
        previewWindow.style.removeProperty('--preview-text');
        previewWindow.style.removeProperty('--preview-background');
        previewWindow.style.removeProperty('--preview-body');
    }

    function updatePreviewButtons(buttons) {
        if (!previewButtons) {
            return;
        }
        previewButtons.innerHTML = '';
        buttons.forEach((button) => {
            const element = document.createElement('span');
            const style = button.style && ['primary', 'ghost', 'danger'].includes(button.style) ? button.style : 'primary';
            element.className = `preview-button preview-button--${style}`;
            element.textContent = button.label;
            if (button.behavior === 'link' && button.href) {
                const hint = document.createElement('small');
                hint.textContent = '↗';
                element.appendChild(hint);
            }
            if (button.behavior === 'dismiss') {
                const hint = document.createElement('small');
                hint.textContent = 'zamknij';
                element.appendChild(hint);
            }
            previewButtons.appendChild(element);
        });
    }

    function collectButtons() {
        if (!buttonsContainer) {
            return [];
        }
        const rows = Array.from(buttonsContainer.querySelectorAll('[data-button-row]'));
        return rows.map((row) => {
            const index = row.getAttribute('data-index');
            const labelField = row.querySelector(`input[name="buttons[${index}][label]"]`);
            const hrefField = row.querySelector(`input[name="buttons[${index}][href]"]`);
            const behaviorField = row.querySelector(`select[name="buttons[${index}][behavior]"]`);
            const styleField = row.querySelector(`select[name="buttons[${index}][style]"]`);
            return {
                label: labelField ? labelField.value.trim() : '',
                href: hrefField ? hrefField.value.trim() : '',
                behavior: behaviorField ? behaviorField.value : 'link',
                style: styleField ? styleField.value : 'primary',
            };
        }).filter((button) => button.label !== '');
    }

    function updatePreview() {
        if (!previewWindow || !previewTitle || !previewMessage) {
            return;
        }
        const mode = getSelectedMode();
        const title = titleInput?.value?.trim() || 'Przykładowy tytuł';
        const message = messageInput?.value?.trim() || 'Tu zobaczysz treść komunikatu.';
        const theme = themeSelect?.value || 'aurora';
        const layer = layerSelect?.value || 'front';
        const closable = !!(closableInput && closableInput.checked);
        const width = widthInput?.value ? Number.parseInt(widthInput.value, 10) : null;
        const height = heightInput?.value ? Number.parseInt(heightInput.value, 10) : null;
        const imageUrl = imageInput?.value?.trim();
        const buttons = collectButtons();

        previewTitle.textContent = title;
        previewMessage.textContent = message;

        clearPreviewThemeClasses();
        if (mode === 'windows') {
            previewWindow.classList.add(THEME_CLASS_MAP['windows-classic']);
            if (previewIcon) {
                previewIcon.textContent = '🪟';
            }
        } else {
            const themeClass = THEME_CLASS_MAP[theme] || THEME_CLASS_MAP.aurora;
            previewWindow.classList.add(themeClass);
            if (previewIcon) {
                previewIcon.textContent = '🔔';
            }
            if (theme === 'custom' && customThemeInputs.background && customThemeInputs.text && customThemeInputs.accent) {
                previewWindow.style.setProperty('--preview-background', customThemeInputs.background.value || '#101b33');
                previewWindow.style.setProperty('--preview-text', customThemeInputs.text.value || '#f8fafc');
                previewWindow.style.setProperty('--preview-accent', customThemeInputs.accent.value || '#60a5fa');
            }
        }

        previewLayer.textContent = `${layer === 'front' ? 'Nad aplikacjami' : 'Pod aplikacjami'} • ${closable ? 'Zamykalne' : 'Zdalne zamykanie'}`;
        previewSize.textContent = normalizeSizeLabel(width, height);
        previewScreen.textContent = buildScreenLabel(screenInput?.value || state.activeMonitor || 'auto');
        previewLocation.textContent = buildLocationLabel();

        if (imageUrl) {
            previewImage.hidden = false;
            previewImage.style.backgroundImage = `url("${imageUrl}")`;
        } else if (previewImage) {
            previewImage.hidden = true;
            previewImage.style.backgroundImage = '';
        }

        updatePreviewButtons(buttons);
    }

    let buttonIndex = 0;

    function toggleHrefInput(row) {
        const behaviorField = row.querySelector('[data-button-behavior]');
        const index = row.getAttribute('data-index');
        if (!behaviorField || !index) {
            return;
        }
        const hrefField = row.querySelector(`input[name="buttons[${index}][href]"]`);
        if (!hrefField) {
            return;
        }
        if (behaviorField.value !== 'link') {
            hrefField.disabled = true;
            hrefField.placeholder = 'Adres nieaktywny';
        } else {
            hrefField.disabled = false;
            hrefField.placeholder = 'https://...';
        }
    }

    function createButtonRow(data = {}) {
        if (!buttonTemplate || !buttonsContainer) {
            return;
        }
        const index = buttonIndex++;
        const wrapper = document.createElement('div');
        wrapper.innerHTML = buttonTemplate.innerHTML.replace(/__INDEX__/g, String(index));
        const row = wrapper.firstElementChild;
        if (!row) {
            return;
        }
        row.setAttribute('data-button-row', '');
        row.setAttribute('data-index', String(index));

        const labelField = row.querySelector(`input[name="buttons[${index}][label]"]`);
        const hrefField = row.querySelector(`input[name="buttons[${index}][href]"]`);
        const behaviorField = row.querySelector(`select[name="buttons[${index}][behavior]"]`);
        const styleField = row.querySelector(`select[name="buttons[${index}][style]"]`);

        if (labelField) {
            labelField.value = data.label || '';
        }
        if (hrefField) {
            hrefField.value = data.href || '';
        }
        if (behaviorField && data.behavior) {
            behaviorField.value = data.behavior;
        }
        if (styleField && data.style) {
            styleField.value = data.style;
        }

        row.addEventListener('input', updatePreview);
        row.addEventListener('change', updatePreview);

        const removeButton = row.querySelector('[data-remove-button]');
        if (removeButton) {
            removeButton.addEventListener('click', () => {
                row.remove();
                updatePreview();
            });
        }

        const behaviorSelect = row.querySelector('[data-button-behavior]');
        if (behaviorSelect) {
            behaviorSelect.addEventListener('change', () => {
                toggleHrefInput(row);
                updatePreview();
            });
        }

        toggleHrefInput(row);
        buttonsContainer.appendChild(row);
    }

    function hydrateButtons() {
        if (!buttonsContainer) {
            return;
        }
        buttonsContainer.innerHTML = '';
        buttonIndex = 0;
        if (Array.isArray(state.buttons) && state.buttons.length > 0) {
            state.buttons.forEach((button) => createButtonRow(button));
        } else {
            createButtonRow();
        }
    }

    function handleMessageCountChange() {
        if (!messageCountInput) {
            return;
        }
        let value = Number.parseInt(messageCountInput.value, 10);
        if (Number.isNaN(value) || value < 1) {
            value = 1;
        }
        value = Math.min(8, value);
        messageCountInput.value = String(value);
        ensurePlacementIntegrity(value);
        if (state.activeMessage > value) {
            state.activeMessage = value;
        }
        renderMessageButtons(value);
        renderGrid();
        updatePlacementInput();
        updatePositionInputs();
        updatePreview();
    }

    function bindEvents() {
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
            if (input) {
                input.addEventListener('input', updatePreview);
            }
        });

        [titleInput, messageInput, layerSelect, widthInput, heightInput, closableInput, imageInput, typeSelect].forEach((field) => {
            if (!field) {
                return;
            }
            const eventName = field.tagName === 'SELECT' || field.type === 'checkbox' ? 'change' : 'input';
            field.addEventListener(eventName, updatePreview);
        });

        if (messageCountInput) {
            messageCountInput.addEventListener('input', handleMessageCountChange);
            messageCountInput.addEventListener('change', handleMessageCountChange);
        }

        if (monitorButtonsContainer) {
            Array.from(monitorButtonsContainer.children).forEach((button) => {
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

        if (addButtonButton) {
            addButtonButton.addEventListener('click', () => {
                createButtonRow();
                updatePreview();
            });
        }

        form.addEventListener('reset', () => {
            window.setTimeout(() => {
                state.mode = initialState.mode === 'windows' ? 'windows' : 'custom';
                state.buttons = Array.isArray(initialState.buttons) ? [...initialState.buttons] : [];
                state.activeMonitor = initialState.monitor && monitorIndex.has(initialState.monitor)
                    ? initialState.monitor
                    : (defaultMonitorId && monitorIndex.has(defaultMonitorId) ? defaultMonitorId : monitorLayouts[0]?.id || null);
                try {
                    placementState = placementRaw ? JSON.parse(placementRaw) : {};
                } catch (error) {
                    placementState = {};
                }
                state.placements = placementState && typeof placementState === 'object' ? structuredClone(placementState) : {};
                const initialCount = typeof initialState.message_count === 'number' ? initialState.message_count : 1;
                ensurePlacementIntegrity(initialCount);
                state.activeMessage = 1;
                hydrateButtons();
                renderMonitorButtons();
                renderMessageButtons(initialCount);
                renderGrid();
                updatePlacementInput();
                updatePositionInputs();
                updateThemeUI();
                updateModeUI();
                updatePreview();
            }, 60);
        });
    }

    ensurePlacementIntegrity(messageCountInitial);
    hydrateButtons();
    renderMonitorButtons();
    renderMessageButtons(messageCountInitial);
    renderGrid();
    updatePlacementInput();
    updatePositionInputs();
    updateThemeUI();
    updateModeUI();
    updatePreview();
    bindEvents();
})();

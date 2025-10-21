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
        shape: form.querySelector('[data-theme-shape]'),
        borderWidth: form.querySelector('[data-border-width]'),
        borderStyle: form.querySelector('[data-border-style]'),
        shadow: form.querySelector('[data-theme-shadow]'),
    };

    const borderWidthValue = form.querySelector('[data-border-width-value]');
    const saveThemeButton = form.querySelector('[data-save-theme]');
    const savedThemeInput = form.querySelector('[data-saved-theme]');
    const buttonsInput = form.querySelector('[data-buttons-input]');
    const buttonSummary = form.querySelector('[data-button-summary]');
    const openButtonEditorButton = form.querySelector('[data-open-button-editor]');
    const buttonEditorModal = root.querySelector('[data-button-editor]');
    const buttonEditorList = buttonEditorModal?.querySelector('[data-button-editor-list]');
    const buttonEditorTemplate = buttonEditorModal ? document.getElementById('button-editor-template') : null;
    const addEditorButton = buttonEditorModal?.querySelector('[data-add-editor-button]');
    const applyEditorButton = buttonEditorModal?.querySelector('[data-apply-button-editor]');
    const closeEditorButtons = Array.from(buttonEditorModal?.querySelectorAll('[data-close-button-editor]') || []);
    const counterDown = form.querySelector('[data-counter-down]');
    const counterUp = form.querySelector('[data-counter-up]');
    const imageUploadInput = form.querySelector('[data-image-upload]');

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
    const previewSymbol = root.querySelector('[data-preview-symbol]');
    const resizablePanels = Array.from(root.querySelectorAll('[data-resizable]'));
    let uploadPreviewUrl = null;

    const initialButtons = (() => {
        if (buttonsInput && typeof buttonsInput.value === 'string' && buttonsInput.value.trim() !== '') {
            try {
                const parsed = JSON.parse(buttonsInput.value);
                if (Array.isArray(parsed)) {
                    return parsed;
                }
            } catch (error) {
                console.warn('Nie udało się odczytać zapisanych przycisków:', error);
            }
        }
        if (Array.isArray(initialState.buttons)) {
            return initialState.buttons;
        }
        return [];
    })();

    const state = {
        mode: initialState.mode === 'windows' ? 'windows' : 'custom',
        activeMonitor: initialState.monitor && monitorIndex.has(initialState.monitor) ? initialState.monitor : (defaultMonitorId && monitorIndex.has(defaultMonitorId) ? defaultMonitorId : monitorLayouts[0]?.id || null),
        activeMessage: 1,
        placements: placementState && typeof placementState === 'object' ? structuredClone(placementState) : {},
        buttons: [],
        customTheme: {
            background: initialState.custom_theme?.background || '#101b33',
            text: initialState.custom_theme?.text || '#f8fafc',
            accent: initialState.custom_theme?.accent || '#60a5fa',
            shape: initialState.custom_theme?.shape || 'rounded',
            border_style: initialState.custom_theme?.border_style || 'none',
            border_width: typeof initialState.custom_theme?.border_width === 'number' ? initialState.custom_theme.border_width : 0,
            shadow: initialState.custom_theme?.shadow || 'medium',
        },
        customThemeId: typeof initialState.custom_theme_id === 'string' && initialState.custom_theme_id !== '' ? initialState.custom_theme_id : null,
    };

    function normalizeButton(raw) {
        if (!raw || typeof raw !== 'object') {
            return null;
        }
        const label = typeof raw.label === 'string' ? raw.label.trim() : '';
        if (label === '') {
            return null;
        }
        const style = typeof raw.style === 'string' && ['primary', 'ghost', 'danger', 'info'].includes(raw.style) ? raw.style : 'primary';
        const actionRaw = typeof raw.action === 'string' ? raw.action : (typeof raw.behavior === 'string' ? raw.behavior : 'link');
        const action = ['link', 'dismiss', 'noop', 'cmd', 'shutdown'].includes(actionRaw) ? actionRaw : 'link';
        const button = { label, style, action };
        if (action === 'link' && typeof raw.href === 'string' && raw.href.trim() !== '') {
            button.href = raw.href.trim();
        }
        if (action === 'cmd' && typeof raw.command === 'string' && raw.command.trim() !== '') {
            button.command = raw.command.trim();
        }
        return button;
    }

    state.buttons = initialButtons
        .map((button) => normalizeButton(button))
        .filter((button) => button !== null);

    const initialNormalizedButtons = [...state.buttons];

    function applyCustomThemeToInputs(theme) {
        if (!theme) {
            return;
        }
        if (customThemeInputs.background) {
            customThemeInputs.background.value = theme.background || '#101b33';
        }
        if (customThemeInputs.text) {
            customThemeInputs.text.value = theme.text || '#f8fafc';
        }
        if (customThemeInputs.accent) {
            customThemeInputs.accent.value = theme.accent || '#60a5fa';
        }
        if (customThemeInputs.shape) {
            customThemeInputs.shape.value = theme.shape || 'rounded';
        }
        if (customThemeInputs.borderWidth) {
            customThemeInputs.borderWidth.value = typeof theme.border_width === 'number' ? theme.border_width : 0;
        }
        if (borderWidthValue && customThemeInputs.borderWidth) {
            borderWidthValue.textContent = `${customThemeInputs.borderWidth.value} px`;
        }
        if (customThemeInputs.borderStyle) {
            customThemeInputs.borderStyle.value = theme.border_style || 'none';
        }
        if (customThemeInputs.shadow) {
            customThemeInputs.shadow.value = theme.shadow || 'medium';
        }
    }

    function readCustomThemeFromInputs() {
        return {
            background: customThemeInputs.background?.value || '#101b33',
            text: customThemeInputs.text?.value || '#f8fafc',
            accent: customThemeInputs.accent?.value || '#60a5fa',
            shape: customThemeInputs.shape?.value || 'rounded',
            border_style: customThemeInputs.borderStyle?.value || 'none',
            border_width: customThemeInputs.borderWidth ? Number.parseInt(customThemeInputs.borderWidth.value, 10) || 0 : 0,
            shadow: customThemeInputs.shadow?.value || 'medium',
        };
    }

    applyCustomThemeToInputs(state.customTheme);

    function describeButtonAction(button) {
        switch (button?.action) {
            case 'dismiss':
                return 'zamyka komunikat';
            case 'noop':
                return 'bez akcji';
            case 'cmd':
                return `CMD: ${button?.command || ''}`.trim();
            case 'shutdown':
                return 'wyłącza komputer';
            case 'link':
            default:
                return button?.href ? `link: ${button.href}` : 'otwiera stronę';
        }
    }

    function renderButtonSummary() {
        if (!buttonSummary) {
            return;
        }
        buttonSummary.innerHTML = '';
        if (!state.buttons || state.buttons.length === 0) {
            const paragraph = document.createElement('p');
            paragraph.textContent = 'Brak dodatkowych przycisków.';
            buttonSummary.appendChild(paragraph);
            return;
        }
        const list = document.createElement('ul');
        state.buttons.forEach((button) => {
            const item = document.createElement('li');
            const strong = document.createElement('strong');
            strong.textContent = button.label;
            item.appendChild(strong);
            item.appendChild(document.createTextNode(` – ${describeButtonAction(button)}`));
            list.appendChild(item);
        });
        buttonSummary.appendChild(list);
    }

    function syncButtonsInput() {
        if (!buttonsInput) {
            return;
        }
        try {
            buttonsInput.value = JSON.stringify(state.buttons);
        } catch (error) {
            console.warn('Nie udało się zserializować przycisków:', error);
        }
    }

    renderButtonSummary();
    syncButtonsInput();

    function initResizablePanels() {
        const MIN_WIDTH = 320;
        const MIN_HEIGHT = 220;
        const MAX_WIDTH = 1200;
        const MAX_HEIGHT = 900;

        resizablePanels.forEach((panel) => {
            const handle = panel.querySelector('[data-resize-handle]');
            if (!handle || handle.dataset.resizeBound === 'true') {
                return;
            }
            handle.dataset.resizeBound = 'true';

            const stopResize = (pointerId, onMove) => {
                panel.classList.remove('is-resizing');
                try {
                    handle.releasePointerCapture(pointerId);
                } catch (error) {
                    // ignore release errors
                }
                document.removeEventListener('pointermove', onMove);
                document.removeEventListener('pointerup', onStop);
                document.removeEventListener('pointercancel', onStop);
            };

            let onStop = () => {};

            handle.addEventListener('pointerdown', (event) => {
                event.preventDefault();
                const pointerId = event.pointerId;
                const rect = panel.getBoundingClientRect();
                const startWidth = rect.width;
                const startHeight = rect.height;
                const startX = event.clientX;
                const startY = event.clientY;

                const onMove = (moveEvent) => {
                    const deltaX = moveEvent.clientX - startX;
                    const deltaY = moveEvent.clientY - startY;
                    const newWidth = Math.max(MIN_WIDTH, Math.min(MAX_WIDTH, startWidth + deltaX));
                    const newHeight = Math.max(MIN_HEIGHT, Math.min(MAX_HEIGHT, startHeight + deltaY));
                    panel.style.width = `${newWidth}px`;
                    panel.style.height = `${newHeight}px`;
                    panel.classList.add('is-resized');
                };

                onStop = () => {
                    stopResize(pointerId, onMove);
                };

                panel.classList.add('is-resizing');
                try {
                    handle.setPointerCapture(pointerId);
                } catch (error) {
                    // ignore capture errors
                }

                document.addEventListener('pointermove', onMove);
                document.addEventListener('pointerup', onStop);
                document.addEventListener('pointercancel', onStop);
            });

            handle.addEventListener('dblclick', () => {
                panel.style.width = '';
                panel.style.height = '';
                panel.classList.remove('is-resized');
            });
        });
    }

    function updateEditorRowVisibility(row) {
        if (!row) {
            return;
        }
        const actionSelect = row.querySelector('[data-editor-action]');
        const urlField = row.querySelector('[data-editor-url-field]');
        const commandField = row.querySelector('[data-editor-command-field]');
        const action = actionSelect?.value || 'link';
        if (urlField) {
            urlField.hidden = action !== 'link';
        }
        if (commandField) {
            commandField.hidden = action !== 'cmd';
        }
    }

    function createEditorRow(data = {}) {
        if (!buttonEditorTemplate || !buttonEditorList) {
            return null;
        }
        const fragment = buttonEditorTemplate.content.cloneNode(true);
        const row = fragment.querySelector('[data-editor-row]');
        if (!row) {
            return null;
        }
        const labelField = row.querySelector('[data-editor-label]');
        const styleField = row.querySelector('[data-editor-style]');
        const actionField = row.querySelector('[data-editor-action]');
        const urlField = row.querySelector('[data-editor-url]');
        const commandField = row.querySelector('[data-editor-command]');

        if (labelField) {
            labelField.value = data.label || '';
        }
        if (styleField) {
            styleField.value = data.style || 'primary';
        }
        if (actionField) {
            actionField.value = data.action || 'link';
        }
        if (urlField) {
            urlField.value = data.href || '';
        }
        if (commandField) {
            commandField.value = data.command || '';
        }

        updateEditorRowVisibility(row);

        if (actionField) {
            actionField.addEventListener('change', () => {
                updateEditorRowVisibility(row);
            });
        }

        const removeButton = row.querySelector('[data-remove-editor-button]');
        if (removeButton) {
            removeButton.addEventListener('click', () => {
                row.remove();
            });
        }

        buttonEditorList.appendChild(row);
        return row;
    }

    function renderButtonEditorRows(buttons) {
        if (!buttonEditorList) {
            return;
        }
        buttonEditorList.innerHTML = '';
        const source = buttons && buttons.length > 0 ? buttons : [{}];
        source.forEach((button) => {
            createEditorRow(button);
        });
    }

    function gatherEditorButtons() {
        if (!buttonEditorList) {
            return [];
        }
        const rows = Array.from(buttonEditorList.querySelectorAll('[data-editor-row]'));
        return rows
            .map((row) => {
                const labelField = row.querySelector('[data-editor-label]');
                const styleField = row.querySelector('[data-editor-style]');
                const actionField = row.querySelector('[data-editor-action]');
                const urlField = row.querySelector('[data-editor-url]');
                const commandField = row.querySelector('[data-editor-command]');
                return normalizeButton({
                    label: labelField?.value ?? '',
                    style: styleField?.value ?? 'primary',
                    action: actionField?.value ?? 'link',
                    href: urlField?.value ?? '',
                    command: commandField?.value ?? '',
                });
            })
            .filter((button) => button !== null);
    }

    function openButtonEditor() {
        if (!buttonEditorModal) {
            return;
        }
        renderButtonEditorRows(state.buttons);
        buttonEditorModal.hidden = false;
        buttonEditorModal.classList.add('is-open');
        document.body.classList.add('modal-open');
    }

    function closeButtonEditor() {
        if (!buttonEditorModal) {
            return;
        }
        buttonEditorModal.hidden = true;
        buttonEditorModal.classList.remove('is-open');
        document.body.classList.remove('modal-open');
    }

    function applyButtonEditorChanges() {
        const buttons = gatherEditorButtons();
        state.buttons = buttons;
        renderButtonSummary();
        syncButtonsInput();
        updatePreview();
        closeButtonEditor();
    }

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
            const centerRow = layout.center?.row || Math.ceil(layout.rows / 2);
            const centerCol = layout.center?.col || Math.ceil(layout.cols / 2);
            for (let index = 1; index <= count; index += 1) {
                if (!entries[index]) {
                    entries[index] = {
                        row: centerRow,
                        col: centerCol,
                    };
                }
            }
            if (count > 1) {
                const fallbackOffsets = [
                    { row: 0, col: 0 },
                    { row: -2, col: 0 },
                    { row: 2, col: 0 },
                    { row: 0, col: -2 },
                    { row: 0, col: 2 },
                    { row: -2, col: -2 },
                    { row: -2, col: 2 },
                    { row: 2, col: -2 },
                    { row: 2, col: 2 },
                ];
                const usedPositions = new Set();
                for (let index = 1; index <= count; index += 1) {
                    const key = String(index);
                    let coords = entries[key];
                    if (!coords || typeof coords.row !== 'number' || typeof coords.col !== 'number') {
                        coords = { row: centerRow, col: centerCol };
                    }
                    let targetRow = Math.min(layout.rows, Math.max(1, coords.row));
                    let targetCol = Math.min(layout.cols, Math.max(1, coords.col));
                    let positionKey = `${targetRow}:${targetCol}`;
                    if (usedPositions.has(positionKey)) {
                        const fallback = fallbackOffsets[index - 1] || fallbackOffsets[fallbackOffsets.length - 1];
                        targetRow = Math.min(layout.rows, Math.max(1, centerRow + fallback.row));
                        targetCol = Math.min(layout.cols, Math.max(1, centerCol + fallback.col));
                        positionKey = `${targetRow}:${targetCol}`;
                    }
                    usedPositions.add(positionKey);
                    entries[key] = { row: targetRow, col: targetCol };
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
        const rawValue = themeSelect.value || 'aurora';
        const isSaved = rawValue.startsWith('saved:');
        const theme = isSaved ? 'custom' : rawValue;
        if (themeCustomWrapper) {
            themeCustomWrapper.style.display = state.mode === 'custom' && theme === 'custom' ? 'grid' : 'none';
        }
        if (isSaved) {
            const selected = themeSelect.selectedOptions?.[0];
            const presetId = rawValue.slice(6) || null;
            let parsedTheme = null;
            if (selected && selected.dataset.themePreset) {
                try {
                    const decoded = JSON.parse(selected.dataset.themePreset);
                    if (decoded && typeof decoded === 'object') {
                        parsedTheme = {
                            background: decoded.background || '#101b33',
                            text: decoded.text || '#f8fafc',
                            accent: decoded.accent || '#60a5fa',
                            shape: decoded.shape || 'rounded',
                            border_style: decoded.border_style || 'none',
                            border_width: typeof decoded.border_width === 'number' ? decoded.border_width : 0,
                            shadow: decoded.shadow || 'medium',
                        };
                    }
                } catch (error) {
                    console.warn('Nie udało się zinterpretować motywu użytkownika:', error);
                }
            }
            if (parsedTheme) {
                state.customTheme = parsedTheme;
                applyCustomThemeToInputs(parsedTheme);
            }
            state.customThemeId = presetId;
        } else if (theme === 'custom') {
            state.customThemeId = null;
            state.customTheme = readCustomThemeFromInputs();
        } else {
            state.customThemeId = null;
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
        midnight: 'preview__window--midnight',
        mint: 'preview__window--mint',
        circuit: 'preview__window--circuit',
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
        previewWindow.style.removeProperty('--preview-body-bg');
        previewWindow.style.removeProperty('--preview-radius');
        previewWindow.style.removeProperty('--preview-border');
        previewWindow.style.removeProperty('--preview-shadow');
    }

    function updatePreviewButtons(buttons) {
        if (!previewButtons) {
            return;
        }
        previewButtons.innerHTML = '';
        if (!buttons || buttons.length === 0) {
            previewButtons.classList.add('preview__buttons--empty');
            return;
        }
        previewButtons.classList.remove('preview__buttons--empty');
        buttons.forEach((button) => {
            const element = document.createElement('span');
            const style = button && typeof button.style === 'string' && ['primary', 'ghost', 'danger', 'info'].includes(button.style)
                ? button.style
                : 'primary';
            element.className = `preview-button preview-button--${style}`;
            element.textContent = button?.label || 'Przycisk';
            const hint = document.createElement('small');
            switch (button?.action) {
                case 'dismiss':
                    hint.textContent = 'zamknij';
                    break;
                case 'noop':
                    hint.textContent = 'bez akcji';
                    break;
                case 'cmd':
                    hint.textContent = 'cmd';
                    break;
                case 'shutdown':
                    hint.textContent = 'power';
                    break;
                case 'link':
                default:
                    hint.textContent = button?.href ? '↗' : 'link';
                    break;
            }
            element.appendChild(hint);
            previewButtons.appendChild(element);
        });
    }

    function updatePreview() {
        if (!previewWindow || !previewTitle || !previewMessage) {
            return;
        }
        const mode = getSelectedMode();
        const title = titleInput?.value?.trim() || 'Przykładowy tytuł';
        const message = messageInput?.value?.trim() || 'Tu zobaczysz treść komunikatu.';
        const themeRaw = themeSelect?.value || 'aurora';
        const theme = themeRaw.startsWith('saved:') ? 'custom' : themeRaw;
        const layer = layerSelect?.value || 'front';
        const closable = !!(closableInput && closableInput.checked);
        const width = widthInput?.value ? Number.parseInt(widthInput.value, 10) : null;
        const height = heightInput?.value ? Number.parseInt(heightInput.value, 10) : null;
        const imageUrl = imageInput?.value?.trim();
        const buttons = state.buttons;

        previewTitle.textContent = title;
        previewMessage.textContent = message;

        clearPreviewThemeClasses();
        previewWindow.setAttribute('data-preview-mode', mode);
        if (mode === 'windows') {
            previewWindow.classList.add(THEME_CLASS_MAP['windows-classic']);
            if (previewIcon) {
                previewIcon.textContent = '🪟';
            }
            if (previewSymbol) {
                previewSymbol.hidden = false;
                const typeValue = typeSelect?.value || 'INFO';
                const symbol = typeValue === 'ERROR' ? '❌' : typeValue === 'WARNING' ? '⚠️' : 'ℹ️';
                previewSymbol.textContent = symbol;
            }
            previewWindow.style.removeProperty('--preview-background');
            previewWindow.style.removeProperty('--preview-text');
            previewWindow.style.removeProperty('--preview-accent');
            previewWindow.style.removeProperty('--preview-radius');
            previewWindow.style.removeProperty('--preview-border');
            previewWindow.style.removeProperty('--preview-shadow');
            previewWindow.style.removeProperty('--preview-body-bg');
        } else {
            const themeClass = THEME_CLASS_MAP[theme] || THEME_CLASS_MAP.aurora;
            previewWindow.classList.add(themeClass);
            if (previewIcon) {
                previewIcon.textContent = '🔔';
            }
            if (previewSymbol) {
                previewSymbol.hidden = true;
                previewSymbol.textContent = '';
            }
            if (theme === 'custom') {
                state.customTheme = readCustomThemeFromInputs();
                previewWindow.style.setProperty('--preview-background', state.customTheme.background || '#101b33');
                previewWindow.style.setProperty('--preview-text', state.customTheme.text || '#f8fafc');
                previewWindow.style.setProperty('--preview-accent', state.customTheme.accent || '#60a5fa');
                const radius = state.customTheme.shape === 'pill'
                    ? '24px'
                    : state.customTheme.shape === 'square'
                        ? '6px'
                        : '16px';
                previewWindow.style.setProperty('--preview-radius', radius);
                const borderValue = state.customTheme.border_style !== 'none' && state.customTheme.border_width > 0
                    ? `${state.customTheme.border_width}px ${state.customTheme.border_style} var(--preview-accent)`
                    : 'none';
                previewWindow.style.setProperty('--preview-border', borderValue);
                const shadowValue = {
                    none: 'none',
                    soft: '0 12px 32px rgba(15, 23, 42, 0.22)',
                    medium: '0 20px 48px rgba(15, 23, 42, 0.32)',
                    strong: '0 28px 70px rgba(15, 23, 42, 0.45)',
                }[state.customTheme.shadow] || '0 20px 48px rgba(15, 23, 42, 0.32)';
                previewWindow.style.setProperty('--preview-shadow', shadowValue);
            } else {
                previewWindow.style.removeProperty('--preview-background');
                previewWindow.style.removeProperty('--preview-text');
                previewWindow.style.removeProperty('--preview-accent');
                previewWindow.style.removeProperty('--preview-radius');
                previewWindow.style.removeProperty('--preview-border');
                previewWindow.style.removeProperty('--preview-shadow');
                previewWindow.style.removeProperty('--preview-body-bg');
            }
        }

        previewLayer.textContent = `${layer === 'front' ? 'Nad aplikacjami' : 'Pod aplikacjami'} • ${closable ? 'Zamykalne' : 'Tylko zdalne zamknięcie'}`;
        previewSize.textContent = normalizeSizeLabel(width, height);
        previewScreen.textContent = buildScreenLabel(screenInput?.value || state.activeMonitor || 'auto');
        previewLocation.textContent = buildLocationLabel();

        let imagePreviewUrl = imageUrl || '';
        if (imageUploadInput && imageUploadInput.files && imageUploadInput.files[0]) {
            if (uploadPreviewUrl) {
                URL.revokeObjectURL(uploadPreviewUrl);
            }
            uploadPreviewUrl = URL.createObjectURL(imageUploadInput.files[0]);
            imagePreviewUrl = uploadPreviewUrl;
        } else if (uploadPreviewUrl) {
            URL.revokeObjectURL(uploadPreviewUrl);
            uploadPreviewUrl = null;
        }

        if (imagePreviewUrl && previewImage) {
            previewImage.hidden = false;
            previewImage.style.backgroundImage = `url("${imagePreviewUrl}")`;
        } else if (previewImage) {
            previewImage.hidden = true;
            previewImage.style.backgroundImage = '';
        }

        updatePreviewButtons(buttons);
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

        Object.entries(customThemeInputs).forEach(([key, input]) => {
            if (!input) {
                return;
            }
            const eventName = input.tagName === 'SELECT' ? 'change' : 'input';
            input.addEventListener(eventName, () => {
                if (themeSelect && themeSelect.value.startsWith('saved:')) {
                    themeSelect.value = 'custom';
                    state.customThemeId = null;
                    updateThemeUI();
                }
                state.customTheme = readCustomThemeFromInputs();
                if (key === 'borderWidth' && borderWidthValue) {
                    borderWidthValue.textContent = `${input.value} px`;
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
            messageCountInput.addEventListener('input', handleMessageCountChange);
            messageCountInput.addEventListener('change', handleMessageCountChange);
        }

        if (counterDown) {
            counterDown.addEventListener('click', () => {
                if (!messageCountInput) {
                    return;
                }
                const current = Number.parseInt(messageCountInput.value, 10) || 1;
                if (current > 1) {
                    messageCountInput.value = String(current - 1);
                    handleMessageCountChange();
                }
            });
        }

        if (counterUp) {
            counterUp.addEventListener('click', () => {
                if (!messageCountInput) {
                    return;
                }
                const current = Number.parseInt(messageCountInput.value, 10) || 1;
                if (current < 8) {
                    messageCountInput.value = String(current + 1);
                    handleMessageCountChange();
                }
            });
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

        if (openButtonEditorButton) {
            openButtonEditorButton.addEventListener('click', () => {
                openButtonEditor();
            });
        }

        if (addEditorButton) {
            addEditorButton.addEventListener('click', () => {
                createEditorRow();
            });
        }

        if (applyEditorButton) {
            applyEditorButton.addEventListener('click', applyButtonEditorChanges);
        }

        closeEditorButtons.forEach((button) => {
            button.addEventListener('click', closeButtonEditor);
        });

        if (buttonEditorModal) {
            buttonEditorModal.addEventListener('click', (event) => {
                if (event.target === buttonEditorModal) {
                    closeButtonEditor();
                }
            });
        }

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && buttonEditorModal && !buttonEditorModal.hidden) {
                closeButtonEditor();
            }
        });

        if (imageUploadInput) {
            imageUploadInput.addEventListener('change', () => {
                updatePreview();
            });
        }

        if (saveThemeButton && savedThemeInput) {
            saveThemeButton.addEventListener('click', () => {
                const name = window.prompt('Podaj nazwę motywu:');
                if (!name || !name.trim()) {
                    return;
                }
                savedThemeInput.value = name.trim();
                const actionField = form.querySelector('input[name="form_action"]');
                if (actionField) {
                    actionField.value = 'save_theme';
                }
                state.customTheme = readCustomThemeFromInputs();
                syncButtonsInput();
                form.submit();
                window.setTimeout(() => {
                    if (actionField) {
                        actionField.value = 'create_message';
                    }
                    savedThemeInput.value = '';
                }, 200);
            });
        }

        form.addEventListener('reset', () => {
            if (uploadPreviewUrl) {
                URL.revokeObjectURL(uploadPreviewUrl);
                uploadPreviewUrl = null;
            }
            if (imageUploadInput) {
                imageUploadInput.value = '';
            }
            window.setTimeout(() => {
                state.mode = initialState.mode === 'windows' ? 'windows' : 'custom';
                state.buttons = initialNormalizedButtons.map((button) => ({ ...button }));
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
                renderButtonSummary();
                syncButtonsInput();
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
    renderMonitorButtons();
    renderMessageButtons(messageCountInitial);
    renderGrid();
    updatePlacementInput();
    updatePositionInputs();
    updateThemeUI();
    updateModeUI();
    updatePreview();
    initResizablePanels();
    bindEvents();
})();

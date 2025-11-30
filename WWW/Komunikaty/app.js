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

    function resolvePrimaryMonitorId() {
        if (defaultMonitorId && monitorIndex.has(defaultMonitorId)) {
            return defaultMonitorId;
        }
        const firstMonitor = monitorLayouts[0];
        if (firstMonitor && typeof firstMonitor.id === 'string') {
            return firstMonitor.id;
        }
        return null;
    }

    const primaryMonitorId = resolvePrimaryMonitorId();

    function normalizeMonitorCounts(rawCounts, fallbackMonitorId, fallbackCount) {
        const normalized = {};
        if (rawCounts && typeof rawCounts === 'object') {
            Object.entries(rawCounts).forEach(([monitorId, count]) => {
                if (typeof monitorId !== 'string' || !monitorIndex.has(monitorId)) {
                    return;
                }
                const numeric = Number.parseInt(count, 10);
                if (Number.isNaN(numeric) || numeric < 1) {
                    return;
                }
                const maxForMonitor = getMonitorMessageLimit(monitorId);
                normalized[monitorId] = Math.min(maxForMonitor, Math.max(1, numeric));
            });
        }

        if (Object.keys(normalized).length === 0) {
            const fallbackId = fallbackMonitorId && monitorIndex.has(fallbackMonitorId)
                ? fallbackMonitorId
                : (monitorLayouts[0]?.id || null);
            if (fallbackId) {
                const maxForMonitor = getMonitorMessageLimit(fallbackId);
                normalized[fallbackId] = Math.min(maxForMonitor, Math.max(1, fallbackCount));
            }
        }

        return normalized;
    }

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
    const monitorCountsInput = form.querySelector('[data-monitor-counts-input]');
    const messageCountInput = form.querySelector('[data-message-count]');

    const locationPanel = form.querySelector('[data-location-panel]');
    const monitorButtonsContainer = locationPanel?.querySelector('.location__monitors');
    const messageList = locationPanel?.querySelector('[data-message-list]');
    const monitorCanvas = locationPanel?.querySelector('[data-monitor-canvas]');
    const historyList = root.querySelector('[data-history-list]');
    const customCountWrapper = locationPanel?.querySelector('[data-custom-only]');
    const messageCountLabel = locationPanel?.querySelector('label[for="message-count"]');
    const messageCountMonitorHint = messageCountLabel?.querySelector('[data-monitor-hint]');

    const modeRadios = Array.from(form.querySelectorAll('input[name="notification_mode"]'));
    const modePanels = Array.from(form.querySelectorAll('[data-mode-panel]'));
    const customOnlyElements = Array.from(form.querySelectorAll('[data-custom-only]'));

    const titleInput = form.querySelector('#title');
    const messageInput = form.querySelector('#message');
    const typeSelect = form.querySelector('#type');
    const themeSelect = form.querySelector('#theme');
    const themeCustomWrapper = form.querySelector('[data-theme-custom]');
    const gradientOptionsWrapper = form.querySelector('[data-gradient-options]');
    const gradientAngleWrapper = form.querySelector('[data-gradient-angle-field]');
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
        gradientType: form.querySelector('[data-theme-gradient]'),
        gradientStart: form.querySelector('[data-gradient-start]'),
        gradientEnd: form.querySelector('[data-gradient-end]'),
        gradientAngle: form.querySelector('[data-gradient-angle]'),
    };

    const borderWidthValue = form.querySelector('[data-border-width-value]');
    const gradientAngleValue = form.querySelector('[data-gradient-angle-value]');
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

    const fallbackMonitorId = initialState.monitor && monitorIndex.has(initialState.monitor)
        ? initialState.monitor
        : (defaultMonitorId && monitorIndex.has(defaultMonitorId) ? defaultMonitorId : monitorLayouts[0]?.id || null);

    const initialMonitorCounts = normalizeMonitorCounts(
        initialState.monitor_counts && typeof initialState.monitor_counts === 'object' ? initialState.monitor_counts : {},
        fallbackMonitorId,
        typeof initialState.message_count === 'number' ? initialState.message_count : 1
    );

    const state = {
        mode: initialState.mode === 'windows' ? 'windows' : 'custom',
        activeMonitor: fallbackMonitorId,
        activeMessage: 1,
        placements: placementState && typeof placementState === 'object' ? structuredClone(placementState) : {},
        buttons: [],
        previousButtons: null,
        customTheme: {
            background: initialState.custom_theme?.background || '#101b33',
            text: initialState.custom_theme?.text || '#f8fafc',
            accent: initialState.custom_theme?.accent || '#60a5fa',
            shape: initialState.custom_theme?.shape || 'rounded',
            border_style: initialState.custom_theme?.border_style || 'none',
            border_width: typeof initialState.custom_theme?.border_width === 'number' ? initialState.custom_theme.border_width : 0,
            shadow: initialState.custom_theme?.shadow || 'medium',
            gradient: initialState.custom_theme?.gradient || { type: 'none', start: '#101b33', end: '#60a5fa', angle: 135 },
        },
        customThemeId: typeof initialState.custom_theme_id === 'string' && initialState.custom_theme_id !== '' ? initialState.custom_theme_id : null,
        monitorCounts: initialMonitorCounts,
        previousCustomCounts: null,
        previousPlacements: null,
        previousActiveMonitor: null,
    };

    const placementDragState = {
        active: false,
        pointerId: null,
        messageId: null,
        monitorId: null,
        originCell: null,
        currentCell: null,
        hasMoved: false,
        rows: 0,
        cols: 0,
    };

    let suppressNextGridClick = false;

    function getMonitorCenter(monitorId) {
        const layout = getMonitorLayout(monitorId);
        const rows = Number.isFinite(layout?.rows) && layout.rows > 0 ? layout.rows : 5;
        const cols = Number.isFinite(layout?.cols) && layout.cols > 0 ? layout.cols : 7;
        return {
            row: layout?.center?.row || Math.ceil(rows / 2),
            col: layout?.center?.col || Math.ceil(cols / 2),
        };
    }

    function buildCellKey(row, col) {
        return `${row}-${col}`;
    }

    function findAvailableCell(layout, occupied) {
        const rows = Number.isFinite(layout?.rows) && layout.rows > 0 ? layout.rows : 5;
        const cols = Number.isFinite(layout?.cols) && layout.cols > 0 ? layout.cols : 7;
        const centerRow = layout?.center?.row || Math.ceil(rows / 2);
        const centerCol = layout?.center?.col || Math.ceil(cols / 2);
        const centerKey = buildCellKey(centerRow, centerCol);
        if (!occupied.has(centerKey)) {
            return { row: centerRow, col: centerCol };
        }

        for (let row = 1; row <= rows; row += 1) {
            for (let col = 1; col <= cols; col += 1) {
                const key = buildCellKey(row, col);
                if (!occupied.has(key)) {
                    return { row, col };
                }
            }
        }

        return { row: centerRow, col: centerCol };
    }

    function resolvePlacementConflicts(monitorId, anchorMessageId = null) {
        const layout = getMonitorLayout(monitorId);
        const placements = state.placements[monitorId]
            && typeof state.placements[monitorId] === 'object'
            ? { ...state.placements[monitorId] }
            : {};
        const rows = Number.isFinite(layout?.rows) && layout.rows > 0 ? layout.rows : 5;
        const cols = Number.isFinite(layout?.cols) && layout.cols > 0 ? layout.cols : 7;
        const occupied = new Set();
        const anchorKey = anchorMessageId !== null ? String(anchorMessageId) : null;
        const orderedKeys = Object.keys(placements).sort((a, b) => {
            if (anchorKey) {
                if (a === anchorKey && b !== anchorKey) {
                    return -1;
                }
                if (b === anchorKey && a !== anchorKey) {
                    return 1;
                }
            }
            return 0;
        });

        orderedKeys.forEach((messageKey) => {
            const coords = placements[messageKey] || {};
            let row = Number.parseInt(coords.row, 10);
            let col = Number.parseInt(coords.col, 10);
            const fallbackCenter = getMonitorCenter(monitorId);
            if (!Number.isFinite(row)) {
                row = fallbackCenter.row;
            }
            if (!Number.isFinite(col)) {
                col = fallbackCenter.col;
            }
            const safeRow = Math.max(1, Math.min(rows, row));
            const safeCol = Math.max(1, Math.min(cols, col));
            const cellKey = buildCellKey(safeRow, safeCol);
            if (occupied.has(cellKey)) {
                const alternative = findAvailableCell(layout, occupied);
                placements[messageKey] = alternative;
                occupied.add(buildCellKey(alternative.row, alternative.col));
            } else {
                placements[messageKey] = { row: safeRow, col: safeCol };
                occupied.add(cellKey);
            }
        });

        state.placements[monitorId] = placements;
    }

    function setPlacement(monitorId, messageId, row, col) {
        const layout = getMonitorLayout(monitorId);
        const rows = Number.isFinite(layout?.rows) && layout.rows > 0 ? layout.rows : 5;
        const cols = Number.isFinite(layout?.cols) && layout.cols > 0 ? layout.cols : 7;
        const safeRow = Math.max(1, Math.min(rows, row));
        const safeCol = Math.max(1, Math.min(cols, col));
        const monitorPlacements = state.placements[monitorId] || {};
        monitorPlacements[String(messageId)] = { row: safeRow, col: safeCol };
        state.placements[monitorId] = monitorPlacements;
        resolvePlacementConflicts(monitorId, messageId);
    }

    function clearPlacementDragHighlights() {
        if (placementDragState.originCell) {
            placementDragState.originCell.removeAttribute('data-dragging');
            placementDragState.originCell.removeAttribute('data-drop-target');
        }
        if (placementDragState.currentCell && placementDragState.currentCell !== placementDragState.originCell) {
            placementDragState.currentCell.removeAttribute('data-drop-target');
        }
    }

    function resetPlacementDragState() {
        placementDragState.active = false;
        placementDragState.pointerId = null;
        placementDragState.messageId = null;
        placementDragState.monitorId = null;
        placementDragState.originCell = null;
        placementDragState.currentCell = null;
        placementDragState.hasMoved = false;
        placementDragState.rows = 0;
        placementDragState.cols = 0;
    }

    function endPlacementDrag({ apply }) {
        const dropCell = placementDragState.currentCell;
        const monitorId = placementDragState.monitorId;
        const messageId = placementDragState.messageId;
        const rows = placementDragState.rows;
        const cols = placementDragState.cols;

        clearPlacementDragHighlights();
        window.removeEventListener('pointermove', handlePlacementPointerMove);
        window.removeEventListener('pointerup', handlePlacementPointerUp);
        window.removeEventListener('pointercancel', handlePlacementPointerCancel);

        suppressNextGridClick = placementDragState.hasMoved;
        resetPlacementDragState();

        if (!apply || !dropCell || !monitorId || !messageId) {
            return;
        }

        const row = Number.parseInt(dropCell.dataset.row || '', 10);
        const col = Number.parseInt(dropCell.dataset.col || '', 10);
        if (Number.isNaN(row) || Number.isNaN(col)) {
            return;
        }

        const safeRow = Math.max(1, Math.min(rows, row));
        const safeCol = Math.max(1, Math.min(cols, col));
        setPlacement(monitorId, messageId, safeRow, safeCol);
        state.activeMessage = Number.parseInt(String(messageId), 10) || state.activeMessage;
        updatePlacementInput();
        updatePositionInputs();
        renderMessageButtons();
        renderGrid();
        updatePreview();
    }

    function updatePlacementDragTarget(cell) {
        if (!placementDragState.active || !monitorCanvas) {
            return;
        }
        if (placementDragState.currentCell) {
            placementDragState.currentCell.removeAttribute('data-drop-target');
        }
        const nextCell = cell && cell.closest?.('[data-monitor-canvas]') === monitorCanvas
            ? cell
            : placementDragState.originCell;
        if (nextCell) {
            nextCell.dataset.dropTarget = 'true';
        }
        placementDragState.currentCell = nextCell || placementDragState.originCell;
        if (nextCell && nextCell !== placementDragState.originCell) {
            placementDragState.hasMoved = true;
        }
    }

    function handlePlacementPointerMove(event) {
        if (!placementDragState.active || event.pointerId !== placementDragState.pointerId || !monitorCanvas) {
            return;
        }
        const target = document.elementFromPoint(event.clientX, event.clientY);
        const cell = target?.closest?.('.monitor-map__cell') || null;
        updatePlacementDragTarget(cell);
    }

    function handlePlacementPointerUp(event) {
        if (!placementDragState.active || event.pointerId !== placementDragState.pointerId) {
            return;
        }
        endPlacementDrag({ apply: placementDragState.hasMoved && !!placementDragState.currentCell });
    }

    function handlePlacementPointerCancel(event) {
        if (!placementDragState.active || event.pointerId !== placementDragState.pointerId) {
            return;
        }
        endPlacementDrag({ apply: false });
    }

    function startPlacementDrag(cell, pointerId, monitorId, rows, cols, messageId) {
        if (placementDragState.active) {
            return;
        }
        placementDragState.active = true;
        placementDragState.pointerId = pointerId;
        placementDragState.messageId = messageId;
        placementDragState.monitorId = monitorId;
        placementDragState.originCell = cell;
        placementDragState.currentCell = cell;
        placementDragState.hasMoved = false;
        placementDragState.rows = rows;
        placementDragState.cols = cols;
        cell.dataset.dragging = 'true';
        cell.dataset.dropTarget = 'true';
        window.addEventListener('pointermove', handlePlacementPointerMove);
        window.addEventListener('pointerup', handlePlacementPointerUp);
        window.addEventListener('pointercancel', handlePlacementPointerCancel);
    }

    function getActiveMonitorId() {
        return state.activeMonitor || fallbackMonitorId || primaryMonitorId || (monitorLayouts[0]?.id ?? null);
    }

    function getMonitorCountValue(monitorId) {
        if (!monitorId) {
            return 0;
        }
        const raw = state.monitorCounts[monitorId];
        if (typeof raw === 'number' && !Number.isNaN(raw)) {
            const maxForMonitor = getMonitorMessageLimit(monitorId);
            return Math.max(0, Math.min(maxForMonitor, raw));
        }
        if (monitorId === primaryMonitorId) {
            return 1;
        }
        return 0;
    }

    function getMonitorMinCount(monitorId) {
        if (!monitorId) {
            return 0;
        }
        if (state.mode === 'windows') {
            return monitorId === primaryMonitorId ? 1 : 0;
        }
        return monitorId === primaryMonitorId ? 1 : 0;
    }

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
        if (customThemeInputs.borderStyle) {
            customThemeInputs.borderStyle.value = theme.border_style || 'none';
        }
        if (customThemeInputs.shadow) {
            customThemeInputs.shadow.value = theme.shadow || 'medium';
        }
        const gradient = theme.gradient && typeof theme.gradient === 'object'
            ? {
                type: theme.gradient.type || 'none',
                start: theme.gradient.start || theme.background || '#101b33',
                end: theme.gradient.end || theme.accent || '#60a5fa',
                angle: typeof theme.gradient.angle === 'number' ? theme.gradient.angle : 135,
            }
            : {
                type: 'none',
                start: theme.background || '#101b33',
                end: theme.accent || '#60a5fa',
                angle: 135,
            };
        if (customThemeInputs.gradientType) {
            customThemeInputs.gradientType.value = gradient.type;
        }
        if (customThemeInputs.gradientStart) {
            customThemeInputs.gradientStart.value = gradient.start;
        }
        if (customThemeInputs.gradientEnd) {
            customThemeInputs.gradientEnd.value = gradient.end;
        }
        if (customThemeInputs.gradientAngle) {
            customThemeInputs.gradientAngle.value = gradient.angle;
        }
        if (gradientAngleValue) {
            gradientAngleValue.textContent = `${gradient.angle}°`;
        }
        if (borderWidthValue && customThemeInputs.borderWidth) {
            borderWidthValue.textContent = `${customThemeInputs.borderWidth.value} px`;
        }
        updateGradientVisibility(gradient.type);
    }

    function updateGradientVisibility(type) {
        const gradientType = type || customThemeInputs.gradientType?.value || 'none';
        if (gradientOptionsWrapper) {
            gradientOptionsWrapper.style.display = gradientType === 'none' ? 'none' : '';
        }
        if (gradientAngleWrapper) {
            gradientAngleWrapper.style.display = gradientType === 'linear' ? '' : 'none';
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
            gradient: {
                type: customThemeInputs.gradientType?.value || 'none',
                start: customThemeInputs.gradientStart?.value || customThemeInputs.background?.value || '#101b33',
                end: customThemeInputs.gradientEnd?.value || customThemeInputs.accent?.value || '#60a5fa',
                angle: customThemeInputs.gradientAngle ? Math.min(360, Math.max(0, Number.parseInt(customThemeInputs.gradientAngle.value, 10) || 135)) : 135,
            },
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
        if (state.mode !== 'custom') {
            const paragraph = document.createElement('p');
            paragraph.textContent = 'Przyciski są dostępne tylko w trybie niestandardowym.';
            buttonSummary.appendChild(paragraph);
            return;
        }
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

    function syncMonitorCountsInput() {
        if (!monitorCountsInput) {
            return;
        }
        try {
            monitorCountsInput.value = JSON.stringify(state.monitorCounts);
        } catch (error) {
            console.warn('Nie udało się zserializować liczby komunikatów:', error);
        }
    }

    function syncImageInputs() {
        const hasFile = Boolean(imageUploadInput && imageUploadInput.files && imageUploadInput.files.length > 0);
        const hasUrl = Boolean(imageInput && typeof imageInput.value === 'string' && imageInput.value.trim() !== '');

        if (imageInput) {
            imageInput.disabled = hasFile;
            imageInput.classList.toggle('is-disabled', hasFile);
            if (hasFile) {
                imageInput.setAttribute('aria-disabled', 'true');
            } else {
                imageInput.removeAttribute('aria-disabled');
            }
        }

        if (imageUploadInput) {
            if (hasUrl) {
                imageUploadInput.value = '';
            }
            imageUploadInput.disabled = hasUrl;
            imageUploadInput.classList.toggle('is-disabled', hasUrl);
            if (hasUrl) {
                imageUploadInput.setAttribute('aria-disabled', 'true');
            } else {
                imageUploadInput.removeAttribute('aria-disabled');
            }
        }
    }

    renderButtonSummary();
    syncButtonsInput();
    syncMonitorCountsInput();
    updateMessageCountLabel();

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

    function structuredClone(value) {
        return JSON.parse(JSON.stringify(value));
    }

    function applyHistoryTemplate(template) {
        if (!template || typeof template !== 'object') {
            return;
        }

        const mode = template.mode === 'windows' ? 'windows' : 'custom';
        modeRadios.forEach((radio) => {
            if (radio.value === mode) {
                radio.checked = true;
            } else {
                radio.checked = false;
            }
        });
        updateModeUI();

        if (typeSelect) {
            const allowedTypes = ['INFO', 'WARNING', 'ERROR'];
            const normalizedType = typeof template.type === 'string' ? template.type.toUpperCase() : 'INFO';
            typeSelect.value = allowedTypes.includes(normalizedType) ? normalizedType : 'INFO';
        }

        if (titleInput) {
            titleInput.value = typeof template.title === 'string' ? template.title : '';
        }
        if (messageInput) {
            messageInput.value = typeof template.message === 'string' ? template.message : '';
        }
        if (closableInput) {
            closableInput.checked = Boolean(template.closable);
        }

        if (layerSelect) {
            const layerValue = typeof template.layer === 'string' && template.layer.toLowerCase() === 'back' ? 'back' : 'front';
            layerSelect.value = layerValue;
        }

        if (widthInput) {
            const numericWidth = typeof template.width === 'number' && Number.isFinite(template.width)
                ? template.width
                : null;
            widthInput.value = numericWidth ? String(numericWidth) : '';
        }
        if (heightInput) {
            const numericHeight = typeof template.height === 'number' && Number.isFinite(template.height)
                ? template.height
                : null;
            heightInput.value = numericHeight ? String(numericHeight) : '';
        }

        const imageValue = typeof template.image === 'string' && template.image !== ''
            ? template.image
            : (typeof template.image_data === 'string' ? template.image_data : '');
        if (imageInput) {
            imageInput.value = imageValue;
        }
        if (imageUploadInput) {
            imageUploadInput.value = '';
        }
        if (uploadPreviewUrl) {
            URL.revokeObjectURL(uploadPreviewUrl);
            uploadPreviewUrl = null;
        }
        syncImageInputs();

        const themeRaw = typeof template.theme === 'string' ? template.theme : 'aurora';
        let themeValue = themeRaw;
        let savedThemeId = typeof template.custom_theme_id === 'string' && template.custom_theme_id !== ''
            ? template.custom_theme_id
            : null;
        if (themeSelect) {
            if (savedThemeId) {
                const candidate = `saved:${savedThemeId}`;
                const hasOption = Array.from(themeSelect.options).some((option) => option.value === candidate);
                if (hasOption) {
                    themeValue = candidate;
                } else {
                    savedThemeId = null;
                }
            }
            if (!themeValue.startsWith('saved:')) {
                const hasTheme = Array.from(themeSelect.options).some((option) => option.value === themeValue);
                if (!hasTheme) {
                    themeValue = 'aurora';
                }
            }
            themeSelect.value = themeValue;
        }

        let customThemeData = null;
        if (template.custom_theme && typeof template.custom_theme === 'object') {
            customThemeData = structuredClone(template.custom_theme);
        }
        if (themeValue === 'custom' && customThemeData) {
            state.customTheme = customThemeData;
            applyCustomThemeToInputs(customThemeData);
        } else if (themeValue.startsWith('saved:') && customThemeData) {
            state.customTheme = customThemeData;
        } else {
            state.customTheme = readCustomThemeFromInputs();
        }
        state.customThemeId = themeValue.startsWith('saved:') ? themeValue.slice(6) || null : null;
        updateThemeUI();

        const templateButtons = Array.isArray(template.buttons)
            ? template.buttons.map((button) => normalizeButton(button)).filter((button) => button !== null)
            : [];
        state.buttons = templateButtons;
        state.previousButtons = null;
        renderButtonSummary();
        syncButtonsInput();

        const placements = template.placements && typeof template.placements === 'object'
            ? structuredClone(template.placements)
            : {};
        state.placements = placements;

        const monitorCountsRaw = template.monitor_counts && typeof template.monitor_counts === 'object'
            ? structuredClone(template.monitor_counts)
            : {};
        const targetMonitor = typeof template.screen === 'string' && template.screen !== ''
            ? template.screen
            : null;
        const templateMessageCount = typeof template.message_count === 'number' && template.message_count > 0
            ? template.message_count
            : 1;
        state.monitorCounts = normalizeMonitorCounts(
            monitorCountsRaw,
            targetMonitor || fallbackMonitorId,
            templateMessageCount
        );
        if (targetMonitor && monitorIndex.has(targetMonitor)) {
            state.activeMonitor = targetMonitor;
        } else if (!monitorIndex.has(state.activeMonitor)) {
            state.activeMonitor = getActiveMonitorId() || fallbackMonitorId || primaryMonitorId || null;
        }
        state.activeMessage = 1;
        state.previousCustomCounts = null;
        state.previousPlacements = null;
        state.previousActiveMonitor = null;

        ensurePlacementIntegrity();
        renderMonitorButtons();
        renderMessageButtons();
        renderGrid();
        updatePlacementInput();
        updatePositionInputs();

        if (messageCountInput) {
            const monitorId = getActiveMonitorId();
            messageCountInput.value = String(getMonitorCountValue(monitorId));
        }
        syncMonitorCountsInput();
        updateMessageCountLabel();
        updateCounterControls();

        updatePreview();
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

    function getMonitorMessageLimit(monitorId) {
        const layout = getMonitorLayout(monitorId);
        const rows = Number.isFinite(layout?.rows) ? layout.rows : 5;
        const cols = Number.isFinite(layout?.cols) ? layout.cols : 7;
        const estimated = Math.floor((rows * cols) / 4);
        return Math.max(8, Math.min(18, estimated || 0));
    }

    function ensurePlacementIntegrity() {
        monitorLayouts.forEach((monitor) => {
            if (!monitor || !monitor.id) {
                return;
            }
            const monitorId = monitor.id;
            const isPrimary = monitorId === primaryMonitorId;
            let count = state.monitorCounts[monitorId];
            if (typeof count !== 'number' || Number.isNaN(count)) {
                count = isPrimary ? 1 : 0;
                if (isPrimary) {
                    state.monitorCounts[monitorId] = 1;
                }
            }
            if (state.mode === 'windows') {
                if (!isPrimary) {
                    delete state.monitorCounts[monitorId];
                    delete state.placements[monitorId];
                    return;
                }
                count = 1;
                state.monitorCounts[monitorId] = 1;
            }
            if (count <= 0) {
                delete state.placements[monitorId];
                return;
            }
            const layout = getMonitorLayout(monitorId);
            const entries = state.placements[monitorId] && typeof state.placements[monitorId] === 'object'
                ? structuredClone(state.placements[monitorId])
                : {};

            Object.keys(entries).forEach((key) => {
                const numeric = Number.parseInt(key, 10);
                if (Number.isNaN(numeric) || numeric < 1 || numeric > count) {
                    delete entries[key];
                }
            });

            if (count === 1 && !entries['1']) {
                const centerRow = layout.center?.row || Math.ceil(layout.rows / 2);
                const centerCol = layout.center?.col || Math.ceil(layout.cols / 2);
                entries['1'] = { row: centerRow, col: centerCol };
            }

            state.placements[monitorId] = entries;
            resolvePlacementConflicts(monitorId, state.activeMessage);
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

    function updateMessageCountLabel() {
        if (!messageCountMonitorHint) {
            return;
        }
        const monitorLabel = labelForMonitor(getActiveMonitorId() || '');
        messageCountMonitorHint.textContent = monitorLabel;
    }

    function updateCounterControls() {
        if (!messageCountInput) {
            return;
        }
        const monitorId = getActiveMonitorId();
        const minCount = getMonitorMinCount(monitorId);
        const currentValue = getMonitorCountValue(monitorId);
        const maxCount = getMonitorMessageLimit(monitorId);
        messageCountInput.min = String(minCount);
        messageCountInput.max = String(maxCount);
        messageCountInput.value = String(currentValue);
        const disableControls = state.mode !== 'custom';
        messageCountInput.disabled = disableControls;
        if (counterDown) {
            const disableDown = disableControls || currentValue <= minCount;
            counterDown.disabled = disableDown;
            counterDown.setAttribute('aria-disabled', disableDown ? 'true' : 'false');
        }
        if (counterUp) {
            const disableUp = disableControls || currentValue >= maxCount;
            counterUp.disabled = disableUp;
            counterUp.setAttribute('aria-disabled', disableUp ? 'true' : 'false');
        }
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
            if (!id) {
                return;
            }
            const isActive = id === getActiveMonitorId();
            child.classList.toggle('is-active', isActive);
            const shouldDisable = state.mode === 'windows' && id !== getActiveMonitorId();
            if (shouldDisable) {
                child.classList.add('is-disabled');
                child.setAttribute('aria-disabled', 'true');
                child.disabled = true;
            } else {
                child.classList.remove('is-disabled');
                child.removeAttribute('aria-disabled');
                child.disabled = false;
            }
        });
    }

    function renderMessageButtons() {
        if (!messageList) {
            return;
        }
        const monitorId = getActiveMonitorId();
        const count = getMonitorCountValue(monitorId);
        const placements = state.placements[monitorId] || {};
        messageList.innerHTML = '';
        if (count < 1) {
            state.activeMessage = 1;
            const emptyMessage = document.createElement('p');
            emptyMessage.className = 'location__empty';
            emptyMessage.textContent = state.mode === 'custom'
                ? 'Brak komunikatów dla tego monitora. Użyj przycisku „+”, aby dodać nowe.'
                : 'Komunikaty systemowe są dostępne tylko na głównym monitorze.';
            messageList.appendChild(emptyMessage);
            updateCounterControls();
            return;
        }
        if (state.activeMessage > count) {
            state.activeMessage = count;
        }
        for (let index = 1; index <= count; index += 1) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `location__message${index === state.activeMessage ? ' is-active' : ''}`;
            button.dataset.messageTarget = String(index);
            button.textContent = `Komunikat ${index}`;
            if (!placements[String(index)] && state.mode === 'custom') {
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
        updateCounterControls();
    }

    function renderGrid() {
        if (!monitorCanvas) {
            return;
        }
        const monitorId = getActiveMonitorId();
        const layout = getMonitorLayout(monitorId);
        const { rows = 5, cols = 7 } = layout;
        const count = getMonitorCountValue(monitorId);
        const entries = state.placements[monitorId] || {};
        monitorCanvas.innerHTML = '';
        monitorCanvas.style.setProperty('--cols', String(cols));
        monitorCanvas.style.setProperty('--rows', String(rows));
        monitorCanvas.style.setProperty('--aspect', `${cols} / ${rows}`);

        if (count < 1) {
            const emptyNotice = document.createElement('p');
            emptyNotice.className = 'monitor-map__empty';
            emptyNotice.textContent = state.mode === 'custom'
                ? 'Zwiększ liczbę komunikatów, aby wybrać położenie na siatce.'
                : 'Tryb Klasyczne Windows wyświetla komunikat na głównym monitorze.';
            monitorCanvas.appendChild(emptyNotice);
            return;
        }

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
                let assignedMessageKey = null;
                if (assignedEntry) {
                    const [messageKey] = assignedEntry;
                    assignedMessageKey = messageKey;
                    cell.dataset.assignment = messageKey;
                    cell.dataset.label = messageKey;
                    cell.title = `${baseLabel} — Komunikat ${messageKey}`;
                }

                if (state.activeMessage <= count
                    && entries[String(state.activeMessage)]
                    && entries[String(state.activeMessage)].row === row
                    && entries[String(state.activeMessage)].col === col) {
                    cell.dataset.active = 'true';
                    cell.setAttribute('aria-pressed', 'true');
                } else {
                    cell.setAttribute('aria-pressed', 'false');
                }

                cell.addEventListener('pointerdown', (event) => {
                    if (state.mode !== 'custom') {
                        return;
                    }
                    if (!assignedMessageKey) {
                        return;
                    }
                    if (event.pointerType === 'mouse' && event.button !== 0) {
                        return;
                    }
                    const messageNumber = Number.parseInt(assignedMessageKey, 10);
                    if (!Number.isNaN(messageNumber) && messageNumber !== state.activeMessage) {
                        state.activeMessage = messageNumber;
                        renderMessageButtons();
                        updatePreview();
                    }
                    suppressNextGridClick = false;
                    startPlacementDrag(cell, event.pointerId, monitorId, rows, cols, assignedMessageKey);
                });

                cell.addEventListener('click', (event) => {
                    if (state.mode !== 'custom') {
                        return;
                    }
                    if (suppressNextGridClick) {
                        suppressNextGridClick = false;
                        event.preventDefault();
                        return;
                    }
                    const messageNumber = assignedMessageKey ? Number.parseInt(assignedMessageKey, 10) : state.activeMessage;
                    if (assignedMessageKey && !Number.isNaN(messageNumber) && messageNumber !== state.activeMessage) {
                        state.activeMessage = messageNumber;
                        renderMessageButtons();
                        renderGrid();
                        updatePreview();
                        return;
                    }
                    const safeRow = Math.max(1, Math.min(rows, row));
                    const safeCol = Math.max(1, Math.min(cols, col));
                    setPlacement(monitorId, state.activeMessage, safeRow, safeCol);
                    updatePlacementInput();
                    updatePositionInputs();
                    renderMessageButtons();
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
        const previousMode = state.mode;
        state.mode = mode;
        if (mode === 'windows') {
            if (!state.previousButtons) {
                state.previousButtons = structuredClone(state.buttons);
            }
            state.buttons = [];
        } else if (state.previousButtons) {
            state.buttons = structuredClone(state.previousButtons);
            state.previousButtons = null;
        }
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
        if (openButtonEditorButton) {
            const disableEditor = mode !== 'custom';
            openButtonEditorButton.disabled = disableEditor;
            openButtonEditorButton.setAttribute('aria-disabled', disableEditor ? 'true' : 'false');
            if (disableEditor && buttonEditorModal && !buttonEditorModal.hidden) {
                closeButtonEditor();
            }
        }
        renderButtonSummary();
        syncButtonsInput();
        const currentActive = getActiveMonitorId();
        if (mode === 'windows') {
            if (!state.previousCustomCounts) {
                state.previousCustomCounts = structuredClone(state.monitorCounts);
            }
            if (!state.previousPlacements) {
                state.previousPlacements = structuredClone(state.placements);
            }
            if (!state.previousActiveMonitor) {
                state.previousActiveMonitor = currentActive;
            }
            const preferredMonitor = primaryMonitorId
                || currentActive
                || fallbackMonitorId
                || defaultMonitorId
                || (monitorLayouts[0]?.id ?? null);
            state.activeMonitor = preferredMonitor;
            const fallbackTarget = preferredMonitor || primaryMonitorId || fallbackMonitorId || defaultMonitorId || (monitorLayouts[0]?.id ?? 'display-1');
            state.monitorCounts = normalizeMonitorCounts({}, fallbackTarget, 1);
            state.placements = {};
            state.activeMessage = 1;
            ensurePlacementIntegrity();
        } else {
            if (state.previousCustomCounts) {
                state.monitorCounts = structuredClone(state.previousCustomCounts);
            }
            if (state.previousPlacements) {
                state.placements = structuredClone(state.previousPlacements);
            }
            const restoredMonitor = state.previousActiveMonitor && state.monitorCounts[state.previousActiveMonitor] !== undefined
                ? state.previousActiveMonitor
                : (state.activeMonitor && state.monitorCounts[state.activeMonitor] !== undefined
                    ? state.activeMonitor
                    : (fallbackMonitorId || primaryMonitorId || state.activeMonitor));
            state.activeMonitor = restoredMonitor;
            state.previousCustomCounts = null;
            state.previousPlacements = null;
            state.previousActiveMonitor = null;
            ensurePlacementIntegrity();
        }
        renderMonitorButtons();
        renderMessageButtons();
        renderGrid();
        updateMessageCountLabel();
        syncMonitorCountsInput();
        updatePlacementInput();
        updatePositionInputs();
        updateThemeUI();
        updatePreview();
        if (previousMode !== state.mode) {
            state.activeMessage = 1;
        }
        updateCounterControls();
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
                            gradient: decoded.gradient && typeof decoded.gradient === 'object'
                                ? {
                                    type: decoded.gradient.type || 'none',
                                    start: decoded.gradient.start || decoded.background || '#101b33',
                                    end: decoded.gradient.end || decoded.accent || '#60a5fa',
                                    angle: typeof decoded.gradient.angle === 'number' ? decoded.gradient.angle : 135,
                                }
                                : {
                                    type: 'none',
                                    start: decoded.background || '#101b33',
                                    end: decoded.accent || '#60a5fa',
                                    angle: 135,
                                },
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
        updateGradientVisibility(state.customTheme?.gradient?.type);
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

    function buildGradientStyle(theme) {
        if (!theme || !theme.gradient || theme.gradient.type === 'none') {
            return null;
        }
        const start = theme.gradient.start || theme.background || '#101b33';
        const end = theme.gradient.end || theme.accent || '#60a5fa';
        const type = theme.gradient.type;
        if (type === 'radial') {
            return `radial-gradient(circle at 50% 50%, ${start}, ${end})`;
        }
        if (type === 'linear') {
            const angle = typeof theme.gradient.angle === 'number' ? theme.gradient.angle : 135;
            return `linear-gradient(${angle}deg, ${start}, ${end})`;
        }
        return null;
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
            previewWindow.style.removeProperty('--preview-shell');
            previewWindow.removeAttribute('data-preview-shape');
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
                const backgroundColor = state.customTheme.background || '#101b33';
                const accentColor = state.customTheme.accent || '#60a5fa';
                previewWindow.style.setProperty('--preview-background', backgroundColor);
                previewWindow.style.setProperty('--preview-text', state.customTheme.text || '#f8fafc');
                previewWindow.style.setProperty('--preview-accent', accentColor);
                const shape = state.customTheme.shape || 'rounded';
                let radius = '16px';
                switch (shape) {
                    case 'pill':
                        radius = '999px';
                        break;
                    case 'square':
                        radius = '6px';
                        break;
                    case 'circle':
                        radius = '50%';
                        break;
                    default:
                        radius = '16px';
                        break;
                }
                previewWindow.style.setProperty('--preview-radius', radius);
                if (shape === 'circle') {
                    previewWindow.setAttribute('data-preview-shape', 'circle');
                } else {
                    previewWindow.removeAttribute('data-preview-shape');
                }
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
                const gradientStyle = buildGradientStyle(state.customTheme);
                if (gradientStyle) {
                    previewWindow.style.setProperty('--preview-shell', gradientStyle);
                    previewWindow.style.setProperty('--preview-body-bg', gradientStyle);
                } else {
                    previewWindow.style.setProperty('--preview-shell', backgroundColor);
                    previewWindow.style.setProperty('--preview-body-bg', backgroundColor);
                }
            } else {
                previewWindow.style.removeProperty('--preview-background');
                previewWindow.style.removeProperty('--preview-text');
                previewWindow.style.removeProperty('--preview-accent');
                previewWindow.style.removeProperty('--preview-radius');
                previewWindow.style.removeProperty('--preview-border');
                previewWindow.style.removeProperty('--preview-shadow');
                previewWindow.style.removeProperty('--preview-body-bg');
                previewWindow.style.removeProperty('--preview-shell');
                previewWindow.removeAttribute('data-preview-shape');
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
        const monitorId = getActiveMonitorId();
        if (!monitorId) {
            return;
        }
        const minCount = getMonitorMinCount(monitorId);
        const maxCount = getMonitorMessageLimit(monitorId);
        let value = Number.parseInt(messageCountInput.value, 10);
        if (Number.isNaN(value) || value < minCount) {
            value = minCount;
        }
        value = Math.min(maxCount, value);
        messageCountInput.value = String(value);
        if (value <= 0) {
            delete state.monitorCounts[monitorId];
        } else {
            state.monitorCounts[monitorId] = value;
        }
        if (state.mode === 'windows') {
            state.monitorCounts = normalizeMonitorCounts({}, monitorId, 1);
            state.activeMonitor = monitorId;
            messageCountInput.value = '1';
            value = 1;
        }
        if (value > 0 && state.activeMessage > value) {
            state.activeMessage = value;
        } else if (value === 0) {
            state.activeMessage = 1;
        }
        ensurePlacementIntegrity();
        renderMessageButtons();
        renderGrid();
        updatePlacementInput();
        updatePositionInputs();
        updatePreview();
        updateMessageCountLabel();
        syncMonitorCountsInput();
        updateCounterControls();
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
                if (key === 'gradientAngle' && gradientAngleValue) {
                    gradientAngleValue.textContent = `${input.value}°`;
                }
                if (key === 'gradientType') {
                    updateGradientVisibility(input.value);
                }
                updatePreview();
            });
        });

        [titleInput, messageInput, layerSelect, widthInput, heightInput, closableInput, imageInput, typeSelect].forEach((field) => {
            if (!field) {
                return;
            }
            const eventName = field.tagName === 'SELECT' || field.type === 'checkbox' ? 'change' : 'input';
            field.addEventListener(eventName, () => {
                if (field === imageInput) {
                    syncImageInputs();
                }
                updatePreview();
            });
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
                const monitorId = getActiveMonitorId();
                const minCount = getMonitorMinCount(monitorId);
                const current = Number.parseInt(messageCountInput.value, 10);
                if (Number.isNaN(current)) {
                    messageCountInput.value = String(minCount);
                    handleMessageCountChange();
                    return;
                }
                if (current > minCount) {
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
                const current = Number.parseInt(messageCountInput.value, 10) || 0;
                const monitorId = getActiveMonitorId();
                const maxCount = getMonitorMessageLimit(monitorId);
                if (current < maxCount) {
                    messageCountInput.value = String(current + 1);
                    handleMessageCountChange();
                }
            });
        }

        if (monitorButtonsContainer) {
            Array.from(monitorButtonsContainer.children).forEach((button) => {
                button.addEventListener('click', () => {
                    if (button.disabled || button.getAttribute('aria-disabled') === 'true') {
                        return;
                    }
                    const monitorId = button.getAttribute('data-monitor-button');
                    if (!monitorId || !monitorIndex.has(monitorId)) {
                        return;
                    }
                    state.activeMonitor = monitorId;
                    state.activeMessage = 1;
                    renderMonitorButtons();
                    renderMessageButtons();
                    if (messageCountInput) {
                        messageCountInput.value = String(getMonitorCountValue(monitorId));
                    }
                    ensurePlacementIntegrity();
                    renderGrid();
                    updateMessageCountLabel();
                    syncMonitorCountsInput();
                    updatePositionInputs();
                    updatePreview();
                    updateCounterControls();
                });
            });
        }

        if (openButtonEditorButton) {
            openButtonEditorButton.addEventListener('click', () => {
                if (openButtonEditorButton.disabled || openButtonEditorButton.getAttribute('aria-disabled') === 'true') {
                    return;
                }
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
                syncImageInputs();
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

        if (historyList) {
            historyList.addEventListener('click', (event) => {
                const trigger = event.target?.closest?.('[data-history-load]');
                if (!trigger) {
                    return;
                }
                event.preventDefault();
                const payload = trigger.getAttribute('data-history-load');
                if (!payload) {
                    return;
                }
                try {
                    const parsed = JSON.parse(payload);
                    applyHistoryTemplate(parsed);
                } catch (error) {
                    console.warn('Nie udało się przywrócić danych komunikatu:', error);
                }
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
            if (imageInput) {
                imageInput.disabled = false;
                imageInput.classList.remove('is-disabled');
                imageInput.removeAttribute('aria-disabled');
            }
            syncImageInputs();
            window.setTimeout(() => {
                state.mode = initialState.mode === 'windows' ? 'windows' : 'custom';
                state.buttons = initialNormalizedButtons.map((button) => ({ ...button }));
                state.previousButtons = null;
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
                state.monitorCounts = normalizeMonitorCounts(
                    initialState.monitor_counts && typeof initialState.monitor_counts === 'object' ? initialState.monitor_counts : {},
                    state.activeMonitor,
                    initialCount
                );
                ensurePlacementIntegrity();
                state.activeMessage = 1;
                state.customTheme = readCustomThemeFromInputs();
                state.previousCustomCounts = null;
                state.previousPlacements = null;
                state.previousActiveMonitor = null;
                renderButtonSummary();
                syncButtonsInput();
                renderMonitorButtons();
                renderMessageButtons();
                renderGrid();
                updatePlacementInput();
                updatePositionInputs();
                updateThemeUI();
                updateModeUI();
                updatePreview();
                if (messageCountInput) {
                    const monitorId = getActiveMonitorId();
                    messageCountInput.value = String(getMonitorCountValue(monitorId));
                }
                syncMonitorCountsInput();
                updateMessageCountLabel();
                updateGradientVisibility(state.customTheme?.gradient?.type);
                syncImageInputs();
            }, 60);
        });
    }

    ensurePlacementIntegrity();
    renderMonitorButtons();
    renderMessageButtons();
    renderGrid();
    updatePlacementInput();
    updatePositionInputs();
    updateThemeUI();
    updateModeUI();
    updatePreview();
    syncImageInputs();
    bindEvents();
})();

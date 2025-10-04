(() => {
    const container = document.querySelector('.notifications-grid');
    if (!container) {
        return;
    }

    let initialState = {};
    const datasetState = container.getAttribute('data-form-state');
    if (datasetState) {
        try {
            initialState = JSON.parse(datasetState);
        } catch (error) {
            console.warn('Nie udało się odczytać stanu formularza:', error);
        }
    }

    const form = document.querySelector('[data-notification-form]');
    const previewWindow = document.querySelector('[data-preview-window]');
    const previewTitle = document.querySelector('[data-preview-title]');
    const previewMessage = document.querySelector('[data-preview-message]');
    const previewLayer = document.querySelector('[data-preview-layer]');
    const previewSize = document.querySelector('[data-preview-size]');
    const previewScreen = document.querySelector('[data-preview-screen]');
    const previewButtons = document.querySelector('[data-preview-buttons]');
    const previewImage = document.querySelector('[data-preview-image]');

    if (!form || !previewWindow) {
        return;
    }

    const titleInput = form.querySelector('#title');
    const messageInput = form.querySelector('#message');
    const themeSelect = form.querySelector('#theme');
    const positionSelect = form.querySelector('#position');
    const layerSelect = form.querySelector('#layer');
    const screenSelect = form.querySelector('#screen_target');
    const widthInput = form.querySelector('#width');
    const heightInput = form.querySelector('#height');
    const closableInput = form.querySelector('input[name="closable"]');
    const imageInput = form.querySelector('#image_url');

    const addButtonButton = form.querySelector('[data-add-button]');
    const buttonsContainer = form.querySelector('[data-buttons-container]');
    const buttonTemplate = document.getElementById('button-template');

    let buttonIndex = 0;

    const THEME_CLASS_MAP = {
        aurora: 'preview__window--aurora',
        glass: 'preview__window--glass',
        terminal: 'preview__window--terminal',
        sunset: 'preview__window--sunset'
    };

    function labelForScreen(value) {
        const labels = {
            auto: 'Ekran: auto',
            primary: 'Ekran główny',
            'display-1': 'Ekran 1',
            'display-2': 'Ekran 2',
            'display-3': 'Ekran 3',
            'display-4': 'Ekran 4'
        };
        return labels[value] || `Ekran: ${value}`;
    }

    function formatSize(width, height) {
        if (!width && !height) {
            return 'Auto';
        }
        const widthLabel = width ? `${width}px` : 'auto';
        const heightLabel = height ? `${height}px` : 'auto';
        return `${widthLabel} × ${heightLabel}`;
    }

    function updatePreviewButtons() {
        if (!buttonsContainer || !previewButtons) {
            return [];
        }
        const rows = Array.from(buttonsContainer.querySelectorAll('[data-button-row]'));
        const mapped = rows.map((row) => {
            const index = row.getAttribute('data-index');
            const labelField = row.querySelector(`input[name="buttons[${index}][label]"]`);
            const hrefField = row.querySelector(`input[name="buttons[${index}][href]"]`);
            const behaviorField = row.querySelector(`select[name="buttons[${index}][behavior]"]`);
            const styleField = row.querySelector(`select[name="buttons[${index}][style]"]`);

            return {
                label: labelField ? labelField.value.trim() : '',
                href: hrefField ? hrefField.value.trim() : '',
                behavior: behaviorField ? behaviorField.value : 'link',
                style: styleField ? styleField.value : 'primary'
            };
        }).filter((button) => button.label !== '');

        previewButtons.innerHTML = '';
        mapped.forEach((button) => {
            const element = document.createElement('span');
            element.className = `preview-button preview-button--${button.style}`;
            element.textContent = button.label;
            if (button.behavior === 'link' && button.href) {
                const hint = document.createElement('small');
                hint.textContent = '↗';
                element.appendChild(hint);
            }
            previewButtons.appendChild(element);
        });

        return mapped;
    }

    function updatePreview() {
        const title = titleInput?.value?.trim() || 'Przykładowy tytuł';
        const message = messageInput?.value?.trim() || 'Tu zobaczysz treść komunikatu.';
        const theme = themeSelect?.value || 'aurora';
        const layer = layerSelect?.value || 'front';
        const screen = screenSelect?.value || 'auto';
        const position = positionSelect?.value || 'top-right';
        const widthValue = widthInput?.value ? parseInt(widthInput.value, 10) : null;
        const heightValue = heightInput?.value ? parseInt(heightInput.value, 10) : null;
        const closable = !!(closableInput && closableInput.checked);
        const imageUrl = imageInput?.value?.trim();

        previewTitle.textContent = title;
        previewMessage.textContent = message;

        previewWindow.classList.remove(...Object.values(THEME_CLASS_MAP));
        const themeClass = THEME_CLASS_MAP[theme] || THEME_CLASS_MAP.aurora;
        previewWindow.classList.add(themeClass);

        previewWindow.dataset.position = position;

        previewLayer.textContent = `${layer === 'front' ? 'Nad aplikacjami' : 'Standardowa warstwa'} • ${closable ? 'Zamykalne' : 'Zdalne zamykanie'}`;
        previewSize.textContent = formatSize(widthValue, heightValue);
        previewScreen.textContent = labelForScreen(screen);

        if (widthValue) {
            previewWindow.style.width = `${Math.min(widthValue, 520)}px`;
        } else {
            previewWindow.style.width = '';
        }

        if (heightValue) {
            previewWindow.style.minHeight = `${Math.min(heightValue, 520)}px`;
        } else {
            previewWindow.style.minHeight = '';
        }

        if (imageUrl) {
            previewImage.style.backgroundImage = `url("${imageUrl}")`;
            previewImage.hidden = false;
        } else {
            previewImage.style.backgroundImage = '';
            previewImage.hidden = true;
        }

        updatePreviewButtons();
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

        buttonsContainer.appendChild(row);
        updatePreview();
    }

    function hydrateInitialState() {
        if (!initialState) {
            updatePreview();
            return;
        }

        if (Array.isArray(initialState.buttons)) {
            initialState.buttons.forEach((button) => {
                createButtonRow(button);
            });
        }

        if (!initialState.buttons || initialState.buttons.length === 0) {
            updatePreview();
        }
    }

    const watchedFields = [titleInput, messageInput, themeSelect, positionSelect, layerSelect, screenSelect, widthInput, heightInput, closableInput, imageInput];
    watchedFields.forEach((field) => {
        if (!field) {
            return;
        }
        const eventName = field.tagName === 'SELECT' || field.type === 'checkbox' ? 'change' : 'input';
        field.addEventListener(eventName, updatePreview);
    });

    if (addButtonButton) {
        addButtonButton.addEventListener('click', () => {
            createButtonRow();
        });
    }

    if (form) {
        form.addEventListener('reset', () => {
            window.setTimeout(() => {
                buttonIndex = 0;
                if (buttonsContainer) {
                    buttonsContainer.innerHTML = '';
                }
                hydrateInitialState();
                updatePreview();
            }, 50);
        });
    }

    hydrateInitialState();
    updatePreview();
})();
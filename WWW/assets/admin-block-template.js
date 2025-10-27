(function () {
    const app = document.querySelector('[data-block-template-app]');
    if (!app || typeof window.CodeMirror === 'undefined') {
        return;
    }

    const bodyDataset = document.body.dataset || {};
    const templateEndpoint = bodyDataset.templateEndpoint || '';
    const rollbackEndpoint = bodyDataset.templateRollbackEndpoint || '';
    const modesEndpoint = bodyDataset.deviceModesEndpoint || '';

    const initialScript = document.getElementById('block-template-initial');
    let initialData = {};
    if (initialScript && initialScript.textContent) {
        try {
            initialData = JSON.parse(initialScript.textContent);
        } catch (error) {
            initialData = {};
        }
    }

    const state = {
        template: initialData.template || null,
        history: initialData.history || [],
        sample: initialData.sample || null,
        devices: [],
    };

    const statusBar = document.querySelector('[data-global-status]');
    const STATUS_CLASSES = ['admin-header__status--success', 'admin-header__status--error', 'admin-header__status--info'];
    let statusTimer = null;

    function showStatus(message, tone = 'info', options = {}) {
        if (!statusBar) {
            return;
        }
        STATUS_CLASSES.forEach((cls) => statusBar.classList.remove(cls));
        statusBar.classList.add(`admin-header__status--${tone}`);
        statusBar.textContent = message;
        statusBar.hidden = false;
        if (statusTimer) {
            window.clearTimeout(statusTimer);
            statusTimer = null;
        }
        if (!options.persist) {
            statusTimer = window.setTimeout(() => {
                statusBar.hidden = true;
                statusBar.textContent = '';
                STATUS_CLASSES.forEach((cls) => statusBar.classList.remove(cls));
            }, typeof options.duration === 'number' ? options.duration : 3600);
        }
    }

    const editors = {};
    const htmlTextarea = app.querySelector('[data-template-html]');
    const cssTextarea = app.querySelector('[data-template-css]');
    const phpTextarea = app.querySelector('[data-template-php]');

    function createEditor(textarea, mode) {
        return window.CodeMirror.fromTextArea(textarea, {
            mode,
            lineNumbers: true,
            lineWrapping: true,
            indentUnit: 2,
            tabSize: 2,
            autofocus: false,
            viewportMargin: Infinity,
        });
    }

    editors.html = createEditor(htmlTextarea, 'htmlmixed');
    editors.css = createEditor(cssTextarea, 'css');
    editors.php = createEditor(phpTextarea, 'application/x-httpd-php');

    const previewFrame = app.querySelector('[data-template-preview]');
    const previewButtons = app.querySelectorAll('[data-preview-mode]');
    const historyContainer = app.querySelector('[data-version-history]');
    const deviceRowsContainer = app.querySelector('[data-device-rows]');
    const emptyState = app.querySelector('[data-empty-state]');

    const settingInputs = app.querySelectorAll('[data-template-setting]');

    function getSettingInput(name) {
        return Array.from(settingInputs).find((input) => input.dataset.templateSetting === name);
    }

    function applySettings(settings) {
        const primaryInput = getSettingInput('primary_color');
        const radiusInput = getSettingInput('border_radius');
        const safeInput = getSettingInput('default_safe_home');
        if (primaryInput && settings.primary_color) {
            primaryInput.value = settings.primary_color;
        }
        if (radiusInput && settings.border_radius !== undefined) {
            radiusInput.value = settings.border_radius;
        }
        if (safeInput && settings.default_safe_home !== undefined) {
            safeInput.value = settings.default_safe_home;
        }
    }

    function getCurrentSettings() {
        const primaryInput = getSettingInput('primary_color');
        const radiusInput = getSettingInput('border_radius');
        const safeInput = getSettingInput('default_safe_home');
        return {
            primary_color: primaryInput ? primaryInput.value || '#0ea5e9' : '#0ea5e9',
            border_radius: radiusInput ? radiusInput.value || '24' : '24',
            default_safe_home: safeInput ? safeInput.value || '/' : '/',
            mode_palette: (state.template && state.template.settings && state.template.settings.mode_palette) || {},
        };
    }

    function slugify(value) {
        const trimmed = (value || '').toString().trim().toLowerCase();
        if (!trimmed) {
            return 'default';
        }
        const slug = trimmed.replace(/[^a-z0-9+]+/g, '-').replace(/^-+|-+$/g, '');
        return slug || 'default';
    }

    function resolveModeColor(settings, mode) {
        const slug = slugify(mode);
        const palette = settings.mode_palette || {};
        if (palette && typeof palette === 'object' && palette[slug]) {
            return palette[slug];
        }
        return settings.primary_color || '#0ea5e9';
    }

    function escapeRegExp(value) {
        return value.replace(/[-/\\^$*+?.()|[\]{}]/g, '\\$&');
    }

    function renderTokens(template, context) {
        if (typeof template !== 'string') {
            return '';
        }
        let output = template;
        Object.keys(context).forEach((key) => {
            const value = context[key] == null ? '' : String(context[key]);
            const pattern = new RegExp(`{{{\\s*${escapeRegExp(key)}\\s*}}}`, 'g');
            output = output.replace(pattern, value);
        });
        Object.keys(context).forEach((key) => {
            const value = context[key] == null ? '' : String(context[key]);
            const escaped = value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
            const pattern = new RegExp(`{{\\s*${escapeRegExp(key)}\\s*}}`, 'g');
            output = output.replace(pattern, escaped);
        });
        output = output.replace(/{{{\s*[^}]+\s*}}}/g, '');
        output = output.replace(/{{\s*[^}]+\s*}}/g, '');
        return output;
    }

    function getSampleData() {
        const fallback = {
            mode: 'Bezpieczny internet+',
            original_url: 'https://example.com/blocked',
            original_host: 'example.com',
            application_id: 'APP-SECURE-12345',
            safe_home: '/'
        };
        if (!state.sample) {
            return fallback;
        }
        return Object.assign({}, fallback, state.sample);
    }

    function applyTemplate(template, options = {}) {
        const replaceEditors = Boolean(options.replaceEditors);
        state.template = template || state.template || {};
        const settings = (state.template && state.template.settings) || {};
        if (replaceEditors) {
            if (editors.html) {
                editors.html.setValue(state.template.html || '');
            }
            if (editors.css) {
                editors.css.setValue(state.template.css || '');
            }
            if (editors.php) {
                editors.php.setValue(state.template.php || '');
            }
        }
        applySettings({
            primary_color: settings.primary_color || '#0ea5e9',
            border_radius: settings.border_radius || '24',
            default_safe_home: settings.default_safe_home || '/',
        });
    }

    function updateHistoryView() {
        if (!historyContainer) {
            return;
        }
        if (!state.history || state.history.length === 0) {
            historyContainer.textContent = 'Brak poprzednich wersji szablonu.';
            return;
        }
        const items = state.history.slice(0, 3).map((entry) => {
            const version = entry.version ? `v${entry.version}` : 'v?';
            const date = entry.updated_at ? new Date(entry.updated_at) : null;
            const formatted = date && !Number.isNaN(date.getTime()) ? date.toLocaleString() : 'nieznana data';
            return `${version} • ${formatted}`;
        });
        historyContainer.textContent = `Poprzednie wersje: ${items.join(', ')}`;
    }

    function renderPreview() {
        if (!previewFrame) {
            return;
        }
        const settings = getCurrentSettings();
        const sample = getSampleData();
        const modeColor = resolveModeColor(settings, sample.mode);
        const context = Object.assign({}, sample, {
            primary_color: settings.primary_color,
            border_radius: settings.border_radius,
            mode_color: modeColor,
            mode_slug: slugify(sample.mode),
            safe_home: sample.safe_home || settings.default_safe_home || '/',
            safe_home_link: sample.safe_home || settings.default_safe_home || '/',
            rendered_at: new Date().toISOString(),
        });

        const cssTokens = Object.assign({}, settings, {
            mode_color: modeColor,
            mode_slug: slugify(sample.mode),
        });

        const css = renderTokens(editors.css.getValue(), cssTokens);
        context.theme_css = `<style>${css}</style>`;

        const html = renderTokens(editors.html.getValue(), context);

        const doc = previewFrame.contentDocument;
        if (!doc) {
            return;
        }
        doc.open();
        doc.write(html);
        doc.close();
    }

    previewButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const mode = button.dataset.previewMode;
            previewButtons.forEach((btn) => btn.classList.toggle('is-active', btn === button));
            if (mode === 'mobile') {
                previewFrame.classList.add('is-mobile');
            } else {
                previewFrame.classList.remove('is-mobile');
            }
            renderPreview();
        });
    });

    function buildDeviceRow(device) {
        const row = document.createElement('div');
        row.className = 'block-template__device-row';
        row.dataset.applicationId = device.application_id || '';
        const modeValue = device.mode || '';
        const safeValue = device.safe_home || '';
        row.innerHTML = `
            <div>
                <strong>${(device.display_name || 'Nieznane urządzenie')}</strong>
                <div class="block-template__device-meta">ID: ${device.application_id || '—'}</div>
            </div>
            <div>
                <input type="text" data-device-mode value="${modeValue}">
            </div>
            <div>
                <input type="text" data-device-safe value="${safeValue}" placeholder="np. https://bezpieczna-strona.pl/">
            </div>
            <div>
                <button type="button" data-device-save>Zapisz</button>
            </div>
        `;
        const button = row.querySelector('[data-device-save]');
        const modeInput = row.querySelector('[data-device-mode]');
        const safeInput = row.querySelector('[data-device-safe]');
        if (button) {
            button.addEventListener('click', () => {
                if (!modesEndpoint) {
                    showStatus('Endpoint aktualizacji nie jest dostępny.', 'error', { persist: true });
                    return;
                }
                button.disabled = true;
                showStatus('Zapisywanie ustawień urządzenia…', 'info');
                fetch(modesEndpoint, {
                    method: 'PUT',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        application_id: device.application_id,
                        mode: modeInput ? modeInput.value : '',
                        safe_home: safeInput ? safeInput.value : '',
                    }),
                }).then(async (response) => {
                    if (!response.ok) {
                        throw new Error('request_failed');
                    }
                    const data = await response.json();
                    if (data && data.device) {
                        modeInput.value = data.device.mode || '';
                        safeInput.value = data.device.safe_home || '';
                    }
                    showStatus('Ustawienia urządzenia zostały zapisane.', 'success');
                }).catch(() => {
                    showStatus('Nie udało się zapisać ustawień urządzenia.', 'error', { persist: true });
                }).finally(() => {
                    button.disabled = false;
                });
            });
        }
        return row;
    }

    function renderDevices(devices) {
        if (!deviceRowsContainer) {
            return;
        }
        deviceRowsContainer.innerHTML = '';
        if (!devices || devices.length === 0) {
            if (emptyState) {
                emptyState.textContent = 'Brak urządzeń do skonfigurowania.';
                deviceRowsContainer.appendChild(emptyState);
            }
            return;
        }
        devices.forEach((device) => {
            const row = buildDeviceRow(device);
            deviceRowsContainer.appendChild(row);
        });
    }

    function loadDevices() {
        if (!modesEndpoint) {
            return;
        }
        fetch(modesEndpoint, { headers: { Accept: 'application/json' } })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('request_failed');
                }
                return response.json();
            })
            .then((data) => {
                state.devices = Array.isArray(data.devices) ? data.devices : [];
                renderDevices(state.devices);
            })
            .catch(() => {
                if (emptyState) {
                    emptyState.textContent = 'Nie udało się pobrać listy urządzeń.';
                }
            });
    }

    function saveTemplate() {
        if (!templateEndpoint) {
            showStatus('Endpoint zapisu nie jest dostępny.', 'error', { persist: true });
            return;
        }
        const payload = {
            html: editors.html.getValue(),
            css: editors.css.getValue(),
            php: editors.php.getValue(),
            settings: getCurrentSettings(),
        };

        showStatus('Zapisywanie szablonu…', 'info');
        fetch(templateEndpoint, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(payload),
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('request_failed');
                }
                return response.json();
            })
            .then((data) => {
                if (data.template) {
                    state.template = data.template;
                    applyTemplate(state.template, { replaceEditors: true });
                }
                if (data.history) {
                    state.history = data.history;
                    updateHistoryView();
                }
                showStatus('Szablon został zapisany.', 'success');
                renderPreview();
            })
            .catch(() => {
                showStatus('Nie udało się zapisać szablonu.', 'error', { persist: true });
            });
    }

    function rollbackTemplate() {
        if (!rollbackEndpoint) {
            showStatus('Endpoint przywracania nie jest dostępny.', 'error', { persist: true });
            return;
        }
        const confirmed = window.confirm('Czy na pewno chcesz przywrócić poprzednią wersję szablonu?');
        if (!confirmed) {
            return;
        }
        showStatus('Przywracanie poprzedniej wersji…', 'info');
        fetch(rollbackEndpoint, {
            method: 'POST',
            headers: { Accept: 'application/json' },
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('request_failed');
                }
                return response.json();
            })
            .then((data) => {
                if (data.template) {
                    state.template = data.template;
                    applyTemplate(state.template, { replaceEditors: true });
                }
                if (data.history) {
                    state.history = data.history;
                    updateHistoryView();
                }
                showStatus('Przywrócono poprzednią wersję szablonu.', 'success');
                renderPreview();
            })
            .catch(() => {
                showStatus('Nie udało się przywrócić poprzedniej wersji.', 'error', { persist: true });
            });
    }

    const previewButton = app.querySelector('[data-action="preview"]');
    const saveButton = app.querySelector('[data-action="save"]');
    const rollbackButton = app.querySelector('[data-action="rollback"]');

    if (previewButton) {
        previewButton.addEventListener('click', renderPreview);
    }
    if (saveButton) {
        saveButton.addEventListener('click', saveTemplate);
    }
    if (rollbackButton) {
        rollbackButton.addEventListener('click', rollbackTemplate);
    }

    if (state.template) {
        applyTemplate(state.template, { replaceEditors: true });
    }
    if (state.history) {
        updateHistoryView();
    }
    renderPreview();
    loadDevices();
}());

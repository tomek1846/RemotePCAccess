(function () {
    const root = document.querySelector('[data-lock-template]');
    if (!root) {
        return;
    }

    const body = document.body;
    const codeMirrorBase = body.dataset.codemirrorBase || '';
    let previewSample = {};
    try {
        previewSample = JSON.parse(body.dataset.previewSample || '{}');
    } catch (error) {
        previewSample = {};
    }

    const editorTextarea = root.querySelector('[data-code-editor]');
    let editorInstance = null;

    const loadStyle = (href) => {
        return new Promise((resolve, reject) => {
            const link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = href;
            link.onload = () => resolve();
            link.onerror = reject;
            document.head.appendChild(link);
        });
    };

    const loadScript = (src) => {
        return new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = src;
            script.defer = true;
            script.onload = () => resolve();
            script.onerror = reject;
            document.head.appendChild(script);
        });
    };

    const initCodeMirror = () => {
        if (!editorTextarea) {
            return Promise.resolve();
        }
        if (!codeMirrorBase) {
            return Promise.resolve();
        }
        const cssUrl = codeMirrorBase.replace(/\/$/, '') + '/lib/codemirror.css';
        const coreUrl = codeMirrorBase.replace(/\/$/, '') + '/lib/codemirror.js';
        const xmlUrl = codeMirrorBase.replace(/\/$/, '') + '/mode/xml/xml.js';
        const cssModeUrl = codeMirrorBase.replace(/\/$/, '') + '/mode/css/css.js';
        const jsModeUrl = codeMirrorBase.replace(/\/$/, '') + '/mode/javascript/javascript.js';
        const htmlMixedUrl = codeMirrorBase.replace(/\/$/, '') + '/mode/htmlmixed/htmlmixed.js';

        return loadStyle(cssUrl)
            .then(() => loadScript(coreUrl))
            .then(() => Promise.all([loadScript(xmlUrl), loadScript(cssModeUrl), loadScript(jsModeUrl), loadScript(htmlMixedUrl)]))
            .then(() => {
                if (window.CodeMirror) {
                    editorInstance = window.CodeMirror.fromTextArea(editorTextarea, {
                        mode: 'htmlmixed',
                        lineNumbers: true,
                        lineWrapping: true,
                        tabSize: 2,
                        viewportMargin: Infinity,
                    });
                }
            })
            .catch(() => {
                editorInstance = null;
            });
    };

    const getTemplateValue = () => {
        if (editorInstance) {
            return editorInstance.getValue();
        }
        return editorTextarea ? editorTextarea.value : '';
    };

    const themeInputs = {
        primary: root.querySelector('[name="theme_primary_color"]'),
        dark: root.querySelector('[name="theme_primary_color_dark"]'),
        accent: root.querySelector('[name="theme_accent_color"]'),
        radius: root.querySelector('[name="theme_border_radius"]'),
        shadow: root.querySelector('[name="theme_shadow"]'),
    };

    const buildContext = () => {
        const context = Object.assign({}, previewSample);
        context.mode = (context.mode || 'TRYB DEMO').toUpperCase();
        context.original_url = context.original_url || 'https://example.com/';
        context.original_host = context.original_host || 'example.com';
        if (themeInputs.primary) {
            context.theme_primary_color = themeInputs.primary.value || '#0ea5e9';
        }
        if (themeInputs.dark) {
            context.theme_primary_color_dark = themeInputs.dark.value || '#60a5fa';
        }
        if (themeInputs.accent) {
            context.theme_accent_color = themeInputs.accent.value || '#ef4444';
        }
        if (themeInputs.radius) {
            context.theme_border_radius = themeInputs.radius.value || '28px';
        }
        if (themeInputs.shadow) {
            context.theme_shadow = themeInputs.shadow.value || '0 32px 80px rgba(15, 23, 42, 0.25)';
        }
        return context;
    };

    const renderTemplate = (template, data) => {
        if (!template) {
            return '';
        }
        return template.replace(/{{\s*([^}]+?)\s*}}/g, (match, key) => {
            const normalized = String(key || '').trim();
            if (!normalized) {
                return '';
            }
            if (Object.prototype.hasOwnProperty.call(data, normalized)) {
                return String(data[normalized] ?? '');
            }
            return '';
        });
    };

    const previewFrame = root.querySelector('[data-preview-frame]');
    const previewButtons = root.querySelectorAll('[data-preview-mode]');

    const setPreviewMode = (mode) => {
        if (!previewFrame) {
            return;
        }
        if (mode === 'mobile') {
            previewFrame.style.width = '390px';
        } else {
            previewFrame.style.width = '100%';
        }
        previewButtons.forEach((button) => {
            button.classList.toggle('is-active', button.dataset.previewMode === mode);
        });
    };

    const updatePreview = (mode) => {
        if (!previewFrame) {
            return;
        }
        const template = getTemplateValue();
        const context = buildContext();
        const rendered = renderTemplate(template, context);
        previewFrame.srcdoc = rendered;
        if (mode) {
            setPreviewMode(mode);
        }
    };

    root.querySelectorAll('[data-template-preview]').forEach((button) => {
        button.addEventListener('click', () => updatePreview('desktop'));
    });

    root.querySelectorAll('[data-template-preview-mobile]').forEach((button) => {
        button.addEventListener('click', () => updatePreview('mobile'));
    });

    previewButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const mode = button.dataset.previewMode === 'mobile' ? 'mobile' : 'desktop';
            updatePreview(mode);
        });
    });

    const deviceSelect = root.querySelector('[data-device-select]');
    const modeSelect = root.querySelector('[data-mode-select]');
    const customWrapper = root.querySelector('[data-mode-custom-wrapper]');
    const customInput = root.querySelector('[data-mode-custom]');
    const safeHomeInput = root.querySelector('[data-safe-home-input]');

    const applyDeviceConfig = (option) => {
        if (!option) {
            if (modeSelect) {
                modeSelect.value = 'Bezpieczny internet+';
            }
            if (safeHomeInput) {
                safeHomeInput.value = '';
            }
            if (customWrapper) {
                customWrapper.hidden = true;
            }
            if (customInput) {
                customInput.value = '';
            }
            return;
        }
        const modeValue = option.getAttribute('data-mode') || '';
        const safeValue = option.getAttribute('data-safe-home') || '';
        let matched = false;
        if (modeSelect) {
            Array.from(modeSelect.options).forEach((opt) => {
                if (opt.value === modeValue) {
                    matched = true;
                }
            });
            if (matched) {
                modeSelect.value = modeValue;
                if (customWrapper) {
                    customWrapper.hidden = true;
                }
                if (customInput) {
                    customInput.value = '';
                }
            } else if (modeSelect) {
                modeSelect.value = '__custom__';
                if (customInput) {
                    customInput.value = modeValue;
                }
                if (customWrapper) {
                    customWrapper.hidden = false;
                }
            }
        }
        if (safeHomeInput) {
            safeHomeInput.value = safeValue;
        }
    };

    if (deviceSelect) {
        deviceSelect.addEventListener('change', () => {
            const option = deviceSelect.selectedOptions[0];
            applyDeviceConfig(option);
        });
        if (deviceSelect.selectedIndex > 0) {
            applyDeviceConfig(deviceSelect.selectedOptions[0]);
        }
    }

    if (modeSelect) {
        modeSelect.addEventListener('change', () => {
            if (modeSelect.value === '__custom__') {
                if (customWrapper) {
                    customWrapper.hidden = false;
                }
                if (customInput) {
                    customInput.focus();
                }
            } else if (customWrapper) {
                customWrapper.hidden = true;
                if (customInput) {
                    customInput.value = '';
                }
            }
        });
    }

    initCodeMirror().finally(() => {
        updatePreview('desktop');
    });
})();

(function () {
    const page = document.querySelector('[data-download-page]');
    if (!page) {
        return;
    }

    const parseBuilds = () => {
        try {
            const data = page.dataset.builds || '[]';
            return JSON.parse(data);
        } catch (e) {
            console.error('Nie udało się przetworzyć listy plików do pobrania.', e);
            return [];
        }
    };

    const builds = parseBuilds();
    const recommendedVersion = page.dataset.recommendedVersion || '';

    const form = page.querySelector('[data-download-form]');
    if (!form) {
        return;
    }

    const componentInputs = Array.from(form.querySelectorAll('[data-component]'));
    const formatInputs = Array.from(form.querySelectorAll('[data-format]'));
    const versionSelect = form.querySelector('[data-build-select]');
    const buildIdField = form.querySelector('[data-build-id]');
    const summaryName = form.querySelector('[data-summary-name]');
    const summaryMeta = form.querySelector('[data-summary-meta]');
    const versionWarning = form.querySelector('[data-version-warning]');

    const formatBytes = (bytes) => {
        if (!Number.isFinite(bytes)) return '';
        const units = ['B', 'KB', 'MB', 'GB'];
        let size = bytes;
        for (const unit of units) {
            if (size < 1024 || unit === 'GB') {
                return `${size.toFixed(1)} ${unit}`;
            }
            size /= 1024;
        }
        return `${bytes} B`;
    };

    const formatDate = (iso) => {
        if (!iso) return '';
        const date = new Date(iso);
        if (Number.isNaN(date.getTime())) {
            return '';
        }
        return date.toLocaleString('pl-PL');
    };

    const getSelectedValue = (inputs) => {
        const active = inputs.find((input) => input.checked);
        return active ? active.value : '';
    };

    const filterBuilds = (component, format) => {
        return builds.filter((entry) => entry.component === component && entry.installer_type === format);
    };

    const setFormatsState = (component) => {
        formatInputs.forEach((input) => {
            const shouldDisable = component === 'full' && input.value !== 'msi';
            input.disabled = shouldDisable;
            if (shouldDisable) {
                input.checked = false;
            }
        });

        const anyChecked = formatInputs.some((input) => input.checked && !input.disabled);
        if (!anyChecked) {
            const fallback = formatInputs.find((input) => !input.disabled);
            if (fallback) {
                fallback.checked = true;
            }
        }
    };

    const updateSummary = (entry) => {
        if (!summaryName || !summaryMeta) return;
        if (!entry) {
            summaryName.textContent = 'Brak dopasowanego pliku';
            summaryMeta.textContent = 'Wybierz inny format lub typ.';
            return;
        }

        const parts = [];
        if (entry.version) {
            parts.push(`v${entry.version}`);
        }
        parts.push(entry.installer_type ? entry.installer_type.toUpperCase() : '');
        if (entry.modified) {
            const formatted = formatDate(entry.modified);
            if (formatted) {
                parts.push(formatted);
            }
        }
        if (Number.isFinite(entry.size)) {
            parts.push(formatBytes(Number(entry.size)));
        }
        summaryName.textContent = entry.file_name || 'Plik instalatora';
        summaryMeta.textContent = parts.filter(Boolean).join(' • ');

        if (versionWarning) {
            const shouldWarn = Boolean(entry.version && recommendedVersion && entry.version !== recommendedVersion);
            versionWarning.classList.toggle('is-hidden', !shouldWarn);
        }
    };

    const renderOptions = () => {
        const component = getSelectedValue(componentInputs) || 'agent';
        setFormatsState(component);
        const format = getSelectedValue(formatInputs) || 'exe';
        const matched = filterBuilds(component, format);
        versionSelect.innerHTML = '';

        if (!matched.length) {
            const option = document.createElement('option');
            option.textContent = 'Brak dostępnych plików dla wyboru';
            option.disabled = true;
            option.selected = true;
            versionSelect.append(option);
            versionSelect.disabled = true;
            buildIdField.value = '';
            updateSummary(null);
            return;
        }

        versionSelect.disabled = false;
        matched.forEach((entry) => {
            const option = document.createElement('option');
            const labelParts = [];
            if (entry.version) {
                labelParts.push(`v${entry.version}`);
            }
            labelParts.push(entry.file_name);
            option.textContent = labelParts.join(' – ');
            option.value = entry.id;
            option.dataset.component = entry.component;
            option.dataset.version = entry.version || '';
            versionSelect.append(option);
        });

        const preferred = matched.find((entry) => recommendedVersion && entry.version === recommendedVersion)
            || matched[0];

        versionSelect.value = preferred?.id || matched[0].id;
        buildIdField.value = versionSelect.value;
        updateSummary(preferred || matched[0]);
    };

    versionSelect.addEventListener('change', (event) => {
        const selectedId = event.target.value;
        const selected = builds.find((entry) => entry.id === selectedId);
        buildIdField.value = selectedId;
        updateSummary(selected || null);
    });

    componentInputs.forEach((input) => {
        input.addEventListener('change', renderOptions);
    });

    formatInputs.forEach((input) => {
        input.addEventListener('change', renderOptions);
    });

    renderOptions();
})();

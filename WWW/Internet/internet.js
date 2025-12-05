(() => {
    const root = document.querySelector('[data-internet-root]');
    if (!root) {
        return;
    }

    const mapUrl = root.dataset.networkMapUrl;
    const csrfToken = root.dataset.csrf;
    const applicationId = root.dataset.applicationId;
    const canLabel = root.dataset.networkMapCanLabel === '1';
    const mapSection = root.querySelector('[data-network-map]');

    if (!mapSection || !mapUrl) {
        return;
    }

    const mapBody = mapSection.querySelector('[data-network-map-body]');
    const updatedLabel = mapSection.querySelector('[data-network-map-updated]');
    const refreshButtons = mapSection.querySelectorAll('[data-network-map-refresh]');

    const icons = {
        gateway: '📡',
        router: '🛜',
        wifi: '📶',
        wired: '🔌',
        computer: '💻',
        default: '🧭',
    };

    const formatDate = (value) => {
        if (!value) {
            return null;
        }
        const parsed = new Date(value);
        if (Number.isNaN(parsed.getTime())) {
            return null;
        }
        return parsed.toLocaleString(undefined, { hour12: false });
    };

    const createEl = (tag, className, text) => {
        const el = document.createElement(tag);
        if (className) {
            el.className = className;
        }
        if (text !== undefined && text !== null) {
            el.textContent = text;
        }
        return el;
    };

    const setUpdatedText = (value) => {
        if (!updatedLabel) {
            return;
        }
        updatedLabel.textContent = value;
    };

    const renderMessage = (text, tone = 'muted') => {
        mapBody.innerHTML = '';
        const wrapper = createEl('div', `network-map__message network-map__message--${tone}`, text);
        mapBody.appendChild(wrapper);
    };

    const createSummaryCard = (label, value, note) => {
        const card = createEl('div', 'network-map__summary-card');
        card.appendChild(createEl('p', 'network-map__summary-label', label));
        card.appendChild(createEl('strong', 'network-map__summary-value', value));
        if (note) {
            card.appendChild(createEl('p', 'network-map__summary-note', note));
        }
        return card;
    };

    const renderInterfaces = (interfaces = []) => {
        if (!interfaces.length) {
            return null;
        }
        const wrapper = createEl('div', 'network-map__interfaces');
        wrapper.appendChild(createEl('h3', '', 'Interfejsy i bramy'));
        const list = createEl('ul', 'network-map__interface-list');
        interfaces.forEach((iface) => {
            const item = createEl('li', 'network-map__interface-item');
            const title = createEl('div', 'network-map__interface-title');
            title.appendChild(createEl('span', 'network-map__interface-name', iface.display_name || iface.name || 'Interfejs'));
            if (iface.gateway) {
                title.appendChild(createEl('span', 'network-map__interface-gateway', `Brama: ${iface.gateway}`));
            }
            item.appendChild(title);
            const meta = createEl('div', 'network-map__interface-meta');
            if (iface.mac) {
                meta.appendChild(createEl('span', 'chip', iface.mac));
            }
            (iface.ipv4 || []).forEach((ip) => meta.appendChild(createEl('span', 'chip chip--soft', ip)));
            (iface.ipv6 || []).forEach((ip) => meta.appendChild(createEl('span', 'chip chip--soft', ip)));
            if (meta.children.length) {
                item.appendChild(meta);
            }
            list.appendChild(item);
        });
        wrapper.appendChild(list);
        return wrapper;
    };

    const iconForDevice = (device) => {
        if (device.is_gateway) {
            return icons.gateway;
        }
        const category = (device.category || '').toLowerCase();
        if (category.includes('router')) {
            return icons.router;
        }
        if (category.includes('wi-fi') || category.includes('wifi')) {
            return icons.wifi;
        }
        if (category.includes('przewod')) {
            return icons.wired;
        }
        if (category.includes('komputer')) {
            return icons.computer;
        }
        return icons.default;
    };

    const renderDeviceCard = (device) => {
        const card = createEl('article', 'network-map__device');
        const header = createEl('header', 'network-map__device-header');
        const avatar = createEl('div', 'network-map__avatar', iconForDevice(device));
        header.appendChild(avatar);

        const titleWrap = createEl('div', 'network-map__device-titles');
        const displayName = device.custom_name || device.name || device.ip || 'Nieznane urządzenie';
        titleWrap.appendChild(createEl('h3', 'network-map__device-name', displayName));
        const meta = [];
        if (device.category) {
            meta.push(device.category);
        }
        if (device.interface) {
            meta.push(device.interface);
        }
        titleWrap.appendChild(createEl('p', 'network-map__device-meta', meta.join(' · ')));
        header.appendChild(titleWrap);
        card.appendChild(header);

        const details = createEl('dl', 'network-map__details');
        const addRow = (label, value) => {
            if (!value) {
                return;
            }
            const row = createEl('div', 'network-map__detail');
            row.appendChild(createEl('dt', '', label));
            row.appendChild(createEl('dd', '', value));
            details.appendChild(row);
        };
        addRow('Adres IP', device.ip || '—');
        addRow('Adres MAC', device.mac || '—');
        addRow('Źródło', device.source || '—');
        addRow('Zauważono', formatDate(device.last_seen) || '—');
        if (device.note) {
            addRow('Typ wpisu', device.note);
        }
        card.appendChild(details);

        if (canLabel) {
            const form = createEl('form', 'network-map__label-form');
            form.dataset.deviceLabelForm = '1';
            form.innerHTML = '';

            const label = createEl('label', 'network-map__label-field');
            label.appendChild(createEl('span', '', 'Twoja nazwa'));
            const input = createEl('input', '');
            input.type = 'text';
            input.name = 'custom_name';
            input.placeholder = 'np. Router na piętrze';
            input.value = device.custom_name || '';
            label.appendChild(input);
            form.appendChild(label);

            const feedback = createEl('p', 'network-map__label-feedback muted');
            form.appendChild(feedback);

            const actions = createEl('div', 'network-map__label-actions');
            const button = createEl('button', 'btn btn--ghost', 'Zapisz nazwę');
            button.type = 'submit';
            actions.appendChild(button);
            form.appendChild(actions);

            const deviceKeyInput = createEl('input', '');
            deviceKeyInput.type = 'hidden';
            deviceKeyInput.name = 'device_key';
            deviceKeyInput.value = device.device_key;
            form.appendChild(deviceKeyInput);

            const appInput = createEl('input', '');
            appInput.type = 'hidden';
            appInput.name = 'application_id';
            appInput.value = applicationId;
            form.appendChild(appInput);

            const csrfInput = createEl('input', '');
            csrfInput.type = 'hidden';
            csrfInput.name = 'csrf';
            csrfInput.value = csrfToken;
            form.appendChild(csrfInput);

            card.appendChild(form);
        }

        return card;
    };

    const renderMap = (data) => {
        mapBody.innerHTML = '';
        const map = data.map || {};
        const devices = Array.isArray(map.devices) ? map.devices : [];
        const interfaces = Array.isArray(map.interfaces) ? map.interfaces : [];
        const summary = map.summary || {};
        const summaryWrap = createEl('div', 'network-map__summary');
        summaryWrap.appendChild(createSummaryCard('Urządzenia', String(summary.device_count ?? devices.length), 'łącznie w ostatniej mapie'));
        summaryWrap.appendChild(createSummaryCard('Interfejsy', String(summary.interface_count ?? interfaces.length), 'aktywnych przy skanie'));
        summaryWrap.appendChild(createSummaryCard('Bramy', String(summary.gateway_count ?? 0), 'wykryte bramy domyślne'));
        const collected = formatDate(map.collected_at);
        summaryWrap.appendChild(createSummaryCard('Zebrano', collected || '—', 'czas pomiaru'));
        mapBody.appendChild(summaryWrap);

        const interfaceView = renderInterfaces(interfaces);
        if (interfaceView) {
            mapBody.appendChild(interfaceView);
        }

        const grid = createEl('div', 'network-map__grid');
        if (devices.length === 0) {
            grid.appendChild(createEl('p', 'network-map__message muted', 'Brak danych o urządzeniach z ostatniej mapy.'));
        } else {
            devices.forEach((device) => {
                grid.appendChild(renderDeviceCard(device));
            });
        }
        mapBody.appendChild(grid);

        if (updatedLabel) {
            const updated = formatDate(map.collected_at) || 'brak danych';
            setUpdatedText(`Ostatnia aktualizacja: ${updated}`);
        }
    };

    const loadMap = async () => {
        renderMessage('Ładowanie mapy sieci…');
        try {
            const response = await fetch(mapUrl, { credentials: 'same-origin' });
            if (!response.ok) {
                throw new Error(`Błąd ${response.status}`);
            }
            const payload = await response.json();
            if (!payload.success) {
                throw new Error(payload.message || 'Nie udało się pobrać mapy.');
            }
            renderMap(payload);
        } catch (error) {
            setUpdatedText('Nie udało się pobrać mapy.');
            renderMessage(error.message || 'Nie udało się załadować mapy.', 'error');
        }
    };

    const submitLabel = async (form) => {
        const submitButton = form.querySelector('button[type="submit"]');
        const feedback = form.querySelector('.network-map__label-feedback');
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Zapisywanie…';
        }
        if (feedback) {
            feedback.textContent = '';
        }

        const formData = new URLSearchParams(new FormData(form));
        try {
            const response = await fetch(mapUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                },
                body: formData,
            });
            const payload = await response.json();
            if (!response.ok || !payload.success) {
                throw new Error(payload.message || 'Nie udało się zapisać nazwy.');
            }
            renderMap(payload);
            if (feedback) {
                feedback.textContent = 'Zapisano nazwę urządzenia.';
                feedback.classList.remove('muted');
            }
        } catch (error) {
            if (feedback) {
                feedback.textContent = error.message || 'Nie udało się zapisać nazwy.';
                feedback.classList.remove('muted');
            }
        } finally {
            if (submitButton) {
                submitButton.disabled = false;
                submitButton.textContent = 'Zapisz nazwę';
            }
        }
    };

    mapBody.addEventListener('submit', (event) => {
        const form = event.target.closest('[data-device-label-form]');
        if (!form) {
            return;
        }
        event.preventDefault();
        submitLabel(form);
    });

    refreshButtons.forEach((button) => {
        button.addEventListener('click', () => {
            setTimeout(() => loadMap(), 3000);
        });
    });

    loadMap();
})();

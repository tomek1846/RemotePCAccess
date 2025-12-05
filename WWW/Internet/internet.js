(() => {
    const root = document.querySelector('[data-internet-root]');
    if (!root) {
        return;
    }

    const applicationId = root.dataset.applicationId || 'default';
    const mapList = root.querySelector('[data-network-list]');
    const mapStatus = root.querySelector('[data-network-status]');
    const refreshButton = root.querySelector('[data-network-refresh]');
    const refreshLabel = root.querySelector('[data-network-refresh-label]');

    if (!mapList || !mapStatus || !refreshButton || !refreshLabel) {
        return;
    }

    const STORAGE_KEY = `remoteaccesor:network-map:${applicationId}`;

    const escapeHtml = (value) => {
        const div = document.createElement('div');
        div.textContent = value;
        return div.innerHTML;
    };

    const formatDate = (isoString) => {
        const date = new Date(isoString);
        if (Number.isNaN(date.getTime())) {
            return 'brak danych';
        }

        return date.toLocaleString('pl-PL', {
            dateStyle: 'short',
            timeStyle: 'short',
        });
    };

    const baseDevices = () => ([
        {
            id: 'gateway',
            name: 'Domowy router',
            category: 'Router',
            icon: '🌐',
            ip: '192.168.0.1',
            vendor: 'EdgeRouter',
            latency: 2,
        },
        {
            id: 'desktop-1',
            name: 'Stacja robocza',
            category: 'Komputer',
            icon: '🖥️',
            ip: '192.168.0.25',
            vendor: 'Windows 11',
            latency: 8,
        },
        {
            id: 'laptop-1',
            name: 'Laptop służbowy',
            category: 'Komputer',
            icon: '🖥️',
            ip: '192.168.0.37',
            vendor: 'Ubuntu',
            latency: 14,
        },
        {
            id: 'phone-1',
            name: 'Smartfon',
            category: 'Telefon',
            icon: '📱',
            ip: '192.168.0.52',
            vendor: 'Android',
            latency: 23,
        },
        {
            id: 'tablet-1',
            name: 'Tablet domowy',
            category: 'Tablet',
            icon: '📱',
            ip: '192.168.0.61',
            vendor: 'iPadOS',
            latency: 19,
        },
        {
            id: 'printer-1',
            name: 'Drukarka sieciowa',
            category: 'Drukarka',
            icon: '🖨️',
            ip: '192.168.0.90',
            vendor: 'HP LaserJet',
            latency: 12,
        },
    ]);

    const initialMap = () => ({
        generatedAt: new Date().toISOString(),
        source: 'agent-start',
        note: 'Mapa przygotowana automatycznie przez agenta przy uruchomieniu.',
        devices: baseDevices(),
    });

    const loadMap = () => {
        try {
            const cached = localStorage.getItem(STORAGE_KEY);
            if (!cached) {
                return initialMap();
            }

            const parsed = JSON.parse(cached);
            if (!parsed || !Array.isArray(parsed.devices)) {
                return initialMap();
            }

            return parsed;
        } catch (error) {
            console.error('Nie udało się odczytać mapy sieci:', error);
            return initialMap();
        }
    };

    const saveMap = (map) => {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(map));
        } catch (error) {
            console.error('Nie udało się zapisać mapy sieci:', error);
        }
    };

    const renderMap = (map) => {
        const sourceLabel = map.source === 'manual-scan' ? 'ręczny skan' : 'mapa z agenta';
        const devices = Array.isArray(map.devices) ? map.devices : [];
        const generatedAt = map.generatedAt || new Date().toISOString();

        mapStatus.innerHTML = `<strong>Ostatnia mapa:</strong> ${escapeHtml(formatDate(generatedAt))} (${sourceLabel}). ` +
            `${escapeHtml(devices.length.toString())} urządzeń, ostatnie dane zawsze pozostają widoczne.`;

        if (!devices.length) {
            mapList.innerHTML = '<p class="muted">Brak urządzeń w sieci. Uruchom skanowanie, aby odświeżyć mapę.</p>';
            return;
        }

        mapList.innerHTML = '';
        devices.forEach((device) => {
            const card = document.createElement('article');
            card.className = 'network-map__device';
            card.dataset.deviceId = device.id;

            const name = device.customName && device.customName.trim() !== ''
                ? device.customName.trim()
                : device.name;

            const customHint = device.customName ? ' (nazwa własna)' : '';
            const latency = typeof device.latency === 'number' ? `${device.latency} ms` : '—';
            const vendor = device.vendor || 'nieznany producent';
            const category = device.category || 'Urządzenie';

            card.innerHTML = `
                <div class="network-map__device-icon" aria-hidden="true">${escapeHtml(device.icon || '🖥️')}</div>
                <div class="network-map__device-meta">
                    <div class="network-map__row">
                        <h4>${escapeHtml(name)}</h4>
                        <span class="network-map__badge">${escapeHtml(category)}</span>
                    </div>
                    <p class="network-map__line">IP: ${escapeHtml(device.ip || '—')} • ${escapeHtml(vendor)} • Opóźnienie: ${escapeHtml(latency)}</p>
                    <p class="network-map__note">Oryginalna nazwa: ${escapeHtml(device.name)}${escapeHtml(customHint)}</p>
                </div>
                <div class="network-map__device-actions">
                    <label>
                        <span>Nadaj własną nazwę</span>
                        <input type="text" value="${escapeHtml(device.customName || '')}" placeholder="np. Laptop Ani" data-device-name />
                    </label>
                    <button type="button" class="btn btn--ghost" data-save-device>Zapisz</button>
                </div>
            `;

            mapList.appendChild(card);
        });
    };

    const mergeCustomNames = (previousDevices, nextDevices) => {
        const customMap = new Map();
        previousDevices.forEach((device) => {
            if (device.customName) {
                customMap.set(device.id, device.customName);
            }
        });

        return nextDevices.map((device) => ({
            ...device,
            customName: customMap.get(device.id) || device.customName || '',
        }));
    };

    const performScan = () => {
        refreshButton.disabled = true;
        refreshButton.classList.add('is-loading');
        refreshLabel.textContent = 'Tworzenie mapy...';

        window.setTimeout(() => {
            const currentMap = loadMap();
            const updatedMap = {
                generatedAt: new Date().toISOString(),
                source: 'manual-scan',
                note: 'Mapa zbudowana na żądanie użytkownika.',
                devices: mergeCustomNames(currentMap.devices || [], baseDevices()),
            };

            saveMap(updatedMap);
            renderMap(updatedMap);

            refreshButton.disabled = false;
            refreshButton.classList.remove('is-loading');
            refreshLabel.textContent = 'Generuj mapę teraz';
        }, 700);
    };

    mapList.addEventListener('click', (event) => {
        const target = event.target;
        if (!(target instanceof HTMLElement)) {
            return;
        }

        const saveButton = target.closest('[data-save-device]');
        if (!saveButton) {
            return;
        }

        const deviceCard = saveButton.closest('[data-device-id]');
        if (!deviceCard) {
            return;
        }

        const deviceId = deviceCard.dataset.deviceId;
        const input = deviceCard.querySelector('[data-device-name]');
        if (!(input instanceof HTMLInputElement)) {
            return;
        }

        const newName = input.value.trim();
        const map = loadMap();
        map.devices = (map.devices || []).map((device) =>
            device.id === deviceId ? { ...device, customName: newName } : device);

        saveMap(map);
        renderMap(map);
    });

    refreshButton.addEventListener('click', performScan);

    renderMap(loadMap());
})();

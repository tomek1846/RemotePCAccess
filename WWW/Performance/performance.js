(() => {
    const root = document.body;
    const refreshUrl = root?.dataset?.refreshUrl || '';
    const refreshInterval = Number.parseInt(root?.dataset?.refreshInterval || '2000', 10) || 2000;
    const applicationId = root?.dataset?.applicationId || '';
    const baseUrl = root?.dataset?.baseUrl || '';
    const storageKey = applicationId ? `performance-cache:${applicationId}` : null;

    const pad = (value) => value.toString().padStart(2, '0');
    const toNumber = (value) => {
        if (typeof value === 'number') {
            return Number.isFinite(value) ? value : null;
        }
        if (typeof value === 'string') {
            const parsed = Number.parseFloat(value);
            return Number.isFinite(parsed) ? parsed : null;
        }
        return null;
    };
    const formatDateTime = (iso) => {
        const date = iso ? new Date(iso) : null;
        if (!date || Number.isNaN(date.getTime())) {
            return null;
        }
        return `${pad(date.getDate())}.${pad(date.getMonth() + 1)}.${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
    };

    const updateClock = () => {
        const now = new Date();
        const formatted = `${pad(now.getDate())}.${pad(now.getMonth() + 1)}.${now.getFullYear()} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;
        document.querySelectorAll('[data-live-clock]').forEach((node) => {
            node.textContent = formatted;
        });
    };

    const setText = (selector, value) => {
        const node = typeof selector === 'string' ? document.querySelector(selector) : selector;
        if (!node) {
            return;
        }
        node.textContent = value ?? 'Brak danych';
    };

    const formatPercent = (value, suffix = '%') => {
        if (typeof value !== 'number' || Number.isNaN(value)) {
            return 'Brak danych';
        }
        return `${Math.max(0, Math.min(999, value)).toFixed(1)}${suffix}`;
    };

    const formatBoolean = (value, positive = 'Tak', negative = 'Nie') => {
        if (value === true) {
            return positive;
        }
        if (value === false) {
            return negative;
        }
        return 'Brak danych';
    };

    const formatBytesMb = (value) => {
        if (typeof value !== 'number' || Number.isNaN(value)) {
            return null;
        }
        if (value >= 1024) {
            return `${(value / 1024).toFixed(1)} GB`;
        }
        return `${value.toFixed(0)} MB`;
    };

    const toggleEmptyState = (hasData) => {
        const message = document.querySelector('[data-empty-message]');
        const grid = document.querySelector('[data-metrics-grid]');
        if (message) {
            message.hidden = !!hasData;
        }
        if (grid) {
            grid.classList.toggle('metrics-grid--dimmed', !hasData);
        }
    };

    const dialColor = (value) => {
        if (typeof value !== 'number' || Number.isNaN(value)) {
            return 'rgba(148, 163, 184, 0.35)';
        }
        const clamped = Math.max(0, Math.min(100, value));
        const hue = 120 - (clamped * 1.2);
        return `hsl(${hue}, 75%, 55%)`;
    };

    const setDialValue = (name, value, unit = '%', maxValue = 100) => {
        const dial = document.querySelector(`[data-meter="${name}"]`);
        if (!dial) {
            return;
        }
        const display = dial.querySelector('[data-value]');
        if (typeof value !== 'number' || Number.isNaN(value)) {
            dial.style.setProperty('--value', '0%');
            dial.classList.add('dial--empty');
            dial.style.background = '';
            if (display) {
                display.textContent = 'Brak danych';
            }
            return;
        }
        const clamped = Math.max(0, Math.min(maxValue, value));
        const normalized = Math.min(100, (clamped / maxValue) * 100);
        const activeColor = dialColor(normalized);
        dial.classList.remove('dial--empty');
        dial.style.setProperty('--value', `${normalized}%`);
        dial.style.background = `conic-gradient(${activeColor} ${normalized}%, var(--dial-track) 0)`;
        if (display) {
            display.textContent = `${clamped.toFixed(1)}${unit}`;
        }
    };

    const renderDisks = (disks) => {
        const list = document.querySelector('[data-disk-list]');
        if (!list) {
            return;
        }
        list.innerHTML = '';
        if (!Array.isArray(disks) || disks.length === 0) {
            list.innerHTML = '<p class="muted">Brak danych o dyskach.</p>';
            return;
        }

        disks.forEach((disk, index) => {
            const container = document.createElement('div');
            container.className = 'disk-item';
            const name = disk.name || disk.label || `Dysk ${index + 1}`;
            const fileSystem = disk.filesystem || disk.fs || 'Nieznany system plików';
            const typeLabel = disk.is_ssd === true ? 'SSD' : (disk.is_ssd === false ? 'HDD' : 'Dysk');
            const capacity = formatBytesMb(Number(disk.total_mb || disk.capacity_mb || 0));
            const used = formatBytesMb(Number(disk.used_mb || disk.used || 0));
            const usage = typeof disk.usage === 'number' ? `${disk.usage.toFixed(1)}%` : null;
            const mount = disk.mount || disk.path || '';

            container.innerHTML = `
                <h4>${name}</h4>
                <p>${typeLabel} · ${fileSystem}${mount ? ` · ${mount}` : ''}</p>
                <p>${used && capacity ? `${used} / ${capacity}` : (capacity || 'Brak danych')} ${usage ? `(${usage})` : ''}</p>
            `;
            list.appendChild(container);
        });
    };

    const renderDisplays = (displays) => {
        const list = document.querySelector('[data-display-list]');
        if (!list) {
            return;
        }
        list.innerHTML = '';
        if (!Array.isArray(displays) || displays.length === 0) {
            list.innerHTML = '<p class="muted">Brak danych o ekranach.</p>';
            return;
        }

        displays.forEach((display, index) => {
            const container = document.createElement('div');
            container.className = 'display-item';
            const name = display.label || display.name || `Ekran ${index + 1}`;
            const resolution = display.resolution || display.size || 'brak rozdzielczości';
            const hz = display.refresh_hz || display.hz;
            const hdr = display.hdr === true ? 'HDR' : (display.hdr === false ? 'SDR' : '');
            const colors = display.color || display.color_gamut || '';

            container.innerHTML = `
                <h4>${name}</h4>
                <p>${resolution}${hz ? ` · ${hz} Hz` : ''}${hdr ? ` · ${hdr}` : ''}</p>
                ${colors ? `<p>${colors}</p>` : ''}
            `;
            list.appendChild(container);
        });
    };

    const updateOfflineIndicator = (visible, dateText = '') => {
        const indicator = document.querySelector('[data-offline-indicator]');
        const dateLabel = document.querySelector('[data-offline-date]');
        if (!indicator || !dateLabel) {
            return;
        }
        indicator.hidden = !visible;
        dateLabel.textContent = dateText || 'Brak daty';
    };

    const applySnapshot = (payload, options = {}) => {
        const { fromCache = false } = options;
        const snapshot = payload?.snapshot || null;
        const fallback = payload?.fallback || {};
        const hasSnapshotData = snapshot && Object.keys(snapshot).length > 0;
        const hasFallbackData = fallback && Object.keys(fallback).length > 0;
        toggleEmptyState(hasSnapshotData || hasFallbackData);
        const cpuModel = snapshot?.cpu_model || fallback.cpu_model || 'Brak danych';
        const gpuModel = snapshot?.gpu_model || fallback.gpu_model || 'Brak danych';
        const ramTotalMb = snapshot?.ram_total_mb || fallback.ram_total_mb || null;
        const monitorCount = snapshot?.monitor_count ?? fallback.monitor_count ?? 0;
        const disks = snapshot?.disks || [];
        const displays = snapshot?.monitors || fallback.monitors || [];

        const computerInfo = payload?.computer || {};
        const osName = computerInfo.os_name || fallback.os_name || 'Brak danych';
        const osVersion = computerInfo.os_version || fallback.os_version || 'Brak danych';
        const osArch = computerInfo.os_arch || fallback.os_arch || 'Brak danych';
        const osSummary = computerInfo.os || fallback.os || [osName, osVersion].filter(Boolean).join(' ').trim() || 'Brak danych';

        setText('[data-os-summary]', osSummary);
        setText('[data-os-name]', osName);
        setText('[data-os-version]', osVersion);
        setText('[data-os-arch]', osArch);
        setText('[data-os-agent]', computerInfo.agent_version || fallback.agent_version || 'Brak danych');
        setText('[data-os-admin]', formatBoolean(computerInfo.agent_is_admin ?? fallback.agent_is_admin));
        setText('[data-os-autostart]', formatBoolean(computerInfo.agent_autostart_enabled ?? fallback.agent_autostart_enabled, 'Włączony', 'Wyłączony'));
        setText('[data-os-user]', computerInfo.current_user || fallback.current_user || 'Brak danych');
        setText('[data-os-ip-local]', computerInfo.local_ip || fallback.local_ip || 'Brak danych');
        setText('[data-os-ip-public]', computerInfo.public_ip || fallback.public_ip || 'Brak danych');
        const osStatus = computerInfo.status?.label || 'Brak danych';
        const osStatusTarget = document.querySelector('[data-os-status]');
        if (osStatusTarget) {
            osStatusTarget.textContent = osStatus;
        }

        setText('[data-cpu-model]', cpuModel);
        setText('[data-cpu-frequency]', snapshot?.cpu_frequency_mhz ? `${(snapshot.cpu_frequency_mhz / 1000).toFixed(2)} GHz` : 'Brak danych');
        setText('[data-cpu-threads]', snapshot?.cpu_threads ?? 'Brak danych');
        setText('[data-cpu-cores]', snapshot?.cpu_cores ?? 'Brak danych');
        setText('[data-cpu-tdp]', snapshot?.cpu_tdp_w ? `${snapshot.cpu_tdp_w} W` : 'Brak danych');
        const cpuUsage = toNumber(snapshot?.cpu_usage);
        const cpuTemp = toNumber(snapshot?.cpu_temperature);
        setDialValue('cpu-usage', cpuUsage);
        setDialValue('cpu-temperature', cpuTemp, '°C', 100);

        setText('[data-gpu-model]', gpuModel);
        setText('[data-gpu-label]', gpuModel);
        setText('[data-gpu-frequency]', snapshot?.gpu_frequency_mhz ? `${(snapshot.gpu_frequency_mhz / 1000).toFixed(2)} GHz` : 'Brak danych');
        setText('[data-gpu-vram]', snapshot?.gpu_vram_mb ? formatBytesMb(snapshot.gpu_vram_mb) : 'Brak danych');
        const gpuUsage = toNumber(snapshot?.gpu_usage);
        const gpuTemp = toNumber(snapshot?.gpu_temperature);
        setDialValue('gpu-usage', gpuUsage);
        setDialValue('gpu-temperature', gpuTemp, '°C', 100);

        setText('[data-board-model]', snapshot?.motherboard_model || 'Brak danych');
        setText('[data-board-label]', snapshot?.motherboard_model || 'Brak danych');
        setText('[data-board-bios]', snapshot?.motherboard_bios || 'Brak danych');
        setText('[data-board-vendor]', snapshot?.motherboard_manufacturer || 'Brak danych');
        setText('[data-board-version]', snapshot?.motherboard_version || 'Brak danych');
        setText('[data-board-serial]', snapshot?.motherboard_serial || 'Brak danych');
        const boardTemp = toNumber(snapshot?.motherboard_temperature);
        setDialValue('board-temperature', boardTemp, '°C', 100);

        setText('[data-ram-model]', snapshot?.ram_model || 'Brak danych');
        setText('[data-ram-type]', snapshot?.ram_type || 'Brak danych');
        setText('[data-ram-modules]', snapshot?.ram_modules ?? 'Brak danych');
        setText('[data-ram-stick]', snapshot?.ram_module_capacity_mb ? formatBytesMb(snapshot.ram_module_capacity_mb) : 'Brak danych');
        setText('[data-ram-total]', ramTotalMb ? formatBytesMb(ramTotalMb) : 'Brak danych');
        setText('[data-ram-clock]', snapshot?.ram_clock_mhz ? `${snapshot.ram_clock_mhz} MHz` : 'Brak danych');
        setText('[data-ram-ecc]', snapshot?.ram_is_ecc === null || typeof snapshot?.ram_is_ecc === 'undefined' ? 'Brak danych' : (snapshot.ram_is_ecc ? 'Tak' : 'Nie'));
        setText('[data-ram-cl]', snapshot?.ram_cl || 'Brak danych');
        const ramUsage = toNumber(snapshot?.ram_usage);
        setDialValue('ram-usage', ramUsage);

        const diskUsage = toNumber(snapshot?.disk_usage)
            ?? (Array.isArray(disks) && disks.length
                ? disks.reduce((acc, disk) => {
                    const val = toNumber(disk.usage);
                    return val !== null ? acc + val : acc;
                }, 0) / Math.max(1, disks.filter((d) => toNumber(d.usage) !== null).length)
                : null);

        const diskLoad = typeof diskUsage === 'number' ? diskUsage : null;
        setDialValue('disk-usage', diskLoad);
        setText('[data-disk-count]', (snapshot?.disk_count ?? disks.length ?? 0).toString());
        renderDisks(disks);

        setText('[data-display-count]', monitorCount.toString());
        renderDisplays(displays);

        const updatedAt = snapshot?.collected_at || payload?.refreshed_at || null;
        const formattedUpdatedAt = formatDateTime(updatedAt) || 'Brak danych';
        setText('[data-last-updated]', formattedUpdatedAt);
        updateOfflineIndicator(fromCache, formattedUpdatedAt);

        if (payload?.computer?.status) {
            const label = payload.computer.status.label || 'Brak danych';
            const state = payload.computer.status.state || 'unknown';
            const chip = document.querySelector('[data-status-chip]');
            if (chip) {
                chip.textContent = label;
                chip.className = `status-chip status-chip--${state}`;
            }
        }

        if (payload?.computer) {
            const displayName = payload.computer.display_name || payload.computer.custom_display_name || payload.computer.computer_name;
            const baseName = payload.computer.base_name || payload.computer.computer_name || payload.computer.hostname;

            const heading = document.querySelector('[data-display-name]');
            if (heading && displayName) {
                heading.textContent = displayName;
            }

            const systemName = document.querySelector('[data-system-name]');
            if (systemName) {
                if (baseName && displayName && displayName !== baseName) {
                    systemName.textContent = `Nazwa systemowa: ${baseName}`;
                    systemName.hidden = false;
                } else {
                    systemName.textContent = '';
                    systemName.hidden = true;
                }
            }
        }
    };

    const persistSnapshot = (data) => {
        if (!storageKey) {
            return;
        }
        try {
            localStorage.setItem(storageKey, JSON.stringify({ payload: data, storedAt: Date.now() }));
        } catch (error) {
            console.warn('Nie udało się zapisać kopii danych:', error);
        }
    };

    const loadCachedSnapshot = () => {
        if (!storageKey) {
            return null;
        }
        try {
            const raw = localStorage.getItem(storageKey);
            if (!raw) {
                return null;
            }
            const parsed = JSON.parse(raw);
            if (parsed?.payload) {
                return parsed.payload;
            }
        } catch (error) {
            console.warn('Nie udało się odczytać kopii danych:', error);
        }
        return null;
    };

    const fetchWithTimeout = async (url, options = {}, timeoutMs = 6000) => {
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), timeoutMs);
        try {
            return await fetch(url, { ...options, signal: controller.signal });
        } finally {
            window.clearTimeout(timer);
        }
    };

    const requestAgentRefresh = async () => {
        if (!applicationId || !baseUrl) {
            return;
        }
        try {
            await fetch(`${baseUrl}/API/agent_refresh.php`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    application_id: applicationId,
                    kind: 'performance',
                    persist: true,
                }),
            });
        } catch (error) {
            console.warn('Nie udało się poprosić agenta o nowy pomiar:', error);
        }
    };

    const loadData = async (manual = false) => {
        if (!refreshUrl) {
            return;
        }
        if (manual) {
            requestAgentRefresh();
        }

        try {
            const response = await fetchWithTimeout(refreshUrl, { credentials: 'same-origin' }, 6500);
            if (!response.ok) {
                throw new Error(`Żądanie nie powiodło się (${response.status})`);
            }
            const data = await response.json();
            if (data?.success) {
                applySnapshot(data, { fromCache: false });
                persistSnapshot(data);
                return;
            }
            throw new Error('Niepoprawna odpowiedź serwera.');
        } catch (error) {
            console.error('Nie udało się odświeżyć danych o obciążeniu:', error);
            const cached = loadCachedSnapshot();
            if (cached?.success) {
                applySnapshot(cached, { fromCache: true });
            }
        }
    };

    document.addEventListener('DOMContentLoaded', () => {
        updateClock();
        window.setInterval(updateClock, 1000);
        loadData();
        const button = document.querySelector('[data-refresh-button]');
        if (button) {
            button.addEventListener('click', () => loadData(true));
        }
        if (refreshInterval > 500) {
            window.setInterval(loadData, refreshInterval);
        }
    });
})();

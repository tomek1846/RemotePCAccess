(() => {
    const root = document.body;
    const refreshUrl = root?.dataset?.refreshUrl || '';
    const refreshInterval = Number.parseInt(root?.dataset?.refreshInterval || '2000', 10) || 2000;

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

    const history = new Map();
    const maxHistory = 180;

    const chartMeta = {
        'cpu-temperature': { label: 'Temperatura CPU', unit: '°C', color: '#f59e0b' },
        'gpu-temperature': { label: 'Temperatura GPU', unit: '°C', color: '#a855f7' },
        'board-temperature': { label: 'Temperatura płyty', unit: '°C', color: '#06b6d4' },
        'cpu-usage': { label: 'Obciążenie CPU', unit: '%', color: '#22c55e' },
        'gpu-usage': { label: 'Obciążenie GPU', unit: '%', color: '#6366f1' },
        'ram-usage': { label: 'Wykorzystanie RAM', unit: '%', color: '#f97316' },
        'disk-usage': { label: 'Obciążenie dysku', unit: '%', color: '#0ea5e9' },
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

    const pushHistory = (metric, value, timestamp) => {
        if (typeof value !== 'number' || Number.isNaN(value)) {
            return;
        }
        if (!history.has(metric)) {
            history.set(metric, []);
        }
        const series = history.get(metric);
        series.push({ ts: timestamp || Date.now(), value });
        while (series.length > maxHistory) {
            series.shift();
        }
    };

    const formatValue = (value, unit) => {
        if (typeof value !== 'number' || Number.isNaN(value)) {
            return 'Brak danych';
        }
        const clamped = unit === '%' ? Math.max(0, Math.min(999, value)) : value;
        return `${clamped.toFixed(1)}${unit}`;
    };

    const renderChart = (metric) => {
        const meta = chartMeta[metric];
        const modal = document.querySelector('[data-chart-modal]');
        const canvas = modal?.querySelector('[data-chart-canvas]');
        const title = modal?.querySelector('[data-chart-title]');
        const empty = modal?.querySelector('[data-chart-empty]');
        const current = modal?.querySelector('[data-chart-current]');
        const series = history.get(metric) || [];

        if (!modal || !canvas || !title || !current || !empty || !meta) {
            return;
        }

        title.textContent = meta.label;
        modal.hidden = false;

        const ctx = canvas.getContext('2d');
        ctx.clearRect(0, 0, canvas.width, canvas.height);

        if (!series.length) {
            empty.hidden = false;
            current.textContent = 'Aktualna wartość: Brak danych';
            return;
        }

        empty.hidden = true;
        const padding = 32;
        const width = canvas.width - padding * 2;
        const height = canvas.height - padding * 2;
        const values = series.map((p) => p.value);
        const min = Math.min(...values);
        const max = Math.max(...values);
        const unit = meta.unit;
        const yMin = Math.min(min, unit === '%' ? 0 : min - 5);
        const yMax = unit === '%' ? Math.min(100, Math.max(max, 100)) : Math.max(max, min + 1);
        const firstTs = series[0].ts;
        const lastTs = series[series.length - 1].ts || firstTs + 1;

        ctx.strokeStyle = 'rgba(148, 163, 184, 0.35)';
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(padding, padding);
        ctx.lineTo(padding, padding + height);
        ctx.lineTo(padding + width, padding + height);
        ctx.stroke();

        ctx.strokeStyle = meta.color;
        ctx.lineWidth = 2;
        ctx.beginPath();
        series.forEach((point, index) => {
            const xRatio = lastTs === firstTs ? 1 : (point.ts - firstTs) / (lastTs - firstTs);
            const yRatio = (point.value - yMin) / (yMax - yMin);
            const x = padding + xRatio * width;
            const y = padding + height - yRatio * height;
            if (index === 0) {
                ctx.moveTo(x, y);
            } else {
                ctx.lineTo(x, y);
            }
        });
        ctx.stroke();

        const latest = series[series.length - 1];
        current.textContent = `Aktualna wartość: ${formatValue(latest.value, meta.unit)}`;
    };

    const setDialValue = (name, value, unit = '%') => {
        const dial = document.querySelector(`[data-meter="${name}"]`);
        if (!dial) {
            return;
        }
        const display = dial.querySelector('[data-value]');
        if (typeof value !== 'number' || Number.isNaN(value)) {
            dial.style.setProperty('--value', '0%');
            if (display) {
                display.textContent = 'Brak danych';
            }
            return;
        }
        const clamped = Math.max(0, Math.min(100, value));
        dial.style.setProperty('--value', `${clamped}%`);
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

    const applySnapshot = (payload) => {
        const snapshot = payload?.snapshot || null;
        const fallback = payload?.fallback || {};
        const hasSnapshotData = snapshot && Object.keys(snapshot).length > 0;
        const timestamp = snapshot?.collected_at ? Date.parse(snapshot.collected_at) : Date.now();
        const hasFallbackData = fallback && Object.keys(fallback).length > 0;
        toggleEmptyState(hasSnapshotData || hasFallbackData);
        const cpuModel = snapshot?.cpu_model || fallback.cpu_model || 'Brak danych';
        const gpuModel = snapshot?.gpu_model || fallback.gpu_model || 'Brak danych';
        const ramTotalMb = snapshot?.ram_total_mb || fallback.ram_total_mb || null;
        const monitorCount = snapshot?.monitor_count ?? fallback.monitor_count ?? 0;
        const disks = snapshot?.disks || [];
        const displays = snapshot?.monitors || fallback.monitors || [];

        setText('[data-cpu-model]', cpuModel);
        setText('[data-cpu-frequency]', snapshot?.cpu_frequency_mhz ? `${(snapshot.cpu_frequency_mhz / 1000).toFixed(2)} GHz` : 'Brak danych');
        setText('[data-cpu-threads]', snapshot?.cpu_threads ?? 'Brak danych');
        setText('[data-cpu-cores]', snapshot?.cpu_cores ?? 'Brak danych');
        setText('[data-cpu-tdp]', snapshot?.cpu_tdp_w ? `${snapshot.cpu_tdp_w} W` : 'Brak danych');
        const cpuUsage = toNumber(snapshot?.cpu_usage);
        const cpuTemp = toNumber(snapshot?.cpu_temperature);
        setDialValue('cpu-usage', cpuUsage);
        setDialValue('cpu-temperature', cpuTemp, '°C');
        pushHistory('cpu-usage', cpuUsage, timestamp);
        pushHistory('cpu-temperature', cpuTemp, timestamp);

        setText('[data-gpu-model]', gpuModel);
        setText('[data-gpu-label]', gpuModel);
        setText('[data-gpu-frequency]', snapshot?.gpu_frequency_mhz ? `${(snapshot.gpu_frequency_mhz / 1000).toFixed(2)} GHz` : 'Brak danych');
        setText('[data-gpu-vram]', snapshot?.gpu_vram_mb ? formatBytesMb(snapshot.gpu_vram_mb) : 'Brak danych');
        const gpuUsage = toNumber(snapshot?.gpu_usage);
        const gpuTemp = toNumber(snapshot?.gpu_temperature);
        setDialValue('gpu-usage', gpuUsage);
        setDialValue('gpu-temperature', gpuTemp, '°C');
        pushHistory('gpu-usage', gpuUsage, timestamp);
        pushHistory('gpu-temperature', gpuTemp, timestamp);

        setText('[data-board-model]', snapshot?.motherboard_model || 'Brak danych');
        setText('[data-board-label]', snapshot?.motherboard_model || 'Brak danych');
        setText('[data-board-bios]', snapshot?.motherboard_bios || 'Brak danych');
        setText('[data-board-vendor]', snapshot?.motherboard_manufacturer || 'Brak danych');
        setText('[data-board-version]', snapshot?.motherboard_version || 'Brak danych');
        setText('[data-board-serial]', snapshot?.motherboard_serial || 'Brak danych');
        const boardTemp = toNumber(snapshot?.motherboard_temperature);
        setDialValue('board-temperature', boardTemp, '°C');
        pushHistory('board-temperature', boardTemp, timestamp);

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
        pushHistory('ram-usage', ramUsage, timestamp);

        const diskUsage = toNumber(snapshot?.disk_usage)
            ?? (Array.isArray(disks) && disks.length
                ? disks.reduce((acc, disk) => {
                    const val = toNumber(disk.usage);
                    return val !== null ? acc + val : acc;
                }, 0) / Math.max(1, disks.filter((d) => toNumber(d.usage) !== null).length)
                : null);

        const diskLoad = typeof diskUsage === 'number' ? diskUsage : null;
        setDialValue('disk-usage', diskLoad);
        pushHistory('disk-usage', diskLoad, timestamp);
        setText('[data-disk-count]', (snapshot?.disk_count ?? disks.length ?? 0).toString());
        renderDisks(disks);

        setText('[data-display-count]', monitorCount.toString());
        renderDisplays(displays);

        const updatedAt = snapshot?.collected_at || payload?.refreshed_at || null;
        const formattedUpdatedAt = formatDateTime(updatedAt) || 'Brak danych';
        setText('[data-last-updated]', formattedUpdatedAt);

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

    const loadData = async () => {
        if (!refreshUrl) {
            return;
        }
        try {
            const response = await fetch(refreshUrl, { credentials: 'same-origin' });
            if (!response.ok) {
                throw new Error(`Żądanie nie powiodło się (${response.status})`);
            }
            const data = await response.json();
            if (data?.success) {
                applySnapshot(data);
            }
        } catch (error) {
            console.error('Nie udało się odświeżyć danych o obciążeniu:', error);
        }
    };

    const attachChartHandlers = () => {
        document.querySelectorAll('.dial').forEach((dial) => {
            const metric = dial.dataset?.meter;
            if (!chartMeta[metric]) {
                return;
            }
            dial.style.cursor = 'pointer';
            dial.addEventListener('click', () => renderChart(metric));
        });

        const modal = document.querySelector('[data-chart-modal]');
        const close = modal?.querySelector('[data-chart-close]');
        const closeModal = () => {
            if (modal) {
                modal.hidden = true;
            }
        };
        if (close) {
            close.addEventListener('click', closeModal);
        }
        if (modal) {
            modal.addEventListener('click', (event) => {
                if (event.target === modal) {
                    closeModal();
                }
            });
        }
    };

    document.addEventListener('DOMContentLoaded', () => {
        updateClock();
        window.setInterval(updateClock, 1000);
        loadData();
        const button = document.querySelector('[data-refresh-button]');
        if (button) {
            button.addEventListener('click', () => loadData());
        }
        attachChartHandlers();
        if (refreshInterval > 500) {
            window.setInterval(loadData, refreshInterval);
        }
    });
})();

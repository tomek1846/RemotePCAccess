(() => {
    const root = document.body;
    const refreshUrl = root?.dataset?.refreshUrl || '';
    const refreshInterval = Number.parseInt(root?.dataset?.refreshInterval || '2000', 10) || 2000;
    const historySeries = [];

    const pad = (value) => value.toString().padStart(2, '0');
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

    const chartUi = (() => {
        const overlay = document.createElement('div');
        overlay.className = 'chart-overlay';
        overlay.hidden = true;

        const modal = document.createElement('div');
        modal.className = 'chart-modal';
        const header = document.createElement('header');

        const heading = document.createElement('div');
        const title = document.createElement('h3');
        const subtitle = document.createElement('p');
        subtitle.className = 'chart-modal__meta';
        heading.append(title, subtitle);

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn btn--ghost';
        close.textContent = 'Zamknij';
        close.addEventListener('click', () => {
            overlay.hidden = true;
        });

        header.append(heading, close);

        const body = document.createElement('div');
        body.className = 'chart-modal__body';
        const canvas = document.createElement('canvas');
        const emptyMessage = document.createElement('p');
        emptyMessage.className = 'chart-modal__empty';
        emptyMessage.textContent = 'Brak danych historycznych.';
        body.append(canvas, emptyMessage);

        const summary = document.createElement('div');
        summary.className = 'chart-modal__summary';

        modal.append(header, body, summary);
        overlay.append(modal);
        document.body.appendChild(overlay);

        overlay.addEventListener('click', (event) => {
            if (event.target === overlay) {
                overlay.hidden = true;
            }
        });

        return { overlay, canvas, title, subtitle, summary, emptyMessage };
    })();

    const describeSeries = (points) => {
        if (!points.length) {
            return null;
        }
        const values = points.map((point) => point.value);
        const min = Math.min(...values);
        const max = Math.max(...values);
        const avg = values.reduce((acc, val) => acc + val, 0) / points.length;
        return { min, max, avg };
    };

    const drawLineChart = (canvas, points, color, unit) => {
        const ctx = canvas.getContext('2d');
        const rect = canvas.getBoundingClientRect();
        const ratio = window.devicePixelRatio || 1;
        const width = rect.width * ratio;
        const height = rect.height * ratio;
        canvas.width = width;
        canvas.height = height;
        ctx.clearRect(0, 0, width, height);

        if (!points.length) {
            return;
        }

        const padding = 32 * ratio;
        const availableWidth = width - padding * 2;
        const availableHeight = height - padding * 2;
        const minValue = Math.min(...points.map((p) => p.value));
        const maxValue = Math.max(...points.map((p) => p.value));
        const valueRange = Math.max(1, maxValue - minValue || 1);

        ctx.lineWidth = 2 * ratio;
        ctx.strokeStyle = color;
        ctx.beginPath();

        points.forEach((point, index) => {
            const progress = points.length > 1 ? index / (points.length - 1) : 0.5;
            const x = padding + progress * availableWidth;
            const valueDelta = point.value - minValue;
            const y = height - padding - (valueDelta / valueRange) * availableHeight;
            if (index === 0) {
                ctx.moveTo(x, y);
            } else {
                ctx.lineTo(x, y);
            }
        });
        ctx.stroke();

        ctx.fillStyle = color;
        points.forEach((point, index) => {
            const progress = points.length > 1 ? index / (points.length - 1) : 0.5;
            const x = padding + progress * availableWidth;
            const valueDelta = point.value - minValue;
            const y = height - padding - (valueDelta / valueRange) * availableHeight;
            ctx.beginPath();
            ctx.arc(x, y, 3 * ratio, 0, Math.PI * 2);
            ctx.fill();
        });

        ctx.fillStyle = 'rgba(255, 255, 255, 0.65)';
        ctx.font = `${12 * ratio}px 'Inter', system-ui, sans-serif`;
        ctx.textBaseline = 'middle';
        const minLabel = `${minValue.toFixed(1)}${unit}`;
        const maxLabel = `${maxValue.toFixed(1)}${unit}`;
        ctx.fillText(minLabel, padding, height - padding + 14 * ratio);
        ctx.textAlign = 'right';
        ctx.fillText(maxLabel, width - padding, padding - 12 * ratio);
    };

    const showChart = (type) => {
        const key = type === 'temperature' ? 'cpu_temperature' : 'cpu_usage';
        const unit = type === 'temperature' ? '°C' : '%';
        const label = type === 'temperature' ? 'temperatury CPU' : 'obciążenia CPU';

        const points = historySeries
            .map((item) => {
                const time = item.collected_at ? new Date(item.collected_at) : null;
                const value = typeof item[key] === 'number' ? Number(item[key]) : null;
                if (!time || Number.isNaN(time.getTime()) || value === null || Number.isNaN(value)) {
                    return null;
                }
                return { time, value };
            })
            .filter(Boolean)
            .sort((a, b) => a.time.getTime() - b.time.getTime());

        chartUi.title.textContent = `Historia ${label}`;
        chartUi.subtitle.textContent = points.length
            ? `Ostatnie ${points.length} pomiarów`
            : 'Brak dostępnych pomiarów';

        const stats = describeSeries(points);
        chartUi.summary.innerHTML = '';
        if (stats) {
            const createStat = (title, value) => {
                const item = document.createElement('div');
                item.innerHTML = `${title}: <strong>${value.toFixed(1)}${unit}</strong>`;
                return item;
            };
            chartUi.summary.append(
                createStat('Min', stats.min),
                createStat('Średnio', stats.avg),
                createStat('Max', stats.max),
            );
        }

        chartUi.emptyMessage.hidden = points.length > 0;
        chartUi.canvas.hidden = !points.length;
        if (points.length) {
            requestAnimationFrame(() => drawLineChart(chartUi.canvas, points, '#60a5fa', unit));
        }

        chartUi.overlay.hidden = false;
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
        const hasFallbackData = fallback && Object.keys(fallback).length > 0;
        historySeries.length = 0;
        if (Array.isArray(payload?.history)) {
            payload.history.forEach((item) => historySeries.push(item));
        }
        toggleEmptyState(hasSnapshotData || hasFallbackData);
        const cpuModel = snapshot?.cpu_model || fallback.cpu_model || 'Brak danych';
        const gpuModel = snapshot?.gpu_model || fallback.gpu_model || 'Brak danych';
        const ramTotalMb = snapshot?.ram_total_mb || fallback.ram_total_mb || null;
        const monitorCount = snapshot?.monitor_count || fallback.monitor_count || 0;
        const disks = snapshot?.disks || [];
        const displays = snapshot?.monitors || fallback.monitors || [];

        setText('[data-cpu-model]', cpuModel);
        setText('[data-cpu-frequency]', snapshot?.cpu_frequency_mhz ? `${(snapshot.cpu_frequency_mhz / 1000).toFixed(2)} GHz` : 'Brak danych');
        setText('[data-cpu-threads]', snapshot?.cpu_threads ?? 'Brak danych');
        setText('[data-cpu-cores]', snapshot?.cpu_cores ?? 'Brak danych');
        setText('[data-cpu-tdp]', snapshot?.cpu_tdp_w ? `${snapshot.cpu_tdp_w} W` : 'Brak danych');
        setDialValue('cpu-usage', typeof snapshot?.cpu_usage === 'number' ? snapshot.cpu_usage : null);
        setDialValue('cpu-temperature', typeof snapshot?.cpu_temperature === 'number' ? snapshot.cpu_temperature : null, '°C');

        setText('[data-gpu-model]', gpuModel);
        setText('[data-gpu-label]', gpuModel);
        setText('[data-gpu-frequency]', snapshot?.gpu_frequency_mhz ? `${(snapshot.gpu_frequency_mhz / 1000).toFixed(2)} GHz` : 'Brak danych');
        setText('[data-gpu-vram]', snapshot?.gpu_vram_mb ? formatBytesMb(snapshot.gpu_vram_mb) : 'Brak danych');
        setDialValue('gpu-usage', typeof snapshot?.gpu_usage === 'number' ? snapshot.gpu_usage : null);
        setDialValue('gpu-temperature', typeof snapshot?.gpu_temperature === 'number' ? snapshot.gpu_temperature : null, '°C');

        setText('[data-board-model]', snapshot?.motherboard_model || 'Brak danych');
        setText('[data-board-label]', snapshot?.motherboard_model || 'Brak danych');
        setText('[data-board-bios]', snapshot?.motherboard_bios || 'Brak danych');
        setDialValue('board-temperature', typeof snapshot?.motherboard_temperature === 'number' ? snapshot.motherboard_temperature : null, '°C');

        setText('[data-ram-model]', snapshot?.ram_model || 'Brak danych');
        setText('[data-ram-type]', snapshot?.ram_type || 'Brak danych');
        setText('[data-ram-modules]', snapshot?.ram_modules ?? 'Brak danych');
        setText('[data-ram-stick]', snapshot?.ram_module_capacity_mb ? formatBytesMb(snapshot.ram_module_capacity_mb) : 'Brak danych');
        setText('[data-ram-total]', ramTotalMb ? formatBytesMb(ramTotalMb) : 'Brak danych');
        setText('[data-ram-clock]', snapshot?.ram_clock_mhz ? `${snapshot.ram_clock_mhz} MHz` : 'Brak danych');
        setText('[data-ram-ecc]', snapshot?.ram_is_ecc === null || typeof snapshot?.ram_is_ecc === 'undefined' ? 'Brak danych' : (snapshot.ram_is_ecc ? 'Tak' : 'Nie'));
        setText('[data-ram-cl]', snapshot?.ram_cl || 'Brak danych');
        setDialValue('ram-usage', typeof snapshot?.ram_usage === 'number' ? snapshot.ram_usage : null);

        const diskUsage = typeof snapshot?.disk_usage === 'number'
            ? snapshot.disk_usage
            : (Array.isArray(disks) && disks.length
                ? disks.reduce((acc, disk) => {
                    const val = typeof disk.usage === 'number' ? disk.usage : null;
                    return val !== null ? acc + val : acc;
                }, 0) / Math.max(1, disks.filter((d) => typeof d.usage === 'number').length)
                : null);

        setDialValue('disk-usage', typeof diskUsage === 'number' ? diskUsage : null);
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
            const displayName = payload.computer.display_name || payload.computer.name || payload.computer.custom_display_name || payload.computer.computer_name;
            const baseName = payload.computer.base_name || payload.computer.computer_name || payload.computer.hostname;

            const heading = document.querySelector('[data-display-name]');
            if (heading && displayName) {
                heading.textContent = displayName;
            }

            const systemName = document.querySelector('[data-system-name]');
            if (systemName) {
                if (baseName) {
                    systemName.textContent = `Nazwa systemowa: ${baseName}`;
                    systemName.classList.remove('is-hidden');
                } else {
                    systemName.textContent = '';
                    systemName.classList.add('is-hidden');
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

    document.addEventListener('DOMContentLoaded', () => {
        updateClock();
        window.setInterval(updateClock, 1000);
        loadData();
        const button = document.querySelector('[data-refresh-button]');
        if (button) {
            button.addEventListener('click', () => loadData());
        }
        const temperatureDial = document.querySelector('[data-meter="cpu-temperature"]');
        if (temperatureDial) {
            temperatureDial.classList.add('dial--interactive');
            temperatureDial.addEventListener('click', () => showChart('temperature'));
        }
        const usageDial = document.querySelector('[data-meter="cpu-usage"]');
        if (usageDial) {
            usageDial.classList.add('dial--interactive');
            usageDial.addEventListener('click', () => showChart('usage'));
        }
        if (refreshInterval > 500) {
            window.setInterval(loadData, refreshInterval);
        }
    });
})();

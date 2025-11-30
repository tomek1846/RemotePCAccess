package pl.tomekf1846.Agent.Agent.System;

import com.fasterxml.jackson.databind.ObjectMapper;
import oshi.SystemInfo;
import oshi.hardware.CentralProcessor;
import oshi.hardware.ComputerSystem;
import oshi.hardware.Firmware;
import oshi.hardware.GlobalMemory;
import oshi.hardware.GraphicsCard;
import oshi.hardware.HWDiskStore;
import oshi.hardware.HardwareAbstractionLayer;
import oshi.hardware.PhysicalMemory;
import oshi.hardware.Sensors;
import oshi.software.os.FileSystem;
import oshi.software.os.OSFileStore;
import oshi.software.os.OperatingSystem;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Runtime.AgentTimestamps;

import java.awt.DisplayMode;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
import java.io.IOException;
import java.lang.reflect.Method;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.Paths;
import java.util.Comparator;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;

public final class PerformanceReporter {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final SystemInfo SYSTEM_INFO = new SystemInfo();
    private static long[] previousCpuTicks;

    private PerformanceReporter() {
    }

    public static boolean sendSnapshot(String baseUrl, String applicationId, String token) {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            AgentLogger.log(LogCategory.WARNING, "Skipping performance snapshot – missing application id or token");
            return false;
        }

        Map<String, Object> metrics = collectSnapshot();
        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", applicationId);
        payload.put("token", token);
        payload.put("timestamp", AgentTimestamps.now());
        payload.put("metrics", metrics);

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/performance_metrics.php", json);
            AgentLogger.log(LogCategory.INFO, "Performance snapshot sent");
            return true;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            AgentLogger.log(LogCategory.WARNING, "Performance snapshot interrupted: " + e.getMessage());
            return false;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to send performance snapshot: " + e.getMessage(), e);
            return false;
        }
    }

    private static Map<String, Object> collectSnapshot() {
        HardwareAbstractionLayer hardware = SYSTEM_INFO.getHardware();
        OperatingSystem os = SYSTEM_INFO.getOperatingSystem();
        Map<String, Object> metrics = new HashMap<>();

        collectCpu(metrics, hardware.getProcessor(), hardware.getSensors());
        collectGpu(metrics, hardware.getGraphicsCards());
        collectMotherboard(metrics, hardware.getComputerSystem());
        collectMemory(metrics, hardware.getMemory());
        collectDisks(metrics, os.getFileSystem(), hardware.getDiskStores());
        collectDisplays(metrics);

        metrics.put("collected_at", AgentTimestamps.now());
        return metrics;
    }

    private static void collectCpu(Map<String, Object> metrics, CentralProcessor cpu, Sensors sensors) {
        CentralProcessor.ProcessorIdentifier id = cpu.getProcessorIdentifier();
        metrics.put("cpu_model", id.getName());
        metrics.put("cpu_cores", cpu.getPhysicalProcessorCount());
        metrics.put("cpu_threads", cpu.getLogicalProcessorCount());
        metrics.put("cpu_frequency_mhz", cpu.getMaxFreq() > 0 ? (int) (cpu.getMaxFreq() / 1_000_000L) : null);
        Long tdp = readCpuTdp(id);
        if (tdp != null) {
            metrics.put("cpu_tdp_w", tdp);
        }
        metrics.put("cpu_usage", measureCpuUsage(cpu));

        Double cpuTemp = readCpuTemperature(sensors);
        if (cpuTemp != null) {
            metrics.put("cpu_temperature", cpuTemp);
        }
    }

    private static double measureCpuUsage(CentralProcessor cpu) {
        long[] ticksBefore = previousCpuTicks;
        if (ticksBefore == null) {
            ticksBefore = cpu.getSystemCpuLoadTicks();
            try {
                Thread.sleep(200);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                return 0.0;
            }
        }
        long[] ticksAfter = cpu.getSystemCpuLoadTicks();
        previousCpuTicks = ticksAfter;
        double load = cpu.getSystemCpuLoadBetweenTicks(ticksBefore);
        if (Double.isNaN(load)) {
            return 0.0;
        }
        return Math.max(0.0, Math.min(100.0, load * 100.0));
    }

    private static Double readCpuTemperature(Sensors sensors) {
        try {
            double value = sensors.getCpuTemperature();
            if (!Double.isNaN(value) && value > 0.0) {
                return value;
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się odczytać temperatury CPU przez OSHI: " + e.getMessage());
        }

        Double fallback = readLinuxThermal();
        if (fallback != null) {
            return fallback;
        }

        return null;
    }

    private static Double readLinuxThermal() {
        try {
            return Files.list(Paths.get("/sys/class/thermal"))
                .filter(path -> path.getFileName().toString().startsWith("thermal_zone"))
                .sorted(Comparator.naturalOrder())
                .map(PerformanceReporter::readThermalValue)
                .filter(val -> val != null && val > 0.0)
                .findFirst()
                .orElse(null);
        } catch (IOException ignored) {
            return null;
        }
    }

    private static Double readThermalValue(Path zonePath) {
        Path tempPath = zonePath.resolve("temp");
        try {
            if (!Files.exists(tempPath)) {
                return null;
            }
            String raw = Files.readString(tempPath).trim();
            if (raw.isEmpty()) {
                return null;
            }
            double value = Double.parseDouble(raw);
            if (value > 1000) {
                return value / 1000.0;
            }
            return value;
        } catch (IOException | NumberFormatException ignored) {
            return null;
        }
    }

    private static void collectGpu(Map<String, Object> metrics, List<GraphicsCard> gpus) {
        if (gpus == null || gpus.isEmpty()) {
            return;
        }
        GraphicsCard primary = gpus.get(0);
        metrics.put("gpu_model", primary.getName());
        long vramMb = primary.getVRam() > 0 ? primary.getVRam() / (1024 * 1024) : 0;
        if (vramMb > 0) {
            metrics.put("gpu_vram_mb", vramMb);
        }
    }

    private static void collectMotherboard(Map<String, Object> metrics, ComputerSystem system) {
        if (system == null) {
            return;
        }
        if (system.getBaseboard() != null) {
            metrics.put("motherboard_model", system.getBaseboard().getModel());
            metrics.put("motherboard_manufacturer", system.getBaseboard().getManufacturer());
            metrics.put("motherboard_version", system.getBaseboard().getVersion());
            metrics.put("motherboard_serial", system.getBaseboard().getSerialNumber());
        }
        Firmware firmware = system.getFirmware();
        if (firmware != null) {
            metrics.put("motherboard_bios", firmware.getVersion());
        }
    }

    private static void collectMemory(Map<String, Object> metrics, GlobalMemory memory) {
        long totalMb = memory.getTotal() / (1024 * 1024);
        long availableMb = memory.getAvailable() / (1024 * 1024);
        long usedMb = Math.max(0, totalMb - availableMb);
        metrics.put("ram_total_mb", totalMb);
        if (totalMb > 0) {
            metrics.put("ram_usage", (usedMb * 100.0) / totalMb);
        }

        List<PhysicalMemory> modules = memory.getPhysicalMemory();
        if (modules != null && !modules.isEmpty()) {
            PhysicalMemory first = modules.get(0);
            metrics.put("ram_type", first.getMemoryType());
            metrics.put("ram_module_capacity_mb", first.getCapacity() / (1024 * 1024));
            if (first.getClockSpeed() > 0) {
                metrics.put("ram_clock_mhz", first.getClockSpeed() / 1_000_000);
            }
            metrics.put("ram_modules", modules.size());
            metrics.put("ram_model", buildRamLabel(first));
        }
    }

    private static String buildRamLabel(PhysicalMemory memory) {
        List<String> parts = new ArrayList<>();
        if (memory.getManufacturer() != null && !memory.getManufacturer().isBlank()) {
            parts.add(memory.getManufacturer().trim());
        }
        if (memory.getBankLabel() != null && !memory.getBankLabel().isBlank()) {
            parts.add(memory.getBankLabel().trim());
        }
        if (memory.getMemoryType() != null && !memory.getMemoryType().isBlank()) {
            parts.add(memory.getMemoryType().trim());
        }
        return String.join(" ", parts);
    }

    private static void collectDisks(Map<String, Object> metrics, FileSystem fs, List<HWDiskStore> stores) {
        if (fs == null) {
            return;
        }
        List<Map<String, Object>> disks = new ArrayList<>();
        double usageSum = 0.0;
        int usageCount = 0;

        for (OSFileStore store : fs.getFileStores()) {
            Map<String, Object> disk = new HashMap<>();
            disk.put("name", store.getName());
            disk.put("filesystem", store.getType());
            disk.put("mount", store.getMount());
            long total = store.getTotalSpace();
            long usable = store.getUsableSpace();
            long used = Math.max(0L, total - usable);
            double percent = total > 0 ? (used * 100.0) / total : Double.NaN;
            disk.put("total_mb", total / (1024 * 1024));
            disk.put("used_mb", used / (1024 * 1024));
            if (!Double.isNaN(percent)) {
                disk.put("usage", percent);
                usageSum += percent;
                usageCount++;
            }
            disk.put("is_ssd", isSsd(store, stores));
            disks.add(disk);
        }

        metrics.put("disks", disks);
        metrics.put("disk_count", disks.size());
        if (usageCount > 0) {
            metrics.put("disk_usage", usageSum / usageCount);
        }
    }

    private static boolean isSsd(OSFileStore store, List<HWDiskStore> hwStores) {
        if (hwStores == null || hwStores.isEmpty()) {
            return false;
        }
        String name = store.getName().toLowerCase(Locale.ROOT);
        for (HWDiskStore hw : hwStores) {
            if (hw.getName() != null && name.contains(hw.getName().toLowerCase(Locale.ROOT))) {
                Long rotationRate = getRotationRate(hw);
                if (rotationRate != null) {
                    return rotationRate == 0;
                }
            }
        }
        return false;
    }

    private static Long getRotationRate(HWDiskStore diskStore) {
        return invokeLongGetter(diskStore, "getRotationRate");
    }

    private static Long readCpuTdp(CentralProcessor.ProcessorIdentifier identifier) {
        if (identifier == null) {
            return null;
        }
        Long tdp = invokeLongGetter(identifier, "getTdp");
        if (tdp == null) {
            tdp = invokeLongGetter(identifier, "getThermalDesignPower");
        }
        if (tdp != null && tdp > 0) {
            return tdp;
        }
        return null;
    }

    private static Long invokeLongGetter(Object target, String methodName) {
        if (target == null) {
            return null;
        }
        try {
            Method method = target.getClass().getMethod(methodName);
            Object result = method.invoke(target);
            if (result instanceof Number number) {
                return number.longValue();
            }
        } catch (ReflectiveOperationException ignored) {
            return null;
        }
        return null;
    }

    private static void collectDisplays(Map<String, Object> metrics) {
        List<Map<String, Object>> displays = new ArrayList<>();
        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            GraphicsDevice[] devices = environment.getScreenDevices();
            if (devices != null) {
                for (int i = 0; i < devices.length; i++) {
                    GraphicsDevice device = devices[i];
                    if (device == null) {
                        continue;
                    }
                    Map<String, Object> entry = new HashMap<>();
                    entry.put("label", buildDisplayLabel(device.getIDstring(), i + 1));
                    DisplayMode mode = device.getDisplayMode();
                    if (mode != null) {
                        entry.put("resolution", mode.getWidth() + "x" + mode.getHeight());
                        if (mode.getRefreshRate() > DisplayMode.REFRESH_RATE_UNKNOWN) {
                            entry.put("refresh_hz", mode.getRefreshRate());
                        }
                        if (mode.getBitDepth() > DisplayMode.BIT_DEPTH_MULTI) {
                            entry.put("color", mode.getBitDepth() + "-bit");
                        }
                    }
                    displays.add(entry);
                }
            }
        } catch (HeadlessException e) {
            AgentLogger.log(LogCategory.WARNING, "Pomijam zbieranie ekranów – środowisko headless: " + e.getMessage());
        }
        metrics.put("monitors", displays);
        metrics.put("monitor_count", displays.size());
    }

    private static String buildDisplayLabel(String rawLabel, int index) {
        if (rawLabel != null) {
            String trimmed = rawLabel.trim();
            if (!trimmed.isEmpty()) {
                String cleaned = trimmed.replace("\\\\", "");
                while (cleaned.startsWith(".")) {
                    cleaned = cleaned.substring(1);
                }
                if (cleaned.isBlank()) {
                    return "Ekran " + index;
                }
                return cleaned;
            }
        }
        return "Ekran " + index;
    }
}

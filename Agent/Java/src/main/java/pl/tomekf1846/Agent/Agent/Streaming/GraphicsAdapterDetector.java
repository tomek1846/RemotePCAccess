package pl.tomekf1846.Agent.Agent.Streaming;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStreamReader;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Objects;
import java.util.concurrent.TimeUnit;

/**
 * Detects the most appropriate GPU encoder profile for the current system.
 * <p>
 * The detector prefers vendor specific hardware acceleration (NVIDIA, AMD, Intel).
 * If nothing suitable is found the detector falls back to a CPU based encoder profile.
 */
public final class GraphicsAdapterDetector {

    private static final long WMIC_TIMEOUT_SECONDS = 5L;

    /**
     * Detects the available GPU vendor by interrogating {@code wmic} and environment hints.
     *
     * @return a non-null {@link StreamingBackend} describing the detected encoder profile.
     */
    public StreamingBackend detect() {
        List<String> adapterNames = queryAdapterNames();
        if (!adapterNames.isEmpty()) {
            StreamingBackend backend = evaluateAdapters(adapterNames);
            if (backend != null) {
                AgentLogger.log(LogCategory.INFO,
                        "GPU detector matched profile " + backend + " from WMIC results: " + adapterNames);
                return backend;
            }
        }

        String processorIdentifier = System.getenv("PROCESSOR_IDENTIFIER");
        StreamingBackend backend = matchVendor(processorIdentifier);
        if (backend != null) {
            AgentLogger.log(LogCategory.INFO,
                    "GPU detector inferred profile " + backend + " from PROCESSOR_IDENTIFIER");
            return backend;
        }

        AgentLogger.log(LogCategory.WARNING,
                "GPU detector did not find a dedicated encoder – using CPU fallback profile");
        return StreamingBackend.CPU_FALLBACK;
    }

    private List<String> queryAdapterNames() {
        List<String> adapters = new ArrayList<>();
        Process process = null;
        try {
            process = new ProcessBuilder("wmic", "path", "win32_videocontroller", "get", "name")
                    .redirectErrorStream(true)
                    .start();

            try (BufferedReader reader = new BufferedReader(
                    new InputStreamReader(process.getInputStream(), StandardCharsets.UTF_8))) {
                String line;
                while ((line = reader.readLine()) != null) {
                    String trimmed = line.trim();
                    if (!trimmed.isEmpty() && !trimmed.equalsIgnoreCase("Name")) {
                        adapters.add(trimmed);
                    }
                }
            }

            if (!process.waitFor(WMIC_TIMEOUT_SECONDS, TimeUnit.SECONDS)) {
                process.destroy();
                AgentLogger.log(LogCategory.WARNING,
                        "GPU detector timed out while executing WMIC query – ignoring results");
                return List.of();
            }
        } catch (IOException | InterruptedException error) {
            if (error instanceof InterruptedException) {
                Thread.currentThread().interrupt();
            }
            AgentLogger.log(LogCategory.WARNING,
                    "GPU detector failed to execute WMIC query: " + error.getMessage());
            return List.of();
        } finally {
            if (process != null) {
                process.destroy();
            }
        }
        return adapters;
    }

    private StreamingBackend evaluateAdapters(List<String> adapters) {
        Objects.requireNonNull(adapters, "adapters");
        StreamingBackend preferred = null;
        for (String adapter : adapters) {
            StreamingBackend candidate = matchVendor(adapter);
            if (candidate == null) {
                continue;
            }
            if (preferred == null) {
                preferred = candidate;
                continue;
            }
            // Prefer dedicated GPUs over integrated ones when multiple entries are present.
            if (preferred == StreamingBackend.INTEL && candidate != StreamingBackend.INTEL) {
                preferred = candidate;
            }
        }
        return preferred;
    }

    private StreamingBackend matchVendor(String descriptor) {
        if (descriptor == null) {
            return null;
        }
        String normalized = descriptor.toLowerCase(Locale.ROOT);
        if (normalized.contains("nvidia")) {
            return StreamingBackend.NVIDIA;
        }
        if (normalized.contains("amd") || normalized.contains("radeon")) {
            return StreamingBackend.AMD;
        }
        if (normalized.contains("intel")) {
            return StreamingBackend.INTEL;
        }
        return null;
    }
}

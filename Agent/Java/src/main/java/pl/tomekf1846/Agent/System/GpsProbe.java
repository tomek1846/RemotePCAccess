package pl.tomekf1846.Agent.System;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStreamReader;
import java.nio.charset.StandardCharsets;
import java.time.Instant;
import java.util.Base64;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.TimeUnit;

/**
 * Collect information about attached GPS modules and the latest fix using PowerShell fallbacks.
 */
public final class GpsProbe {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final long PROCESS_TIMEOUT_SECONDS = 10L;
    private static final boolean SUPPORTED = isWindows();

    private static final String POWERSHELL_SCRIPT = String.join("\n",
            "$ErrorActionPreference = 'SilentlyContinue'",
            "$module = $null",
            "try {",
            "    $module = Get-PnpDevice -Class Sensor -PresentOnly | Where-Object {",
            "        $_.FriendlyName -match 'GPS' -or $_.FriendlyName -match 'GNSS' -or $_.FriendlyName -match 'Location'",
            "    } | Sort-Object Status -Descending | Select-Object -First 1 FriendlyName,InstanceId,Manufacturer,Description",
            "} catch { }",
            "$geo = $null",
            "try {",
            "    if (Get-Command Get-Geolocation -ErrorAction SilentlyContinue) {",
            "        $geo = Get-Geolocation -ErrorAction Stop",
            "    }",
            "} catch { }",
            "if (-not $geo) {",
            "    try {",
            "        $cim = Get-CimInstance -Namespace root\\cimv2\\mdm\\dmmap -ClassName MDM_Gps_SensorData -ErrorAction Stop |",
            "            Sort-Object -Property Timestamp -Descending | Select-Object -First 1",
            "        if ($cim) {",
            "            $geo = [pscustomobject]@{",
            "                Latitude = $cim.Latitude",
            "                Longitude = $cim.Longitude",
            "                Accuracy = $cim.HorizontalAccuracy",
            "                Altitude = $cim.Altitude",
            "                Speed = $cim.Speed",
            "                Timestamp = $cim.Timestamp",
            "                Provider = $cim.Provider",
            "            }",
            "        }",
            "    } catch { }",
            "}",
            "if (-not $geo) {",
            "    try {",
            "        $wmi = Get-WmiObject -Namespace root\\wmi -Class MSFT_GPSData -ErrorAction Stop |",
            "            Sort-Object -Property TimeStamp -Descending | Select-Object -First 1",
            "        if ($wmi) {",
            "            $geo = [pscustomobject]@{",
            "                Latitude = $wmi.Latitude",
            "                Longitude = $wmi.Longitude",
            "                Accuracy = $wmi.HorizontalAccuracy",
            "                Altitude = $wmi.Altitude",
            "                Speed = $wmi.Speed",
            "                Timestamp = $wmi.TimeStamp",
            "                Provider = $wmi.Provider",
            "            }",
            "        }",
            "    } catch { }",
            "}",
            "$provider = $null",
            "if ($geo) {",
            "    if ($geo | Get-Member -Name Provider -ErrorAction SilentlyContinue) {",
            "        $provider = $geo.Provider",
            "    } elseif ($geo | Get-Member -Name PositionSource -ErrorAction SilentlyContinue) {",
            "        $provider = $geo.PositionSource",
            "    }",
            "}",
            "$result = [ordered]@{",
            "    module = if ($module) { $module.FriendlyName } else { $null }",
            "    module_id = if ($module) { $module.InstanceId } else { $null }",
            "    module_manufacturer = if ($module) { $module.Manufacturer } else { $null }",
            "    module_description = if ($module) { $module.Description } else { $null }",
            "    provider = $provider",
            "    location = $null",
            "}",
            "if ($geo) {",
            "    $result.location = [ordered]@{",
            "        latitude = $geo.Latitude",
            "        longitude = $geo.Longitude",
            "        accuracy = $geo.Accuracy",
            "        altitude = $geo.Altitude",
            "        speed = $geo.Speed",
            "        timestamp = $geo.Timestamp",
            "        provider = $provider",
            "    }",
            "}",
            "$result | ConvertTo-Json -Depth 5 -Compress");

    private GpsProbe() {
    }

    public static boolean isSupported() {
        return SUPPORTED;
    }

    public static Map<String, Object> collect() {
        if (!SUPPORTED) {
            return null;
        }

        try {
            String output = runPowershell();
            if (output == null || output.isBlank()) {
                return null;
            }

            Map<String, Object> raw = MAPPER.readValue(output, new TypeReference<>() {
            });
            Map<String, Object> normalized = new HashMap<>();

            Object moduleName = raw.get("module");
            if (moduleName instanceof String module && !module.isBlank()) {
                normalized.put("module_name", module.trim());
            }

            Object moduleId = raw.get("module_id");
            if (moduleId instanceof String id && !id.isBlank()) {
                normalized.put("module_id", id.trim());
            }

            Object manufacturer = raw.get("module_manufacturer");
            if (manufacturer instanceof String m && !m.isBlank()) {
                normalized.put("module_manufacturer", m.trim());
            }

            Object description = raw.get("module_description");
            if (description instanceof String d && !d.isBlank()) {
                normalized.put("module_description", d.trim());
            }

            Object provider = raw.get("provider");
            if (provider instanceof String prov && !prov.isBlank()) {
                normalized.put("provider", prov.trim());
            }

            Object location = raw.get("location");
            if (location instanceof Map<?, ?> locationMap) {
                Map<String, Object> loc = normalizeLocation((Map<?, ?>) locationMap);
                if (!loc.isEmpty()) {
                    normalized.put("location", loc);
                }
            }
            return normalized.isEmpty() ? null : normalized;
        } catch (IOException e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to parse GPS probe output: " + e.getMessage(), e);
            return null;
        } catch (RuntimeException e) {
            AgentLogger.log(LogCategory.WARNING, "GPS probe failed: " + e.getMessage(), e);
            return null;
        }
    }

    private static String runPowershell() {
        String encoded = Base64.getEncoder().encodeToString(POWERSHELL_SCRIPT.getBytes(StandardCharsets.UTF_16LE));
        ProcessBuilder builder = new ProcessBuilder("powershell.exe", "-NoProfile", "-EncodedCommand", encoded);
        builder.redirectErrorStream(true);
        try {
            Process process = builder.start();
            boolean finished = process.waitFor(PROCESS_TIMEOUT_SECONDS, TimeUnit.SECONDS);
            if (!finished) {
                process.destroyForcibly();
                AgentLogger.log(LogCategory.WARNING, "GPS probe timed out after " + PROCESS_TIMEOUT_SECONDS + "s");
                return null;
            }

            try (BufferedReader reader = new BufferedReader(new InputStreamReader(process.getInputStream(), StandardCharsets.UTF_8))) {
                StringBuilder sb = new StringBuilder();
                String line;
                while ((line = reader.readLine()) != null) {
                    sb.append(line);
                    sb.append('\n');
                }
                String sanitized = sanitizeJsonPayload(sb.toString());
                if (sanitized == null || sanitized.isBlank()) {
                    return null;
                }

                return sanitized;
            }
        } catch (IOException | InterruptedException e) {
            if (e instanceof InterruptedException) {
                Thread.currentThread().interrupt();
            }
            AgentLogger.log(LogCategory.WARNING, "Unable to execute GPS probe: " + e.getMessage());
            return null;
        }
    }

    private static String sanitizeJsonPayload(String rawOutput) {
        if (rawOutput == null) {
            return null;
        }

        String[] lines = rawOutput.split("\\r?\\n");
        StringBuilder cleaned = new StringBuilder();
        for (String line : lines) {
            if (line == null) {
                continue;
            }

            String trimmed = line.trim();
            if (trimmed.isEmpty()) {
                continue;
            }

            if (trimmed.startsWith("#") || trimmed.startsWith("PS ") || trimmed.startsWith("PS>")) {
                continue;
            }

            cleaned.append(trimmed);
        }

        String candidate = cleaned.toString().trim();
        if (candidate.isEmpty()) {
            return null;
        }

        int firstObject = candidate.indexOf('{');
        int firstArray = candidate.indexOf('[');
        int startIndex = -1;
        if (firstObject >= 0 && firstArray >= 0) {
            startIndex = Math.min(firstObject, firstArray);
        } else if (firstObject >= 0) {
            startIndex = firstObject;
        } else if (firstArray >= 0) {
            startIndex = firstArray;
        }

        if (startIndex > 0 && startIndex < candidate.length()) {
            candidate = candidate.substring(startIndex);
        }

        int lastObject = candidate.lastIndexOf('}');
        int lastArray = candidate.lastIndexOf(']');
        int endIndex = Math.max(lastObject, lastArray);
        if (endIndex >= 0 && endIndex + 1 < candidate.length()) {
            candidate = candidate.substring(0, endIndex + 1);
        }

        return candidate.trim();
    }

    private static Map<String, Object> normalizeLocation(Map<?, ?> rawLocation) {
        Map<String, Object> normalized = new HashMap<>();

        Object lat = rawLocation.get("latitude");
        Object lon = rawLocation.get("longitude");
        Double latitude = parseDouble(lat);
        Double longitude = parseDouble(lon);
        if (latitude == null || longitude == null) {
            return normalized;
        }

        normalized.put("latitude", latitude);
        normalized.put("longitude", longitude);

        Double accuracy = parseDouble(rawLocation.get("accuracy"));
        if (accuracy != null) {
            normalized.put("accuracy_m", accuracy);
        }

        Double altitude = parseDouble(rawLocation.get("altitude"));
        if (altitude != null) {
            normalized.put("altitude_m", altitude);
        }

        Double speed = parseDouble(rawLocation.get("speed"));
        if (speed != null) {
            normalized.put("speed_mps", speed);
        }

        Object provider = rawLocation.get("provider");
        if (provider instanceof String prov && !prov.isBlank()) {
            normalized.put("provider", prov.trim());
        }

        Object timestamp = rawLocation.get("timestamp");
        if (timestamp instanceof String ts && !ts.isBlank()) {
            normalized.put("captured_at", ts.trim());
        } else {
            normalized.put("captured_at", Instant.now().toString());
        }

        normalized.put("source", "gps");

        return normalized;
    }

    private static Double parseDouble(Object value) {
        if (value == null) {
            return null;
        }
        if (value instanceof Number number) {
            return number.doubleValue();
        }
        if (value instanceof String text) {
            String trimmed = text.trim();
            if (trimmed.isEmpty()) {
                return null;
            }
            try {
                return Double.parseDouble(trimmed.replace(',', '.'));
            } catch (NumberFormatException ignored) {
                return null;
            }
        }
        return null;
    }

    private static boolean isWindows() {
        String osName = System.getProperty("os.name", "");
        return osName.toLowerCase(Locale.ROOT).contains("windows");
    }
}
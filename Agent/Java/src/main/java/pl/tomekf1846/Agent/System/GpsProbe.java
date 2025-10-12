package pl.tomekf1846.Agent.System;

import com.sun.jna.Pointer;
import com.sun.jna.platform.win32.COM.COMException;
import com.sun.jna.platform.win32.COM.COMUtils;
import com.sun.jna.platform.win32.COM.WbemcliUtil;
import com.sun.jna.platform.win32.Ole32;
import com.sun.jna.platform.win32.WinError;
import com.sun.jna.platform.win32.WinNT;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.time.Instant;
import java.time.LocalDateTime;
import java.time.ZoneOffset;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Optional;
import java.util.concurrent.TimeoutException;

/**
 * Collect information about attached GPS modules and the latest fix using WMI repositories directly.
 */
public final class GpsProbe {
    private static final boolean SUPPORTED = isWindows();
    private static final String WMI_NAMESPACE_SENSORS = "ROOT\\CIMV2";
    private static final String WMI_NAMESPACE_GPS = "ROOT\\WMI";

    private GpsProbe() {
    }

    public static boolean isSupported() {
        return SUPPORTED;
    }

    public static Map<String, Object> collect() {
        if (!SUPPORTED) {
            return null;
        }

        ComSession session = initializeCom();
        if (!session.available()) {
            return null;
        }

        try {
            Map<String, Object> result = new HashMap<>();
            Map<String, Object> module = queryGpsModule();
            if (module != null) {
                result.putAll(module);
            }

            Map<String, Object> location = queryGpsLocation();
            if (location != null && !location.isEmpty()) {
                result.put("location", location);
            }

            return result.isEmpty() ? null : result;
        } finally {
            session.close();
        }
    }

    private static Map<String, Object> queryGpsModule() {
        if (!WbemcliUtil.hasNamespace(WMI_NAMESPACE_SENSORS)) {
            AgentLogger.log(LogCategory.WARNING, "GPS module namespace not available: " + WMI_NAMESPACE_SENSORS);
            return null;
        }

        WbemcliUtil.WmiQuery<ModuleProperty> query = new WbemcliUtil.WmiQuery<>(WMI_NAMESPACE_SENSORS, "Win32_PnPEntity", ModuleProperty.class);
        try {
            WbemcliUtil.WmiResult<ModuleProperty> result = query.execute(5000);
            int count = result.getResultCount();
            ModuleCandidate bestCandidate = null;
            for (int index = 0; index < count; index++) {
                ModuleCandidate candidate = ModuleCandidate.fromResult(result, index);
                if (candidate == null) {
                    continue;
                }
                if (bestCandidate == null || candidate.score() > bestCandidate.score()) {
                    bestCandidate = candidate;
                }
            }

            if (bestCandidate == null) {
                return null;
            }

            Map<String, Object> normalized = new HashMap<>();
            bestCandidate.name().ifPresent(value -> normalized.put("module_name", value));
            bestCandidate.deviceId().ifPresent(value -> normalized.put("module_id", value));
            bestCandidate.manufacturer().ifPresent(value -> normalized.put("module_manufacturer", value));
            bestCandidate.description().ifPresent(value -> normalized.put("module_description", value));
            bestCandidate.provider().ifPresent(value -> normalized.put("provider", value));
            return normalized.isEmpty() ? null : normalized;
        } catch (TimeoutException timeout) {
            AgentLogger.log(LogCategory.WARNING, "Timed out while querying GPS module information: " + timeout.getMessage());
            return null;
        } catch (COMException comError) {
            AgentLogger.log(LogCategory.WARNING, "Unable to query GPS module information: " + comError.getMessage(), comError);
            return null;
        }
    }

    private static Map<String, Object> queryGpsLocation() {
        if (!WbemcliUtil.hasNamespace(WMI_NAMESPACE_GPS)) {
            AgentLogger.log(LogCategory.WARNING, "GPS location namespace not available: " + WMI_NAMESPACE_GPS);
            return null;
        }

        WbemcliUtil.WmiQuery<GpsDataProperty> query = new WbemcliUtil.WmiQuery<>(WMI_NAMESPACE_GPS, "MSFT_GPSData", GpsDataProperty.class);
        try {
            WbemcliUtil.WmiResult<GpsDataProperty> result = query.execute(5000);
            int count = result.getResultCount();
            if (count == 0) {
                return null;
            }

            Map<String, Object> normalized = new HashMap<>();
            LocationCandidate bestCandidate = null;
            for (int index = 0; index < count; index++) {
                LocationCandidate candidate = LocationCandidate.fromResult(result, index);
                if (candidate == null) {
                    continue;
                }
                if (bestCandidate == null || candidate.isBetterThan(bestCandidate)) {
                    bestCandidate = candidate;
                }
            }

            if (bestCandidate == null) {
                return null;
            }

            normalized.put("latitude", bestCandidate.latitude());
            normalized.put("longitude", bestCandidate.longitude());
            bestCandidate.accuracyMeters().ifPresent(value -> normalized.put("accuracy_m", value));
            bestCandidate.altitudeMeters().ifPresent(value -> normalized.put("altitude_m", value));
            bestCandidate.speedMetersPerSecond().ifPresent(value -> normalized.put("speed_mps", value));
            bestCandidate.provider().ifPresent(value -> normalized.put("provider", value));
            normalized.put("captured_at", bestCandidate.timestamp().orElseGet(() -> Instant.now().toString()));
            normalized.put("source", "gps");
            return normalized;
        } catch (TimeoutException timeout) {
            AgentLogger.log(LogCategory.WARNING, "Timed out while querying GPS location: " + timeout.getMessage());
            return null;
        } catch (COMException comError) {
            AgentLogger.log(LogCategory.WARNING, "Unable to query GPS location: " + comError.getMessage(), comError);
            return null;
        }
    }

    private static ComSession initializeCom() {
        if (!SUPPORTED) {
            return ComSession.unavailable();
        }

        try {
            WinNT.HRESULT result = Ole32.INSTANCE.CoInitializeEx(Pointer.NULL, Ole32.COINIT_MULTITHREADED);
            if (COMUtils.SUCCEEDED(result)) {
                return ComSession.initialized(true);
            }
            int code = result.intValue();
            if (code == WinError.RPC_E_CHANGED_MODE) {
                AgentLogger.log(LogCategory.INFO, "COM already initialized in a different mode. Reusing existing context.");
                return ComSession.initialized(false);
            }
            AgentLogger.log(LogCategory.WARNING, "Unable to initialize COM for GPS probe. HRESULT=" + code);
            return ComSession.unavailable();
        } catch (UnsatisfiedLinkError error) {
            AgentLogger.log(LogCategory.WARNING, "COM libraries unavailable: " + error.getMessage());
            return ComSession.unavailable();
        }
    }

    private static Double parseDouble(Object value) {
        if (value == null) {
            return null;
        }
        if (value instanceof Number number) {
            double normalized = number.doubleValue();
            if (Double.isFinite(normalized)) {
                return normalized;
            }
            return null;
        }
        if (value instanceof String text) {
            String trimmed = text.trim();
            if (trimmed.isEmpty()) {
                return null;
            }
            try {
                double parsed = Double.parseDouble(trimmed.replace(',', '.'));
                return Double.isFinite(parsed) ? parsed : null;
            } catch (NumberFormatException ignored) {
                return null;
            }
        }
        return null;
    }

    private static String parseTimestamp(Object value) {
        if (value instanceof String text) {
            String trimmed = text.trim();
            if (trimmed.isEmpty()) {
                return null;
            }
            Instant instant = parseWmiDateTime(trimmed);
            if (instant != null) {
                return instant.toString();
            }
            return trimmed;
        }
        if (value instanceof Number number) {
            long epoch = number.longValue();
            if (epoch > 0L) {
                if (String.valueOf(epoch).length() <= 10) {
                    return Instant.ofEpochSecond(epoch).toString();
                }
                return Instant.ofEpochMilli(epoch).toString();
            }
        }
        return null;
    }

    private static Instant parseWmiDateTime(String value) {
        if (value.length() < 14) {
            return null;
        }
        try {
            int year = safeParseComponent(value.substring(0, 4));
            int month = safeParseComponent(value.substring(4, 6));
            int day = safeParseComponent(value.substring(6, 8));
            int hour = safeParseComponent(value.substring(8, 10));
            int minute = safeParseComponent(value.substring(10, 12));
            int second = safeParseComponent(value.substring(12, 14));
            int micros = 0;
            if (value.length() >= 21 && value.charAt(14) == '.') {
                micros = safeParseComponent(value.substring(15, 21));
            }

            char offsetSign = '+';
            int offsetMinutes = 0;
            if (value.length() >= 25) {
                offsetSign = value.charAt(21);
                offsetMinutes = safeParseComponent(value.substring(22, 25));
            }

            if (year <= 0 || month <= 0 || day <= 0) {
                return null;
            }

            LocalDateTime localDateTime = LocalDateTime.of(year, month, day, Math.max(hour, 0), Math.max(minute, 0), Math.max(second, 0), micros * 1000);
            int offsetSeconds = offsetMinutes * 60;
            if (offsetSign == '-') {
                offsetSeconds = -offsetSeconds;
            }
            ZoneOffset offset = ZoneOffset.ofTotalSeconds(offsetSeconds);
            return localDateTime.toInstant(offset);
        } catch (Exception ignored) {
            return null;
        }
    }

    private static int safeParseComponent(String component) {
        if (component == null) {
            return 0;
        }
        String trimmed = component.trim();
        if (trimmed.isEmpty() || trimmed.chars().allMatch(ch -> ch == '*')) {
            return 0;
        }
        try {
            return Integer.parseInt(trimmed);
        } catch (NumberFormatException ignored) {
            return 0;
        }
    }

    private static boolean isWindows() {
        String osName = System.getProperty("os.name", "");
        return osName.toLowerCase(Locale.ROOT).contains("windows");
    }

    private enum ModuleProperty {
        Name,
        DeviceID,
        Manufacturer,
        Description,
        Status,
        PNPClass
    }

    private enum GpsDataProperty {
        Latitude,
        Longitude,
        Altitude,
        Speed,
        HorizontalAccuracy,
        PositionSource,
        Provider,
        TimeStamp
    }

    private record ModuleCandidate(Optional<String> name,
                                   Optional<String> deviceId,
                                   Optional<String> manufacturer,
                                   Optional<String> description,
                                   Optional<String> provider,
                                   int score) {

        static ModuleCandidate fromResult(WbemcliUtil.WmiResult<ModuleProperty> result, int index) {
            Object rawName = result.getValue(ModuleProperty.Name, index);
            String name = sanitize(rawName);
            if (name == null) {
                return null;
            }

            String description = sanitize(result.getValue(ModuleProperty.Description, index));
            String manufacturer = sanitize(result.getValue(ModuleProperty.Manufacturer, index));
            String deviceId = sanitize(result.getValue(ModuleProperty.DeviceID, index));
            String pnpClass = sanitize(result.getValue(ModuleProperty.PNPClass, index));
            String status = sanitize(result.getValue(ModuleProperty.Status, index));

            int score = computeScore(name, description, pnpClass, status);
            if (score <= 0) {
                return null;
            }

            Optional<String> provider = Optional.ofNullable(pnpClass)
                    .filter(s -> !s.isBlank())
                    .map(String::trim);

            return new ModuleCandidate(
                    Optional.of(name.trim()),
                    Optional.ofNullable(deviceId).map(String::trim),
                    Optional.ofNullable(manufacturer).map(String::trim),
                    Optional.ofNullable(description).map(String::trim),
                    provider,
                    score
            );
        }

        private static int computeScore(String name, String description, String pnpClass, String status) {
            int score = 0;
            String loweredName = name.toLowerCase(Locale.ROOT);
            if (loweredName.contains("gps") || loweredName.contains("gnss")) {
                score += 5;
            }
            if (loweredName.contains("location")) {
                score += 2;
            }
            if (description != null) {
                String loweredDescription = description.toLowerCase(Locale.ROOT);
                if (loweredDescription.contains("gps") || loweredDescription.contains("gnss")) {
                    score += 3;
                }
                if (loweredDescription.contains("sensor")) {
                    score += 1;
                }
            }
            if (pnpClass != null && pnpClass.equalsIgnoreCase("Sensors")) {
                score += 2;
            }
            if (status != null && status.equalsIgnoreCase("OK")) {
                score += 1;
            }
            return score;
        }

        private static String sanitize(Object value) {
            if (value == null) {
                return null;
            }
            if (value instanceof String text) {
                String trimmed = text.trim();
                return trimmed.isEmpty() ? null : trimmed;
            }
            return Objects.toString(value, null);
        }
    }

    private record LocationCandidate(double latitude,
                                     double longitude,
                                     Optional<Double> accuracyMeters,
                                     Optional<Double> altitudeMeters,
                                     Optional<Double> speedMetersPerSecond,
                                     Optional<String> provider,
                                     Optional<String> timestamp) {

        static LocationCandidate fromResult(WbemcliUtil.WmiResult<GpsDataProperty> result, int index) {
            Double latitude = parseDouble(result.getValue(GpsDataProperty.Latitude, index));
            Double longitude = parseDouble(result.getValue(GpsDataProperty.Longitude, index));
            if (latitude == null || longitude == null) {
                return null;
            }

            Optional<Double> accuracy = Optional.ofNullable(parseDouble(result.getValue(GpsDataProperty.HorizontalAccuracy, index)));
            Optional<Double> altitude = Optional.ofNullable(parseDouble(result.getValue(GpsDataProperty.Altitude, index)));
            Optional<Double> speed = Optional.ofNullable(parseDouble(result.getValue(GpsDataProperty.Speed, index)));
            Optional<String> provider = sanitizeProvider(result.getValue(GpsDataProperty.Provider, index))
                    .or(() -> sanitizeProvider(result.getValue(GpsDataProperty.PositionSource, index)));
            Optional<String> timestamp = Optional.ofNullable(parseTimestamp(result.getValue(GpsDataProperty.TimeStamp, index)));

            return new LocationCandidate(latitude, longitude, accuracy, altitude, speed, provider, timestamp);
        }

        boolean isBetterThan(LocationCandidate other) {
            if (other == null) {
                return true;
            }
            double thisAccuracy = accuracyMeters().orElse(Double.MAX_VALUE);
            double otherAccuracy = other.accuracyMeters().orElse(Double.MAX_VALUE);
            if (thisAccuracy != otherAccuracy) {
                return thisAccuracy < otherAccuracy;
            }
            return timestamp().orElse("").compareTo(other.timestamp().orElse("")) >= 0;
        }

        private static Optional<String> sanitizeProvider(Object value) {
            if (value instanceof String text) {
                String trimmed = text.trim();
                if (!trimmed.isEmpty()) {
                    return Optional.of(trimmed);
                }
            }
            return Optional.empty();
        }
    }

    private record ComSession(boolean available, boolean needsUninitialize) {
        static ComSession initialized(boolean needsUninitialize) {
            return new ComSession(true, needsUninitialize);
        }

        static ComSession unavailable() {
            return new ComSession(false, false);
        }

        void close() {
            if (needsUninitialize) {
                try {
                    Ole32.INSTANCE.CoUninitialize();
                } catch (UnsatisfiedLinkError ignored) {
                    // Nothing we can do here.
                }
            }
        }
    }
}

package pl.tomekf1846.Agent.Media.Stream;

import java.time.Duration;
import java.util.Map;
import java.util.Objects;

public record ScreenStreamerConfig(
        Duration requestTimeout,
        Duration metadataRefreshInterval,
        Duration uploadRetryDelay,
        Duration segmentDuration,
        int targetFps,
        int targetWidth,
        int targetHeight,
        String videoBitrate,
        int maxSimultaneousStreams
) {

    public static ScreenStreamerConfig defaults() {
        return new ScreenStreamerConfig(
                Duration.ofSeconds(8),
                Duration.ofSeconds(30),
                Duration.ofSeconds(2),
                Duration.ofMillis(250),
                60,
                1920,
                1080,
                "6M",
                2
        );
    }

    public ScreenStreamerConfig {
        Objects.requireNonNull(requestTimeout, "requestTimeout");
        Objects.requireNonNull(metadataRefreshInterval, "metadataRefreshInterval");
        Objects.requireNonNull(uploadRetryDelay, "uploadRetryDelay");
        Objects.requireNonNull(segmentDuration, "segmentDuration");
        Objects.requireNonNull(videoBitrate, "videoBitrate");
        if (targetFps <= 0) {
            throw new IllegalArgumentException("targetFps must be positive");
        }
        if (targetWidth <= 0 || targetHeight <= 0) {
            throw new IllegalArgumentException("Frame dimensions must be positive");
        }
        if (maxSimultaneousStreams <= 0) {
            throw new IllegalArgumentException("maxSimultaneousStreams must be positive");
        }
    }

    public static ScreenStreamerConfig fromMap(ScreenStreamerConfig defaults, Map<String, Object> payload) {
        if (payload == null) {
            return defaults;
        }
        Duration requestTimeout = parseDuration(payload.get("request_timeout_ms"), defaults.requestTimeout());
        Duration metadataRefresh = parseDuration(payload.get("metadata_refresh_ms"), defaults.metadataRefreshInterval());
        Duration uploadRetry = parseDuration(payload.get("upload_retry_ms"), defaults.uploadRetryDelay());
        Duration segmentDuration = parseDuration(payload.get("segment_duration_ms"), defaults.segmentDuration());
        int fps = parseInt(payload.get("fps"), defaults.targetFps());
        int width = parseInt(payload.get("width"), defaults.targetWidth());
        int height = parseInt(payload.get("height"), defaults.targetHeight());
        String bitrate = parseString(payload.get("bitrate"), defaults.videoBitrate());
        int maxStreams = parseInt(payload.get("max_streams"), defaults.maxSimultaneousStreams());
        return new ScreenStreamerConfig(requestTimeout, metadataRefresh, uploadRetry, segmentDuration,
                fps, width, height, bitrate, maxStreams);
    }

    private static Duration parseDuration(Object value, Duration fallback) {
        if (value instanceof Number number) {
            long millis = number.longValue();
            if (millis <= 0) {
                return fallback;
            }
            return Duration.ofMillis(millis);
        }
        if (value instanceof String string) {
            String normalized = string.trim();
            if (normalized.endsWith("ms")) {
                normalized = normalized.substring(0, normalized.length() - 2);
            }
            try {
                long millis = Long.parseLong(normalized);
                if (millis > 0) {
                    return Duration.ofMillis(millis);
                }
            } catch (NumberFormatException ignored) {
                return fallback;
            }
        }
        return fallback;
    }

    private static int parseInt(Object value, int fallback) {
        if (value instanceof Number number) {
            return Math.max(1, number.intValue());
        }
        if (value instanceof String string) {
            try {
                return Math.max(1, Integer.parseInt(string.trim()));
            } catch (NumberFormatException ignored) {
                return fallback;
            }
        }
        return fallback;
    }

    private static String parseString(Object value, String fallback) {
        if (value instanceof String string) {
            String normalized = string.trim();
            if (!normalized.isEmpty()) {
                return normalized;
            }
        }
        return fallback;
    }
}

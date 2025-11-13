package pl.tomekf1846.Agent.Agent.Update;

import java.time.Instant;
import java.time.LocalDateTime;
import java.time.OffsetDateTime;
import java.time.ZoneId;
import java.time.ZoneOffset;
import java.time.format.DateTimeFormatter;
import java.util.ArrayList;
import java.util.HashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Set;

public record AgentUpdateInfo(
        String agentVersion,
        String latestVersion,
        Instant latestReleasedAt,
        List<String> latestChangelog,
        String recommendedVersion,
        Instant recommendedReleasedAt,
        List<String> recommendedChangelog,
        boolean requiresAttention,
        boolean forceNotification,
        String targetVersion,
        Instant targetReleasedAt,
        List<String> targetChangelog,
        String downloadUrl
) {
    public static final DateTimeFormatter DISPLAY_FORMATTER =
            DateTimeFormatter.ofPattern("d MMMM yyyy HH:mm", new Locale("pl", "PL"));
    private static final DateTimeFormatter LEGACY_FORMAT =
            DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");
    private static final Set<String> TRUE_VALUES = new HashSet<>(List.of("1", "true", "yes", "tak", "on", "y"));
    private static final Set<String> FALSE_VALUES = new HashSet<>(List.of("0", "false", "no", "nie", "off", "n"));

    public AgentUpdateInfo {
        latestChangelog = latestChangelog != null ? List.copyOf(latestChangelog) : List.of();
        recommendedChangelog = recommendedChangelog != null ? List.copyOf(recommendedChangelog) : List.of();
        targetChangelog = targetChangelog != null ? List.copyOf(targetChangelog) : List.of();
    }

    public String resolveVersionKey() {
        if (targetVersion != null && !targetVersion.isBlank()) {
            return targetVersion.trim();
        }
        if (recommendedVersion != null && !recommendedVersion.isBlank()) {
            return recommendedVersion.trim();
        }
        if (latestVersion != null && !latestVersion.isBlank()) {
            return latestVersion.trim();
        }
        return null;
    }

    public static AgentUpdateInfo fromMap(Map<String, Object> payload) {
        if (payload == null) {
            return null;
        }
        String agentVersion = sanitizeString(payload.get("agent_version"));
        String latestVersion = sanitizeString(payload.get("latest_version"));
        Instant latestReleasedAt = parseInstant(payload.get("latest_released_at"));
        List<String> latestChangelog = sanitizeChangelog(payload.get("latest_changelog"));
        String recommendedVersion = sanitizeString(payload.get("recommended_version"));
        Instant recommendedReleasedAt = parseInstant(payload.get("recommended_released_at"));
        List<String> recommendedChangelog = sanitizeChangelog(payload.get("recommended_changelog"));
        boolean requiresAttention = parseBoolean(payload.get("requires_attention"));
        boolean forceNotification = parseBoolean(payload.get("force_notification"));
        String targetVersion = sanitizeString(payload.get("target_version"));
        Instant targetReleasedAt = parseInstant(payload.get("target_released_at"));
        List<String> targetChangelog = sanitizeChangelog(payload.get("target_changelog"));
        String downloadUrl = sanitizeString(payload.get("download_url"));
        return new AgentUpdateInfo(
                agentVersion,
                latestVersion,
                latestReleasedAt,
                latestChangelog,
                recommendedVersion,
                recommendedReleasedAt,
                recommendedChangelog,
                requiresAttention,
                forceNotification,
                targetVersion,
                targetReleasedAt,
                targetChangelog,
                downloadUrl
        );
    }

    private static String sanitizeString(Object value) {
        if (value == null) {
            return null;
        }
        if (value instanceof String text) {
            String trimmed = text.trim();
            return trimmed.isEmpty() ? null : trimmed;
        }
        if (value instanceof Number number) {
            return Objects.toString(number);
        }
        return null;
    }

    private static List<String> sanitizeChangelog(Object value) {
        if (!(value instanceof Iterable<?> iterable)) {
            return List.of();
        }
        List<String> lines = new ArrayList<>();
        for (Object item : iterable) {
            if (item == null) {
                continue;
            }
            String text = item.toString().trim();
            if (text.isEmpty()) {
                continue;
            }
            lines.add(text.length() > 500 ? text.substring(0, 500) : text);
            if (lines.size() >= 50) {
                break;
            }
        }
        return lines;
    }

    private static boolean parseBoolean(Object value) {
        if (value instanceof Boolean bool) {
            return bool;
        }
        if (value instanceof Number number) {
            return number.intValue() != 0;
        }
        if (value instanceof String text) {
            String normalized = text.trim().toLowerCase(Locale.ROOT);
            if (TRUE_VALUES.contains(normalized)) {
                return true;
            }
            if (FALSE_VALUES.contains(normalized)) {
                return false;
            }
        }
        return false;
    }

    private static Instant parseInstant(Object value) {
        if (value instanceof Instant instant) {
            return instant;
        }
        if (value instanceof Number number) {
            long epochMillis = number.longValue();
            if (String.valueOf(number.longValue()).length() <= 10) {
                return Instant.ofEpochSecond(number.longValue());
            }
            return Instant.ofEpochMilli(epochMillis);
        }
        if (value instanceof String text) {
            String trimmed = text.trim();
            if (trimmed.isEmpty()) {
                return null;
            }
            try {
                return Instant.parse(trimmed);
            } catch (Exception ignored) {
                // fall through
            }
            try {
                return OffsetDateTime.parse(trimmed).toInstant();
            } catch (Exception ignored) {
                // fall through
            }
            try {
                LocalDateTime legacy = LocalDateTime.parse(trimmed, LEGACY_FORMAT);
                return legacy.toInstant(ZoneOffset.UTC);
            } catch (Exception ignored) {
                // fall through
            }
            try {
                LocalDateTime isoLocal = LocalDateTime.parse(trimmed, DateTimeFormatter.ISO_LOCAL_DATE_TIME);
                return isoLocal.toInstant(ZoneOffset.UTC);
            } catch (Exception ignored) {
                // fall through
            }
        }
        return null;
    }

    public String formatReleaseLabel(Instant instant, ZoneId zoneId) {
        if (instant == null) {
            return null;
        }
        ZoneId zone = zoneId != null ? zoneId : ZoneId.systemDefault();
        try {
            return DISPLAY_FORMATTER.withZone(zone).format(instant);
        } catch (Exception e) {
            return null;
        }
    }
}

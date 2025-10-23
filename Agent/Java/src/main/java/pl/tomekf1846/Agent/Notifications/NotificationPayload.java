package pl.tomekf1846.Agent.Notifications;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.net.URI;
import java.util.ArrayList;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

public record NotificationPayload(
        int id,
        String mode,
        String type,
        String title,
        String message,
        boolean closable,
        String theme,
        String position,
        boolean alwaysOnTop,
        Integer width,
        Integer height,
        String screenTarget,
        String imageUrl,
        String imageData,
        String controlKey,
        List<NotificationButton> buttons,
        List<Placement> placements,
        CustomTheme customTheme,
        Map<String, Integer> monitorMessageCounts,
        int messageCount
) {
    private static final TypeReference<Map<String, Object>> MAP_TYPE = new TypeReference<>() {};
    private static final Pattern GRID_POSITION_PATTERN = Pattern.compile("^grid:([^:]+):r(\\d+):c(\\d+)$", Pattern.CASE_INSENSITIVE);

    public static NotificationPayload fromMap(ObjectMapper mapper, Map<String, Object> message) throws Exception {
        int id = ((Number) message.get("id")).intValue();
        String type = stringValue(message.getOrDefault("type", message.getOrDefault("message_type", "INFO"))).toUpperCase();
        String title = stringValue(message.getOrDefault("title", type));
        boolean closableColumn = booleanValue(message.get("closable"));
        String mode = stringValue(message.get("mode"));

        Object bodyObject = message.get("body");
        Map<String, Object> structured = null;
        String fallbackText = null;

        if (bodyObject instanceof Map<?, ?> bodyMap) {
            structured = normalizeMap(bodyMap);
        } else if (bodyObject instanceof String bodyString) {
            fallbackText = bodyString;
            String trimmed = bodyString.trim();
            if (trimmed.startsWith("{") && mapper != null) {
                try {
                    structured = mapper.readValue(trimmed, MAP_TYPE);
                } catch (Exception ignored) {
                    structured = null;
                }
            }
        }

        String messageText = fallbackText != null ? fallbackText : "";
        String theme = null;
        String position = null;
        String layer = null;
        String screen = null;
        Integer width = null;
        Integer height = null;
        String imageUrl = null;
        String imageData = null;
        String controlKey = null;
        Boolean closableOverride = null;
        List<NotificationButton> buttons = new ArrayList<>();
        List<Placement> placements = new ArrayList<>();
        CustomTheme customTheme = null;
        Map<String, Integer> monitorCounts = new LinkedHashMap<>();
        int declaredMessageCount = 1;

        if (structured != null) {
            String structuredMode = stringValue(structured.get("mode"));
            if (structuredMode != null) {
                mode = structuredMode;
            }
            Map<String, Object> messageBlock = asMap(structured.get("message"));
            if (messageBlock != null) {
                String text = stringValue(messageBlock.get("text"));
                if (text != null) {
                    messageText = text;
                }
            }
            String directText = stringValue(structured.get("text"));
            if (directText != null) {
                messageText = directText;
            }

            Map<String, Object> appearance = asMap(structured.get("appearance"));
            if (appearance != null) {
                theme = stringValue(appearance.get("theme"));
                position = stringValue(appearance.get("position"));
                layer = stringValue(appearance.get("layer"));
                screen = stringValue(appearance.get("screen"));
                width = integerValue(appearance.get("width"));
                height = integerValue(appearance.get("height"));
                customTheme = parseCustomTheme(appearance.get("custom_theme"));
                placements = parsePlacements(appearance.get("grid_layout"));
            }

            imageUrl = stringValue(structured.get("image"));
            imageData = stringValue(structured.get("image_data"));

            Map<String, Object> behavior = asMap(structured.get("behavior"));
            if (behavior != null) {
                closableOverride = booleanValueNullable(behavior.get("closable"));
                controlKey = stringValue(behavior.get("manual_close_key"));
            }

            List<?> buttonsRaw = listValue(structured.get("buttons"));
            if (buttonsRaw != null) {
                for (Object entry : buttonsRaw) {
                    Map<String, Object> buttonMap = asMap(entry);
                    if (buttonMap == null) {
                        continue;
                    }
                    String label = stringValue(buttonMap.get("label"));
                    if (label == null || label.isBlank()) {
                        continue;
                    }
                    String href = stringValue(buttonMap.get("href"));
                    String actionName = stringValue(buttonMap.containsKey("action")
                            ? buttonMap.get("action")
                            : buttonMap.get("behavior"));
                    String styleName = stringValue(buttonMap.get("style"));
                    String command = stringValue(buttonMap.get("command"));
                    buttons.add(new NotificationButton(label, href, actionName, styleName, command));
                }
            }

            Map<String, Object> meta = asMap(structured.get("meta"));
            if (meta != null) {
                Integer messageCountValue = integerValue(meta.get("message_count"));
                if (messageCountValue != null && messageCountValue > 0) {
                    declaredMessageCount = messageCountValue;
                }
                Map<String, Object> monitorMeta = asMap(meta.get("monitor_message_counts"));
                if (monitorMeta != null) {
                    monitorCounts = parseMonitorCounts(monitorMeta);
                }
            }
        }

        if (messageText == null || messageText.isBlank()) {
            messageText = fallbackText != null ? fallbackText : "";
        }

        boolean closable = closableOverride != null ? closableOverride : closableColumn;
        String normalizedTheme = resolveTheme(theme, type);
        String normalizedPosition = (position != null && !position.isBlank()) ? position.toLowerCase(Locale.ROOT) : "top-right";
        String normalizedLayer = (layer != null && !layer.isBlank()) ? layer.toLowerCase() : "front";
        boolean alwaysOnTop = !"normal".equals(normalizedLayer);
        String normalizedScreen = (screen != null && !screen.isBlank()) ? screen : "auto";
        String normalizedImage = (imageUrl != null && !imageUrl.isBlank()) ? imageUrl : null;
        String normalizedImageData = (imageData != null && !imageData.isBlank()) ? imageData : null;
        String normalizedControlKey = (controlKey != null && !controlKey.isBlank()) ? controlKey : null;
        String normalizedMode = (mode != null && !mode.isBlank()) ? mode.toLowerCase(Locale.ROOT) : "custom";

        if (placements.isEmpty()) {
            Placement inferred = inferPlacementFromPosition(normalizedPosition, normalizedScreen);
            if (inferred != null) {
                placements = new ArrayList<>();
                placements.add(inferred);
            }
        }

        List<NotificationButton> safeButtons = Collections.unmodifiableList(buttons);
        List<Placement> safePlacements = placements.isEmpty()
                ? List.of(new Placement(normalizedScreen, 1, 0, 0))
                : Collections.unmodifiableList(placements);
        Map<String, Integer> safeMonitorCounts = monitorCounts.isEmpty()
                ? Map.of()
                : Collections.unmodifiableMap(monitorCounts);
        CustomTheme safeTheme = customTheme;

        return new NotificationPayload(
                id,
                normalizedMode,
                type,
                title != null && !title.isBlank() ? title : type,
                messageText,
                closable,
                normalizedTheme,
                normalizedPosition,
                alwaysOnTop,
                width,
                height,
                normalizedScreen,
                normalizedImage,
                normalizedImageData,
                normalizedControlKey,
                safeButtons,
                safePlacements,
                safeTheme,
                safeMonitorCounts,
                declaredMessageCount > 0 ? declaredMessageCount : 1
        );
    }

    public NotificationPayload withBaseUrl(String baseUrl) {
        if (baseUrl == null || baseUrl.isBlank()) {
            return this;
        }

        String resolvedImage = resolveAbsoluteUrl(baseUrl, imageUrl);
        List<NotificationButton> resolvedButtons = buttons;
        boolean buttonsChanged = false;
        if (!buttons.isEmpty()) {
            List<NotificationButton> remapped = new ArrayList<>(buttons.size());
            for (NotificationButton button : buttons) {
                String originalHref = button.href();
                String resolvedHref = resolveAbsoluteUrl(baseUrl, originalHref);
                if (!Objects.equals(originalHref, resolvedHref)) {
                    remapped.add(new NotificationButton(
                            button.label(),
                            resolvedHref,
                            button.action(),
                            button.style(),
                            button.command()
                    ));
                    buttonsChanged = true;
                } else {
                    remapped.add(button);
                }
            }
            if (buttonsChanged) {
                resolvedButtons = List.copyOf(remapped);
            }
        }

        if (!buttonsChanged && Objects.equals(resolvedImage, imageUrl)) {
            return this;
        }

        return new NotificationPayload(
                id,
                mode,
                type,
                title,
                message,
                closable,
                theme,
                position,
                alwaysOnTop,
                width,
                height,
                screenTarget,
                resolvedImage,
                imageData,
                controlKey,
                resolvedButtons,
                placements,
                customTheme,
                monitorMessageCounts,
                messageCount
        );
    }

    private static String resolveAbsoluteUrl(String baseUrl, String candidate) {
        if (candidate == null) {
            return null;
        }
        String trimmed = candidate.trim();
        if (trimmed.isEmpty()) {
            return candidate;
        }
        try {
            URI candidateUri = URI.create(trimmed);
            if (candidateUri.isAbsolute()) {
                return trimmed;
            }
        } catch (Exception ignored) {
            // Try to resolve using the base URL even if the raw value is not a valid absolute URI.
        }
        try {
            URI base = URI.create(baseUrl);
            URI root = base.resolve("/");
            URI resolved = root.resolve(trimmed);
            return resolved.toString();
        } catch (Exception ignored) {
            return candidate;
        }
    }

    private static String resolveTheme(String theme, String type) {
        if (theme != null && !theme.isBlank()) {
            return theme.toLowerCase();
        }
        return switch (type.toUpperCase()) {
            case "ERROR" -> "win-error";
            case "WARNING" -> "win-warning";
            default -> "win-info";
        };
    }

    private static Map<String, Object> normalizeMap(Map<?, ?> input) {
        Map<String, Object> result = new LinkedHashMap<>();
        for (Map.Entry<?, ?> entry : input.entrySet()) {
            result.put(String.valueOf(entry.getKey()), entry.getValue());
        }
        return result;
    }

    private static Map<String, Object> asMap(Object value) {
        if (value instanceof Map<?, ?> map) {
            return normalizeMap(map);
        }
        return null;
    }

    private static List<?> listValue(Object value) {
        if (value instanceof List<?> list) {
            return list;
        }
        return null;
    }

    private static String stringValue(Object value) {
        if (value == null) {
            return null;
        }
        String string = String.valueOf(value);
        return string != null ? string.trim() : null;
    }

    private static boolean booleanValue(Object value) {
        Boolean result = booleanValueNullable(value);
        return result != null && result;
    }

    private static Boolean booleanValueNullable(Object value) {
        if (value instanceof Boolean bool) {
            return bool;
        }
        if (value instanceof Number number) {
            return number.intValue() != 0;
        }
        if (value instanceof String string) {
            String normalized = string.trim().toLowerCase();
            if (normalized.isEmpty()) {
                return null;
            }
            return normalized.equals("1") || normalized.equals("true") || normalized.equals("yes");
        }
        return null;
    }

    private static Integer integerValue(Object value) {
        if (value instanceof Number number) {
            return number.intValue();
        }
        if (value instanceof String string) {
            try {
                return Integer.parseInt(string.trim());
            } catch (NumberFormatException ignored) {
                return null;
            }
        }
        return null;
    }

    private static List<Placement> parsePlacements(Object gridLayoutObject) {
        Map<String, Object> gridLayout = asMap(gridLayoutObject);
        if (gridLayout == null || gridLayout.isEmpty()) {
            return List.of();
        }
        List<Placement> placements = new ArrayList<>();
        for (Map.Entry<String, Object> entry : gridLayout.entrySet()) {
            String monitorId = entry.getKey();
            Map<String, Object> messages = asMap(entry.getValue());
            if (messages == null) {
                continue;
            }
            for (Map.Entry<String, Object> messageEntry : messages.entrySet()) {
                String key = messageEntry.getKey();
                int messageIndex;
                try {
                    messageIndex = Integer.parseInt(key);
                } catch (NumberFormatException ex) {
                    continue;
                }
                Map<String, Object> coords = asMap(messageEntry.getValue());
                if (coords == null) {
                    continue;
                }
                Integer row = integerValue(coords.get("row"));
                Integer col = integerValue(coords.get("col"));
                if (row == null || col == null) {
                    continue;
                }
                placements.add(new Placement(monitorId, messageIndex, Math.max(1, row), Math.max(1, col)));
            }
        }
        placements.sort((a, b) -> {
            int monitorCompare = a.monitorId().compareToIgnoreCase(b.monitorId());
            if (monitorCompare != 0) {
                return monitorCompare;
            }
            return Integer.compare(a.messageIndex(), b.messageIndex());
        });
        return placements;
    }

    private static CustomTheme parseCustomTheme(Object rawTheme) {
        Map<String, Object> theme = asMap(rawTheme);
        if (theme == null || theme.isEmpty()) {
            return null;
        }
        String background = normalizeColor(stringValue(theme.get("background")), "#101b33");
        String text = normalizeColor(stringValue(theme.get("text")), "#f8fafc");
        String accent = normalizeColor(stringValue(theme.get("accent")), "#60a5fa");
        String shape = normalizeShape(stringValue(theme.get("shape")));
        String borderStyle = normalizeBorderStyle(stringValue(theme.get("border_style")));
        int borderWidth = Math.max(0, Math.min(8, integerValue(theme.get("border_width")) != null
                ? Objects.requireNonNull(integerValue(theme.get("border_width")))
                : 0));
        String shadow = normalizeShadow(stringValue(theme.get("shadow")));
        CustomTheme.Gradient gradient = parseGradient(theme.get("gradient"), background, accent);
        return new CustomTheme(background, text, accent, shape, borderStyle, borderWidth, shadow, gradient);
    }

    private static CustomTheme.Gradient parseGradient(Object rawGradient, String fallbackStart, String fallbackEnd) {
        Map<String, Object> gradient = asMap(rawGradient);
        if (gradient == null || gradient.isEmpty()) {
            return new CustomTheme.Gradient("none", fallbackStart, fallbackEnd, 135);
        }
        String type = normalizeGradientType(stringValue(gradient.get("type")));
        String start = normalizeColor(stringValue(gradient.get("start")), fallbackStart);
        String end = normalizeColor(stringValue(gradient.get("end")), fallbackEnd);
        Integer angle = integerValue(gradient.get("angle"));
        int normalizedAngle = angle != null ? Math.max(0, Math.min(360, angle)) : 135;
        return new CustomTheme.Gradient(type, start, end, normalizedAngle);
    }

    private static String normalizeShape(String value) {
        if (value == null) {
            return "rounded";
        }
        return switch (value.toLowerCase(Locale.ROOT)) {
            case "square" -> "square";
            case "pill" -> "pill";
            case "circle" -> "circle";
            default -> "rounded";
        };
    }

    private static String normalizeBorderStyle(String value) {
        if (value == null) {
            return "none";
        }
        return switch (value.toLowerCase(Locale.ROOT)) {
            case "solid" -> "solid";
            case "dashed" -> "dashed";
            default -> "none";
        };
    }

    private static String normalizeShadow(String value) {
        if (value == null) {
            return "medium";
        }
        return switch (value.toLowerCase(Locale.ROOT)) {
            case "none" -> "none";
            case "soft" -> "soft";
            case "strong" -> "strong";
            default -> "medium";
        };
    }

    private static String normalizeGradientType(String value) {
        if (value == null) {
            return "none";
        }
        return switch (value.toLowerCase(Locale.ROOT)) {
            case "linear" -> "linear";
            case "radial" -> "radial";
            default -> "none";
        };
    }

    private static String normalizeColor(String value, String fallback) {
        String candidate = value != null ? value.trim() : "";
        if (candidate.matches("^#[0-9a-fA-F]{6}$")) {
            return candidate.toLowerCase(Locale.ROOT);
        }
        return fallback;
    }

    private static Map<String, Integer> parseMonitorCounts(Map<String, Object> monitorMeta) {
        Map<String, Integer> result = new LinkedHashMap<>();
        for (Map.Entry<String, Object> entry : monitorMeta.entrySet()) {
            Integer value = integerValue(entry.getValue());
            if (value == null || value <= 0) {
                continue;
            }
            result.put(entry.getKey(), Math.max(1, Math.min(8, value)));
        }
        return result;
    }

    private static Placement inferPlacementFromPosition(String position, String screen) {
        if (position == null) {
            return null;
        }
        Matcher matcher = GRID_POSITION_PATTERN.matcher(position);
        if (matcher.matches()) {
            String monitorId = matcher.group(1);
            int row = Integer.parseInt(matcher.group(2));
            int col = Integer.parseInt(matcher.group(3));
            return new Placement(monitorId, 1, Math.max(1, row), Math.max(1, col));
        }
        if (screen != null) {
            return new Placement(screen, 1, 0, 0);
        }
        return null;
    }

    public record Placement(String monitorId, int messageIndex, int row, int col) {
    }

    public record CustomTheme(String background,
                              String text,
                              String accent,
                              String shape,
                              String borderStyle,
                              int borderWidth,
                              String shadow,
                              Gradient gradient) {

        public record Gradient(String type, String start, String end, int angle) {
        }
    }
}
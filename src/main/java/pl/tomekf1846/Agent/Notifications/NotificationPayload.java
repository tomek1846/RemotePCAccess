package pl.tomekf1846.Agent.Notifications;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.util.ArrayList;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;

public record NotificationPayload(
        int id,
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
        String gradientStart,
        String gradientEnd,
        String controlKey,
        List<NotificationButton> buttons
) {
    private static final TypeReference<Map<String, Object>> MAP_TYPE = new TypeReference<>() {};

    public static NotificationPayload fromMap(ObjectMapper mapper, Map<String, Object> message) throws Exception {
        int id = ((Number) message.get("id")).intValue();
        String type = stringValue(message.getOrDefault("type", message.getOrDefault("message_type", "INFO"))).toUpperCase();
        String title = stringValue(message.getOrDefault("title", type));
        boolean closableColumn = booleanValue(message.get("closable"));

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
        String gradientStart = null;
        String gradientEnd = null;
        String controlKey = null;
        Boolean closableOverride = null;
        List<NotificationButton> buttons = new ArrayList<>();

        if (structured != null) {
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
                Map<String, Object> gradient = asMap(appearance.get("gradient"));
                if (gradient != null) {
                    gradientStart = stringValue(gradient.get("start"));
                    gradientEnd = stringValue(gradient.get("end"));
                }
            }

            imageUrl = stringValue(structured.get("image"));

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
                    String behaviorName = stringValue(buttonMap.get("behavior"));
                    String styleName = stringValue(buttonMap.get("style"));
                    buttons.add(new NotificationButton(label, href, behaviorName, styleName));
                }
            }
        }

        if (messageText == null || messageText.isBlank()) {
            messageText = fallbackText != null ? fallbackText : "";
        }

        boolean closable = closableOverride != null ? closableOverride : closableColumn;
        String normalizedTheme = resolveTheme(theme, type);
        String normalizedPosition = (position != null && !position.isBlank()) ? position.toLowerCase() : "top-right";
        String normalizedLayer = (layer != null && !layer.isBlank()) ? layer.toLowerCase() : "front";
        boolean alwaysOnTop = !"normal".equals(normalizedLayer);
        String normalizedScreen = (screen != null && !screen.isBlank()) ? screen : "auto";
        String normalizedImage = (imageUrl != null && !imageUrl.isBlank()) ? imageUrl : null;
        String normalizedGradientStart = normalizeColor(gradientStart);
        String normalizedGradientEnd = normalizeColor(gradientEnd);
        String normalizedControlKey = (controlKey != null && !controlKey.isBlank()) ? controlKey : null;

        return new NotificationPayload(
                id,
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
                normalizedGradientStart,
                normalizedGradientEnd,
                normalizedControlKey,
                Collections.unmodifiableList(buttons)
        );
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

    private static String normalizeColor(String color) {
        if (color == null) {
            return null;
        }
        String trimmed = color.trim();
        if (trimmed.matches("^#[0-9a-fA-F]{6}$")) {
            return trimmed.toLowerCase();
        }
        return null;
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
}
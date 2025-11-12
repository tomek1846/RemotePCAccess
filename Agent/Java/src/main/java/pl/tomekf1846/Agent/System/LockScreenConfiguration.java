package pl.tomekf1846.Agent.System;

import java.util.ArrayList;
import java.util.Collections;
import java.util.HashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;

public final class LockScreenConfiguration {
    private static final String DEFAULT_MESSAGE = "Komputer został zablokowany przez Administratora";

    private final String message;
    private final List<String> lines;
    private final String textColor;
    private final int messageFontSize;
    private final int lineFontSize;
    private final Background background;
    private final ImageDefinition image;

    private LockScreenConfiguration(String message,
                                    List<String> lines,
                                    String textColor,
                                    int messageFontSize,
                                    int lineFontSize,
                                    Background background,
                                    ImageDefinition image) {
        this.message = message;
        this.lines = Collections.unmodifiableList(new ArrayList<>(lines));
        this.textColor = textColor;
        this.messageFontSize = messageFontSize;
        this.lineFontSize = lineFontSize;
        this.background = background;
        this.image = image;
    }

    public String getMessage() {
        return message;
    }

    public List<String> getLines() {
        return lines;
    }

    public String getTextColor() {
        return textColor;
    }

    public int getMessageFontSize() {
        return messageFontSize;
    }

    public int getLineFontSize() {
        return lineFontSize;
    }

    public Background getBackground() {
        return background;
    }

    public ImageDefinition getImage() {
        return image;
    }

    public Map<String, Object> toMap() {
        Map<String, Object> map = new HashMap<>();
        map.put("message", message);
        map.put("lines", new ArrayList<>(lines));
        map.put("text_color", textColor);
        map.put("message_font_size", messageFontSize);
        map.put("line_font_size", lineFontSize);
        map.put("background", background.toMap());
        if (image != null) {
            map.put("image", image.toMap());
        }
        return map;
    }

    public static LockScreenConfiguration defaultConfiguration() {
        return fromPayload(Collections.emptyMap());
    }

    public static LockScreenConfiguration fromPayload(Map<String, Object> payload) {
        Map<String, Object> data = payload != null ? payload : Collections.emptyMap();
        String rawMessage = sanitizeText(data.get("message"), DEFAULT_MESSAGE, 240);
        List<String> parsedLines = parseLines(data.get("lines"));
        String textColor = normalizeColor(data.get("text_color"), "#111827");
        int messageFontSize = sanitizeFontSize(data.get("message_font_size"), 42, 16, 120);
        int lineFontSize = sanitizeFontSize(data.get("line_font_size"), 24, 10, 72);

        Background background = Background.fromPayload(asMap(data.get("background")));
        ImageDefinition image = ImageDefinition.fromPayload(asMap(data.get("image")));

        return new LockScreenConfiguration(rawMessage, parsedLines, textColor, messageFontSize, lineFontSize, background, image);
    }

    private static Map<String, Object> asMap(Object value) {
        if (value instanceof Map<?, ?> map) {
            @SuppressWarnings("unchecked")
            Map<String, Object> converted = (Map<String, Object>) map;
            return converted;
        }
        return Collections.emptyMap();
    }

    private static String sanitizeText(Object value, String fallback, int limit) {
        if (value instanceof String text) {
            String trimmed = text.trim();
            if (!trimmed.isEmpty()) {
                if (trimmed.length() > limit) {
                    return trimmed.substring(0, limit);
                }
                return trimmed;
            }
        }
        return fallback;
    }

    private static List<String> parseLines(Object value) {
        List<String> result = new ArrayList<>();
        if (value instanceof Iterable<?> iterable) {
            for (Object item : iterable) {
                if (result.size() >= 6) {
                    break;
                }
                if (item instanceof String text) {
                    String trimmed = text.trim();
                    if (!trimmed.isEmpty()) {
                        result.add(trimmed.length() > 200 ? trimmed.substring(0, 200) : trimmed);
                    }
                }
            }
        }
        return result;
    }

    private static String normalizeColor(Object value, String fallback) {
        if (value instanceof String text) {
            String trimmed = text.trim();
            if (!trimmed.isEmpty()) {
                String normalized = trimmed.toLowerCase(Locale.ROOT);
                if (normalized.matches("#?[0-9a-f]{6}")) {
                    return normalized.startsWith("#") ? normalized : "#" + normalized;
                }
                if (normalized.matches("#?[0-9a-f]{3}")) {
                    return normalized.startsWith("#") ? normalized : "#" + normalized;
                }
            }
        }
        return fallback;
    }

    private static int sanitizeFontSize(Object value, int fallback, int min, int max) {
        int lowerBound = Math.max(1, min);
        int upperBound = Math.max(lowerBound, max);
        int candidate = fallback;

        if (value instanceof Number number) {
            candidate = Math.round(number.floatValue());
        } else if (value instanceof String text) {
            String trimmed = text.trim();
            if (trimmed.isEmpty()) {
                return clamp(fallback, lowerBound, upperBound);
            }
            try {
                candidate = Math.round(Float.parseFloat(trimmed));
            } catch (NumberFormatException ex) {
                return clamp(fallback, lowerBound, upperBound);
            }
        } else {
            return clamp(fallback, lowerBound, upperBound);
        }

        return clamp(candidate, lowerBound, upperBound);
    }

    private static int clamp(int value, int min, int max) {
        if (value < min) {
            return min;
        }
        if (value > max) {
            return max;
        }
        return value;
    }

    public static final class Background {
        private final String mode;
        private final String color;
        private final Gradient gradient;
        private final int opacity;

        private Background(String mode, String color, Gradient gradient, int opacity) {
            this.mode = mode;
            this.color = color;
            this.gradient = gradient;
            this.opacity = opacity;
        }

        public String getMode() {
            return mode;
        }

        public String getColor() {
            return color;
        }

        public Gradient getGradient() {
            return gradient;
        }

        public int getOpacity() {
            return opacity;
        }

        public Map<String, Object> toMap() {
            Map<String, Object> map = new HashMap<>();
            map.put("mode", mode);
            map.put("color", color);
            map.put("opacity", opacity);
            if (gradient != null) {
                map.put("gradient", gradient.toMap());
            }
            return map;
        }

        private static Background fromPayload(Map<String, Object> payload) {
            Map<String, Object> data = payload != null ? payload : Collections.emptyMap();
            String mode = sanitizeMode(data.get("mode"));
            String color = normalizeColor(data.get("color"), "#ffffff");
            Gradient gradient = Gradient.fromPayload(asMap(data.get("gradient")), color);
            int opacity = sanitizeOpacity(data.get("opacity"));
            return new Background(mode, color, gradient, opacity);
        }

        private static String sanitizeMode(Object value) {
            if (value instanceof String text) {
                String normalized = text.trim().toLowerCase(Locale.ROOT);
                if (normalized.equals("gradient")) {
                    return "gradient";
                }
            }
            return "solid";
        }

        private static int sanitizeOpacity(Object value) {
            int candidate;
            if (value instanceof Number number) {
                candidate = Math.round(number.floatValue());
            } else if (value instanceof String text) {
                String trimmed = text.trim();
                if (trimmed.isEmpty()) {
                    return 100;
                }
                try {
                    candidate = Math.round(Float.parseFloat(trimmed));
                } catch (NumberFormatException ex) {
                    return 100;
                }
            } else {
                return 100;
            }

            if (candidate < 0) {
                return 0;
            }
            if (candidate > 100) {
                return 100;
            }
            return candidate;
        }
    }

    public static final class Gradient {
        private final String type;
        private final String start;
        private final String end;
        private final int angle;

        private Gradient(String type, String start, String end, int angle) {
            this.type = type;
            this.start = start;
            this.end = end;
            this.angle = angle;
        }

        public String getType() {
            return type;
        }

        public String getStart() {
            return start;
        }

        public String getEnd() {
            return end;
        }

        public int getAngle() {
            return angle;
        }

        public Map<String, Object> toMap() {
            Map<String, Object> map = new HashMap<>();
            map.put("type", type);
            map.put("start", start);
            map.put("end", end);
            map.put("angle", angle);
            return map;
        }

        private static Gradient fromPayload(Map<String, Object> payload, String fallbackColor) {
            Map<String, Object> data = payload != null ? payload : Collections.emptyMap();
            String type = sanitizeType(data.get("type"));
            String start = normalizeColor(data.get("start"), fallbackColor);
            String end = normalizeColor(data.get("end"), start);
            int angle = sanitizeAngle(data.get("angle"));
            if (type.equals("linear")) {
                return new Gradient(type, start, end, angle);
            }
            return new Gradient("radial", start, end, angle);
        }

        private static String sanitizeType(Object value) {
            if (value instanceof String text) {
                String normalized = text.trim().toLowerCase(Locale.ROOT);
                if (normalized.equals("radial")) {
                    return "radial";
                }
            }
            return "linear";
        }

        private static int sanitizeAngle(Object value) {
            if (value instanceof Number number) {
                return ((int) Math.round(number.doubleValue())) % 360;
            }
            if (value instanceof String text && !text.isBlank()) {
                try {
                    return Integer.parseInt(text.trim()) % 360;
                } catch (NumberFormatException ignored) {
                    return 135;
                }
            }
            return 135;
        }
    }

    public static final class ImageDefinition {
        private final String mode;
        private final String dataUri;
        private final String url;

        private ImageDefinition(String mode, String dataUri, String url) {
            this.mode = mode;
            this.dataUri = dataUri;
            this.url = url;
        }

        public String getMode() {
            return mode;
        }

        public String getDataUri() {
            return dataUri;
        }

        public String getUrl() {
            return url;
        }

        public Map<String, Object> toMap() {
            Map<String, Object> map = new HashMap<>();
            map.put("mode", mode);
            if (mode.equals("upload") && dataUri != null) {
                map.put("data_uri", dataUri);
            }
            if (mode.equals("url") && url != null) {
                map.put("url", url);
            }
            return map;
        }

        private static ImageDefinition fromPayload(Map<String, Object> payload) {
            if (payload.isEmpty()) {
                return null;
            }
            Object modeRaw = payload.get("mode");
            String mode = (modeRaw instanceof String text) ? text.trim().toLowerCase(Locale.ROOT) : "none";
            if (mode.equals("upload")) {
                Object dataUriRaw = payload.get("data_uri");
                if (dataUriRaw instanceof String dataUri) {
                    String trimmed = dataUri.trim();
                    if (!trimmed.isEmpty()) {
                        return new ImageDefinition("upload", trimmed, null);
                    }
                }
            } else if (mode.equals("url")) {
                Object urlRaw = payload.get("url");
                if (urlRaw instanceof String url) {
                    String trimmed = url.trim();
                    if (!trimmed.isEmpty()) {
                        return new ImageDefinition("url", null, trimmed);
                    }
                }
            }
            return null;
        }
    }
}

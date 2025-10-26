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
    private final Background background;
    private final ImageDefinition image;

    private LockScreenConfiguration(String message,
                                    List<String> lines,
                                    String textColor,
                                    Background background,
                                    ImageDefinition image) {
        this.message = message;
        this.lines = Collections.unmodifiableList(new ArrayList<>(lines));
        this.textColor = textColor;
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

        Background background = Background.fromPayload(asMap(data.get("background")));
        ImageDefinition image = ImageDefinition.fromPayload(asMap(data.get("image")));

        return new LockScreenConfiguration(rawMessage, parsedLines, textColor, background, image);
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

    public static final class Background {
        private final String mode;
        private final String color;
        private final Gradient gradient;
        private final double opacity;

        private Background(String mode, String color, Gradient gradient, double opacity) {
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

        public double getOpacity() {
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
            double opacity = sanitizeOpacity(data.get("opacity"));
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

        private static double sanitizeOpacity(Object value) {
            double fallback = 1.0;
            double candidate;
            if (value instanceof Number number) {
                candidate = number.doubleValue();
            } else if (value instanceof String text && !text.isBlank()) {
                try {
                    candidate = Double.parseDouble(text.trim());
                } catch (NumberFormatException ignored) {
                    return fallback;
                }
            } else {
                return fallback;
            }

            if (Double.isFinite(candidate)) {
                if (candidate > 1.0) {
                    candidate = candidate / 100.0;
                }
                if (candidate < 0.0) {
                    candidate = 0.0;
                }
                if (candidate > 1.0) {
                    candidate = 1.0;
                }
                return candidate;
            }

            return fallback;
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

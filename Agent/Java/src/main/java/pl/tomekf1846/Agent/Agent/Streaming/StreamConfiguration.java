package pl.tomekf1846.Agent.Agent.Streaming;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import org.jetbrains.annotations.NotNull;
import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.awt.Dimension;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Map;
import java.util.Objects;

/**
 * Represents the runtime configuration of the FFmpeg based desktop stream.
 */
public record StreamConfiguration(Dimension targetResolution, int targetFps, String videoBitrate, String serverAddress,
                                  int serverPort, int screenId, Path configFile) {

    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final String CONFIG_FILE_NAME = "stream_config.json";
    private static final int DEFAULT_WIDTH = 1920;
    private static final int DEFAULT_HEIGHT = 1080;
    private static final int DEFAULT_FPS = 60;
    private static final String DEFAULT_BITRATE = "6M";
    private static final int DEFAULT_PORT = 5000;
    private static final int DEFAULT_SCREEN_ID = 0;

    public StreamConfiguration(Dimension targetResolution,
                               int targetFps,
                               String videoBitrate,
                               String serverAddress,
                               int serverPort,
                               int screenId,
                               Path configFile) {
        this.targetResolution = Objects.requireNonNull(targetResolution, "targetResolution");
        this.targetFps = targetFps;
        this.videoBitrate = Objects.requireNonNull(videoBitrate, "videoBitrate");
        this.serverAddress = Objects.requireNonNull(serverAddress, "serverAddress");
        this.serverPort = serverPort;
        this.screenId = screenId;
        this.configFile = Objects.requireNonNull(configFile, "configFile");
    }

    /**
     * Loads the configuration from disk if present, otherwise falls back to defaults.
     *
     * @param apiBaseUrl API base URL used to derive the default server address when no configuration is provided.
     * @return resolved configuration.
     */
    public static StreamConfiguration loadOrDefaults(String apiBaseUrl) {
        Path configPath = AgentDirectories.resolveBaseDir().resolve(CONFIG_FILE_NAME);
        StreamConfiguration defaults = defaults(apiBaseUrl, configPath);
        if (!Files.isRegularFile(configPath)) {
            return defaults;
        }
        try {
            byte[] raw = Files.readAllBytes(configPath);
            if (raw.length == 0) {
                return defaults;
            }
            Map<String, Object> payload = MAPPER.readValue(raw, new TypeReference<>() {
            });
            return merge(payload, defaults);
        } catch (Exception error) {
            AgentLogger.log(LogCategory.WARNING,
                    "Failed to load stream configuration – using defaults: " + error.getMessage());
            return defaults;
        }
    }

    private static StreamConfiguration defaults(String apiBaseUrl, Path configPath) {
        String host = "127.0.0.1";
        if (apiBaseUrl != null && !apiBaseUrl.isBlank()) {
            try {
                String normalized = getString(apiBaseUrl);
                if (!normalized.isBlank()) {
                    host = normalized;
                }
            } catch (Exception ignored) {
                /* Keep default host. */
            }
        }
        Dimension resolution = new Dimension(DEFAULT_WIDTH, DEFAULT_HEIGHT);
        return new StreamConfiguration(resolution, DEFAULT_FPS, DEFAULT_BITRATE, host, DEFAULT_PORT,
                DEFAULT_SCREEN_ID, configPath);
    }

    private static @NotNull String getString(String apiBaseUrl) {
        String normalized = apiBaseUrl.trim();
        int schemeIndex = normalized.indexOf("//");
        if (schemeIndex >= 0) {
            normalized = normalized.substring(schemeIndex + 2);
        }
        int slashIndex = normalized.indexOf('/');
        if (slashIndex >= 0) {
            normalized = normalized.substring(0, slashIndex);
        }
        int colonIndex = normalized.indexOf(':');
        if (colonIndex >= 0) {
            normalized = normalized.substring(0, colonIndex);
        }
        return normalized;
    }

    private static StreamConfiguration merge(Map<String, Object> payload, StreamConfiguration defaults) {
        Dimension resolution = parseResolution(payload, defaults.targetResolution);
        int fps = parseInt(payload.get("fps"), defaults.targetFps);
        String bitrate = parseBitrate(payload.get("bitrate"), defaults.videoBitrate);
        String server = parseServer(payload.get("server_ip"), defaults.serverAddress);
        int port = parseInt(payload.get("port"), defaults.serverPort);
        int screenId = parseInt(payload.get("screen_id"), defaults.screenId);
        return new StreamConfiguration(resolution, fps, bitrate, server, port, screenId, defaults.configFile);
    }

    private static Dimension parseResolution(Map<String, Object> payload, Dimension fallback) {
        if (payload == null) {
            return fallback;
        }
        Object widthObj = payload.get("width");
        Object heightObj = payload.get("height");
        int width = parseInt(widthObj, fallback.width);
        int height = parseInt(heightObj, fallback.height);
        if (width <= 0) {
            width = fallback.width;
        }
        if (height <= 0) {
            height = fallback.height;
        }
        return new Dimension(width, height);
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

    private static String parseBitrate(Object value, String fallback) {
        if (value instanceof Number number) {
            int numeric = number.intValue();
            if (numeric <= 0) {
                return fallback;
            }
            if (numeric % 1_000_000 == 0) {
                return (numeric / 1_000_000) + "M";
            }
            return numeric + "k";
        }
        if (value instanceof String string) {
            String normalized = string.trim();
            if (!normalized.isEmpty()) {
                return normalized;
            }
        }
        return fallback;
    }

    private static String parseServer(Object value, String fallback) {
        if (value instanceof String string) {
            String normalized = string.trim();
            if (!normalized.isEmpty()) {
                return normalized;
            }
        }
        return fallback;
    }

    @Override
    public Dimension targetResolution() {
        return new Dimension(targetResolution);
    }

}

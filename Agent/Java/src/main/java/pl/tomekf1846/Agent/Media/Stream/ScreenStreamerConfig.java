package pl.tomekf1846.Agent.Media.Stream;

import java.time.Duration;
import java.util.Objects;

public record ScreenStreamerConfig(
        Duration requestTimeout,
        Duration metadataRefreshInterval,
        Duration uploadRetryDelay,
        int targetFps,
        int maxFrameWidth,
        int maxFrameHeight,
        int maxSimultaneousStreams,
        float jpegQuality
) {

    public static ScreenStreamerConfig defaults() {
        return new ScreenStreamerConfig(
                Duration.ofSeconds(8),
                Duration.ofSeconds(30),
                Duration.ofSeconds(2),
                30,
                1920,
                1080,
                2,
                0.82f
        );
    }

    public ScreenStreamerConfig {
        Objects.requireNonNull(requestTimeout, "requestTimeout");
        Objects.requireNonNull(metadataRefreshInterval, "metadataRefreshInterval");
        Objects.requireNonNull(uploadRetryDelay, "uploadRetryDelay");
        if (targetFps <= 0) {
            throw new IllegalArgumentException("targetFps must be positive");
        }
        if (maxFrameWidth <= 0 || maxFrameHeight <= 0) {
            throw new IllegalArgumentException("Frame dimensions must be positive");
        }
        if (maxSimultaneousStreams <= 0) {
            throw new IllegalArgumentException("maxSimultaneousStreams must be positive");
        }
        if (jpegQuality <= 0 || jpegQuality > 1) {
            throw new IllegalArgumentException("jpegQuality must be between 0 and 1");
        }
    }
}

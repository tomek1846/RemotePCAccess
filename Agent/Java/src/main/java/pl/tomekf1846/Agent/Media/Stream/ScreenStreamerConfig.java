package pl.tomekf1846.Agent.Media.Stream;

import java.time.Duration;
import java.util.Objects;

public record ScreenStreamerConfig(
        Duration requestTimeout,
        Duration metadataRefreshInterval,
        Duration offerRetryInterval,
        Duration answerPollInterval,
        Duration remoteIcePollInterval,
        Duration iceGatherTimeout,
        Duration iceSilenceTimeout,
        int targetFps,
        int maxFrameWidth,
        int maxFrameHeight,
        int maxSimultaneousStreams
) {

    public static ScreenStreamerConfig defaults() {
        return new ScreenStreamerConfig(
                Duration.ofSeconds(8),
                Duration.ofSeconds(30),
                Duration.ofSeconds(10),
                Duration.ofSeconds(2),
                Duration.ofSeconds(3),
                Duration.ofSeconds(12),
                Duration.ofSeconds(3),
                60,
                2560,
                1440,
                1
        );
    }

    public ScreenStreamerConfig {
        Objects.requireNonNull(requestTimeout, "requestTimeout");
        Objects.requireNonNull(metadataRefreshInterval, "metadataRefreshInterval");
        Objects.requireNonNull(offerRetryInterval, "offerRetryInterval");
        Objects.requireNonNull(answerPollInterval, "answerPollInterval");
        Objects.requireNonNull(remoteIcePollInterval, "remoteIcePollInterval");
        Objects.requireNonNull(iceGatherTimeout, "iceGatherTimeout");
        Objects.requireNonNull(iceSilenceTimeout, "iceSilenceTimeout");
        if (targetFps <= 0) {
            throw new IllegalArgumentException("targetFps must be positive");
        }
        if (maxFrameWidth <= 0 || maxFrameHeight <= 0) {
            throw new IllegalArgumentException("Frame dimensions must be positive");
        }
        if (maxSimultaneousStreams <= 0) {
            throw new IllegalArgumentException("maxSimultaneousStreams must be positive");
        }
    }
}

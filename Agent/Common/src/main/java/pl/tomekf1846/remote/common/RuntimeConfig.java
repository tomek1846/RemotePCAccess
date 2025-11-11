package pl.tomekf1846.remote.common;

import java.nio.file.Path;
import java.time.Duration;
import java.util.Objects;
import java.util.Optional;

/**
 * Shared runtime configuration used by every subproject.
 */
public final class RuntimeConfig {
    private final String environment;
    private final Path workDirectory;
    private final Duration heartbeatInterval;

    private RuntimeConfig(Builder builder) {
        this.environment = Objects.requireNonNull(builder.environment, "environment");
        this.workDirectory = Objects.requireNonNull(builder.workDirectory, "workDirectory");
        this.heartbeatInterval = Optional.ofNullable(builder.heartbeatInterval).orElse(Duration.ofSeconds(10));
    }

    public String getEnvironment() {
        return environment;
    }

    public Path getWorkDirectory() {
        return workDirectory;
    }

    public Duration getHeartbeatInterval() {
        return heartbeatInterval;
    }

    @Override
    public String toString() {
        return "RuntimeConfig{" +
            "environment='" + environment + '\'' +
            ", workDirectory=" + workDirectory +
            ", heartbeatInterval=" + heartbeatInterval +
            '}';
    }

    public static Builder builder() {
        return new Builder();
    }

    public static final class Builder {
        private String environment = "production";
        private Path workDirectory = Path.of(".");
        private Duration heartbeatInterval;

        private Builder() {
        }

        public Builder environment(String environment) {
            this.environment = environment;
            return this;
        }

        public Builder workDirectory(Path workDirectory) {
            this.workDirectory = workDirectory;
            return this;
        }

        public Builder heartbeatInterval(Duration heartbeatInterval) {
            this.heartbeatInterval = heartbeatInterval;
            return this;
        }

        public RuntimeConfig build() {
            return new RuntimeConfig(this);
        }
    }
}

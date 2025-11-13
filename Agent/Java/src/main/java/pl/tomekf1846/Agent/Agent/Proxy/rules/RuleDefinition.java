package pl.tomekf1846.Agent.Agent.Proxy.rules;

import org.jetbrains.annotations.NotNull;

import java.util.Objects;

public record RuleDefinition(RuleType type, String pattern) {
    public RuleDefinition(RuleType type, String pattern) {
        this.type = Objects.requireNonNull(type, "type");
        this.pattern = Objects.requireNonNull(pattern, "pattern").trim();
        if (this.pattern.isEmpty()) {
            throw new IllegalArgumentException("Empty rule pattern");
        }
    }

    @Override
    public @NotNull String toString() {
        return type + ":" + pattern;
    }
}

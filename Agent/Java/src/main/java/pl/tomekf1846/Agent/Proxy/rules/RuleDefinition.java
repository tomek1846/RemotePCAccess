package pl.tomekf1846.Agent.Proxy.rules;

import java.util.Objects;

public final class RuleDefinition {
    private final RuleType type;
    private final String pattern;

    public RuleDefinition(RuleType type, String pattern) {
        this.type = Objects.requireNonNull(type, "type");
        this.pattern = Objects.requireNonNull(pattern, "pattern").trim();
        if (this.pattern.isEmpty()) {
            throw new IllegalArgumentException("Empty rule pattern");
        }
    }

    public RuleType type() {
        return type;
    }

    public String pattern() {
        return pattern;
    }

    @Override
    public String toString() {
        return type + ":" + pattern;
    }
}

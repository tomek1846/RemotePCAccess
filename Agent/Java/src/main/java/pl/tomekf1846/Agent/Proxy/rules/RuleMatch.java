package pl.tomekf1846.Agent.Proxy.rules;

import java.util.Objects;

public final class RuleMatch {
    private final RuleDefinition rule;
    private final String reason;

    public RuleMatch(RuleDefinition rule, String reason) {
        this.rule = Objects.requireNonNull(rule, "rule");
        this.reason = Objects.requireNonNull(reason, "reason");
    }

    public RuleDefinition rule() {
        return rule;
    }

    public String reason() {
        return reason;
    }
}

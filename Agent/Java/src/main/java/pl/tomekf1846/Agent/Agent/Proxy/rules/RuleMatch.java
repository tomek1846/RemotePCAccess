package pl.tomekf1846.Agent.Agent.Proxy.rules;

import java.util.Objects;

public record RuleMatch(RuleDefinition rule, String reason) {
    public RuleMatch(RuleDefinition rule, String reason) {
        this.rule = Objects.requireNonNull(rule, "rule");
        this.reason = Objects.requireNonNull(reason, "reason");
    }
}

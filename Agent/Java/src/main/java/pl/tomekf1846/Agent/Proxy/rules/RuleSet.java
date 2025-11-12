package pl.tomekf1846.Agent.Proxy.rules;

import java.util.ArrayList;
import java.util.Collection;
import java.util.Collections;
import java.util.List;
import java.util.Objects;

public final class RuleSet {
    private final List<RuleDefinition> blocked;
    private final List<String> whitelist;
    private final String modeName;
    private final String note;

    public RuleSet(String modeName, Collection<RuleDefinition> blocked, Collection<String> whitelist, String note) {
        this.modeName = modeName;
        this.blocked = List.copyOf(blocked == null ? List.of() : new ArrayList<>(blocked));
        this.whitelist = List.copyOf(whitelist == null ? List.of() : sanitize(whitelist));
        this.note = note;
    }

    private static List<String> sanitize(Collection<String> raw) {
        List<String> sanitized = new ArrayList<>(raw.size());
        for (String entry : raw) {
            if (entry == null) {
                continue;
            }
            String normalized = entry.trim();
            if (!normalized.isEmpty()) {
                sanitized.add(normalized);
            }
        }
        return sanitized;
    }

    public static RuleSet empty() {
        return new RuleSet(null, Collections.emptyList(), Collections.emptyList(), null);
    }

    public List<RuleDefinition> blocked() {
        return blocked;
    }

    public List<String> whitelist() {
        return whitelist;
    }

    public String modeName() {
        return modeName;
    }

    public String note() {
        return note;
    }

    public RuleSet merge(RuleSet other) {
        Objects.requireNonNull(other, "other");
        List<RuleDefinition> mergedBlocked = new ArrayList<>(blocked.size() + other.blocked.size());
        mergedBlocked.addAll(blocked);
        mergedBlocked.addAll(other.blocked);

        List<String> mergedWhitelist = new ArrayList<>(whitelist.size() + other.whitelist.size());
        mergedWhitelist.addAll(whitelist);
        mergedWhitelist.addAll(other.whitelist);

        String description = other.note != null ? other.note : note;
        return new RuleSet(modeName != null ? modeName : other.modeName, mergedBlocked, mergedWhitelist, description);
    }

    public static RuleSet of(String mode, Collection<RuleDefinition> blocked, Collection<String> whitelist, String note) {
        return new RuleSet(mode, blocked, whitelist, note);
    }

    @Override
    public String toString() {
        return "RuleSet{" +
                "mode='" + modeName + '\'' +
                ", blocked=" + blocked.size() +
                ", whitelist=" + whitelist.size() +
                (note != null ? ", note='" + note + '\'' : "") +
                '}';
    }
}

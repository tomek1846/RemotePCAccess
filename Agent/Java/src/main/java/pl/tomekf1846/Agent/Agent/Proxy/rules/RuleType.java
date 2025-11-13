package pl.tomekf1846.Agent.Agent.Proxy.rules;

public enum RuleType {
    DOMAIN,
    WILDCARD,
    URL_REGEX;

    public static RuleType fromWireName(String name) {
        if (name == null) {
            throw new IllegalArgumentException("Rule type is null");
        }
        return switch (name.toLowerCase()) {
            case "domain" -> DOMAIN;
            case "wildcard" -> WILDCARD;
            case "url_regex" -> URL_REGEX;
            default -> throw new IllegalArgumentException("Unknown rule type: " + name);
        };
    }
}

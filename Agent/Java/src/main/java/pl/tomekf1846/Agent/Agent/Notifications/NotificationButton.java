package pl.tomekf1846.Agent.Agent.Notifications;

import java.util.Locale;

public record NotificationButton(String label,
                                  String href,
                                  String action,
                                  String style,
                                  String command) {

    public enum Action {
        LINK,
        DISMISS,
        NOOP,
        CMD,
        SHUTDOWN
    }

    public Action actionType() {
        if (action == null || action.isBlank()) {
            return Action.LINK;
        }
        return switch (action.trim().toLowerCase(Locale.ROOT)) {
            case "dismiss", "close" -> Action.DISMISS;
            case "noop", "none" -> Action.NOOP;
            case "cmd", "command" -> Action.CMD;
            case "shutdown" -> Action.SHUTDOWN;
            default -> Action.LINK;
        };
    }

    public String normalizedStyle() {
        return switch (style == null ? "primary" : style.toLowerCase(Locale.ROOT)) {
            case "ghost" -> "ghost";
            case "danger" -> "danger";
            case "info" -> "info";
            default -> "primary";
        };
    }
}

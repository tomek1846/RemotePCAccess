package pl.tomekf1846.Agent.Notifications;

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

    public boolean opensLink() {
        return href != null && !href.isBlank() && actionType() == Action.LINK;
    }

    public boolean runsCommand() {
        return actionType() == Action.CMD && command != null && !command.isBlank();
    }

    public boolean requestsShutdown() {
        return actionType() == Action.SHUTDOWN;
    }

    public boolean dismissesWindow() {
        return actionType() == Action.DISMISS;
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
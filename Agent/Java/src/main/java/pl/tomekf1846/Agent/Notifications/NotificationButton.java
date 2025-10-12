package pl.tomekf1846.Agent.Notifications;

public record NotificationButton(String label, String href, String behavior, String style) {
    public boolean opensLink() {
        return href != null && !href.isBlank() && "link".equalsIgnoreCase(behavior);
    }

    public String normalizedStyle() {
        return switch (style == null ? "primary" : style.toLowerCase()) {
            case "ghost" -> "ghost";
            case "danger" -> "danger";
            default -> "primary";
        };
    }
}
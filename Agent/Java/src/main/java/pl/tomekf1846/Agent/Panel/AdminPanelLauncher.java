package pl.tomekf1846.Agent.Panel;

/**
 * Entrypoint responsible for showing the admin panel window when the agent is
 * started with the {@code panel} argument.
 */
public final class AdminPanelLauncher {
    private static final String PANEL_URL = resolvePanelUrl();

    private AdminPanelLauncher() {
    }

    public static void launchStandalone() {
        PanelAuthenticator authenticator = new PanelAuthenticator();
        if (!authenticator.authenticateWithWindowsHello()) {
            return;
        }
        AdminPanelWindow window = new AdminPanelWindow(PANEL_URL);
        window.showAndWait();
    }

    private static String resolvePanelUrl() {
        String override = System.getProperty("remoteaccesor.panel.url");
        if (override != null && !override.isBlank()) {
            return override;
        }

        return System.getProperty("remoteaccesor.panel.url", PanelConfig.DEFAULT_PANEL_URL);
    }
}

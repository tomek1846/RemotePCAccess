package pl.tomekf1846.Agent.Panel;

/**
 * Entrypoint responsible for showing the admin panel window when the agent is
 * started with the {@code panel} argument.
 */
public final class AdminPanelLauncher {
    private static final String PANEL_URL = System.getProperty(
            "systeminfo.panel.url",
            PanelConfig.DEFAULT_PANEL_URL
    );

    private AdminPanelLauncher() {
    }

    public static void launchStandalone() {
        PanelAuthenticator authenticator = new PanelAuthenticator(PANEL_URL);
        if (!authenticator.authenticateWithWindowsHello()) {
            return;
        }
        AdminPanelWindow window = new AdminPanelWindow(PANEL_URL);
        window.showAndWait();
    }
}

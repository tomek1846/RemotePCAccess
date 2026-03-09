package pl.tomekf1846.Agent.Panel.APP;

import pl.tomekf1846.Agent.Panel.UI.Window.AdminPanelWindow;
import pl.tomekf1846.Agent.Panel.Config.PanelConfig;

/**
 * Entrypoint responsible for showing the admin panel window when the agent is
 * started with the {@code panel} argument.
 */
public final class AdminPanelLauncher {
    private static final String PANEL_URL = resolvePanelUrl();

    private AdminPanelLauncher() {
    }

    public static void launchStandalone() {
        AdminPanelWindow window = new AdminPanelWindow(PANEL_URL);
        window.showAndWait();
    }

    private static String resolvePanelUrl() {
        String override = System.getProperty("remoteaccessor.panel.url");
        if (override != null && !override.isBlank()) {
            return override;
        }

        return System.getProperty("remoteaccessor.panel.url", PanelConfig.DEFAULT_PANEL_URL);
    }
}

package pl.tomekf1846.Agent.Panel.APP;

/**
 * Separate entry point used when launching the admin panel in a dedicated JVM
 * with dynamically downloaded dependencies.
 */
public final class PanelEntryPoint {
    private PanelEntryPoint() {
    }

    public static void main(String[] args) {
        AdminPanelLauncher.launchStandalone();
    }
}

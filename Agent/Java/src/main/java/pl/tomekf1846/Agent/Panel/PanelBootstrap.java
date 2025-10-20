package pl.tomekf1846.Agent.Panel;

/**
 * Bootstraps the admin panel runtime. The previous implementation downloaded
 * JavaFX modules on demand; the panel now relies on the lightweight JCEF
 * runtime which is fetched lazily by the Chromium initialiser. As a result the
 * bootstrapper only needs to ensure the browser cache directories exist and
 * delegate to the main launcher.
 */
public final class PanelBootstrap {
    private PanelBootstrap() {
    }

    public static void launchStandalone(String[] args) {
        PanelWebCache.installPersistentCache();
        AdminPanelLauncher.launchStandalone();
    }
}

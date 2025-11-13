package pl.tomekf1846.Agent.Panel.Startup;

import pl.tomekf1846.Agent.Panel.APP.AdminPanelLauncher;
import pl.tomekf1846.Agent.Panel.WEB.Cache.PanelWebCache;
import pl.tomekf1846.Agent.Agent.Runtime.LibraryBootstrapper;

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

    public static void launchStandalone() {
        LibraryBootstrapper.ensureBaseLibraries();
        PanelWebCache.installPersistentCache();
        AdminPanelLauncher.launchStandalone();
    }
}

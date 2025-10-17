package pl.tomekf1846.Agent.Panel;

import java.nio.file.Path;

/**
 * Utility for resolving directories used by the admin panel runtime. All
 * folders are grouped under a single base directory so that caches and
 * downloaded libraries are easy to locate and clean up.
 */
final class PanelDirectories {
    private static final String WINDOWS_BASE = "SysInfo";
    private static final String UNIX_BASE = ".sysinfo";
    private static final String LIB_DIR = "panel-libs";
    private static final String WEB_CACHE_DIR = "panel-webcache";
    private static final String WEB_DATA_DIR = "panel-webdata";

    private PanelDirectories() {
    }

    static Path resolveBaseDir() {
        String appData = System.getenv("APPDATA");
        if (appData != null && !appData.isBlank()) {
            return Path.of(appData, WINDOWS_BASE);
        }
        String userHome = System.getProperty("user.home", ".");
        return Path.of(userHome, UNIX_BASE);
    }

    static Path resolveLibraryCacheDir() {
        return resolveBaseDir().resolve(LIB_DIR);
    }

    static Path resolveWebCacheDir() {
        return resolveBaseDir().resolve(WEB_CACHE_DIR);
    }

    static Path resolveWebDataDir() {
        return resolveBaseDir().resolve(WEB_DATA_DIR);
    }
}

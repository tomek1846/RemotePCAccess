package pl.tomekf1846.Agent.Panel.Config;

import pl.tomekf1846.Agent.AgentDirectories;

import java.nio.file.Files;
import java.nio.file.Path;

/**
 * Utility for resolving directories used by the admin panel runtime. All
 * folders are grouped under a single base directory so that caches and
 * downloaded libraries are easy to locate and clean up.
 */
public final class PanelDirectories {
    private static final String PANEL_DIR = "Panel";
    private static final String PANEL_LIB_SUBDIR = "Panel";
    private static final String PANEL_WEB_CACHE = "webcache";
    private static final String PANEL_WEB_DATA = "webdata";

    private PanelDirectories() {
    }

    static Path resolveBaseDir() {
        return ensureDirectory(AgentDirectories.resolveBaseDir().resolve(PANEL_DIR));
    }

    public static Path resolveLibraryCacheDir() {
        Path libraries = ensureDirectory(AgentDirectories.resolveLibrariesDir());
        return ensureDirectory(libraries.resolve(PANEL_LIB_SUBDIR));
    }

    public static Path resolveWebCacheDir() {
        return ensureDirectory(resolveBaseDir().resolve(PANEL_WEB_CACHE));
    }

    public static Path resolveWebDataDir() {
        return ensureDirectory(resolveBaseDir().resolve(PANEL_WEB_DATA));
    }

    public static Path resolveConfigDir() {
        return resolveBaseDir();
    }

    private static Path ensureDirectory(Path path) {
        try {
            Files.createDirectories(path);
            return path;
        } catch (Exception e) {
            throw new IllegalStateException("Nie udało się utworzyć katalogu panelu: " + path, e);
        }
    }
}

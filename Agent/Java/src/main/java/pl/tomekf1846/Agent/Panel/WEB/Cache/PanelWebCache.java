package pl.tomekf1846.Agent.Panel.WEB.Cache;


import pl.tomekf1846.Agent.Panel.Config.PanelDirectories;
import pl.tomekf1846.Agent.Panel.System.PanelFeatureToggles;

import static pl.tomekf1846.Agent.Panel.System.PanelFeatureToggles.Flag.PERSISTENT_CACHE;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Ensures that directories used by the embedded Chromium runtime exist. Native
 * binaries provided by JCEF as well as persistent browser state (cookies,
 * cache, preferences) are stored in these folders and shared between agent
 * launches so that the main application archive can remain lightweight.
 */
public final class PanelWebCache {
    private static final AtomicBoolean CACHE_INITIALIZED = new AtomicBoolean(false);

    private PanelWebCache() {
    }

    public static void installPersistentCache() {
        if (!PanelFeatureToggles.isEnabled(PERSISTENT_CACHE)) {
            return;
        }
        if (CACHE_INITIALIZED.compareAndSet(false, true)) {
            ensureDirectory(PanelDirectories.resolveLibraryCacheDir());
            ensureDirectory(PanelDirectories.resolveWebCacheDir());
            ensureDirectory(PanelDirectories.resolveWebDataDir());
        }
    }

    public static Path resolveBrowserCacheDir() {
        return PanelDirectories.resolveWebCacheDir();
    }

    private static void ensureDirectory(Path path) {
        Objects.requireNonNull(path, "path");
        try {
            Files.createDirectories(path);
        } catch (IOException e) {
            System.err.println("[Panel] Nie udało się przygotować katalogu panelu: " + e.getMessage());
        }
    }
}

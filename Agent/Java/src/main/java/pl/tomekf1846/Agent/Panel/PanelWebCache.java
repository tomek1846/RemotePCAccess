package pl.tomekf1846.Agent.Panel;

import javafx.scene.web.WebEngine;

import java.io.IOException;
import java.net.CookieHandler;
import java.net.CookieManager;
import java.net.CookiePolicy;
import java.net.ResponseCache;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Configures persistent caching for resources used by the embedded web view.
 * The cache is shared between application runs so that stylesheets, fonts and
 * other static assets are only downloaded once when possible.
 */
final class PanelWebCache {
    private static final long DEFAULT_MAX_SIZE = resolveMaxSize();

    private static final AtomicBoolean CACHE_INITIALIZED = new AtomicBoolean(false);

    private PanelWebCache() {
    }

    static void installPersistentCache() {
        if (!CACHE_INITIALIZED.compareAndSet(false, true)) {
            return;
        }

        Path cacheDir = PanelDirectories.resolveWebCacheDir();
        Path dataDir = PanelDirectories.resolveWebDataDir();
        try {
            Files.createDirectories(cacheDir);
            Files.createDirectories(dataDir);
        } catch (IOException e) {
            System.err.println("[Panel] Nie udało się utworzyć katalogów pamięci podręcznej: " + e.getMessage());
            CACHE_INITIALIZED.set(false);
            return;
        }

        ResponseCache delegate = ResponseCache.getDefault();
        try {
            ResponseCache.setDefault(new WebResourceCache(cacheDir, DEFAULT_MAX_SIZE, delegate));
        } catch (IllegalArgumentException | SecurityException e) {
            System.err.println("[Panel] Nie udało się zainicjalizować pamięci podręcznej zasobów: " + e.getMessage());
            CACHE_INITIALIZED.set(false);
            return;
        }

        CookieManager cookieManager = new CookieManager(
                new PersistentCookieStore(dataDir.resolve("cookies.store")),
                CookiePolicy.ACCEPT_ALL
        );
        CookieHandler.setDefault(cookieManager);

        System.setProperty("com.sun.webkit.network.diskCache.enabled", "true");
        System.setProperty("com.sun.webkit.network.diskCache.maxsize", Long.toString(DEFAULT_MAX_SIZE));
        System.setProperty("com.sun.webkit.network.cookie.persistent", "true");
    }

    static void prepareWebEngine(WebEngine engine) {
        Objects.requireNonNull(engine, "engine");
        Path dataDir = PanelDirectories.resolveWebDataDir();
        try {
            Files.createDirectories(dataDir);
            engine.setUserDataDirectory(dataDir.toFile());
        } catch (IOException e) {
            System.err.println("[Panel] Nie udało się przygotować katalogu danych przeglądarki: " + e.getMessage());
        } catch (SecurityException e) {
            System.err.println("[Panel] Brak uprawnień do zapisu danych przeglądarki: " + e.getMessage());
        }
    }

    private static long resolveMaxSize() {
        String override = System.getProperty("remoteaccesor.panel.webcache.maxBytes");
        if (override != null && !override.isBlank()) {
            try {
                return Long.parseLong(override.trim());
            } catch (NumberFormatException ignored) {
                /* Fall back to legacy configuration handling below. */
            }
        }

        return Long.getLong("remoteaccesor.panel.webcache.maxBytes", 200L * 1024 * 1024);
    }
}

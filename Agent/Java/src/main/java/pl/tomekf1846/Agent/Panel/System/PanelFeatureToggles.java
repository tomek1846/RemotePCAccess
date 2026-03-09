package pl.tomekf1846.Agent.Panel.System;

import com.sun.jna.Platform;
import com.sun.jna.platform.win32.Advapi32Util;
import com.sun.jna.platform.win32.WinReg;

import java.util.EnumMap;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.concurrent.TimeUnit;

/**
 * Reads feature toggles for the admin panel UI from the Windows registry. Values live under
 * {@code HKEY_CURRENT_USER\Software\RemoteAccessor\Panel} and default to enabled when missing. Toggles are cached for a
 * short amount of time to avoid hammering the registry.
 */
public final class PanelFeatureToggles {

    private static final String REGISTRY_PATH = "Software\\RemoteAccessor\\Panel";
    private static final long CACHE_TTL_MILLIS = TimeUnit.SECONDS.toMillis(20);

    private static volatile Map<Flag, Boolean> cachedValues = Map.of();
    private static volatile long cacheExpiryMillis;

    private PanelFeatureToggles() {
    }

    public static boolean isEnabled(Flag flag) {
        Objects.requireNonNull(flag, "flag");
        Boolean override = readSystemOverride(flag);
        if (override != null) {
            return override;
        }

        Map<Flag, Boolean> snapshot = cachedValues;
        long now = System.currentTimeMillis();
        if (now >= cacheExpiryMillis || snapshot.isEmpty()) {
            synchronized (PanelFeatureToggles.class) {
                if (now >= cacheExpiryMillis || cachedValues.isEmpty()) {
                    cachedValues = loadRegistryValues();
                    cacheExpiryMillis = now + CACHE_TTL_MILLIS;
                }
                snapshot = cachedValues;
            }
        }
        return snapshot.getOrDefault(flag, Boolean.TRUE);
    }

    private static Map<Flag, Boolean> loadRegistryValues() {
        Map<Flag, Boolean> values = new EnumMap<>(Flag.class);
        for (Flag flag : Flag.values()) {
            values.put(flag, readRegistryFlag(flag));
        }
        return values;
    }

    private static boolean readRegistryFlag(Flag flag) {
        if (!Platform.isWindows()) {
            return true;
        }

        try {
            if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, REGISTRY_PATH)) {
                return true;
            }
            if (!Advapi32Util.registryValueExists(WinReg.HKEY_CURRENT_USER, REGISTRY_PATH, flag.registryValue())) {
                return true;
            }
            try {
                int numeric = Advapi32Util.registryGetIntValue(WinReg.HKEY_CURRENT_USER, REGISTRY_PATH,
                        flag.registryValue());
                return numeric != 0;
            } catch (RuntimeException numericFailure) {
                String text = Advapi32Util.registryGetStringValue(WinReg.HKEY_CURRENT_USER, REGISTRY_PATH,
                        flag.registryValue());
                return parseBoolean(text);
            }
        } catch (RuntimeException e) {
            return true;
        }
    }

    private static Boolean readSystemOverride(Flag flag) {
        String property = System.getProperty("remoteaccessor.panel.flag." + flag.registryValue());
        if (property != null) {
            return parseBoolean(property);
        }
        String envName = "REMOTEACCESOR_PANEL_FLAG_" + flag.registryValue().toUpperCase(Locale.ROOT);
        String envValue = System.getenv(envName);
        if (envValue != null && !envValue.isBlank()) {
            return parseBoolean(envValue);
        }
        return null;
    }

    private static boolean parseBoolean(String value) {
        if (value == null) {
            return true;
        }
        String normalized = value.trim().toLowerCase(Locale.ROOT);
        if (normalized.isEmpty()) {
            return true;
        }
        return switch (normalized) {
            case "0", "false", "off", "no", "disabled" -> false;
            default -> true;
        };
    }

    static void resetForTests() {
        cachedValues = Map.of();
        cacheExpiryMillis = 0L;
    }

    public enum Flag {
        IDENTITY_HEADERS("IdentityHeaders"),
        PERSIST_PANEL_TOKEN("PersistPanelToken"),
        PERSISTENT_CACHE("PersistentCache"),
        ENVIRONMENT_SNAPSHOT("EnvironmentSnapshot"),
        SPLASH_SCREEN("SplashScreen"),
        THEME_WATCHER("ThemeWatcher"),
        CONNECTIVITY_WATCHER("ConnectivityWatcher"),
        OFFLINE_OVERLAY("OfflineOverlay");

        private final String registryValue;

        Flag(String registryValue) {
            this.registryValue = registryValue;
        }

        public String registryValue() {
            return registryValue;
        }
    }
}

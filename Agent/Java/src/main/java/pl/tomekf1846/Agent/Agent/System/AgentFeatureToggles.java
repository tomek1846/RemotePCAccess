package pl.tomekf1846.Agent.Agent.System;

import com.sun.jna.Platform;
import com.sun.jna.platform.win32.Advapi32Util;
import com.sun.jna.platform.win32.WinReg;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.util.EnumMap;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.concurrent.TimeUnit;

/**
 * Reads agent feature toggles from the Windows registry. Each toggle is stored as a DWORD (1 = enabled, 0 = disabled)
 * under {@code HKEY_CURRENT_USER\Software\RemoteAccessor\Agent}. When the registry is unavailable (non-Windows
 * systems or missing keys), all flags default to enabled to preserve the historical behaviour of the agent.
 * <p>
 * Values can be overridden for troubleshooting by using system properties in the form
 * {@code remoteaccessor.agent.flag.<ValueName>} where {@code <ValueName>} matches the registry value. Setting the
 * property to {@code 0}, {@code false}, {@code off} or {@code no} disables the feature, any other value enables it.
 */
public final class AgentFeatureToggles {

    private static final String REGISTRY_PATH = "Software\\RemoteAccessor\\Agent";
    private static final long CACHE_TTL_MILLIS = TimeUnit.SECONDS.toMillis(20);

    private static volatile Map<Flag, Boolean> cachedValues = Map.of();
    private static volatile long cacheExpiryMillis;

    private AgentFeatureToggles() {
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
            synchronized (AgentFeatureToggles.class) {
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
                if (text == null) {
                    return true;
                }
                return parseBoolean(text);
            }
        } catch (RuntimeException e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się odczytać ustawienia " + flag.registryValue() + ": " + e.getMessage());
            return true;
        }
    }

    private static Boolean readSystemOverride(Flag flag) {
        String property = System.getProperty("remoteaccessor.agent.flag." + flag.registryValue());
        if (property != null) {
            return parseBoolean(property);
        }
        String envName = "REMOTEACCESOR_AGENT_FLAG_" + flag.registryValue().toUpperCase(Locale.ROOT);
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
        SCREEN_STREAMING("EnableScreenStreaming"),
        WEB_FILTERING("EnableWebFiltering"),
        REMOTE_RESTART("EnableRemoteRestart"),
        REMOTE_SHUTDOWN("EnableRemoteShutdown"),
        REMOTE_KILL_PROCESS("EnableKillProcess"),
        REMOTE_STATUS_REFRESH("EnableStatusRefresh"),
        REMOTE_HARDWARE_REFRESH("EnableHardwareRefresh"),
        REMOTE_LOCATION_REFRESH("EnableLocationRefresh"),
        REQUEST_ELEVATION("EnableRequestElevation"),
        CLOSE_NOTIFICATION("EnableCloseNotification"),
        CONFIGURE_AUTOSTART("EnableConfigureAutostart"),
        RUN_POWERSHELL("EnableRemoteShell"),
        LOGOUT_USER("EnableLogoutUser"),
        LOGIN_USER("EnableLoginUser"),
        WAKE_REMOTE_COMPUTER("EnableWakeOnLan"),
        REMOTE_PERFORMANCE_REFRESH("EnablePerformanceRefresh"),
        REMOTE_NETWORK_MAP("EnableNetworkMap"),
        LOCK_MOUSE("EnableLockMouse"),
        UNLOCK_MOUSE("EnableUnlockMouse"),
        LOCK_KEYBOARD("EnableLockKeyboard"),
        UNLOCK_KEYBOARD("EnableUnlockKeyboard"),
        LOCK_COMPUTER("EnableLockComputer"),
        UNLOCK_COMPUTER("EnableUnlockComputer"),
        APPLY_AGENT_UPDATE("EnableAgentUpdates"),
        FILE_LIST("EnableFileList"),
        FILE_DELETE("EnableFileDelete"),
        FILE_RENAME("EnableFileRename"),
        FILE_DOWNLOAD("EnableFileDownload"),
        FILE_UPLOAD("EnableFileUpload"),
        FILE_PREVIEW("EnableFilePreview"),
        FILE_CREATE_DIRECTORY("EnableFileCreateDirectory"),
        FILE_SAVE_TEXT("EnableFileSaveText");

        private final String registryValue;

        Flag(String registryValue) {
            this.registryValue = registryValue;
        }

        public String registryValue() {
            return registryValue;
        }
    }
}

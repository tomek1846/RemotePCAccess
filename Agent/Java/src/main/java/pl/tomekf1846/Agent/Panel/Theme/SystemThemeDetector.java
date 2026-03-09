package pl.tomekf1846.Agent.Panel.Theme;

import com.sun.jna.Platform;
import com.sun.jna.platform.win32.Advapi32Util;
import com.sun.jna.platform.win32.WinReg;

import java.util.Locale;

/**
 * Utility responsible for detecting the preferred system theme so that the
 * admin panel can mirror the appearance of the operating system.
 */
public final class SystemThemeDetector {
    private static final String WINDOWS_THEME_REG_PATH =
            "Software\\Microsoft\\Windows\\CurrentVersion\\Themes\\Personalize";
    private static final String WINDOWS_THEME_VALUE = "AppsUseLightTheme";

    private SystemThemeDetector() {
    }

    public static SystemTheme detectTheme() {
        String override = System.getProperty("remoteaccessor.panel.theme");
        if (override == null || override.isBlank()) {
            override = System.getProperty("remoteaccessor.panel.theme");
        }
        if (override != null && !override.isBlank()) {
            return parseOverride(override);
        }

        if (Platform.isWindows()) {
            SystemTheme theme = detectWindowsTheme();
            if (theme != null) {
                return theme;
            }
        }

        return SystemTheme.DARK;
    }

    public static boolean supportsAutomaticSwitching() {
        return Platform.isWindows();
    }

    private static SystemTheme parseOverride(String override) {
        String normalized = override.trim().toLowerCase(Locale.ROOT);
        return switch (normalized) {
            case "light", "jasny" -> SystemTheme.LIGHT;
            default -> SystemTheme.DARK;
        };
    }

    private static SystemTheme detectWindowsTheme() {
        try {
            int value = Advapi32Util.registryGetIntValue(
                    WinReg.HKEY_CURRENT_USER,
                    WINDOWS_THEME_REG_PATH,
                    WINDOWS_THEME_VALUE
            );
            return value == 0 ? SystemTheme.DARK : SystemTheme.LIGHT;
        } catch (RuntimeException | UnsatisfiedLinkError ex) {
            return null;
        }
    }
}

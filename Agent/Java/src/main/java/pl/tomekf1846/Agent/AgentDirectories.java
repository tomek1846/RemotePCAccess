package pl.tomekf1846.Agent;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Objects;

public final class AgentDirectories {
    private static final String WINDOWS_BASE = "RemoteAccesor";
    private static final String UNIX_BASE = ".remoteaccesor";
    private static final String LIBRARIES_DIR = "Libraries";
    private static final String LOGS_DIR = "Logs";
    private static final String CRASH_REPORTS_DIR = "Crash-Reports";
    private static final String CONFIG_DIR = "Config";
    private static final String AGENTS_DIR = "Agents";
    private static final String UPDATES_DIR = "Updates";
    private static final String LATEST_LOG_NAME = "latest.log";

    private AgentDirectories() {
    }

    public static Path resolveBaseDir() {
        String appData = System.getenv("APPDATA");
        if (appData != null && !appData.isBlank()) {
            return Path.of(appData, WINDOWS_BASE);
        }
        String userHome = System.getProperty("user.home", ".");
        return Path.of(userHome, UNIX_BASE);
    }

    public static Path resolveLibrariesDir() {
        return resolveBaseDir().resolve(LIBRARIES_DIR);
    }

    public static Path resolveLogsDir() {
        return resolveBaseDir().resolve(LOGS_DIR);
    }

    public static Path resolveCrashReportsDir() {
        return resolveBaseDir().resolve(CRASH_REPORTS_DIR);
    }

    public static Path resolveConfigDir() {
        return resolveBaseDir().resolve(CONFIG_DIR);
    }

    public static Path resolveAgentsDir() {
        return resolveBaseDir().resolve(AGENTS_DIR);
    }

    public static Path resolveUpdatesDir() {
        return resolveBaseDir().resolve(UPDATES_DIR);
    }

    public static Path resolveLatestLogFile() {
        return resolveLogsDir().resolve(LATEST_LOG_NAME);
    }

    public static void ensureStructure() throws IOException {
        Path baseDir = resolveBaseDir();
        Files.createDirectories(baseDir);
        Files.createDirectories(resolveLibrariesDir());
        Files.createDirectories(resolveLogsDir());
        Files.createDirectories(resolveCrashReportsDir());
        Files.createDirectories(resolveConfigDir());
        Files.createDirectories(resolveAgentsDir());
        Files.createDirectories(resolveUpdatesDir());
    }

    public static Path ensureSubDirectory(Path parent, String name) throws IOException {
        Objects.requireNonNull(parent, "parent");
        Objects.requireNonNull(name, "name");
        Path dir = parent.resolve(name);
        Files.createDirectories(dir);
        return dir;
    }
}

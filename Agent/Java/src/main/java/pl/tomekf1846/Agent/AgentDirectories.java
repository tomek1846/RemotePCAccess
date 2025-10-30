package pl.tomekf1846.Agent;

import java.io.IOException;
import java.nio.file.DirectoryStream;
import java.nio.file.FileVisitResult;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.SimpleFileVisitor;
import java.nio.file.StandardCopyOption;
import java.nio.file.attribute.BasicFileAttributes;
import java.util.Objects;

public final class AgentDirectories {
    private static final String WINDOWS_BASE = "RemoteAccesor";
    private static final String UNIX_BASE = ".remoteaccesor";
    private static final String LIBRARIES_DIR = "Libraries";
    private static final String LOGS_DIR = "Logs";
    private static final String CRASH_REPORTS_DIR = "Crash-Reports";
    private static final String CONFIG_DIR = "Config";
    private static final String AGENTS_DIR = "Agents";
    private static final String AGENTS_JAR_DIR = "JAR";
    private static final String AGENTS_WINDOWS_DIR = "WINDOWS";
    private static final String AGENTS_WINDOWS_ALL_DIR = "ALL";
    private static final String LEGACY_AGENTS_EXE_DIR = "EXE";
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
        Files.createDirectories(resolveAgentsJarDir());
        Files.createDirectories(resolveAgentsWindowsDir());
        Files.createDirectories(resolveAgentsWindowsAllDir());
        Files.createDirectories(resolveUpdatesDir());
        migrateLegacyExeDirectory();
    }

    public static Path ensureSubDirectory(Path parent, String name) throws IOException {
        Objects.requireNonNull(parent, "parent");
        Objects.requireNonNull(name, "name");
        Path dir = parent.resolve(name);
        Files.createDirectories(dir);
        return dir;
    }

    public static Path resolveAgentsJarDir() {
        return resolveAgentsDir().resolve(AGENTS_JAR_DIR);
    }

    public static Path resolveAgentsWindowsDir() {
        return resolveAgentsDir().resolve(AGENTS_WINDOWS_DIR);
    }

    public static Path resolveAgentsWindowsAllDir() {
        return resolveAgentsWindowsDir().resolve(AGENTS_WINDOWS_ALL_DIR);
    }

    private static void migrateLegacyExeDirectory() throws IOException {
        Path legacyExeDir = resolveAgentsDir().resolve(LEGACY_AGENTS_EXE_DIR);
        if (!Files.isDirectory(legacyExeDir)) {
            return;
        }

        Path windowsAllDir = resolveAgentsWindowsAllDir();
        Files.createDirectories(windowsAllDir);

        try (DirectoryStream<Path> entries = Files.newDirectoryStream(legacyExeDir)) {
            for (Path entry : entries) {
                Path target = windowsAllDir.resolve(entry.getFileName());
                try {
                    Files.move(entry, target, StandardCopyOption.REPLACE_EXISTING);
                } catch (IOException ignored) {
                    // If moving fails we try to continue with the next file and
                    // clean up the legacy directory afterwards.
                }
            }
        }

        try {
            deleteRecursively(legacyExeDir);
        } catch (IOException ignored) {
            // Best-effort cleanup of the old structure.
        }
    }

    private static void deleteRecursively(Path root) throws IOException {
        if (root == null || Files.notExists(root)) {
            return;
        }

        Files.walkFileTree(root, new SimpleFileVisitor<>() {
            @Override
            public FileVisitResult visitFile(Path file, BasicFileAttributes attrs) throws IOException {
                Files.deleteIfExists(file);
                return FileVisitResult.CONTINUE;
            }

            @Override
            public FileVisitResult postVisitDirectory(Path dir, IOException exc) throws IOException {
                if (exc != null) {
                    throw exc;
                }
                Files.deleteIfExists(dir);
                return FileVisitResult.CONTINUE;
            }
        });
    }
}

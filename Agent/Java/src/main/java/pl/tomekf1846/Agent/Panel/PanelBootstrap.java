package pl.tomekf1846.Agent.Panel;

import java.io.BufferedInputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URI;
import java.net.URISyntaxException;
import java.net.URL;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.Paths;
import java.nio.file.StandardCopyOption;
import java.time.Duration;
import java.util.ArrayList;
import java.util.Collection;
import java.util.Collections;
import java.util.List;
import java.util.Locale;
import java.util.Objects;
import java.util.StringJoiner;

/**
 * Bootstraps the admin panel runtime when the agent is launched with the
 * {@code panel} argument. The panel requires JavaFX binaries which weigh over
 * 100 MB when bundled directly in the agent archive. To keep the agent small,
 * the dependencies are downloaded on demand and cached locally.
 */
public final class PanelBootstrap {
    private static final String MAVEN_BASE = "https://repo1.maven.org/maven2";
    private static final String JAVAFX_GROUP = "org.openjfx";
    private static final String JAVAFX_VERSION = System.getProperty(
            "systeminfo.panel.javafx.version",
            "17.0.10"
    );
    private static final List<JavaFxModule> JAVAFX_MODULES = List.of(
            new JavaFxModule("javafx.base", "javafx-base"),
            new JavaFxModule("javafx.controls", "javafx-controls"),
            new JavaFxModule("javafx.web", "javafx-web"),
            new JavaFxModule("javafx.swing", "javafx-swing"),
            new JavaFxModule("javafx.graphics", "javafx-graphics"),
            new JavaFxModule("javafx.media", "javafx-media")
    );
    private static final List<String> REQUIRED_JAVAFX_CLASSES = List.of(
            "javafx.application.Platform",
            "javafx.scene.Scene",
            "javafx.embed.swing.JFXPanel",
            "javafx.scene.web.WebView",
            "javafx.scene.media.Media"
    );

    private PanelBootstrap() {
    }

    public static void launchStandalone(String[] args) {
        boolean exploded = isRunningFromExplodedClasses();
        boolean hasJavaFx = hasJavaFxOnClasspath();
        if (exploded && hasJavaFx) {
            // Running from IDE or exploded build where dependencies are already
            // provided by the build tool. No bootstrapping required.
            AdminPanelLauncher.launchStandalone();
            return;
        }
        if (exploded) {
            System.out.println("[Panel] Nie znaleziono bibliotek JavaFX na classpath. Pobieram brakujące moduły...");
        }

        Platform platform = Platform.detect();
        if (platform == Platform.UNSUPPORTED) {
            System.err.println("[Panel] Niewspierany system operacyjny do automatycznego pobierania JavaFX.");
            System.err.println("[Panel] Upewnij się, że wymagane biblioteki JavaFX znajdują się na classpath.");
            if (!hasJavaFx) {
                throw new IllegalStateException("Brak bibliotek JavaFX w classpath oraz brak możliwości automatycznego pobrania.");
            }
            AdminPanelLauncher.launchStandalone();
            return;
        }

        try {
            Path cacheDir = resolveCacheDir();
            Files.createDirectories(cacheDir);
            System.out.println("[Panel] Katalog pamięci podręcznej bibliotek: " + cacheDir);

            List<Path> modulePaths = ensureDependencies(platform, cacheDir);
            launchPanelProcess(modulePaths);
        } catch (Exception e) {
            throw new IllegalStateException("Nie udało się przygotować panelu administracyjnego", e);
        }
    }

    private static boolean isRunningFromExplodedClasses() {
        try {
            URI codeSource = PanelBootstrap.class.getProtectionDomain().getCodeSource().getLocation().toURI();
            Path path = Paths.get(codeSource);
            return Files.isDirectory(path);
        } catch (URISyntaxException e) {
            return false;
        }
    }

    private static Path resolveCacheDir() {
        String appData = System.getenv("APPDATA");
        if (appData != null && !appData.isBlank()) {
            return Path.of(appData, "SysInfo", "panel-libs");
        }
        String userHome = System.getProperty("user.home", ".");
        return Path.of(userHome, ".sysinfo", "panel-libs");
    }

    private static List<Path> ensureDependencies(Platform platform, Path cacheDir) throws IOException {
        List<MavenArtifact> artifacts = platformArtifacts(platform);
        List<Path> modulePaths = new ArrayList<>(artifacts.size());
        for (MavenArtifact artifact : artifacts) {
            Path target = cacheDir.resolve(artifact.fileName());
            if (Files.exists(target)) {
                System.out.println("[Panel] Wykorzystanie lokalnej biblioteki: " + target.getFileName());
            } else {
                downloadWithProgress(artifact, target);
            }
            modulePaths.add(target.toAbsolutePath());
        }
        return modulePaths;
    }

    private static void downloadWithProgress(MavenArtifact artifact, Path target) throws IOException {
        URL url = artifact.url();
        System.out.println("[Panel] Pobieranie " + url);
        HttpURLConnection connection = (HttpURLConnection) url.openConnection();
        connection.setConnectTimeout((int) Duration.ofSeconds(20).toMillis());
        connection.setReadTimeout((int) Duration.ofSeconds(60).toMillis());
        connection.setRequestProperty("User-Agent", "SysInfo-Agent");
        try {
            int status = connection.getResponseCode();
            if (status >= 400) {
                throw new IOException("Błąd HTTP " + status + " podczas pobierania " + url);
            }
            long contentLength = connection.getContentLengthLong();
            if (contentLength <= 0) {
                System.out.println("[Panel] Rozmiar pliku nieznany, pobieranie bez informacji o postępie.");
            } else {
                System.out.println("[Panel] Rozmiar pliku: " + formatSize(contentLength));
            }

            Path tempFile = target.resolveSibling(target.getFileName() + ".part");
            Files.createDirectories(tempFile.getParent());

            try (InputStream raw = new BufferedInputStream(connection.getInputStream());
                 OutputStream out = Files.newOutputStream(tempFile)) {
                byte[] buffer = new byte[8192];
                long downloaded = 0;
                long lastReportedPercent = -1;
                int read;
                while ((read = raw.read(buffer)) != -1) {
                    out.write(buffer, 0, read);
                    downloaded += read;
                    if (contentLength > 0) {
                        long percent = downloaded * 100 / contentLength;
                        if (percent != lastReportedPercent) {
                            System.out.printf(Locale.ROOT, "[Panel] Postęp %s: %d%%%n", target.getFileName(), percent);
                            lastReportedPercent = percent;
                        }
                    } else {
                        System.out.printf(Locale.ROOT, "[Panel] Pobrano %s z %s%n", formatSize(downloaded), target.getFileName());
                    }
                }
            }

            Files.move(tempFile, target, StandardCopyOption.REPLACE_EXISTING);
            System.out.println("[Panel] Zapisano " + target.getFileName());
        } finally {
            connection.disconnect();
        }
    }

    private static String formatSize(long bytes) {
        if (bytes <= 0) {
            return "0 B";
        }
        String[] units = {"B", "KB", "MB", "GB"};
        double size = bytes;
        int unitIndex = 0;
        while (size >= 1024 && unitIndex < units.length - 1) {
            size /= 1024;
            unitIndex++;
        }
        return String.format(Locale.ROOT, "%.1f %s", size, units[unitIndex]);
    }

    private static List<MavenArtifact> platformArtifacts(Platform platform) {
        String classifier = platform.classifier;
        if (classifier == null) {
            return Collections.emptyList();
        }
        List<MavenArtifact> artifacts = new ArrayList<>();
        for (JavaFxModule module : JAVAFX_MODULES) {
            artifacts.add(new MavenArtifact(JAVAFX_GROUP, module.artifactId(), JAVAFX_VERSION, classifier));
        }
        return artifacts;
    }

    private static void launchPanelProcess(List<Path> modulePaths) throws IOException, InterruptedException {
        Path javaBinary = resolveJavaBinary();
        StringJoiner modulePathJoiner = new StringJoiner(System.getProperty("path.separator"));
        modulePaths.stream()
                .map(Path::toAbsolutePath)
                .map(Path::toString)
                .forEach(modulePathJoiner::add);

        String classPath = System.getProperty("java.class.path");
        List<String> command = new ArrayList<>();
        command.add(javaBinary.toString());
        collectForwardedProperties().forEach(command::add);
        if (modulePaths.isEmpty()) {
            System.err.println("[Panel] Brak pobranych bibliotek JavaFX. Uruchamiam panel w aktualnym procesie.");
            AdminPanelLauncher.launchStandalone();
            return;
        }
        command.add("--module-path");
        command.add(modulePathJoiner.toString());
        command.add("--add-modules");
        StringJoiner modules = new StringJoiner(",");
        for (JavaFxModule module : JAVAFX_MODULES) {
            modules.add(module.moduleName());
        }
        command.add(modules.toString());
        command.add("-cp");
        command.add(classPath);
        command.add(PanelEntryPoint.class.getName());

        System.out.println("[Panel] Uruchamianie panelu w osobnym procesie: ");
        for (String arg : command) {
            System.out.println("  " + arg);
        }

        ProcessBuilder builder = new ProcessBuilder(command);
        builder.inheritIO();
        Process process = builder.start();
        int exitCode = process.waitFor();
        System.exit(exitCode);
    }

    private static List<String> collectForwardedProperties() {
        List<String> forwarded = new ArrayList<>();
        forwardIfPresent(forwarded, "systeminfo.panel.url");
        forwardIfPresent(forwarded, "javafx.verbose");
        return forwarded;
    }

    private static void forwardIfPresent(Collection<String> args, String property) {
        String value = System.getProperty(property);
        if (value != null) {
            args.add("-D" + property + "=" + value);
        }
    }

    private static Path resolveJavaBinary() {
        String javaHome = System.getProperty("java.home");
        String executable = Platform.detect() == Platform.WINDOWS ? "java.exe" : "java";
        Path candidate = Path.of(javaHome, "bin", executable);
        if (Files.exists(candidate)) {
            return candidate;
        }
        return Paths.get(executable);
    }

    private static boolean hasJavaFxOnClasspath() {
        for (String className : REQUIRED_JAVAFX_CLASSES) {
            try {
                Class.forName(className, false, PanelBootstrap.class.getClassLoader());
            } catch (ClassNotFoundException e) {
                return false;
            }
        }
        return true;
    }

    private enum Platform {
        WINDOWS("win"),
        LINUX("linux"),
        UNSUPPORTED(null);

        private final String classifier;

        Platform(String classifier) {
            this.classifier = classifier;
        }

        static Platform detect() {
            String os = System.getProperty("os.name", "").toLowerCase(Locale.ROOT);
            if (os.contains("win")) {
                return WINDOWS;
            }
            if (os.contains("nux") || os.contains("nix")) {
                return LINUX;
            }
            return UNSUPPORTED;
        }
    }

    private record JavaFxModule(String moduleName, String artifactId) {
        JavaFxModule {
            Objects.requireNonNull(moduleName, "moduleName");
            Objects.requireNonNull(artifactId, "artifactId");
        }
    }

    private record MavenArtifact(String groupId, String artifactId, String version, String classifier) {
        MavenArtifact {
            Objects.requireNonNull(groupId, "groupId");
            Objects.requireNonNull(artifactId, "artifactId");
            Objects.requireNonNull(version, "version");
        }

        String fileName() {
            String suffix = classifier == null || classifier.isBlank() ? "" : "-" + classifier;
            return artifactId + '-' + version + suffix + ".jar";
        }

        URL url() throws IOException {
            String groupPath = groupId.replace('.', '/');
            String file = fileName();
            StringBuilder builder = new StringBuilder();
            builder.append(MAVEN_BASE)
                    .append('/')
                    .append(groupPath)
                    .append('/')
                    .append(artifactId)
                    .append('/')
                    .append(version)
                    .append('/')
                    .append(file);
            return new URL(builder.toString());
        }
    }
}

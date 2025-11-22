package pl.tomekf1846.Agent;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import org.jetbrains.annotations.NotNull;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.API.HttpUtil.HttpRequestException;
import pl.tomekf1846.Agent.Agent.API.WebSocketGateway;
import pl.tomekf1846.Agent.Agent.API.WebSocketGatewayHolder;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.CrashReportHandler;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Panel.Startup.PanelBootstrap;
import pl.tomekf1846.Agent.Agent.Proxy.network.SystemProxyManager;
import pl.tomekf1846.Agent.Agent.Runtime.AgentRuntimeInfo;
import pl.tomekf1846.Agent.Agent.Runtime.AutostartManager;
import pl.tomekf1846.Agent.Agent.Runtime.LibraryBootstrapper;
import pl.tomekf1846.Agent.Agent.System.AgentRegistryStore;
import pl.tomekf1846.Agent.Agent.System.AgentRegistryStore.AgentCredentials;
import pl.tomekf1846.Agent.Agent.System.RemoteAccesorInfo;
import pl.tomekf1846.Agent.Agent.System.WinAPI;
import pl.tomekf1846.Agent.Agent.Tasks.MessagePoller;

import java.io.IOException;
import java.io.InputStream;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.nio.file.FileVisitResult;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.SimpleFileVisitor;
import java.nio.file.StandardCopyOption;
import java.nio.file.attribute.BasicFileAttributes;
import java.time.LocalDateTime;
import java.time.format.DateTimeFormatter;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

public final class Main {
    public static final String API_BASE_URL = "https://remoteaccesor.tomekf1846.pl/API";
    private static final String DEFAULT_AGENT_VERSION = "1.0.0";
    private static final String VERSION_RESOURCE = "/Agent-Data.yml";
    private static final Pattern AGENT_VERSION_PATTERN = Pattern.compile("agentVersion\\s*:\\s*(.+)");
    private static final Pattern PANEL_VERSION_PATTERN = Pattern.compile("panelVersion\\s*:\\s*(.+)");
    private static final VersionInfo VERSION_INFO = loadVersionInfo();
    public static final String AGENT_VERSION = VERSION_INFO.agentVersion();
    public static final String PANEL_VERSION = VERSION_INFO.panelVersion();
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final String CONFIG_FILE_NAME = "AgentDetails.json";

    private Main() {
    }

    public static void main(String[] args) throws Exception {
        if (args != null && Arrays.stream(args).anyMatch("remove"::equalsIgnoreCase)) {
            performRemoval();
            return;
        }

        if (args != null && Arrays.stream(args).anyMatch("panel"::equalsIgnoreCase)) {
            PanelBootstrap.launchStandalone();
            return;
        }

        AgentDirectories.ensureStructure();
        LibraryBootstrapper.ensureBaseLibraries();
        Path cfg = AgentDirectories.resolveConfigDir().resolve(CONFIG_FILE_NAME);
        migrateLegacyFiles(cfg);

        AgentLogger.initialize(API_BASE_URL);
        AgentLogger.attachLocalLogDirectory(AgentDirectories.resolveLogsDir());
        CrashReportHandler.install(AgentDirectories.resolveCrashReportsDir(), AgentLogger::getCurrentLocalLogFile);
        harvestNativeCrashLogs();
        AgentLogger.log(LogCategory.INFO, "Starting agent version " + AGENT_VERSION);

        copyAgentBinary(AgentDirectories.resolveAgentsDir());

        System.setProperty("remoteaccesor.agent.version", AGENT_VERSION);
        System.setProperty("remoteaccesor.panel.version", PANEL_VERSION);

        AgentCredentials stored = AgentRegistryStore.loadCredentials();
        if (stored.isValid()) {
            AgentLogger.updateCredentials(stored.applicationId(), stored.token());
            AgentLogger.log(LogCategory.INFO, "Znaleziono zapisane poświadczenia w rejestrze. Weryfikacja rejestracji...");
            if (validateRegistration(stored.applicationId(), stored.token())) {
                AgentLogger.log(LogCategory.INFO, "Poświadczenia zaakceptowane. Uruchamianie MessagePoller.");
                startAndWaitPoller();
                return;
            }

            AgentLogger.log(LogCategory.WARNING, "Poświadczenia odrzucone przez serwer. Rejestracja od nowa.");
        } else {
            AgentLogger.log(LogCategory.WARNING, "Brak ważnych poświadczeń w rejestrze. Rozpoczynanie nowej rejestracji.");
        }
        registerAndStart();
    }

    private static void performRemoval() {
        RemovalLog log = new RemovalLog();
        log.info("=== Rozpoczynanie usuwania RemoteAccesor Agent " + AGENT_VERSION + " ===");

        if (!isWindows()) {
            log.warn("Pełne usuwanie jest w pełni obsługiwane wyłącznie w systemie Windows.");
        }

        try {
            log.info("Przywracanie ustawień proxy...");
            try (SystemProxyManager proxyManager = new SystemProxyManager(0)) {
                proxyManager.restorePersistedState();
            }
            log.info("Ustawienia proxy zostały przywrócone.");
        } catch (Exception e) {
            log.error("Nie udało się przywrócić ustawień proxy: " + e.getMessage());
        }

        try {
            log.info("Wyłączanie autostartu...");
            AutostartManager.Result result = AutostartManager.configure(AutostartManager.Mode.DISABLED);
            log.info(result.message());
        } catch (Exception e) {
            log.error("Nie udało się wyłączyć autostartu: " + e.getMessage());
        }

        Path baseDir = AgentDirectories.resolveBaseDir();
        log.info("Usuwanie katalogu danych: " + baseDir);
        deleteRecursively(baseDir, log);

        if (AgentRegistryStore.clearCredentials()) {
            log.info("Usunięto zapisane poświadczenia z rejestru użytkownika.");
        } else {
            log.warn("Nie udało się wyczyścić poświadczeń z rejestru.");
        }

        log.info("Proces usuwania został zakończony.");
        Path report = log.flush();
        if (report != null) {
            System.out.println("[RemoteAccesor] Zapisano raport usuwania: " + report);
        }
    }

    private static void deleteRecursively(Path root, RemovalLog log) {
        if (root == null) {
            log.warn("Pominięto usuwanie katalogu — ścieżka jest pusta.");
            return;
        }
        if (!Files.exists(root)) {
            log.info("Katalog " + root + " nie istnieje. Nie ma nic do usunięcia.");
            return;
        }

        try {
            Files.walkFileTree(root, new SimpleFileVisitor<>() {
                @Override
                public @NotNull FileVisitResult visitFile(@NotNull Path file, @NotNull BasicFileAttributes attrs) {
                    try {
                        Files.deleteIfExists(file);
                        log.info("Usunięto plik: " + file);
                    } catch (IOException e) {
                        log.error("Nie udało się usunąć pliku " + file + ": " + e.getMessage());
                    }
                    return FileVisitResult.CONTINUE;
                }

                @Override
                public @NotNull FileVisitResult postVisitDirectory(@NotNull Path dir, IOException exc) {
                    if (exc != null) {
                        log.error("Błąd podczas odwiedzania katalogu " + dir + ": " + exc.getMessage());
                    }
                    try {
                        Files.deleteIfExists(dir);
                        log.info("Usunięto katalog: " + dir);
                    } catch (IOException e) {
                        log.error("Nie udało się usunąć katalogu " + dir + ": " + e.getMessage());
                    }
                    return FileVisitResult.CONTINUE;
                }
            });
        } catch (IOException e) {
            log.error("Nie udało się przejść po katalogu " + root + ": " + e.getMessage());
        }
    }

    private static void registerAndStart() throws Exception {
        Map<String, Object> local = RemoteAccesorInfo.collect();
        String ipinfoRaw = HttpUtil.get("https://ipinfo.io/json");
        Map<String, Object> ipinfo = MAPPER.readValue(ipinfoRaw, new TypeReference<>() {});

        AgentLogger.log(LogCategory.INFO, "Nazwa komputera: " + local.get("computer_name"));
        AgentLogger.log(LogCategory.INFO, "CPU: " + local.get("cpu"));
        AgentLogger.log(LogCategory.INFO, "RAM: " + local.get("ram_mb") + " MB");
        AgentLogger.log(LogCategory.INFO, "ipinfo: " + ipinfo);

        var payload = Map.of("ipinfo", ipinfo, "local", local);
        String json = MAPPER.writeValueAsString(payload);

        AgentLogger.log(LogCategory.TASK, "Sending registration payload");
        String resp = HttpUtil.postJson(API_BASE_URL + "/register.php", json);
        AgentLogger.log(LogCategory.INFO, "Odpowiedź serwera: " + resp);

        Map<String, Object> parsed = MAPPER.readValue(resp, new TypeReference<>() {});
        String id = (String) parsed.getOrDefault("application_id", parsed.get("id"));
        String token = (String) parsed.get("token");
        Object responseId = parsed.get("response_id");
        if (responseId != null) {
            AgentLogger.updateResponseId(String.valueOf(responseId));
        }

        if (id != null && token != null) {
            boolean persisted = AgentRegistryStore.saveCredentials(id, token);
            if (persisted) {
                AgentLogger.log(LogCategory.INFO, "Zapisano ID i token w rejestrze użytkownika.");
            } else {
                AgentLogger.log(LogCategory.ERROR, "Nie udało się zapisać poświadczeń w rejestrze.");
            }
            AgentLogger.updateCredentials(id, token);
            WinAPI.startError(id);
            startAndWaitPoller();
        } else {
            AgentLogger.log(LogCategory.ERROR, "Brak id/token w odpowiedzi.");
        }
    }

    private static VersionInfo loadVersionInfo() {
        String agentVersion = null;
        String panelVersion = null;

        try (InputStream stream = Main.class.getResourceAsStream(VERSION_RESOURCE)) {
            if (stream != null) {
                String content = new String(stream.readAllBytes(), StandardCharsets.UTF_8);
                agentVersion = extractVersion(content, AGENT_VERSION_PATTERN);
                panelVersion = extractVersion(content, PANEL_VERSION_PATTERN);
            }
        } catch (IOException e) {
            System.err.println("Failed to read version metadata from " + VERSION_RESOURCE + ": " + e.getMessage());
        }

        if (agentVersion == null || agentVersion.isBlank()) {
            Package pkg = Main.class.getPackage();
            if (pkg != null) {
                String implementationVersion = pkg.getImplementationVersion();
                if (implementationVersion != null && !implementationVersion.isBlank()) {
                    agentVersion = implementationVersion.trim();
                }
            }
        }

        if (agentVersion == null || agentVersion.isBlank()) {
            agentVersion = DEFAULT_AGENT_VERSION;
        }

        if (panelVersion == null || panelVersion.isBlank() || panelVersion.startsWith("${")) {
            panelVersion = agentVersion;
        }

        return new VersionInfo(agentVersion, panelVersion);
    }

    private static String extractVersion(String content, Pattern pattern) {
        Matcher matcher = pattern.matcher(content);
        if (matcher.find()) {
            String value = matcher.group(1).trim();
            if (!value.isEmpty() && !value.startsWith("${")) {
                return value;
            }
        }
        return null;
    }

    private static void migrateLegacyFiles(Path newConfig) {
        for (Path legacyBase : legacyBases()) {
            Path legacyConfig = legacyBase.resolve("sysinfo_client.json");
            if (Files.exists(legacyConfig)) {
                try {
                    if (Files.notExists(newConfig)) {
                        Files.createDirectories(newConfig.getParent());
                        Files.move(legacyConfig, newConfig, StandardCopyOption.REPLACE_EXISTING);
                        System.out.println("[Main] Migrated legacy config from " + legacyConfig + " to " + newConfig);
                    } else {
                        Files.deleteIfExists(legacyConfig);
                        System.out.println("[Main] Removed duplicate legacy config at " + legacyConfig);
                    }
                } catch (IOException e) {
                    System.err.println("[Main] Failed to migrate legacy config from " + legacyConfig + ": " + e.getMessage());
                }
            }

            Path legacyLog = legacyBase.resolve("diagnostic.log");
            try {
                if (Files.deleteIfExists(legacyLog)) {
                    System.out.println("[Main] Removed legacy diagnostic log at " + legacyLog);
                }
            } catch (IOException e) {
                System.err.println("[Main] Failed to remove legacy diagnostic log at " + legacyLog + ": " + e.getMessage());
            }
        }

        if (AgentRegistryStore.migrateConfigFile(newConfig)) {
            System.out.println("[Main] Migrated stored credentials from " + newConfig + " to registry storage");
        }
    }

    private static Path[] legacyBases() {
        return new Path[] {
                Path.of(System.getenv().getOrDefault("APPDATA", "."), "SysInfo"),
                Path.of(System.getProperty("user.home", "."), ".sysinfo")
        };
    }

    private record VersionInfo(String agentVersion, String panelVersion) {
    }

    private static void copyAgentBinary(Path agentsDir) {
        try {
            Files.createDirectories(agentsDir);

            Path agentBinary = AgentRuntimeInfo.findAgentBinary();
            Path distributionRoot = determineDistributionRoot(agentBinary);
            if (distributionRoot == null) {
                AgentLogger.log(LogCategory.WARNING, "Nie udało się ustalić katalogu źródłowego dystrybucji agenta.");
                return;
            }

            synchronizeArtifact(distributionRoot, AgentDirectories.resolveAgentsJarDir(),
                    "RemoteAccesor-Agent-" + AGENT_VERSION + ".jar");
            synchronizeArtifact(distributionRoot, AgentDirectories.resolveAgentsJarDir(),
                    "RemoteAccesor-Panel-" + AGENT_VERSION + ".jar");
            synchronizeArtifact(distributionRoot, AgentDirectories.resolveAgentsJarDir(),
                    "RemoteAccesor-ALL-" + AGENT_VERSION + ".jar");

            synchronizeArtifact(distributionRoot, AgentDirectories.resolveAgentsWindowsAllDir(),
                    "RemoteAccesor-Agent-" + AGENT_VERSION + ".exe");
            synchronizeArtifact(distributionRoot, AgentDirectories.resolveAgentsWindowsAllDir(),
                    "RemoteAccesor-Panel-" + AGENT_VERSION + ".exe");
            synchronizeArtifact(distributionRoot, AgentDirectories.resolveAgentsWindowsDir(),
                    "RemoteAccesor-ALL.msi");
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Nie udało się zsynchronizować plików dystrybucyjnych agenta.", e);
        }
    }

    private static Path determineDistributionRoot(Path agentBinary) {
        if (agentBinary == null) {
            return null;
        }

        Path parent = agentBinary.getParent();
        if (parent == null) {
            return null;
        }

        Path normalizedParent = parent.toAbsolutePath().normalize();
        if (normalizedParent.getFileName() != null
                && normalizedParent.getFileName().toString().equalsIgnoreCase("JAR")) {
            Path grandParent = normalizedParent.getParent();
            if (grandParent != null) {
                normalizedParent = grandParent;
            }
        }

        if (!Files.isDirectory(normalizedParent)) {
            Path fallback = normalizedParent.getParent();
            return fallback != null && Files.isDirectory(fallback) ? fallback : null;
        }
        return normalizedParent;
    }

    private static void synchronizeArtifact(Path distributionRoot, Path targetDir, String fileName) throws IOException {
        Files.createDirectories(targetDir);
        Path artifact = findArtifact(distributionRoot, fileName);
        if (artifact == null) {
            AgentLogger.log(LogCategory.WARNING, "Nie znaleziono pliku " + fileName + " w katalogu " + distributionRoot);
            return;
        }

        Path target = targetDir.resolve(fileName);
        Path normalizedSource = artifact.toAbsolutePath().normalize();
        Path normalizedTarget = target.toAbsolutePath().normalize();
        if (normalizedSource.equals(normalizedTarget)) {
            AgentLogger.log(LogCategory.INFO, "Plik " + fileName + " jest już dostępny w katalogu docelowym: " + target);
            return;
        }

        Files.copy(normalizedSource, normalizedTarget, StandardCopyOption.REPLACE_EXISTING);
        AgentLogger.log(LogCategory.INFO, "Zsynchronizowano plik " + fileName + " do katalogu " + targetDir);
    }

    private static Path findArtifact(Path root, String fileName) throws IOException {
        if (root == null || !Files.isDirectory(root)) {
            return null;
        }

        try (var stream = Files.find(root, 4,
                (path, attrs) -> attrs.isRegularFile() && fileNameEquals(path.getFileName(), fileName))) {
            return stream.findFirst().orElse(null);
        }
    }

    private static boolean fileNameEquals(Path candidate, String expected) {
        if (candidate == null) {
            return false;
        }
        return candidate.toString().equalsIgnoreCase(expected);
    }

    private static void harvestNativeCrashLogs() {
        try {
            Path crashDir = AgentDirectories.resolveCrashReportsDir();
            Path agentBinary = AgentRuntimeInfo.findAgentBinary();
            Path binaryDir = agentBinary != null ? agentBinary.getParent() : null;
            Path workingDir = Path.of(System.getProperty("user.dir", ".")).toAbsolutePath().normalize();
            CrashReportHandler.harvestJvmCrashLogs(crashDir, binaryDir, workingDir);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Nie udało się przenieść raportów awarii JVM: " + e.getMessage(), e);
        }
    }

    private static boolean validateRegistration(String applicationId, String token) {
        boolean registrationExists = checkAgentPresence(applicationId);
        boolean tokenAccepted = registrationExists && checkTokenValidity(applicationId, token);

        if (!registrationExists) {
            AgentLogger.log(LogCategory.WARNING, "Agent not found on server. Re-registration required.");
        } else if (!tokenAccepted) {
            AgentLogger.log(LogCategory.WARNING, "Stored token rejected by server. Re-registration required.");
        }

        return registrationExists && tokenAccepted;
    }

    private static boolean checkAgentPresence(String applicationId) {
        return queryAgentPresence(applicationId, "application_id")
                || queryAgentPresence(applicationId, "id");
    }

    private static boolean queryAgentPresence(String applicationId, String queryParam) {
        try {
            String url = API_BASE_URL + "/inventory.php?" + queryParam + "="
                    + URLEncoder.encode(applicationId, StandardCharsets.UTF_8);
            AgentLogger.log(LogCategory.TASK, "Verifying agent presence using '" + queryParam + "': " + url);
            String body = HttpUtil.get(url);
            Map<String, Object> response = MAPPER.readValue(body, new TypeReference<>() {});
            if (Boolean.TRUE.equals(response.get("success"))) {
                return true;
            }
            String error = String.valueOf(response.getOrDefault("error", ""));
            if ("not_found".equalsIgnoreCase(error) || "agent_not_found".equalsIgnoreCase(error)) {
                return false;
            }
        } catch (HttpRequestException e) {
            if (isAuthorizationFailure(e.statusCode()) || e.statusCode() == 404) {
                AgentLogger.log(LogCategory.WARNING,
                        "Agent presence verification returned status " + e.statusCode()
                                + " for parameter '" + queryParam + "'.");
                return false;
            }
            AgentLogger.log(LogCategory.ERROR, "Agent presence verification failed: " + e.getMessage(), e);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Agent presence verification failed: " + e.getMessage(), e);
        }
        return false;
    }

    private static boolean checkTokenValidity(String applicationId, String token) {
        return queryTokenValidity(applicationId, token, "application_id")
                || queryTokenValidity(applicationId, token, "id");
    }

    private static boolean queryTokenValidity(String applicationId, String token, String queryParam) {
        try {
            String url = API_BASE_URL + "/requests.php?" + queryParam + "="
                    + URLEncoder.encode(applicationId, StandardCharsets.UTF_8)
                    + "&token=" + URLEncoder.encode(token, StandardCharsets.UTF_8);
            AgentLogger.log(LogCategory.TASK, "Validating agent token using '" + queryParam + "': " + url);
            String body = HttpUtil.get(url);
            Map<String, Object> response = MAPPER.readValue(body, new TypeReference<>() {});
            if (Boolean.TRUE.equals(response.get("success"))) {
                return true;
            }

            String error = String.valueOf(response.getOrDefault("error", ""));
            if (isAuthError(error)) {
                return false;
            }
        } catch (HttpRequestException e) {
            if (isAuthorizationFailure(e.statusCode())) {
                AgentLogger.log(LogCategory.WARNING,
                        "Token validation failed with status " + e.statusCode()
                                + " for parameter '" + queryParam + "'.");
                return false;
            }
            AgentLogger.log(LogCategory.ERROR, "Token validation failed: " + e.getMessage(), e);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Token validation failed: " + e.getMessage(), e);
        }
        return false;
    }

    private static boolean isAuthError(String errorCode) {
        if (errorCode == null) {
            return false;
        }
        String normalized = errorCode.trim().toLowerCase();
        return normalized.contains("invalid_token")
                || normalized.contains("unauthorized")
                || normalized.contains("auth")
                || normalized.contains("not_found");
    }

    private static boolean isAuthorizationFailure(int statusCode) {
        return statusCode == 401 || statusCode == 403;
    }

    private static boolean isWindows() {
        return System.getProperty("os.name", "").toLowerCase(Locale.ROOT).contains("win");
    }

    private static void startAndWaitPoller() {
        WebSocketGateway gateway = createWebSocketGateway();
        if (gateway != null) {
            WebSocketGatewayHolder.register(gateway);
        }

        MessagePoller poller = new MessagePoller(AgentDirectories.resolveConfigDir(), API_BASE_URL, gateway);
        Thread t = new Thread(poller, "MessagePoller");
        t.setDaemon(false);
        t.start();

        Runtime.getRuntime().addShutdownHook(new Thread(() -> {
            AgentLogger.log(LogCategory.INFO, "Shutdown requested, interrupting poller thread.");
            poller.close();
            if (gateway != null) {
                gateway.close();
            }
            t.interrupt();
            try {
                t.join(3000);
            } catch (InterruptedException ignored) {
                Thread.currentThread().interrupt();
            }
        }));

        try {
            t.join();
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            t.interrupt();
        }
    }

    private static WebSocketGateway createWebSocketGateway() {
        try {
            String endpoint = resolveWebSocketEndpoint();
            AgentLogger.log(LogCategory.INFO, "Using WebSocket endpoint: " + endpoint);
            return new WebSocketGateway(endpoint, msg -> AgentLogger.log(LogCategory.INFO, msg));
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Failed to initialize WebSocket gateway: " + e.getMessage());
            return null;
        }
    }

    private static String resolveWebSocketEndpoint() {
        String configured = System.getProperty("remoteaccesor.ws.url");
        if (configured != null && !configured.isBlank()) {
            return configured.trim();
        }

        String env = System.getenv("REMOTEACCESOR_WS_URL");
        if (env != null && !env.isBlank()) {
            return env.trim();
        }

        if (API_BASE_URL.startsWith("https://")) {
            return API_BASE_URL.replaceFirst("^https://", "wss://").replace("/API", "/ws");
        }
        if (API_BASE_URL.startsWith("http://")) {
            return API_BASE_URL.replaceFirst("^http://", "ws://").replace("/API", "/ws");
        }
        return "wss://remoteaccesor.tomekf1846.pl/ws";
    }

    private static final class RemovalLog {
        private static final DateTimeFormatter FORMATTER = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");
        private final List<String> lines = new ArrayList<>();

        void info(String message) {
            append("INFO", message);
        }

        void warn(String message) {
            append("WARN", message);
        }

        void error(String message) {
            append("ERROR", message);
        }

        private void append(String level, String message) {
            String timestamp = LocalDateTime.now().format(FORMATTER);
            String entry = String.format(Locale.ROOT, "[%s] %s %s", level, timestamp, message);
            lines.add(entry);
            System.out.println(entry);
        }

        Path flush() {
            try {
                Path target = Files.createTempFile("RemoteAccesor-removal-", ".log");
                Files.write(target, lines, StandardCharsets.UTF_8);
                return target;
            } catch (IOException e) {
                System.err.println("[RemoteAccesor] Nie udało się zapisać raportu usuwania: " + e.getMessage());
                return null;
            }
        }
    }
}

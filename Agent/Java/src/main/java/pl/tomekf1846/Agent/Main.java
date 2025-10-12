package pl.tomekf1846.Agent;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.System.SystemInfo;
import pl.tomekf1846.Agent.System.WinAPI;
import pl.tomekf1846.Agent.Tasks.MessagePoller;

import java.io.IOException;
import java.io.InputStream;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Collections;
import java.util.Map;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

public final class Main {
    public static final String API_BASE_URL = "https://api.tomekf1846.com.pl/Systeminfo/API";
    private static final String DEFAULT_AGENT_VERSION = "1.0.0";
    private static final String VERSION_RESOURCE = "/Agent-Data.yml";
    private static final Pattern VERSION_PATTERN = Pattern.compile("agentVersion\\s*:\\s*(.+)");
    public static final String AGENT_VERSION = loadAgentVersion();
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private Main() {
    }

    public static void main(String[] args) throws Exception {
        Path appDir = Path.of(System.getenv().getOrDefault("APPDATA", "."), "SysInfo");
        Files.createDirectories(appDir);
        Path cfg = appDir.resolve("sysinfo_client.json");
        Path log = appDir.resolve("diagnostic.log");

        AgentLogger.initialize(API_BASE_URL);
        AgentLogger.attachLocalLog(log);
        AgentLogger.log(LogCategory.INFO, "Starting agent version " + AGENT_VERSION);

        System.setProperty("systeminfo.agent.version", AGENT_VERSION);

        if (Files.exists(cfg)) {
            String content = Files.readString(cfg);
            AgentLogger.log(LogCategory.INFO, "Plik konfiguracyjny znaleziony: " + cfg);
            AgentLogger.log(LogCategory.INFO, content);
            Map<String, String> cfgMap = MAPPER.readValue(content, new TypeReference<>() {});
            String storedId = cfgMap.get("id");
            String storedToken = cfgMap.get("token");

            if (storedId != null && !storedId.isBlank() && storedToken != null && !storedToken.isBlank()) {
                AgentLogger.updateCredentials(storedId, storedToken);
                AgentLogger.log(LogCategory.INFO, "Config found. Validating stored registration.");
                if (validateRegistration(storedId, storedToken)) {
                    AgentLogger.log(LogCategory.INFO, "Stored credentials accepted. Starting MessagePoller.");
                    startAndWaitPoller(cfg);
                    return;
                }

                AgentLogger.log(LogCategory.WARNING, "Stored credentials rejected. Re-registering agent.");
            } else {
                AgentLogger.log(LogCategory.WARNING, "Config file missing id/token. Performing fresh registration.");
            }
        }
        registerAndStart(cfg);
    }

    private static void registerAndStart(Path cfg) throws Exception {
        Map<String, Object> local = SystemInfo.collect();
        Map<String, Object> ipinfo = fetchIpinfo();

        AgentLogger.log(LogCategory.INFO, "Nazwa komputera: " + local.get("computer_name"));
        AgentLogger.log(LogCategory.INFO, "CPU: " + local.get("cpu"));
        AgentLogger.log(LogCategory.INFO, "RAM: " + local.get("ram_mb") + " MB");
        AgentLogger.log(LogCategory.INFO, "ipinfo: " + ipinfo);

        var payload = Map.of("ipinfo", ipinfo, "local", local);
        String json = MAPPER.writeValueAsString(payload);

        AgentLogger.log(LogCategory.TASK, "Sending registration payload");
        String resp = HttpUtil.postJson(API_BASE_URL + "/register.php", json);
        if (resp.isBlank()) {
            throw new IOException("Pusta odpowiedź z endpointu rejestracji.");
        }
        AgentLogger.log(LogCategory.INFO, "Odpowiedź serwera: " + resp);

        Map<String, Object> parsed;
        try {
            parsed = MAPPER.readValue(resp, new TypeReference<>() {});
        } catch (Exception e) {
            throw new IOException("Niepoprawna odpowiedź JSON z rejestracji: " + resp, e);
        }
        String id = (String) parsed.getOrDefault("application_id", parsed.get("id"));
        String token = (String) parsed.get("token");
        Object responseId = parsed.get("response_id");
        if (responseId != null) {
            AgentLogger.updateResponseId(String.valueOf(responseId));
        }

        if (id != null && token != null) {
            String cfgJson = "{ \"id\":\"" + id + "\", \"token\":\"" + token + "\" }";
            Files.writeString(cfg, cfgJson);
            AgentLogger.log(LogCategory.INFO, "Zapisano ID i token w: " + cfg);
            AgentLogger.log(LogCategory.INFO, "Saved config: " + cfgJson);
            AgentLogger.updateCredentials(id, token);
            WinAPI.startError(id);
            startAndWaitPoller(cfg);
        } else {
            AgentLogger.log(LogCategory.ERROR, "Brak id/token w odpowiedzi.");
        }
    }

    private static Map<String, Object> fetchIpinfo() {
        try {
            String ipinfoRaw = HttpUtil.get("https://ipinfo.io/json");
            if (ipinfoRaw.isBlank()) {
                AgentLogger.log(LogCategory.WARNING, "ipinfo.io zwróciło pustą odpowiedź. Kontynuuję bez danych geolokalizacji IP.");
                return Collections.emptyMap();
            }

            try {
                return MAPPER.readValue(ipinfoRaw, new TypeReference<>() {});
            } catch (Exception parseEx) {
                AgentLogger.log(LogCategory.WARNING, "Nie udało się sparsować odpowiedzi ipinfo.io: " + ipinfoRaw, parseEx);
                return Collections.emptyMap();
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Nie można pobrać danych ipinfo.io: " + e.getMessage(), e);
            return Collections.emptyMap();
        }
    }

    private static String loadAgentVersion() {
        String resourceVersion = readAgentVersionFromResource();
        if (resourceVersion != null) {
            return resourceVersion;
        }

        Package pkg = Main.class.getPackage();
        if (pkg != null) {
            String implementationVersion = pkg.getImplementationVersion();
            if (implementationVersion != null && !implementationVersion.isBlank()) {
                return implementationVersion.trim();
            }
        }

        return DEFAULT_AGENT_VERSION;
    }

    private static String readAgentVersionFromResource() {
        try (InputStream stream = Main.class.getResourceAsStream(VERSION_RESOURCE)) {
            if (stream == null) {
                return null;
            }
            String content = new String(stream.readAllBytes(), StandardCharsets.UTF_8);
            Matcher matcher = VERSION_PATTERN.matcher(content);
            if (matcher.find()) {
                String value = matcher.group(1).trim();
                if (!value.isEmpty() && !value.startsWith("${")) {
                    return value;
                }
            }
        } catch (IOException e) {
            System.err.println("Failed to read agent version from " + VERSION_RESOURCE + ": " + e.getMessage());
        }
        return null;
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
        try {
            String url = API_BASE_URL + "/inventory.php?application_id=" + URLEncoder.encode(applicationId, StandardCharsets.UTF_8);
            AgentLogger.log(LogCategory.TASK, "Verifying agent presence: " + url);
            String body = HttpUtil.get(url);
            Map<String, Object> response = MAPPER.readValue(body, new TypeReference<>() {});
            if (Boolean.TRUE.equals(response.get("success"))) {
                return true;
            }
            String error = String.valueOf(response.getOrDefault("error", ""));
            if ("not_found".equalsIgnoreCase(error) || "agent_not_found".equalsIgnoreCase(error)) {
                return false;
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Agent presence verification failed: " + e.getMessage(), e);
        }
        return true;
    }

    private static boolean checkTokenValidity(String applicationId, String token) {
        try {
            String url = API_BASE_URL + "/requests.php?application_id="
                    + URLEncoder.encode(applicationId, StandardCharsets.UTF_8)
                    + "&token=" + URLEncoder.encode(token, StandardCharsets.UTF_8);
            AgentLogger.log(LogCategory.TASK, "Validating agent token: " + url);
            String body = HttpUtil.get(url);
            Map<String, Object> response = MAPPER.readValue(body, new TypeReference<>() {});
            if (Boolean.TRUE.equals(response.get("success"))) {
                return true;
            }

            String error = String.valueOf(response.getOrDefault("error", ""));
            if (isAuthError(error)) {
                return false;
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Token validation failed: " + e.getMessage(), e);
        }
        return true;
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

    private static void startAndWaitPoller(Path cfg) {
        MessagePoller poller = new MessagePoller(cfg, API_BASE_URL);
        Thread t = new Thread(poller, "MessagePoller");
        t.setDaemon(false);
        t.start();

        Runtime.getRuntime().addShutdownHook(new Thread(() -> {
            AgentLogger.log(LogCategory.INFO, "Shutdown requested, interrupting poller thread.");
            poller.close();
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
}

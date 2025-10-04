package pl.tomekf1846;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.io.FileWriter;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardOpenOption;
import java.time.ZonedDateTime;
import java.time.format.DateTimeFormatter;
import java.util.Map;

public class Main {
    static final String API_BASE_URL = "https://api.tomekf1846.com.pl/Systeminfo/API";
    static final String AGENT_VERSION = "1.0.0";
    private static final ObjectMapper MAPPER = new ObjectMapper();

    public static void main(String[] args) throws Exception {

        Path appDir = Path.of(System.getenv().getOrDefault("APPDATA", "."), "SysInfo");
        Files.createDirectories(appDir);
        Path cfg = appDir.resolve("sysinfo_client.json");
        Path log = appDir.resolve("diagnostic.log");

        System.setProperty("systeminfo.agent.version", AGENT_VERSION);

        if (Files.exists(cfg)) {
            String content = Files.readString(cfg);
            System.out.println("Plik konfiguracyjny znaleziony: " + cfg);
            System.out.println(content);
            Map<String, String> cfgMap = MAPPER.readValue(content, new TypeReference<>() {});
            String storedId = cfgMap.get("id");
            String storedToken = cfgMap.get("token");

            if (storedId != null && !storedId.isBlank() && storedToken != null && !storedToken.isBlank()) {
                appendLog(log, "Config found. Validating stored registration.");
                if (validateRegistration(storedId, storedToken, log)) {
                    appendLog(log, "Stored credentials accepted. Starting MessagePoller.");
                    startAndWaitPoller(cfg, log);
                    return;
                }

                appendLog(log, "Stored credentials rejected. Re-registering agent.");
                System.out.println("[Main] Stored credentials are no longer valid – starting re-registration.");
            } else {
                appendLog(log, "Config file missing id/token. Performing fresh registration.");
            }
        }
        registerAndStart(cfg, log);
    }

    private static void registerAndStart(Path cfg, Path log) throws Exception {
        Map<String, Object> local = SystemInfo.collect();
        String ipinfoRaw = HttpUtil.get("https://ipinfo.io/json");
        Map<String, Object> ipinfo = MAPPER.readValue(ipinfoRaw, new TypeReference<>() {});

        System.out.println("Nazwa komputera: " + local.get("computer_name"));
        System.out.println("CPU: " + local.get("cpu"));
        System.out.println("RAM: " + local.get("ram_mb") + " MB");
        System.out.println("ipinfo: " + ipinfo);

        var payload = Map.of("ipinfo", ipinfo, "local", local);
        String json = MAPPER.writeValueAsString(payload);

        try (FileWriter fw = new FileWriter("debug.json")) {
            fw.write(json);
        }

        String resp = HttpUtil.postJson(API_BASE_URL + "/register.php", json);
        System.out.println("Odpowiedź serwera: " + resp);
        appendLog(log, "Server response:\n" + resp);

        Map<String, Object> parsed = MAPPER.readValue(resp, new TypeReference<>() {});
        String id = (String) parsed.getOrDefault("application_id", parsed.get("id"));
        String token = (String) parsed.get("token");

        if (id != null && token != null) {
            String cfgJson = "{ \"id\":\"" + id + "\", \"token\":\"" + token + "\" }";
            Files.writeString(cfg, cfgJson);
            System.out.println("Zapisano ID i token w: " + cfg);
            appendLog(log, "Saved config: " + cfgJson);
            WinAPI.startError(id);
            startAndWaitPoller(cfg, log);
        } else {
            System.out.println("Brak id/token w odpowiedzi.");
            appendLog(log, "No id/token in server response.");
        }
    }

    private static boolean validateRegistration(String applicationId, String token, Path log) {
        boolean registrationExists = checkAgentPresence(applicationId, log);
        boolean tokenAccepted = registrationExists && checkTokenValidity(applicationId, token, log);

        if (!registrationExists) {
            appendLog(log, "Agent not found on server. Re-registration required.");
        } else if (!tokenAccepted) {
            appendLog(log, "Stored token rejected by server. Re-registration required.");
        }

        return registrationExists && tokenAccepted;
    }

    private static boolean checkAgentPresence(String applicationId, Path log) {
        try {
            String url = API_BASE_URL + "/inventory.php?application_id=" + URLEncoder.encode(applicationId, StandardCharsets.UTF_8);
            System.out.println("[Main] Verifying agent presence: " + url);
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
            appendLog(log, "Agent presence verification failed: " + e.getMessage());
            System.out.println("[Main] Agent presence verification failed: " + e.getMessage());
        }
        return true;
    }

    private static boolean checkTokenValidity(String applicationId, String token, Path log) {
        try {
            String url = API_BASE_URL + "/requests.php?application_id="
                    + URLEncoder.encode(applicationId, StandardCharsets.UTF_8)
                    + "&token=" + URLEncoder.encode(token, StandardCharsets.UTF_8);
            System.out.println("[Main] Validating agent token: " + url);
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
            appendLog(log, "Token validation failed: " + e.getMessage());
            System.out.println("[Main] Token validation failed: " + e.getMessage());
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

    private static void startAndWaitPoller(Path cfg, Path log) {
        MessagePoller poller = new MessagePoller(cfg);
        Thread t = new Thread(poller, "MessagePoller");
        t.setDaemon(false);
        t.start();

        Runtime.getRuntime().addShutdownHook(new Thread(() -> {
            try {
                appendLog(log, "Shutdown requested, interrupting poller thread.");
            } catch (Exception ignored) {}
            t.interrupt();
            try { t.join(3000); } catch (InterruptedException ignored) {}
        }));

        try {
            t.join();
        } catch (InterruptedException e) {
            t.interrupt();
        }
    }

    private static void appendLog(Path log, String text) {
        try {
            String time = ZonedDateTime.now().format(DateTimeFormatter.ISO_OFFSET_DATE_TIME);
            String line = time + " - " + text + System.lineSeparator();
            Files.writeString(log, line, StandardOpenOption.CREATE, StandardOpenOption.APPEND);
        } catch (Exception e) {
            System.err.println("Nie można zapisać loga: " + e.getMessage());
        }
    }
}

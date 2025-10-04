package pl.tomekf1846;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.io.FileWriter;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardOpenOption;
import java.time.ZonedDateTime;
import java.time.format.DateTimeFormatter;
import java.util.Map;

public class Main {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    public static void main(String[] args) throws Exception {
        Path appDirForInstall = Path.of("C:", "Users", System.getProperty("user.name"), "AppData", "Roaming", "SysInfo");
        Path installLog = appDirForInstall.resolve("diagnostic.log");

        Path appDir = Path.of(System.getenv().getOrDefault("APPDATA", "."), "SysInfo");
        Files.createDirectories(appDir);
        Path cfg = appDir.resolve("sysinfo_client.json");
        Path log = appDir.resolve("diagnostic.log");

        if (Files.exists(cfg)) {
            String content = Files.readString(cfg);
            System.out.println("Plik konfiguracyjny znaleziony: " + cfg);
            System.out.println(content);
            appendLog(log, "Config found. Starting MessagePoller.");
            startAndWaitPoller(cfg, log);
            return;
        }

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

        String resp = HttpUtil.postJson("https://api.tomekf1846.com.pl/Systeminfo/API/register.php", json);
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

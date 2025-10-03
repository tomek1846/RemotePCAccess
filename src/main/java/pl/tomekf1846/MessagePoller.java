package pl.tomekf1846;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.Map;

public class MessagePoller implements Runnable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final Path config;
    private final String baseUrl = "https://api.tomekf1846.com.pl/Systeminfo/API";

    public MessagePoller(Path config) {
        this.config = config;
    }

    @Override
    public void run() {
        try {
            String json = Files.readString(config);
            Map<String, String> cfg = MAPPER.readValue(json, new TypeReference<>() {});
            String appId = cfg.get("id");
            String token = cfg.get("token");

            while (!Thread.currentThread().isInterrupted()) {
                try {
                    String url = baseUrl + "/GETKOMUNIKATY.php?application_id=" + appId
                            + "&token=" + token + "&format=json";
                    String body = HttpUtil.get(url);

                    Map<String, Object> parsed = MAPPER.readValue(body, new TypeReference<>(){});
                    if (parsed.containsKey("actions")) {
                        List<Map<String,Object>> actions = (List<Map<String,Object>>) parsed.get("actions");
                        for (Map<String,Object> act : actions) {
                            int actionId = (int) act.get("actionid");
                            String type = (String) act.get("type");
                            String title = (String) act.get("title");
                            String msg = (String) act.get("message");
                            boolean closable = ((Number) act.get("closable")).intValue() == 1;

                            showMessage(type, title, msg, closable);

                            String ack = HttpUtil.get(baseUrl + "/SUCCESSACTION.php?application_id=" + appId
                                    + "&token=" + token + "&actionid=" + actionId);
                            System.out.println("ACK: " + ack);
                        }
                    }
                } catch (Exception e) {
                    e.printStackTrace();
                }
                Thread.sleep(1_000);
            }
        } catch (Exception ex) {
            ex.printStackTrace();
        }
    }

    private void showMessage(String type, String title, String msg, boolean closable) {
        switch (type.toUpperCase()) {
            case "ERROR" -> WinAPI.showError(title, msg, closable);
            case "WARNING" -> WinAPI.showWarning(title, msg, closable);
            default -> WinAPI.showInfo(title, msg, closable);
        }
    }
}
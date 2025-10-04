package pl.tomekf1846;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.HashMap;
import java.util.List;
import java.util.Map;
import java.util.concurrent.TimeUnit;

public class MessagePoller implements Runnable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final Path config;
    private final String baseUrl = "https://api.tomekf1846.com.pl/Systeminfo/API";

    public MessagePoller(Path config) {
        this.config = config;
    }

    @Override
    public void run() {
        String appId = null;
        String token = null;
        long lastHeartbeat = 0L;
        final long heartbeatIntervalMs = 30_000L;
        try {
            String json = Files.readString(config);
            Map<String, String> cfg = MAPPER.readValue(json, new TypeReference<>() {});
            appId = cfg.get("id");
            token = cfg.get("token");

            long lastHardwareSync = 0L;
            final long hardwareIntervalMs = TimeUnit.MINUTES.toMillis(15);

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

                if (appId != null && token != null) {
                    processRemoteActions(appId, token);
                }

                long now = System.currentTimeMillis();
                if (appId != null && token != null && now - lastHardwareSync >= hardwareIntervalMs) {
                    HardwareReporter.sendSnapshot(baseUrl, appId, token);
                    lastHardwareSync = now;
                }
                if (now - lastHeartbeat >= heartbeatIntervalMs) {
                    StatusReporter.sendOnlineHeartbeat(baseUrl, appId, token);
                    lastHeartbeat = now;
                }

                try {
                    Thread.sleep(1_000);
                } catch (InterruptedException e) {
                    Thread.currentThread().interrupt();
                    break;
                }
            }
        } catch (Exception ex) {
            ex.printStackTrace();
        } finally {
            StatusReporter.sendOffline(baseUrl, appId, token);
        }
    }

    private void showMessage(String type, String title, String msg, boolean closable) {
        switch (type.toUpperCase()) {
            case "ERROR" -> WinAPI.showError(title, msg, closable);
            case "WARNING" -> WinAPI.showWarning(title, msg, closable);
            default -> WinAPI.showInfo(title, msg, closable);
        }
    }

    private void processRemoteActions(String appId, String token) {
        try {
            String query = "?application_id=" + URLEncoder.encode(appId, StandardCharsets.UTF_8)
                    + "&token=" + URLEncoder.encode(token, StandardCharsets.UTF_8);
            String url = baseUrl + "/ACTIONS.php" + query;
            String body = HttpUtil.get(url);

            Map<String, Object> parsed = MAPPER.readValue(body, new TypeReference<>() {});
            boolean success = Boolean.TRUE.equals(parsed.get("success"));
            if (!success) {
                return;
            }

            List<Map<String, Object>> actions = (List<Map<String, Object>>) parsed.get("actions");
            if (actions == null) {
                return;
            }

            for (Map<String, Object> action : actions) {
                int actionId = ((Number) action.get("id")).intValue();
                String type = String.valueOf(action.get("action_type"));
                System.out.println("Executing remote action " + type + " (#" + actionId + ")");
                if ("RESTART".equalsIgnoreCase(type)) {
                    executePowerAction(appId, token, actionId, "RESTART", SystemController::restartComputer);
                } else if ("SHUTDOWN".equalsIgnoreCase(type)) {
                    executePowerAction(appId, token, actionId, "SHUTDOWN", SystemController::shutdownComputer);
                } else {
                    acknowledgeAction(appId, token, actionId, "failed", "Unsupported action: " + type);
                }
            }
        } catch (Exception e) {
            e.printStackTrace();
        }
    }

    private void executePowerAction(String appId, String token, int actionId, String eventType,
                                    ThrowingAction action) {
        boolean success = false;
        String errorMessage = null;
        try {
            action.run();
            success = true;
        } catch (Exception actionError) {
            errorMessage = actionError.getMessage();
        }

        if (success) {
            acknowledgeAction(appId, token, actionId, "completed", null);
        } else {
            acknowledgeAction(appId, token, actionId, "failed", errorMessage);
        }

        reportLifecycleEvent(appId, token, eventType, success, errorMessage);
    }

    private void reportLifecycleEvent(String appId, String token, String eventType, boolean success, String details) {
        try {
            EventReporter.reportLifecycle(baseUrl, appId, token, eventType, success, details);
        } catch (Exception e) {
            e.printStackTrace();
        }
    }

    private void acknowledgeAction(String appId, String token, int actionId, String status, String message) {
        Map<String, Object> payload = new HashMap<>();
        payload.put("operation", "ack");
        payload.put("application_id", appId);
        payload.put("token", token);
        payload.put("action_id", actionId);
        payload.put("status", status);
        if (message != null && !message.isBlank()) {
            payload.put("message", message);
        }

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/ACTIONS.php", json);
        } catch (Exception primaryError) {
            primaryError.printStackTrace();
            try {
                StringBuilder url = new StringBuilder(baseUrl)
                        .append("/ACTIONS.php?operation=ack&application_id=")
                        .append(URLEncoder.encode(appId, StandardCharsets.UTF_8))
                        .append("&token=")
                        .append(URLEncoder.encode(token, StandardCharsets.UTF_8))
                        .append("&action_id=")
                        .append(actionId)
                        .append("&status=")
                        .append(URLEncoder.encode(status, StandardCharsets.UTF_8));
                if (message != null && !message.isBlank()) {
                    url.append("&message=")
                            .append(URLEncoder.encode(message, StandardCharsets.UTF_8));
                }

                HttpUtil.get(url.toString());
            } catch (Exception fallbackError) {
                fallbackError.printStackTrace();
            }
        }
    }

    @FunctionalInterface
    private interface ThrowingAction {
        void run() throws Exception;
    }
}

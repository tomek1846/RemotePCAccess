package pl.tomekf1846;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.HashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.TimeUnit;

import pl.tomekf1846.notifications.NotificationManager;
import pl.tomekf1846.notifications.NotificationPayload;

public class MessagePoller implements Runnable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final Path config;
    private final String baseUrl = Main.API_BASE_URL;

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

                if (appId != null && token != null) {
                    fetchAndProcessRequests(appId, token);
                }

                long now = System.currentTimeMillis();
                if (appId != null && token != null && now - lastHardwareSync >= hardwareIntervalMs) {
                    if (HardwareReporter.sendSnapshot(baseUrl, appId, token)) {
                        lastHardwareSync = now;
                    }
                }
                if (now - lastHeartbeat >= heartbeatIntervalMs) {
                    StatusReporter.sendOnlineHeartbeat(baseUrl, appId, token, (int) (heartbeatIntervalMs / 1000));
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

    private void showLegacyMessage(String type, String title, String msg, boolean closable) {
        switch (type.toUpperCase()) {
            case "ERROR" -> WinAPI.showError(title, msg, closable);
            case "WARNING" -> WinAPI.showWarning(title, msg, closable);
            default -> WinAPI.showInfo(title, msg, closable);
        }
    }

    private void fetchAndProcessRequests(String appId, String token) {
        try {
            String query = "?application_id=" + URLEncoder.encode(appId, StandardCharsets.UTF_8)
                    + "&token=" + URLEncoder.encode(token, StandardCharsets.UTF_8);
            String body = HttpUtil.get(baseUrl + "/requests.php" + query);

            Map<String, Object> parsed = MAPPER.readValue(body, new TypeReference<>() {});
            if (!Boolean.TRUE.equals(parsed.get("success"))) {
                if (isAuthFailure(parsed)) {
                    System.out.println("[MessagePoller] Server rejected stored credentials: "
                            + parsed.getOrDefault("error", "unknown_error"));
                }
                return;
            }
            List<Map<String, Object>> messages = (List<Map<String, Object>>) parsed.get("messages");
            if (messages != null) {
                for (Map<String, Object> message : messages) {
                    int messageId = ((Number) message.get("id")).intValue();
                    try {
                        NotificationPayload payload = NotificationPayload.fromMap(MAPPER, message);
                        NotificationManager.show(payload);
                    } catch (Exception parseError) {
                        parseError.printStackTrace();
                        String type = String.valueOf(message.getOrDefault("type", "INFO"));
                        String title = String.valueOf(message.getOrDefault("title", type));
                        String bodyText = String.valueOf(message.getOrDefault("body", ""));
                        boolean closable = Boolean.TRUE.equals(message.get("closable"))
                                || ((message.get("closable") instanceof Number)
                                && ((Number) message.get("closable")).intValue() == 1);
                        showLegacyMessage(type, title, bodyText, closable);
                    }
                    acknowledgeMessage(appId, token, messageId);
                }
            }

            List<Map<String, Object>> commands = (List<Map<String, Object>>) parsed.get("commands");
            if (commands != null) {
                processRemoteCommands(appId, token, commands);
            }
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        } catch (Exception e) {
            e.printStackTrace();
        }
    }

    private void processRemoteCommands(String appId, String token, List<Map<String, Object>> commands) {
        for (Map<String, Object> action : commands) {
            int actionId = ((Number) action.get("id")).intValue();
            String type = String.valueOf(action.get("type"));
            System.out.println("Executing remote action " + type + " (#" + actionId + ")");
            if ("RESTART".equalsIgnoreCase(type)) {
                executePowerAction(appId, token, actionId, "RESTART", SystemController::restartComputer);
            } else if ("SHUTDOWN".equalsIgnoreCase(type)) {
                executePowerAction(appId, token, actionId, "SHUTDOWN", SystemController::shutdownComputer);
            } else if ("KILL_PROCESS".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                executeKillProcessAction(appId, token, actionId, payload);
            } else if ("REFRESH_STATUS".equalsIgnoreCase(type)) {
                boolean success = triggerStatusRefresh(appId, token);
                acknowledgeAction(appId, token, actionId, success ? "completed" : "failed",
                        success ? null : "Heartbeat refresh failed");
            } else if ("REFRESH_HARDWARE".equalsIgnoreCase(type)) {
                boolean success = triggerHardwareRefresh(appId, token);
                acknowledgeAction(appId, token, actionId, success ? "completed" : "failed",
                        success ? null : "Hardware refresh failed");
            } else if ("REFRESH_LOCATION".equalsIgnoreCase(type)) {
                boolean success = triggerLocationRefresh(appId, token);
                acknowledgeAction(appId, token, actionId, success ? "completed" : "failed",
                        success ? null : "Location refresh failed");
            } else if ("REQUEST_ADMIN_PRIVILEGES".equalsIgnoreCase(type)
                    || "ELEVATE_PRIVILEGES".equalsIgnoreCase(type)) {
                boolean success = AgentRuntimeInfo.requestElevationPrompt();
                if (success) {
                    HardwareReporter.sendSnapshot(baseUrl, appId, token);
                }
                acknowledgeAction(appId, token, actionId, success ? "completed" : "failed",
                        success ? null : "UAC prompt failure");
            } else if ("CLOSE_NOTIFICATION".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                boolean success = handleCloseNotification(payload);
                acknowledgeAction(appId, token, actionId, success ? "completed" : "failed",
                        success ? null : "Notification not found");
            } else if ("RUN_POWERSHELL".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                executeTerminalAction(appId, token, actionId, payload);
            } else {
                acknowledgeAction(appId, token, actionId, "failed", "Unsupported action: " + type);
            }
        }
    }

    private void executeKillProcessAction(String appId, String token, int actionId, Map<String, Object> payload) {
        boolean success = false;
        String errorMessage = null;

        try {
            ProcessKillCommand command = ProcessKillCommand.fromPayload(payload);
            SystemController.killProcess(command);
            success = true;
        } catch (Exception actionError) {
            errorMessage = actionError.getMessage();
            if (errorMessage == null || errorMessage.isBlank()) {
                errorMessage = actionError.getClass().getSimpleName();
            }
            System.out.println("[MessagePoller] Nie udało się zakończyć procesu: " + errorMessage);
            actionError.printStackTrace();
        }

        if (success) {
            acknowledgeAction(appId, token, actionId, "completed", null);
        } else {
            acknowledgeAction(appId, token, actionId, "failed", errorMessage);
        }

        reportLifecycleEvent(appId, token, "KILL_PROCESS", success, errorMessage);
    }

    private boolean handleCloseNotification(Map<String, Object> payload) {
        String controlKey = null;
        Integer messageId = null;
        if (payload != null) {
            Object key = payload.get("control_key");
            if (key != null) {
                controlKey = String.valueOf(key);
            }
            Object id = payload.get("message_id");
            if (id instanceof Number number) {
                messageId = number.intValue();
            } else if (id instanceof String string && !string.isBlank()) {
                try {
                    messageId = Integer.parseInt(string.trim());
                } catch (NumberFormatException ignored) {
                    messageId = null;
                }
            }
        }

        if (controlKey != null && !controlKey.isBlank()) {
            boolean closed = NotificationManager.closeByControlKey(controlKey);
            if (closed) {
                return true;
            }
        }

        if (messageId != null) {
            return NotificationManager.closeById(messageId);
        }

        return false;
    }

    private void executeTerminalAction(String appId, String token, int actionId, Map<String, Object> payload) {
        String command = null;
        String shellValue = null;
        if (payload != null) {
            Object value = payload.get("command");
            if (value != null) {
                command = value.toString();
            }
            Object shellObject = payload.get("shell");
            if (shellObject != null) {
                shellValue = shellObject.toString();
            }
        }

        String shell = normalizeShell(shellValue);
        String shellLabel = shellLabel(shell);
        String prompt = "cmd".equals(shell) ? CmdRunner.currentPrompt() : PowershellRunner.currentPrompt();

        if (command == null || command.isBlank()) {
            String message = "Otrzymano puste polecenie " + shellLabel + ".";
            sendTerminalErrorEvent(appId, token, actionId, command, message, null, null, prompt, "FAILED", shell);
            acknowledgeAction(appId, token, actionId, "failed", "Puste polecenie " + shellLabel + '.');
            return;
        }

        sendTerminalCommandEvent(appId, token, actionId, command, "RUNNING", null, prompt, shell);

        PowershellRunner.Result result;
        try {
            if ("cmd".equals(shell)) {
                result = CmdRunner.runCommand(command);
            } else {
                result = PowershellRunner.runCommand(command);
            }
        } catch (InterruptedException interrupted) {
            Thread.currentThread().interrupt();
            sendTerminalErrorEvent(appId, token, actionId, command,
                    "Wykonywanie polecenia zostało przerwane.", null, null, prompt, "FAILED", shell);
            sendTerminalCommandEvent(appId, token, actionId, command, "FAILED", null, prompt, shell);
            acknowledgeAction(appId, token, actionId, "failed", "Polecenie przerwane.");
            return;
        } catch (Exception exception) {
            String message = exception.getMessage();
            if (message == null || message.isBlank()) {
                message = exception.getClass().getSimpleName();
            }
            sendTerminalErrorEvent(appId, token, actionId, command, message, null, null, prompt, "FAILED", shell);
            sendTerminalCommandEvent(appId, token, actionId, command, "FAILED", null, prompt, shell);
            acknowledgeAction(appId, token, actionId, "failed", message);
            return;
        }

        long durationMs = result.durationMs();
        if (result.isSuccess()) {
            sendTerminalOutputEvent(appId, token, actionId, command, result.output(), durationMs, prompt, shell);
            sendTerminalCommandEvent(appId, token, actionId, command, "SUCCESS", durationMs, prompt, shell);
            acknowledgeAction(appId, token, actionId, "completed", null);
        } else {
            String errorMessage = result.output();
            if (errorMessage == null || errorMessage.isBlank()) {
                errorMessage = result.timedOut()
                        ? "Polecenie zostało przerwane po przekroczeniu limitu czasu."
                        : shellLabel + " zwrócił kod " + result.exitCode();
            }
            String status = result.timedOut() ? "TIMEOUT" : "FAILED";
            sendTerminalErrorEvent(appId, token, actionId, command, errorMessage, durationMs,
                    result.exitCode(), prompt, status, shell);
            sendTerminalCommandEvent(appId, token, actionId, command, status, durationMs, prompt, shell);
            acknowledgeAction(appId, token, actionId, "failed", errorMessage);
        }
    }

    private void sendTerminalCommandEvent(String appId, String token, int actionId, String command,
                                          String status, Long durationMs, String prompt, String shell) {
        Map<String, Object> event = new HashMap<>();
        event.put("type", "POWERSHELL_COMMAND");
        event.put("status", status);
        event.put("details", command);
        event.put("command", command);
        event.put("prompt", prompt);
        event.put("direction", "outbound");
        event.put("action_id", actionId);
        event.put("shell", shell);
        if (durationMs != null) {
            event.put("duration_ms", durationMs);
        }

        EventReporter.reportEvent(baseUrl, appId, token, event);
    }

    private void sendTerminalOutputEvent(String appId, String token, int actionId, String command,
                                         String output, long durationMs, String prompt, String shell) {
        Map<String, Object> event = new HashMap<>();
        event.put("type", "POWERSHELL_OUTPUT");
        event.put("status", "SUCCESS");
        event.put("command", command);
        event.put("output", output);
        event.put("direction", "inbound");
        event.put("action_id", actionId);
        event.put("duration_ms", durationMs);
        event.put("prompt", prompt);
        event.put("shell", shell);

        EventReporter.reportEvent(baseUrl, appId, token, event);
    }

    private void sendTerminalErrorEvent(String appId, String token, int actionId, String command,
                                        String message, Long durationMs, Integer exitCode, String prompt,
                                        String status, String shell) {
        Map<String, Object> event = new HashMap<>();
        event.put("type", "POWERSHELL_ERROR");
        event.put("status", status != null ? status : "FAILED");
        event.put("command", command);
        event.put("message", message);
        event.put("direction", "inbound");
        event.put("action_id", actionId);
        if (durationMs != null) {
            event.put("duration_ms", durationMs);
        }
        if (exitCode != null) {
            event.put("exit_code", exitCode);
        }
        event.put("prompt", prompt);
        event.put("shell", shell);

        EventReporter.reportEvent(baseUrl, appId, token, event);
    }

    private String normalizeShell(String shell) {
        if (shell == null) {
            return "powershell";
        }
        String normalized = shell.trim().toLowerCase(Locale.ROOT);
        if ("cmd".equals(normalized) || "command".equals(normalized)) {
            return "cmd";
        }
        return "powershell";
    }

    private String shellLabel(String shell) {
        return "cmd".equals(shell) ? "CMD" : "PowerShell";
    }

    private boolean triggerStatusRefresh(String appId, String token) {
        try {
            System.out.println("[MessagePoller] Triggering status refresh");
            StatusReporter.sendOnlineHeartbeat(baseUrl, appId, token, 30);
            return true;
        } catch (Exception e) {
            System.out.println("[MessagePoller] Status refresh failed: " + e.getMessage());
            e.printStackTrace();
            return false;
        }
    }

    private boolean triggerHardwareRefresh(String appId, String token) {
        try {
            System.out.println("[MessagePoller] Triggering hardware refresh");
            return HardwareReporter.sendSnapshot(baseUrl, appId, token);
        } catch (Exception e) {
            System.out.println("[MessagePoller] Hardware refresh failed: " + e.getMessage());
            e.printStackTrace();
            return false;
        }
    }

    private boolean triggerLocationRefresh(String appId, String token) {
        try {
            System.out.println("[MessagePoller] Triggering location refresh");
            return LocationReporter.sendSnapshot(baseUrl, appId, token);
        } catch (Exception e) {
            System.out.println("[MessagePoller] Location refresh failed: " + e.getMessage());
            e.printStackTrace();
            return false;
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
        payload.put("application_id", appId);
        payload.put("token", token);
        payload.put("kind", "command");
        payload.put("id", actionId);
        payload.put("status", status);
        if (message != null && !message.isBlank()) {
            payload.put("message", message);
        }

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/acknowledge.php", json);
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        } catch (Exception e) {
            e.printStackTrace();
        }
    }

    private void acknowledgeMessage(String appId, String token, int messageId) {
        Map<String, Object> payload = new HashMap<>();
        payload.put("application_id", appId);
        payload.put("token", token);
        payload.put("kind", "message");
        payload.put("id", messageId);

        try {
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/acknowledge.php", json);
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        } catch (Exception e) {
            e.printStackTrace();
        }
    }

    private boolean isAuthFailure(Map<String, Object> payload) {
        Object error = payload.get("error");
        if (error == null) {
            return false;
        }
        String code = error.toString().toLowerCase();
        return code.contains("invalid_token")
                || code.contains("unauthorized")
                || code.contains("auth")
                || code.contains("not_found");
    }

    @FunctionalInterface
    private interface ThrowingAction {
        void run() throws Exception;
    }
}

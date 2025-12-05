package pl.tomekf1846.Agent.Agent.Tasks;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.System.*;
import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Agent.API.EventReporter;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Streaming.ScreenManager;
import pl.tomekf1846.Agent.Agent.Notifications.NotificationManager;
import pl.tomekf1846.Agent.Agent.Notifications.NotificationPayload;
import pl.tomekf1846.Agent.Agent.Notifications.PersistentNotificationStore;
import pl.tomekf1846.Agent.Agent.Runtime.AgentRuntimeInfo;
import pl.tomekf1846.Agent.Agent.Runtime.AutostartManager;
import pl.tomekf1846.Agent.Agent.Shell.CmdRunner;
import pl.tomekf1846.Agent.Agent.Shell.PowershellRunner;
import pl.tomekf1846.Agent.Agent.Proxy.WebFilteringModule;
import pl.tomekf1846.Agent.Agent.Update.UpdateNotificationManager;

import java.io.InputStream;
import java.io.OutputStream;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardOpenOption;
import java.util.HashMap;
import java.util.Iterator;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.function.Supplier;
import java.util.stream.Stream;
import java.util.zip.ZipEntry;
import java.util.zip.ZipInputStream;

public final class MessagePoller implements Runnable, AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final String baseUrl;
    private final PersistentNotificationStore notificationStore;
    private ResilientTaskScheduler scheduler;
    private volatile String applicationId;
    private volatile String token;
    private final AtomicBoolean running = new AtomicBoolean();
    private ScreenManager screenManager;
    private final Map<Integer, NotificationPayload> persistentNotifications = new ConcurrentHashMap<>();
    private final Map<Integer, String> persistentNotificationKeys = new ConcurrentHashMap<>();
    private final Map<String, Integer> persistentIdsByKey = new ConcurrentHashMap<>();
    private WebFilteringModule webFilteringModule;
    private final UpdateNotificationManager updateNotificationManager = new UpdateNotificationManager();

    public MessagePoller(Path stateDir, String baseUrl) {
        this.baseUrl = baseUrl;
        Path parent = stateDir != null ? stateDir : AgentDirectories.resolveConfigDir();
        this.notificationStore = new PersistentNotificationStore(parent);
    }

    @Override
    public void run() {
        running.set(true);
        try {
            if (!loadConfiguration()) {
                AgentLogger.log(LogCategory.ERROR, "Unable to start poller – missing credentials");
                return;
            }
            AgentLogger.log(LogCategory.INFO, "Message poller starting for application " + applicationId);
            scheduler = new ResilientTaskScheduler(4, "agent-executor");
            scheduler.scheduleWithFixedDelay("request-poll", this::pollRequests, 0L, 1L, TimeUnit.SECONDS);
            scheduler.scheduleWithFixedDelay("hardware-sync", this::syncHardware, 10L, 15L, TimeUnit.MINUTES);
            scheduler.scheduleWithFixedDelay("performance-sync", this::syncPerformance, 5L, 10L, TimeUnit.SECONDS);
            scheduler.scheduleWithFixedDelay("network-map", this::syncNetworkMap, 3L, 20L, TimeUnit.MINUTES);
            scheduler.scheduleWithFixedDelay("heartbeat", this::sendHeartbeat, 5L, 5L, TimeUnit.SECONDS);
            startScreenStreamingIfEnabled();
            startWebFiltering();
            restorePersistentNotifications();
            syncNetworkMap();

            while (running.get()) {
                try {
                    Thread.sleep(TimeUnit.SECONDS.toMillis(5));
                } catch (InterruptedException e) {
                    if (!running.get()) {
                        Thread.currentThread().interrupt();
                        break;
                    }
                    AgentLogger.log(LogCategory.WARNING,
                            "Message poller sleep interrupted unexpectedly: " + e.getMessage());
                }
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Message poller crashed: " + e.getMessage(), e);
        } finally {
            close();
        }
    }

    @Override
    public void close() {
        if (running.compareAndSet(true, false)) {
            if (scheduler != null) {
                scheduler.close();
            }
            StatusReporter.sendOffline(baseUrl, applicationId, token);
        }
        if (screenManager != null) {
            screenManager.close();
            screenManager = null;
        }
        if (webFilteringModule != null) {
            webFilteringModule.close();
            webFilteringModule = null;
        }
        updateNotificationManager.close();
    }

    private boolean loadConfiguration() {
        AgentRegistryStore.AgentCredentials credentials = AgentRegistryStore.loadCredentials();
        applicationId = credentials.applicationId();
        token = credentials.token();
        if (hasCredentials()) {
            AgentLogger.updateCredentials(applicationId, token);
            return true;
        }
        return false;
    }

    private boolean hasCredentials() {
        return applicationId != null && !applicationId.isBlank() && token != null && !token.isBlank();
    }

    private void pollRequests() {
        if (!hasCredentials()) {
            return;
        }
        try {
            fetchAndProcessRequests(applicationId, token);
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }

    private void syncHardware() {
        if (!hasCredentials()) {
            return;
        }
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_HARDWARE_REFRESH)) {
            return;
        }
        if (HardwareReporter.sendSnapshot(baseUrl, applicationId, token)) {
            AgentLogger.log(LogCategory.TASK, "Hardware snapshot uploaded");
        }
    }

    private void syncPerformance() {
        if (!hasCredentials()) {
            return;
        }
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_PERFORMANCE_REFRESH)) {
            return;
        }
        if (PerformanceReporter.sendSnapshot(baseUrl, applicationId, token)) {
            AgentLogger.log(LogCategory.TASK, "Performance snapshot uploaded");
        }
    }

    private void syncNetworkMap() {
        if (!hasCredentials()) {
            return;
        }
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_NETWORK_MAP)) {
            return;
        }
        if (NetworkMapReporter.sendSnapshot(baseUrl, applicationId, token)) {
            AgentLogger.log(LogCategory.TASK, "Network map uploaded");
        }
    }

    private void sendHeartbeat() {
        if (!hasCredentials()) {
            return;
        }
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_STATUS_REFRESH)) {
            return;
        }
        StatusReporter.sendOnlineHeartbeat(baseUrl, applicationId, token, 5);
    }

    private void startScreenStreamingIfEnabled() {
        if (!AgentRuntimeInfo.isScreenStreamingEnabled()) {
            AgentLogger.log(LogCategory.INFO,
                    "Screen streaming is disabled by configuration. Skipping media initialisation.");
            return;
        }
        if (!hasCredentials()) {
            AgentLogger.log(LogCategory.WARNING,
                    "Screen streaming skipped – missing credentials.");
            return;
        }
        try {
            screenManager = new ScreenManager(baseUrl, applicationId, token);
            screenManager.start();
        } catch (Throwable error) {
            screenManager = null;
            AgentLogger.log(LogCategory.ERROR,
                    "Screen streaming failed to start: " + error.getMessage(), error);
        }
    }

    private void startWebFiltering() {
        if (webFilteringModule != null) {
            return;
        }
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.WEB_FILTERING)) {
            AgentLogger.log(LogCategory.INFO,
                    "Moduł filtrowania stron jest wyłączony w konfiguracji. Pomijam inicjalizację.");
            return;
        }
        if (!hasCredentials()) {
            return;
        }
        try {
            webFilteringModule = new WebFilteringModule(baseUrl, applicationId);
            webFilteringModule.start();
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Nie udało się uruchomić modułu filtrowania: " + e.getMessage(), e);
        }
    }

    private void restorePersistentNotifications() {
        Map<Integer, NotificationPayload> stored = notificationStore.loadAll();
        if (stored.isEmpty()) {
            return;
        }
        for (Map.Entry<Integer, NotificationPayload> entry : stored.entrySet()) {
            Integer messageId = entry.getKey();
            NotificationPayload payload = entry.getValue();
            if (messageId == null || payload == null || payload.closable()) {
                continue;
            }
            NotificationPayload resolved = payload.withBaseUrl(baseUrl);
            registerPersistentNotification(messageId, resolved);
            NotificationManager.show(resolved);
        }
    }

    private void fetchAndProcessRequests(String appId, String tok) throws InterruptedException {
        try {
            String query = "?application_id=" + URLEncoder.encode(appId, StandardCharsets.UTF_8)
                    + "&token=" + URLEncoder.encode(tok, StandardCharsets.UTF_8);
            String body = HttpUtil.get(baseUrl + "/requests.php" + query);
            String trimmedBody = body.trim();
            if (!trimmedBody.isEmpty()) {
                if (!(trimmedBody.startsWith("{") || trimmedBody.startsWith("["))) {
                    String snippet = trimmedBody.length() > 200 ? trimmedBody.substring(0, 200) + "…" : trimmedBody;
                    AgentLogger.log(LogCategory.ERROR,
                            "Failed to fetch requests: Unexpected response content: " + snippet);
                    return;
                }

                Map<String, Object> parsed = MAPPER.readValue(trimmedBody, new TypeReference<>() {
                });
                if (!Boolean.TRUE.equals(parsed.get("success"))) {
                    if (isAuthFailure(parsed)) {
                        AgentLogger.log(LogCategory.ERROR, "Server rejected stored credentials: "
                                + parsed.getOrDefault("error", "unknown_error"));
                    }
                    return;
                }
                List<Map<String, Object>> messages = (List<Map<String, Object>>) parsed.get("messages");
                if (messages != null) {
                    for (Map<String, Object> message : messages) {
                        int messageId = ((Number) message.get("id")).intValue();
                        boolean closableFlag = isMessageClosable(message);
                        boolean acknowledged = false;
                        try {
                            NotificationPayload payload = NotificationPayload.fromMap(MAPPER, message)
                                    .withBaseUrl(baseUrl);
                            if (payload.closable()) {
                                closableFlag = true;
                                removePersistentNotification(messageId);
                                NotificationManager.show(payload);
                                acknowledgeMessage(appId, tok, messageId);
                                acknowledged = true;
                            } else {
                                handlePersistentNotification(messageId, payload);
                            }
                        } catch (Exception parseError) {
                            AgentLogger.log(LogCategory.ERROR, "Failed to render notification: " + parseError.getMessage(), parseError);
                            String type = String.valueOf(message.getOrDefault("type", "INFO"));
                            String title = String.valueOf(message.getOrDefault("title", type));
                            String bodyText = String.valueOf(message.getOrDefault("body", ""));
                            showLegacyMessage(type, title, bodyText, closableFlag);
                        }
                        if (closableFlag && !acknowledged) {
                            acknowledgeMessage(appId, tok, messageId);
                        }
                    }
                }

                List<Map<String, Object>> commands = (List<Map<String, Object>>) parsed.get("commands");
                if (commands != null) {
                    processRemoteCommands(appId, tok, commands);
                }

                Map<String, Object> updatePayload = asObjectMap(parsed.get("update"));
                updateNotificationManager.handlePayload(updatePayload);
            } else {
                AgentLogger.log(LogCategory.ERROR, "Failed to fetch requests: Empty response body");
            }
        } catch (InterruptedException e) {
            throw e;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to fetch requests: " + e.getMessage(), e);
        }
    }

    @SuppressWarnings("unchecked")
    private Map<String, Object> asObjectMap(Object value) {
        if (value instanceof Map<?, ?> map) {
            try {
                return (Map<String, Object>) map;
            } catch (ClassCastException ignored) {
                return null;
            }
        }
        return null;
    }

    private void showLegacyMessage(String type, String title, String msg, boolean closable) {
        switch (type.toUpperCase(Locale.ROOT)) {
            case "ERROR" -> WinAPI.showError(title, msg, closable);
            case "WARNING" -> WinAPI.showWarning(title, msg, closable);
            default -> WinAPI.showInfo(title, msg, closable);
        }
    }

    private void processRemoteCommands(String appId, String tok, List<Map<String, Object>> commands) {
        for (Map<String, Object> action : commands) {
            int actionId = ((Number) action.get("id")).intValue();
            String type = String.valueOf(action.get("type"));
            AgentLogger.log(LogCategory.TASK, "Executing remote action " + type + " (#" + actionId + ")");
            if ("RESTART".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "RESTART",
                        AgentFeatureToggles.Flag.REMOTE_RESTART, true)) {
                    continue;
                }
                executePowerAction(appId, tok, actionId, "RESTART", SystemController::restartComputer);
            } else if ("SHUTDOWN".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "SHUTDOWN",
                        AgentFeatureToggles.Flag.REMOTE_SHUTDOWN, true)) {
                    continue;
                }
                executePowerAction(appId, tok, actionId, "SHUTDOWN", SystemController::shutdownComputer);
            } else if ("KILL_PROCESS".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                if (isActionDisabled(appId, tok, actionId, "KILL_PROCESS",
                        AgentFeatureToggles.Flag.REMOTE_KILL_PROCESS, true)) {
                    continue;
                }
                executeKillProcessAction(appId, tok, actionId, payload);
            } else if ("REFRESH_STATUS".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "REFRESH_STATUS",
                        AgentFeatureToggles.Flag.REMOTE_STATUS_REFRESH, false)) {
                    continue;
                }
                boolean success = triggerStatusRefresh(appId, tok);
                acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed",
                        success ? null : "Heartbeat refresh failed");
            } else if ("REFRESH_HARDWARE".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "REFRESH_HARDWARE",
                        AgentFeatureToggles.Flag.REMOTE_HARDWARE_REFRESH, false)) {
                    continue;
                }
                boolean success = triggerHardwareRefresh(appId, tok);
                acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed",
                        success ? null : "Hardware refresh failed");
            } else if ("REFRESH_LOCATION".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "REFRESH_LOCATION",
                        AgentFeatureToggles.Flag.REMOTE_LOCATION_REFRESH, false)) {
                    continue;
                }
                boolean success = triggerLocationRefresh(appId, tok);
                acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed",
                        success ? null : "Location refresh failed");
            } else if ("REFRESH_NETWORK_MAP".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "REFRESH_NETWORK_MAP",
                        AgentFeatureToggles.Flag.REMOTE_NETWORK_MAP, false)) {
                    continue;
                }
                boolean success = triggerNetworkMapRefresh(appId, tok);
                acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed",
                        success ? null : "Network map refresh failed");
            } else if ("REQUEST_ADMIN_PRIVILEGES".equalsIgnoreCase(type)
                    || "ELEVATE_PRIVILEGES".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "REQUEST_ADMIN_PRIVILEGES",
                        AgentFeatureToggles.Flag.REQUEST_ELEVATION, false)) {
                    continue;
                }
                boolean success = AgentRuntimeInfo.requestElevationPrompt();
                if (success && AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_HARDWARE_REFRESH)) {
                    HardwareReporter.sendSnapshot(baseUrl, appId, tok);
                }
                acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed",
                        success ? null : "UAC prompt failure");
            } else if ("CLOSE_NOTIFICATION".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                if (isActionDisabled(appId, tok, actionId, "CLOSE_NOTIFICATION",
                        AgentFeatureToggles.Flag.CLOSE_NOTIFICATION, false)) {
                    continue;
                }
                boolean success = handleCloseNotification(payload);
                acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed",
                        success ? null : "Notification not found");
            } else if ("CONFIGURE_AUTOSTART".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                if (isActionDisabled(appId, tok, actionId, "CONFIGURE_AUTOSTART",
                        AgentFeatureToggles.Flag.CONFIGURE_AUTOSTART, true)) {
                    continue;
                }
                executeAutostartAction(appId, tok, actionId, payload);
            } else if ("RUN_POWERSHELL".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                if (isActionDisabled(appId, tok, actionId, "RUN_POWERSHELL",
                        AgentFeatureToggles.Flag.RUN_POWERSHELL, false)) {
                    continue;
                }
                executeTerminalAction(appId, tok, actionId, payload);
            } else if ("LOGOUT_USER".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "LOGOUT_USER",
                        AgentFeatureToggles.Flag.LOGOUT_USER, true)) {
                    continue;
                }
                executeLogoutUserAction(appId, tok, actionId);
            } else if ("LOGIN_USER".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                if (isActionDisabled(appId, tok, actionId, "LOGIN_USER",
                        AgentFeatureToggles.Flag.LOGIN_USER, true)) {
                    continue;
                }
                executeLoginUserAction(appId, tok, actionId, payload);
            } else if ("WAKE_REMOTE_COMPUTER".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                if (isActionDisabled(appId, tok, actionId, "WAKE_REMOTE_COMPUTER",
                        AgentFeatureToggles.Flag.WAKE_REMOTE_COMPUTER, true)) {
                    continue;
                }
                executeWakeRemoteComputerAction(appId, tok, actionId, payload);
            } else if ("LOCK_MOUSE".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "LOCK_MOUSE",
                        AgentFeatureToggles.Flag.LOCK_MOUSE, true)) {
                    continue;
                }
                handleLockAction(appId, tok, actionId, "LOCK_MOUSE",
                        () -> InputLockManager.getInstance().lockMouse());
            } else if ("UNLOCK_MOUSE".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "UNLOCK_MOUSE",
                        AgentFeatureToggles.Flag.UNLOCK_MOUSE, true)) {
                    continue;
                }
                handleLockAction(appId, tok, actionId, "UNLOCK_MOUSE",
                        () -> InputLockManager.getInstance().unlockMouse());
            } else if ("LOCK_KEYBOARD".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "LOCK_KEYBOARD",
                        AgentFeatureToggles.Flag.LOCK_KEYBOARD, true)) {
                    continue;
                }
                handleLockAction(appId, tok, actionId, "LOCK_KEYBOARD",
                        () -> InputLockManager.getInstance().lockKeyboard());
            } else if ("UNLOCK_KEYBOARD".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "UNLOCK_KEYBOARD",
                        AgentFeatureToggles.Flag.UNLOCK_KEYBOARD, true)) {
                    continue;
                }
                handleLockAction(appId, tok, actionId, "UNLOCK_KEYBOARD",
                        () -> InputLockManager.getInstance().unlockKeyboard());
            } else if ("LOCK_COMPUTER".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : Map.of();
                if (isActionDisabled(appId, tok, actionId, "LOCK_COMPUTER",
                        AgentFeatureToggles.Flag.LOCK_COMPUTER, true)) {
                    continue;
                }
                LockScreenConfiguration configuration = null;
                Object configPayload = payload != null ? payload.get("configuration") : null;
                if (configPayload instanceof Map<?, ?> configMap) {
                    @SuppressWarnings("unchecked")
                    Map<String, Object> cast = (Map<String, Object>) configMap;
                    configuration = LockScreenConfiguration.fromPayload(cast);
                }
                LockScreenConfiguration finalConfiguration = configuration;
                handleLockAction(appId, tok, actionId, "LOCK_COMPUTER",
                        () -> InputLockManager.getInstance().lockComputer(finalConfiguration));
            } else if ("UNLOCK_COMPUTER".equalsIgnoreCase(type)) {
                if (isActionDisabled(appId, tok, actionId, "UNLOCK_COMPUTER",
                        AgentFeatureToggles.Flag.UNLOCK_COMPUTER, true)) {
                    continue;
                }
                handleLockAction(appId, tok, actionId, "UNLOCK_COMPUTER",
                        () -> InputLockManager.getInstance().unlockComputer());
            } else if ("APPLY_AGENT_UPDATE".equalsIgnoreCase(type)
                    || "UPDATE_AGENT".equalsIgnoreCase(type)) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                if (isActionDisabled(appId, tok, actionId, "APPLY_AGENT_UPDATE",
                        AgentFeatureToggles.Flag.APPLY_AGENT_UPDATE, true)) {
                    continue;
                }
                executeAgentUpdateAction(appId, tok, actionId, payload);
            } else if (type != null && type.toUpperCase(Locale.ROOT).startsWith("FILE_")) {
                Map<String, Object> payload = action.get("payload") instanceof Map
                        ? (Map<String, Object>) action.get("payload") : null;
                executeFileManagerAction(appId, tok, actionId, type, payload);
            } else {
                acknowledgeAction(appId, tok, actionId, "failed", "Unsupported action: " + type);
            }
        }
    }

    private boolean isActionDisabled(String appId,
                                     String tok,
                                     int actionId,
                                     String actionType,
                                     AgentFeatureToggles.Flag flag,
                                     boolean reportLifecycle) {
        if (AgentFeatureToggles.isEnabled(flag)) {
            return false;
        }
        String message = "Funkcja jest wyłączona w ustawieniach agenta.";
        AgentLogger.log(LogCategory.TASK,
                actionType + " pominięta – funkcja wyłączona w konfiguracji.");
        acknowledgeAction(appId, tok, actionId, "failed", message);
        if (reportLifecycle) {
            reportLifecycleEvent(appId, tok, actionType, false, message);
        }
        return true;
    }

    private void handleLockAction(String appId,
                                   String tok,
                                   int actionId,
                                   String eventType,
                                   Supplier<InputLockManager.ActionOutcome> operation) {
        InputLockManager.ActionOutcome outcome;
        try {
            outcome = operation.get();
        } catch (Exception e) {
            String message = e.getMessage();
            if (message == null || message.isBlank()) {
                message = e.getClass().getSimpleName();
            }
            AgentLogger.log(LogCategory.ERROR, eventType + " failed: " + message, e);
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, eventType, false, message);
            return;
        }

        boolean success = outcome.success();
        String message = outcome.message();
        acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed", message);
        reportLifecycleEvent(appId, tok, eventType, success, message);
        if (success) {
            triggerStatusRefresh(appId, tok);
        }
    }

    private void executeAutostartAction(String appId,
                                        String tok,
                                        int actionId,
                                        Map<String, Object> payload) {
        String modeValue = null;
        if (payload != null && payload.get("mode") != null) {
            modeValue = String.valueOf(payload.get("mode"));
        }

        AutostartManager.Mode mode = AutostartManager.Mode.USER;
        if (modeValue != null) {
            String normalized = modeValue.trim().toLowerCase(Locale.ROOT);
            if (normalized.equals("admin") || normalized.equals("administrator")) {
                mode = AutostartManager.Mode.ADMIN;
            } else if (normalized.equals("disabled") || normalized.equals("off")
                    || normalized.equals("none")) {
                mode = AutostartManager.Mode.DISABLED;
            } else if (!normalized.equals("user") && !normalized.equals("standard")) {
                acknowledgeAction(appId, tok, actionId, "failed", "Nieobsługiwany tryb autostartu: " + normalized);
                reportLifecycleEvent(appId, tok, "CONFIGURE_AUTOSTART", false,
                        "Nieobsługiwany tryb autostartu: " + normalized);
                return;
            }
        }

        AutostartManager.Result result = AutostartManager.configure(mode);
        boolean success = result.success();
        String message = result.message();
        acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed", message);
        reportLifecycleEvent(appId, tok, "CONFIGURE_AUTOSTART", success, message);

        if (success && AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_STATUS_REFRESH)) {
            try {
                StatusReporter.sendOnlineHeartbeat(baseUrl, appId, tok, 5);
            } catch (Exception e) {
                AgentLogger.log(LogCategory.WARNING, "Failed to push autostart status update: " + e.getMessage(), e);
            }
        }
    }

    private void executeAgentUpdateAction(String appId,
                                          String tok,
                                          int actionId,
                                          Map<String, Object> payload) {
        String downloadUrl = sanitizeString(payload != null ? payload.get("download_url") : null);
        String targetVersion = sanitizeString(payload != null ? payload.get("target_version") : null);
        if (downloadUrl == null) {
            String message = "Brak adresu pobierania aktualizacji.";
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, "APPLY_AGENT_UPDATE", false, message);
            return;
        }

        Path updatesDir = AgentDirectories.resolveUpdatesDir();
        Path workingDir;
        try {
            Files.createDirectories(updatesDir);
            String prefix = targetVersion != null ? targetVersion.replaceAll("[^a-zA-Z0-9._-]", "-") : "update";
            prefix = prefix.isBlank() ? "update" : prefix;
            workingDir = Files.createTempDirectory(updatesDir, prefix + "-");
        } catch (Exception e) {
            String message = "Nie udało się przygotować katalogu aktualizacji: " + e.getMessage();
            AgentLogger.log(LogCategory.ERROR, message, e);
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, "APPLY_AGENT_UPDATE", false, message);
            return;
        }

        Path archivePath = workingDir.resolve("agent-update.zip");
        try {
            byte[] archiveBytes = HttpUtil.getBytes(downloadUrl);
            Files.write(archivePath, archiveBytes, StandardOpenOption.CREATE, StandardOpenOption.TRUNCATE_EXISTING);
        } catch (Exception e) {
            String message = "Nie udało się pobrać archiwum aktualizacji: " + e.getMessage();
            AgentLogger.log(LogCategory.ERROR, message, e);
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, "APPLY_AGENT_UPDATE", false, message);
            return;
        }

        Path extractionDir = workingDir.resolve("extract");
        try {
            Files.createDirectories(extractionDir);
            extractZipArchive(archivePath, extractionDir);
        } catch (Exception e) {
            String message = "Nie udało się rozpakować aktualizacji: " + e.getMessage();
            AgentLogger.log(LogCategory.ERROR, message, e);
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, "APPLY_AGENT_UPDATE", false, message);
            return;
        }

        Path installer;
        try {
            installer = findUpdateInstaller(extractionDir);
        } catch (Exception e) {
            String message = "Nie udało się wyszukać pliku instalacyjnego: " + e.getMessage();
            AgentLogger.log(LogCategory.ERROR, message, e);
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, "APPLY_AGENT_UPDATE", false, message);
            return;
        }

        if (installer == null) {
            String message = "Archiwum aktualizacji nie zawiera pliku instalacyjnego.";
            AgentLogger.log(LogCategory.ERROR, message);
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, "APPLY_AGENT_UPDATE", false, message);
            return;
        }

        try {
            launchInstaller(installer);
            AgentLogger.log(LogCategory.INFO, "Uruchomiono instalator aktualizacji: " + installer);
        } catch (Exception e) {
            String message = "Nie udało się uruchomić instalatora aktualizacji: " + e.getMessage();
            AgentLogger.log(LogCategory.ERROR, message, e);
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, "APPLY_AGENT_UPDATE", false, message);
            return;
        }

        String successMessage = targetVersion != null
                ? "Uruchomiono instalator aktualizacji do wersji " + targetVersion + ". "
                : "Uruchomiono instalator aktualizacji.";
        acknowledgeAction(appId, tok, actionId, "completed", successMessage.trim());
        reportLifecycleEvent(appId, tok, "APPLY_AGENT_UPDATE", true, successMessage.trim());

        try {
            triggerStatusRefresh(appId, tok);
        } catch (Exception ignored) {
            // status refresh is best effort
        }
    }

    private void executeKillProcessAction(String appId, String tok, int actionId, Map<String, Object> payload) {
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
            AgentLogger.log(LogCategory.ERROR, "Nie udało się zakończyć procesu: " + errorMessage, actionError);
        }

        if (success) {
            acknowledgeAction(appId, tok, actionId, "completed", null);
        } else {
            acknowledgeAction(appId, tok, actionId, "failed", errorMessage);
        }

        reportLifecycleEvent(appId, tok, "KILL_PROCESS", success, errorMessage);
    }

    private void executeLogoutUserAction(String appId, String tok, int actionId) {
        boolean success = false;
        String message = null;
        try {
            UserSessionManager.Result result = UserSessionManager.logoutCurrentUser();
            success = result.success();
            message = result.message();
        } catch (Exception e) {
            message = e.getMessage();
            if (message == null || message.isBlank()) {
                message = e.getClass().getSimpleName();
            }
            AgentLogger.log(LogCategory.ERROR, "LOGOUT_USER failed: " + message, e);
        }

        acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed", message);
        reportLifecycleEvent(appId, tok, "LOGOUT_USER", success, message);

        if (success) {
            triggerStatusRefresh(appId, tok);
        }
    }

    private void executeLoginUserAction(String appId, String tok, int actionId, Map<String, Object> payload) {
        String username = sanitizeString(payload != null ? payload.get("username") : null);
        if (username == null) {
            String message = "Nie podano nazwy użytkownika.";
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, "LOGIN_USER", false, message);
            return;
        }

        String rawType = sanitizeString(payload != null ? payload.get("credential_type") : null);
        UserSessionManager.CredentialType credentialType = UserSessionManager.CredentialType.fromString(rawType);

        String credential = "";
        if (payload != null && payload.containsKey("credential")) {
            Object rawCredential = payload.get("credential");
            if (rawCredential instanceof String text) {
                credential = text;
            } else if (rawCredential instanceof Number number) {
                credential = Objects.toString(number);
            } else {
                String sanitized = sanitizeString(rawCredential);
                if (sanitized != null) {
                    credential = sanitized;
                }
            }
        }

        if (credentialType.requiresSecret() && credential.trim().isEmpty()) {
            String message = "Brak hasła lub PIN-u dla wybranego trybu logowania.";
            acknowledgeAction(appId, tok, actionId, "failed", message);
            reportLifecycleEvent(appId, tok, "LOGIN_USER", false, message);
            return;
        }

        boolean success = false;
        String message;
        try {
            UserSessionManager.Result result = UserSessionManager.loginUser(username, credential, credentialType);
            success = result.success();
            message = result.message();
        } catch (Exception e) {
            message = e.getMessage();
            if (message == null || message.isBlank()) {
                message = e.getClass().getSimpleName();
            }
            AgentLogger.log(LogCategory.ERROR, "LOGIN_USER failed: " + message, e);
        }

        acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed", message);
        reportLifecycleEvent(appId, tok, "LOGIN_USER", success, message);

        if (success) {
            triggerStatusRefresh(appId, tok);
        }
    }

    private void executeWakeRemoteComputerAction(String appId, String tok, int actionId, Map<String, Object> payload) {
        WakeOnLanManager.WakeRequest request = WakeOnLanManager.fromPayload(payload);
        WakeOnLanManager.WakeResult result = WakeOnLanManager.dispatch(request);
        boolean success = result.success();
        String message = result.message();

        acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed", message);
        reportLifecycleEvent(appId, tok, "WAKE_REMOTE_COMPUTER", success, message);
    }

    private void executeFileManagerAction(String appId, String tok, int actionId, String actionType,
                                          Map<String, Object> payload) {
        FileManager.Operation operation = FileManager.Operation.fromAction(actionType);
        AgentFeatureToggles.Flag feature = featureForOperation(operation);
        if (!AgentFeatureToggles.isEnabled(feature)) {
            String message = "Operacja menedżera plików została wyłączona w konfiguracji agenta.";
            AgentLogger.log(LogCategory.TASK,
                    operation.name() + " pominięta – moduł plików wyłączony w ustawieniach.");
            acknowledgeAction(appId, tok, actionId, "failed", message);
            return;
        }
        scheduler.submitAsync("file-manager-action", () -> {
            FileManager.Result result = FileManager.execute(operation, payload != null ? payload : Map.of());
            boolean success = result.success();
            acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed",
                    success ? null : result.message());
            sendFileManagerResult(appId, tok, actionId, result);
        });
    }

    private void sendFileManagerResult(String appId, String tok, int actionId, FileManager.Result result) {
        try {
            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", appId);
            payload.put("token", tok);
            payload.put("action_id", actionId);
            payload.put("result", result.toMap());
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/file_manager_results.php", json);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to deliver file manager result: " + e.getMessage(), e);
        }
    }

    private AgentFeatureToggles.Flag featureForOperation(FileManager.Operation operation) {
        return switch (operation) {
            case LIST -> AgentFeatureToggles.Flag.FILE_LIST;
            case DELETE -> AgentFeatureToggles.Flag.FILE_DELETE;
            case RENAME -> AgentFeatureToggles.Flag.FILE_RENAME;
            case DOWNLOAD -> AgentFeatureToggles.Flag.FILE_DOWNLOAD;
            case UPLOAD -> AgentFeatureToggles.Flag.FILE_UPLOAD;
            case PREVIEW -> AgentFeatureToggles.Flag.FILE_PREVIEW;
            case CREATE_DIRECTORY -> AgentFeatureToggles.Flag.FILE_CREATE_DIRECTORY;
            case SAVE_TEXT -> AgentFeatureToggles.Flag.FILE_SAVE_TEXT;
        };
    }

    private void extractZipArchive(Path archive, Path destination) throws Exception {
        try (InputStream input = Files.newInputStream(archive);
             ZipInputStream zip = new ZipInputStream(input)) {
            ZipEntry entry;
            byte[] buffer = new byte[8192];
            while ((entry = zip.getNextEntry()) != null) {
                String name = entry.getName();
                if (name.isBlank()) {
                    continue;
                }
                Path resolved = destination.resolve(name).normalize();
                if (!resolved.startsWith(destination)) {
                    throw new IllegalStateException("Nieprawidłowa ścieżka w archiwum: " + name);
                }
                if (entry.isDirectory()) {
                    Files.createDirectories(resolved);
                } else {
                    Path parent = resolved.getParent();
                    if (parent != null) {
                        Files.createDirectories(parent);
                    }
                    try (OutputStream output = Files.newOutputStream(resolved,
                            StandardOpenOption.CREATE, StandardOpenOption.TRUNCATE_EXISTING, StandardOpenOption.WRITE)) {
                        int read;
                        while ((read = zip.read(buffer)) > 0) {
                            output.write(buffer, 0, read);
                        }
                    }
                }
            }
        }
    }

    private Path findUpdateInstaller(Path directory) throws Exception {
        if (directory == null || !Files.exists(directory)) {
            return null;
        }
        Path best = null;
        int bestScore = 0;
        try (Stream<Path> stream = Files.walk(directory)) {
            Iterator<Path> iterator = stream.iterator();
            while (iterator.hasNext()) {
                Path path = iterator.next();
                if (!Files.isRegularFile(path)) {
                    continue;
                }
                int score = scoreUpdateCandidate(path);
                if (score > bestScore) {
                    bestScore = score;
                    best = path;
                }
            }
        }
        return best;
    }

    private int scoreUpdateCandidate(Path path) {
        String fileName = path.getFileName() != null ? path.getFileName().toString().toLowerCase(Locale.ROOT) : "";
        if (fileName.endsWith(".exe")) {
            int bonus = (fileName.contains("update") || fileName.contains("install") || fileName.contains("setup")) ? 10 : 0;
            return 100 + bonus;
        }
        if (fileName.endsWith(".msi")) {
            return 90;
        }
        if (fileName.endsWith(".bat") || fileName.endsWith(".cmd")) {
            return 70;
        }
        if (fileName.endsWith(".ps1")) {
            return 60;
        }
        return 0;
    }

    private void launchInstaller(Path installer) throws Exception {
        String fileName = installer.getFileName() != null ? installer.getFileName().toString().toLowerCase(Locale.ROOT) : "";
        ProcessBuilder builder;
        if (fileName.endsWith(".bat") || fileName.endsWith(".cmd")) {
            builder = new ProcessBuilder("cmd.exe", "/c", installer.toString());
        } else if (fileName.endsWith(".ps1")) {
            builder = new ProcessBuilder("powershell.exe", "-ExecutionPolicy", "Bypass", "-File", installer.toString());
        } else if (fileName.endsWith(".msi")) {
            builder = new ProcessBuilder("msiexec.exe", "/i", installer.toString());
        } else {
            builder = new ProcessBuilder(installer.toString());
        }
        builder.directory(installer.getParent() != null ? installer.getParent().toFile() : null);
        builder.start();
    }

    private String sanitizeString(Object value) {
        if (value == null) {
            return null;
        }
        if (value instanceof String text) {
            String trimmed = text.trim();
            return trimmed.isEmpty() ? null : trimmed;
        }
        if (value instanceof Number number) {
            return Objects.toString(number);
        }
        return null;
    }

    private void executePowerAction(String appId, String tok, int actionId, String type,
                                    CheckedRunnable action) {
        boolean success = false;
        String message = null;
        try {
            action.run();
            success = true;
        } catch (Exception e) {
            message = e.getMessage();
            AgentLogger.log(LogCategory.ERROR, type + " action failed: " + message, e);
        }
        acknowledgeAction(appId, tok, actionId, success ? "completed" : "failed", message);
        reportLifecycleEvent(appId, tok, type, success, message);
    }

    private boolean triggerStatusRefresh(String appId, String tok) {
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_STATUS_REFRESH)) {
            return false;
        }
        try {
            StatusReporter.sendOnlineHeartbeat(baseUrl, appId, tok, 5);
            return true;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Status refresh failed: " + e.getMessage(), e);
            return false;
        }
    }

    private boolean triggerHardwareRefresh(String appId, String tok) {
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_HARDWARE_REFRESH)) {
            return false;
        }
        return HardwareReporter.sendSnapshot(baseUrl, appId, tok);
    }

    private boolean triggerLocationRefresh(String appId, String tok) {
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_LOCATION_REFRESH)) {
            return false;
        }
        return LocationReporter.sendLocation(baseUrl, appId, tok);
    }

    private boolean triggerNetworkMapRefresh(String appId, String tok) {
        if (!AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_NETWORK_MAP)) {
            return false;
        }
        return NetworkMapReporter.sendSnapshot(baseUrl, appId, tok);
    }

    private boolean handleCloseNotification(Map<String, Object> payload) {
        if (payload == null) {
            return false;
        }
        Object idValue = payload.get("id");
        if (idValue == null || String.valueOf(idValue).trim().isEmpty()) {
            Object messageId = payload.get("message_id");
            if (messageId != null && !String.valueOf(messageId).trim().isEmpty()) {
                idValue = messageId;
            } else {
                Object controlKey = payload.get("control_key");
                if (controlKey != null && !String.valueOf(controlKey).trim().isEmpty()) {
                    idValue = controlKey;
                }
            }
        }
        if (idValue == null) {
            return false;
        }
        String text = String.valueOf(idValue).trim();
        if (text.isEmpty()) {
            return false;
        }
        Integer numericId = null;
        boolean closed;
        try {
            numericId = Integer.parseInt(text);
            closed = NotificationManager.closeById(numericId);
        } catch (NumberFormatException ignored) {
            closed = NotificationManager.closeByControlKey(text);
            if (closed) {
                Integer mapped = persistentIdsByKey.get(text);
                if (mapped != null) {
                    numericId = mapped;
                }
            }
        }
        if (!closed) {
            return false;
        }
        if (numericId == null) {
            Integer mapped = persistentIdsByKey.get(text);
            if (mapped != null) {
                numericId = mapped;
            }
        }
        if (numericId != null) {
            removePersistentNotification(numericId);
            if (hasCredentials()) {
                acknowledgeMessage(applicationId, token, numericId);
            }
        }
        return true;
    }

    private void executeTerminalAction(String appId, String tok, int actionId, Map<String, Object> payload) {
        if (payload == null) {
            acknowledgeAction(appId, tok, actionId, "failed", "Missing payload");
            return;
        }
        String shell = String.valueOf(payload.getOrDefault("shell", "powershell"));
        String command = Objects.toString(payload.get("command"), "").trim();
        if (command.isEmpty()) {
            acknowledgeAction(appId, tok, actionId, "failed", "Empty command");
            return;
        }

        scheduler.submitAsync("terminal-exec", () -> {
            try {
                PowershellRunner.Result result;
                if ("cmd".equalsIgnoreCase(shell)) {
                    result = CmdRunner.runCommand(command);
                } else {
                    result = PowershellRunner.runCommand(command);
                }
                Map<String, Object> response = new HashMap<>();
                response.put("exit_code", result.exitCode());
                response.put("output", result.output());
                response.put("duration_ms", result.durationMs());
                response.put("timed_out", result.timedOut());
                acknowledgeAction(appId, tok, actionId,
                        result.isSuccess() ? "completed" : "failed",
                        result.isSuccess() ? null : "Command failed");
                sendCommandResult(appId, tok, actionId, response);
            } catch (Exception e) {
                AgentLogger.log(LogCategory.ERROR, "Terminal action failed: " + e.getMessage(), e);
                acknowledgeAction(appId, tok, actionId, "failed", e.getMessage());
            }
        });
    }

    private void sendCommandResult(String appId, String tok, int actionId, Map<String, Object> result) {
        try {
            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", appId);
            payload.put("token", tok);
            payload.put("action_id", actionId);
            payload.put("result", result);
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/command_results.php", json);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to deliver command result: " + e.getMessage(), e);
        }
    }

    private void acknowledgeMessage(String appId, String tok, int messageId) {
        try {
            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", appId);
            payload.put("token", tok);
            payload.put("kind", "message");
            payload.put("id", messageId);
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/acknowledge.php", json);
        } catch (Exception primaryError) {
            AgentLogger.log(LogCategory.ERROR, "Failed to acknowledge message: " + primaryError.getMessage(), primaryError);
            try {
                Map<String, Object> fallbackPayload = new HashMap<>();
                fallbackPayload.put("application_id", appId);
                fallbackPayload.put("token", tok);
                fallbackPayload.put("message_id", messageId);
                String legacyJson = MAPPER.writeValueAsString(fallbackPayload);
                HttpUtil.postJson(baseUrl + "/ack.php", legacyJson);
            } catch (Exception ignored) {
                // Already logged the primary failure.
            }
        }
    }

    private boolean isMessageClosable(Map<String, Object> message) {
        Object closableValue = message.get("closable");
        if (closableValue instanceof Boolean bool) {
            return bool;
        }
        if (closableValue instanceof Number number) {
            return number.intValue() == 1;
        }
        return false;
    }

    private void handlePersistentNotification(int messageId, NotificationPayload payload) {
        NotificationPayload previous = persistentNotifications.get(messageId);
        if (previous != null && previous.equals(payload)) {
            registerPersistentNotification(messageId, payload);
            return;
        }
        NotificationManager.show(payload);
        storePersistentNotification(messageId, payload);
    }

    private void storePersistentNotification(int messageId, NotificationPayload payload) {
        registerPersistentNotification(messageId, payload);
        if (!payload.closable()) {
            notificationStore.save(messageId, payload);
        }
    }

    private void removePersistentNotification(int messageId) {
        persistentNotifications.remove(messageId);
        String key = persistentNotificationKeys.remove(messageId);
        if (key != null) {
            persistentIdsByKey.remove(key, messageId);
        }
        notificationStore.remove(messageId);
    }

    private void registerPersistentNotification(int messageId, NotificationPayload payload) {
        persistentNotifications.put(messageId, payload);
        String controlKey = payload.controlKey();
        String previousKey = persistentNotificationKeys.put(messageId, controlKey);
        if (previousKey != null && !Objects.equals(previousKey, controlKey)) {
            persistentIdsByKey.remove(previousKey, messageId);
        }
        if (controlKey != null && !controlKey.isBlank()) {
            persistentIdsByKey.put(controlKey, messageId);
        } else if (previousKey != null) {
            persistentIdsByKey.remove(previousKey, messageId);
        }
    }

    private void acknowledgeAction(String appId, String tok, int actionId, String status, String details) {
        try {
            Map<String, Object> payload = new HashMap<>();
            payload.put("application_id", appId);
            payload.put("token", tok);
            payload.put("kind", "command");
            payload.put("id", actionId);
            payload.put("status", status);
            if (details != null && !details.isBlank()) {
                payload.put("message", details);
            }
            String json = MAPPER.writeValueAsString(payload);
            HttpUtil.postJson(baseUrl + "/acknowledge.php", json);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to acknowledge action: " + e.getMessage(), e);
        }
    }

    private void reportLifecycleEvent(String appId, String tok, String eventType, boolean success, String message) {
        EventReporter.reportLifecycle(baseUrl, appId, tok, eventType, success, message);
    }

    private boolean isAuthFailure(Map<String, Object> response) {
        String error = String.valueOf(response.getOrDefault("error", ""));
        return error.toLowerCase(Locale.ROOT).contains("invalid")
                || error.toLowerCase(Locale.ROOT).contains("unauthorized")
                || error.toLowerCase(Locale.ROOT).contains("auth");
    }

    @FunctionalInterface
    private interface CheckedRunnable {
        void run() throws Exception;
    }
}

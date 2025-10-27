package pl.tomekf1846.Agent.Update;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.util.ArrayList;
import java.util.List;
import java.util.Map;
import java.util.Objects;

public final class AgentUpdateService implements AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private final String baseUrl;
    private final String applicationId;
    private final String token;
    private final String agentVersion;
    private final UpdateNotificationController notificationController = new UpdateNotificationController();

    private String lastForcedVersion;
    private String lastLoggedVersion;

    public AgentUpdateService(String baseUrl, String applicationId, String token, String agentVersion) {
        this.baseUrl = Objects.requireNonNull(baseUrl, "baseUrl");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
        this.agentVersion = agentVersion != null ? agentVersion : "";
    }

    public void checkForUpdates() {
        try {
            AgentUpdateInfo info = fetchUpdateInfo();
            if (!info.isSuccess()) {
                return;
            }

            if (info.isUpdateAvailable()) {
                if (info.isForceNotification()) {
                    handleForcedUpdate(info);
                } else {
                    handleOptionalUpdate(info);
                }
            } else {
                if (notificationController.isShowing()) {
                    AgentLogger.log(LogCategory.INFO, "Zamykam okno UNG – agent jest aktualny.");
                    notificationController.hide();
                }
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się sprawdzić aktualizacji agenta: " + e.getMessage(), e);
        }
    }

    private void handleForcedUpdate(AgentUpdateInfo info) {
        String version = info.getLatestVersion();
        if (version == null || version.isBlank()) {
            version = "nieznana";
        }
        if (!version.equals(lastForcedVersion)) {
            AgentLogger.log(LogCategory.WARNING,
                    "Wymagana aktualizacja agenta do wersji " + version + " (wydanie: " + info.getReleaseLabel() + ")");
            UpdateNotificationModel model = new UpdateNotificationModel(
                    info.getLatestVersion() != null ? info.getLatestVersion() : "", 
                    info.getReleaseLabel(),
                    info.getLatestVersion(),
                    info.getLatestReleaseLabel(),
                    info.getChangelog(),
                    info.isRecommended()
            );
            notificationController.show(model);
            lastForcedVersion = version;
        } else if (!notificationController.isShowing()) {
            UpdateNotificationModel model = new UpdateNotificationModel(
                    info.getLatestVersion() != null ? info.getLatestVersion() : "",
                    info.getReleaseLabel(),
                    info.getLatestVersion(),
                    info.getLatestReleaseLabel(),
                    info.getChangelog(),
                    info.isRecommended()
            );
            notificationController.show(model);
        }
    }

    private void handleOptionalUpdate(AgentUpdateInfo info) {
        if (notificationController.isShowing()) {
            notificationController.hide();
        }
        String version = info.getLatestVersion();
        if (version == null || version.isBlank()) {
            version = "nieznana";
        }
        if (!version.equals(lastLoggedVersion)) {
            AgentLogger.log(LogCategory.INFO,
                    "Dostępna jest nowa wersja agenta: " + version + " (wydanie: " + info.getReleaseLabel() + ")");
            lastLoggedVersion = version;
        }
    }

    private AgentUpdateInfo fetchUpdateInfo() throws Exception {
        Map<String, Object> payload = Map.of(
                "application_id", applicationId,
                "token", token,
                "agent_version", agentVersion
        );
        String request = MAPPER.writeValueAsString(payload);
        String response = HttpUtil.postJson(baseUrl + "/agent_updates.php", request);
        JsonNode root = MAPPER.readTree(response);
        boolean success = root.path("success").asBoolean(false);
        if (!success) {
            return new AgentUpdateInfo(false, false, false, false, null, null, null, List.of(), null);
        }
        boolean updateAvailable = root.path("update_available").asBoolean(false);
        boolean forceNotification = root.path("force_notification").asBoolean(false);
        JsonNode current = root.path("current");
        String latestVersion = current.path("version").asText(null);
        String releaseLabel = current.path("release_label").asText("");
        String latestReleaseLabel = current.path("release_label").asText("");
        boolean recommended = current.path("is_recommended").asBoolean(false);
        String downloadUrl = current.path("download_url").asText(null);
        List<String> changelog = new ArrayList<>();
        if (current.path("changelog").isArray()) {
            for (JsonNode entry : current.path("changelog")) {
                String line = entry.asText().trim();
                if (!line.isEmpty()) {
                    changelog.add(line);
                }
            }
        }
        return new AgentUpdateInfo(true, updateAvailable, forceNotification, recommended, latestVersion,
                releaseLabel, latestReleaseLabel, changelog, downloadUrl);
    }

    @Override
    public void close() {
        notificationController.hide();
    }
}

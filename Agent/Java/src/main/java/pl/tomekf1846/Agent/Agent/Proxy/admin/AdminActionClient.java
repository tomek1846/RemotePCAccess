package pl.tomekf1846.Agent.Agent.Proxy.admin;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.Proxy.FilterMode;
import pl.tomekf1846.Agent.Agent.Proxy.ui.BlockNotificationWindow.ActionResult;

import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.HashMap;
import java.util.Map;
import java.util.Objects;

/**
 * Performs privileged admin actions against the RemoteAccessor API using the
 * device's emergency password. The responses are mapped to UI-friendly
 * {@link ActionResult} objects.
 */
public final class AdminActionClient {
    private static final ObjectMapper MAPPER = new ObjectMapper();

    private final String baseUrl;
    private final String applicationId;

    public AdminActionClient(String baseUrl, String applicationId) {
        this.baseUrl = Objects.requireNonNull(baseUrl, "baseUrl");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
    }

    public ActionResult verifyPassword(String password) {
        return performAction("verify", password, null, null, null, null);
    }

    public ActionResult allowOnce(String password, String host, String originalUrl) {
        return performAction("allow_once", password, host, originalUrl, null, null);
    }

    public ActionResult whitelist(String password, String host) {
        return performAction("whitelist", password, host, null, null, null);
    }

    public ActionResult changeMode(String password, FilterMode mode) {
        return performAction("change_mode", password, null, null, mode != null ? mode.displayName() : null, null);
    }

    private ActionResult performAction(String action, String password, String host, String originalUrl, String mode,
            String safeHome) {
        if (password == null || password.isBlank()) {
            return new ActionResult(false, "Hasło administratora jest wymagane.");
        }

        Map<String, Object> payload = new HashMap<>();
        payload.put("action", action);
        payload.put("application_id", applicationId);
        payload.put("password", password);
        if (host != null) {
            payload.put("original_host", host);
        }
        if (originalUrl != null) {
            payload.put("original_url", originalUrl);
        }
        if (mode != null) {
            payload.put("mode", mode);
        }
        if (safeHome != null) {
            payload.put("safe_home", safeHome);
        }

        try {
            String endpoint = endpointUrl();
            String json = MAPPER.writeValueAsString(payload);
            String response = HttpUtil.postJson(endpoint, json);
            return parseResponse(response);
        } catch (Exception exception) {
            return new ActionResult(false, "Błąd połączenia z serwerem: " + exception.getMessage());
        }
    }

    private ActionResult parseResponse(String body) {
        try {
            JsonNode node = MAPPER.readTree(body);
            boolean success = node.path("success").asBoolean(false);
            String message = node.path("message").asText("");
            if (message.isBlank()) {
                message = success ? "Operacja zakończona powodzeniem." : "Serwer odrzucił żądanie.";
            }
            return new ActionResult(success, message);
        } catch (Exception exception) {
            return new ActionResult(false, "Niepoprawna odpowiedź serwera: " + exception.getMessage());
        }
    }

    private String endpointUrl() {
        if (baseUrl.endsWith("/")) {
            return baseUrl + "admin_actions.php?application_id=" + urlEncodedApplicationId();
        }
        return baseUrl + "/admin_actions.php?application_id=" + urlEncodedApplicationId();
    }

    private String urlEncodedApplicationId() {
        return URLEncoder.encode(applicationId, StandardCharsets.UTF_8);
    }
}

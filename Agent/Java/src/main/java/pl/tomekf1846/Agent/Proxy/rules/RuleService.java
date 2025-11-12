package pl.tomekf1846.Agent.Proxy.rules;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;

public final class RuleService {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private final String baseUrl;
    private final String applicationId;

    public RuleService(String baseUrl, String applicationId) {
        this.baseUrl = baseUrl;
        this.applicationId = applicationId;
    }

    public RuleSet fetchGlobalRules() {
        return fetch("mode=global");
    }

    public RuleSet fetchModeRules(String mode) {
        String encoded = URLEncoder.encode(mode, StandardCharsets.UTF_8);
        return fetch("mode=" + encoded + "&application_id=" + urlEncodedApplicationId());
    }

    public RuleSet fetchDeviceRules() {
        return fetch("application_id=" + urlEncodedApplicationId());
    }

    private String urlEncodedApplicationId() {
        return URLEncoder.encode(applicationId, StandardCharsets.UTF_8);
    }

    private RuleSet fetch(String query) {
        String url = baseUrl + "/internet-rules.php" + (query.isEmpty() ? "" : "?" + query);
        try {
            String body = HttpUtil.get(url);
            JsonNode node = MAPPER.readTree(body);
            String modeName = node.path("mode").asText(null);
            String note = node.path("note").asText(null);
            List<RuleDefinition> blocked = new ArrayList<>();
            JsonNode blockedNode = node.path("blocked");
            if (blockedNode.isArray()) {
                for (JsonNode entry : blockedNode) {
                    String type = entry.path("type").asText(null);
                    String pattern = entry.path("pattern").asText(null);
                    if (type == null || pattern == null) {
                        continue;
                    }
                    try {
                        blocked.add(new RuleDefinition(RuleType.fromWireName(type), pattern));
                    } catch (Exception e) {
                        AgentLogger.log(LogCategory.WARNING,
                                "Pominięto niepoprawną regułę " + type + "=" + pattern + ": " + e.getMessage());
                    }
                }
            }

            List<String> whitelist = new ArrayList<>();
            JsonNode whitelistNode = node.path("whitelist");
            if (whitelistNode.isArray()) {
                for (JsonNode entry : whitelistNode) {
                    if (entry.isTextual()) {
                        whitelist.add(entry.asText());
                    }
                }
            }

            RuleSet ruleSet = RuleSet.of(modeName, blocked, whitelist, note);
            AgentLogger.log(LogCategory.INFO, "Pobrano reguły z " + url + ": " + ruleSet);
            return ruleSet;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Nie udało się pobrać reguł z " + url + ": " + e.getMessage(), e);
            return RuleSet.empty();
        }
    }
}

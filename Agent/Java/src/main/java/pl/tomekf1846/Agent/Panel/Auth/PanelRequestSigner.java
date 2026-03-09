package pl.tomekf1846.Agent.Panel.Auth;

import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;
import java.net.URI;
import java.net.URISyntaxException;
import java.nio.charset.StandardCharsets;
import java.security.GeneralSecurityException;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;
import java.util.UUID;

/**
 * Computes per-request authentication headers for the embedded panel browser. Requests are
 * signed with the installer login token so the backend can verify that the session originates
 * from the desktop panel application rather than a regular browser.
 */
public final class PanelRequestSigner {
    private final String token;
    private final String panelVersion;
    private final PanelEnvironmentSnapshot environment;

    public PanelRequestSigner(String token, String panelVersion, PanelEnvironmentSnapshot environment) {
        this.token = token != null ? token.trim() : null;
        this.panelVersion = panelVersion != null ? panelVersion.trim() : null;
        this.environment = environment;
    }

    public Map<String, String> buildHeaders(String method, String url) {
        Map<String, String> headers = new HashMap<>();
        headers.put("X-RemoteAccessor-Panel-Client", "desktop");
        if (panelVersion != null && !panelVersion.isEmpty()) {
            headers.put("X-RemoteAccessor-Panel-Version", panelVersion);
        }
        if (environment != null) {
            String encoded = environment.encode();
            if (encoded != null && !encoded.isBlank()) {
                headers.put("X-RemoteAccessor-Panel-Env", encoded);
            }
            String localIp = environment.localIp();
            if (localIp != null && !localIp.isBlank()) {
                headers.put("X-RemoteAccessor-Panel-Local-Ip", localIp);
            }
        }
        if (token == null || token.isEmpty()) {
            return headers;
        }

        String httpMethod = method != null ? method.toUpperCase(Locale.ROOT) : "GET";
        long timestamp = System.currentTimeMillis() / 1000L;
        String nonce = UUID.randomUUID().toString().replace("-", "");
        String requestUri = extractPathAndQuery(url);
        String payload = timestamp + "\n" + nonce + "\n" + httpMethod + "\n" + requestUri;
        String signature = sign(payload);

        headers.put("X-RemoteAccessor-App-Login", token);
        headers.put("X-RemoteAccessor-Panel-Signature", signature);
        headers.put("X-RemoteAccessor-Panel-Timestamp", Long.toString(timestamp));
        headers.put("X-RemoteAccessor-Panel-Nonce", nonce);

        return headers;
    }

    private String extractPathAndQuery(String url) {
        if (url == null || url.isBlank()) {
            return "/";
        }
        try {
            URI uri = new URI(url);
            String path = uri.getRawPath();
            if (path == null || path.isBlank()) {
                path = "/";
            }
            String query = uri.getRawQuery();
            if (query != null && !query.isBlank()) {
                return path + '?' + query;
            }
            return path;
        } catch (URISyntaxException e) {
            return "/";
        }
    }

    private String sign(String payload) {
        try {
            Mac mac = Mac.getInstance("HmacSHA256");
            mac.init(new SecretKeySpec(token.getBytes(StandardCharsets.UTF_8), "HmacSHA256"));
            byte[] digest = mac.doFinal(payload.getBytes(StandardCharsets.UTF_8));
            StringBuilder builder = new StringBuilder(digest.length * 2);
            for (byte b : digest) {
                builder.append(String.format(Locale.ROOT, "%02x", b));
            }
            return builder.toString();
        } catch (GeneralSecurityException e) {
            throw new IllegalStateException("Unable to sign panel request", e);
        }
    }
}

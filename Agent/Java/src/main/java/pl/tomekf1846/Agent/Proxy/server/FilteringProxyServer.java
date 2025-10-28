package pl.tomekf1846.Agent.Proxy.server;

import com.browserup.bup.BrowserUpProxyServer;
import com.browserup.bup.filters.RequestFilter;
import com.browserup.bup.filters.ResponseFilter;
import com.browserup.bup.util.HttpMessageContents;
import com.browserup.bup.util.HttpMessageInfo;
import io.netty.buffer.Unpooled;
import io.netty.handler.codec.http.DefaultFullHttpResponse;
import io.netty.handler.codec.http.HttpHeaderNames;
import io.netty.handler.codec.http.HttpHeaderValues;
import io.netty.handler.codec.http.HttpHeaders;
import io.netty.handler.codec.http.HttpMethod;
import io.netty.handler.codec.http.HttpRequest;
import io.netty.handler.codec.http.HttpResponse;
import io.netty.handler.codec.http.HttpResponseStatus;
import io.netty.handler.codec.http.HttpVersion;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Main;
import pl.tomekf1846.Agent.Proxy.FilterMode;
import pl.tomekf1846.Agent.Proxy.alerts.BlockAlertDispatcher;
import pl.tomekf1846.Agent.Proxy.alerts.BlockEvent;
import pl.tomekf1846.Agent.Proxy.events.NavigationEvent;
import pl.tomekf1846.Agent.Proxy.events.NavigationEventDispatcher;
import pl.tomekf1846.Agent.Proxy.logging.FilteringAuditLog;
import pl.tomekf1846.Agent.Proxy.mitmca.MitmCertificateAuthority;
import pl.tomekf1846.Agent.Proxy.mode.ModeManager;
import pl.tomekf1846.Agent.Proxy.network.ClientIpResolver;
import pl.tomekf1846.Agent.Proxy.rules.RuleEngine;
import pl.tomekf1846.Agent.Proxy.rules.RuleMatch;
import pl.tomekf1846.Agent.Proxy.rules.RuleSynchronizer;
import pl.tomekf1846.Agent.Proxy.tls.RemoteAccesorMitmManager;
import pl.tomekf1846.Agent.Proxy.web.BlockPageRenderer;

import java.net.InetAddress;
import java.nio.charset.StandardCharsets;
import java.time.Instant;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;
import java.util.Optional;

public final class FilteringProxyServer implements AutoCloseable {
    private final RuleEngine ruleEngine;
    private final BlockAlertDispatcher alertDispatcher;
    private final NavigationEventDispatcher navigationDispatcher;
    private final FilteringAuditLog auditLog;
    private final BlockPageRenderer renderer;
    private final ModeManager modeManager;
    private final RuleSynchronizer synchronizer;
    private final String applicationId;
    private final int port;

    private BrowserUpProxyServer server;
    private RemoteAccesorMitmManager mitmManager;
    private MitmCertificateAuthority certificateAuthority;

    public FilteringProxyServer(RuleEngine ruleEngine, BlockAlertDispatcher alertDispatcher,
            NavigationEventDispatcher navigationDispatcher, FilteringAuditLog auditLog, BlockPageRenderer renderer,
            ModeManager modeManager, RuleSynchronizer synchronizer, String applicationId, int port) {
        this.ruleEngine = ruleEngine;
        this.alertDispatcher = alertDispatcher;
        this.navigationDispatcher = navigationDispatcher;
        this.auditLog = auditLog;
        this.renderer = renderer;
        this.modeManager = modeManager;
        this.synchronizer = synchronizer;
        this.applicationId = applicationId;
        this.port = port;
    }

    public synchronized void start() throws Exception {
        if (server != null) {
            return;
        }
        certificateAuthority = new MitmCertificateAuthority();
        mitmManager = new RemoteAccesorMitmManager(certificateAuthority, ruleEngine::isHostWhitelisted);
        modeManager.addListener(synchronizer);
        modeManager.start();
        synchronizer.bootstrap(modeManager.currentMode());

        server = new BrowserUpProxyServer();
        server.setMitmManager(mitmManager);
        server.setTrustSource(certificateAuthority.trustSource());
        server.addRequestFilter(new FilteringRequestFilter());
        server.addResponseFilter(new OfflineResponseFilter());
        InetAddress bindAddress = InetAddress.getByName("0.0.0.0");
        server.start(port, bindAddress, null);
        AgentLogger.log(LogCategory.INFO, "Uruchomiono serwer proxy RemoteAccesor na porcie " + port);
    }

    @Override
    public synchronized void close() {
        if (server != null) {
            try {
                server.stop();
            } catch (Exception ignored) {
            }
            server = null;
        }
        synchronizer.close();
        modeManager.close();
        alertDispatcher.close();
        navigationDispatcher.close();
    }

    private String resolveHost(HttpRequest request) {
        if (request == null) {
            return null;
        }
        if (HttpMethod.CONNECT.equals(request.getMethod())) {
            String uri = request.getUri();
            if (uri != null) {
                int colon = uri.indexOf(':');
                if (colon > 0) {
                    return uri.substring(0, colon);
                }
                return uri;
            }
        }
        String hostHeader = request.headers().get(HttpHeaderNames.HOST);
        if (hostHeader != null) {
            return hostHeader.split(":")[0];
        }
        String uri = request.getUri();
        if (uri != null && uri.contains("//")) {
            int start = uri.indexOf("//") + 2;
            int end = uri.indexOf('/', start);
            if (end == -1) {
                end = uri.length();
            }
            String host = uri.substring(start, end);
            return host.split(":")[0];
        }
        return null;
    }

    private final class FilteringRequestFilter implements RequestFilter {
        private final String clientIp = ClientIpResolver.resolveLocalIp();

        @Override
        public HttpResponse filterRequest(HttpRequest request, HttpMessageContents contents, HttpMessageInfo messageInfo) {
            if (request == null) {
                return null;
            }
            if (HttpMethod.CONNECT.equals(request.getMethod())) {
                handleMitmPassthrough(request);
                return null;
            }
            return evaluateStandardRequest(request, messageInfo);
        }

        private void handleMitmPassthrough(HttpRequest request) {
            if (mitmManager == null) {
                return;
            }
            String host = resolveHost(request);
            if (host != null && ruleEngine.isHostWhitelisted(host)) {
                mitmManager.markHostAsPassthrough(host);
            }
        }

        private HttpResponse evaluateStandardRequest(HttpRequest request, HttpMessageInfo messageInfo) {
            String host = resolveHost(request);
            String url = resolveDisplayUrl(request, messageInfo, host);
            Optional<RuleMatch> match = ruleEngine.shouldBlock(url, host);
            FilterMode mode = modeManager.currentMode();
            String modeName = mode != null ? mode.displayName() : "nieznany";
            if (match.isPresent()) {
                RuleMatch rule = match.get();
                auditLog.log(applicationId, modeName, url, "blocked");
                AgentLogger.log(LogCategory.INFO, "Zablokowano " + url + " przez regułę " + rule.rule());
                alertDispatcher.dispatch(new BlockEvent(applicationId,
                        mode != null ? mode.displayName() : "", url != null ? url : "",
                        host != null ? host : "", Instant.now(), clientIp, rule.reason()));
                return buildBlockResponse(url, host, rule.reason(), modeName);
            }
            auditLog.log(applicationId, modeName, url, "allowed");
            AgentLogger.log(LogCategory.INFO, "Przepuszczono " + url);
            reportNavigation(modeName, url, host);
            return null;
        }

        private String resolveDisplayUrl(HttpRequest request, HttpMessageInfo info, String host) {
            if (info != null) {
                String original = info.getOriginalUrl();
                if (original != null && !original.isBlank()) {
                    return original;
                }
                String derived = info.getUrl();
                if (derived != null && !derived.isBlank()) {
                    return derived;
                }
            }
            String uri = request.getUri();
            if (uri == null || uri.isBlank()) {
                return buildUrlFromHost(host, info != null && info.isHttps());
            }
            if (uri.startsWith("http://") || uri.startsWith("https://")) {
                return uri;
            }
            if (host == null || host.isBlank()) {
                return uri;
            }
            String scheme = (info != null && info.isHttps()) ? "https" : "http";
            if (uri.startsWith("/")) {
                return scheme + "://" + host + uri;
            }
            return scheme + "://" + host + "/" + uri;
        }

        private String buildUrlFromHost(String host, boolean https) {
            if (host == null || host.isBlank()) {
                return "";
            }
            return (https ? "https" : "http") + "://" + host;
        }

        private void reportNavigation(String modeName, String url, String host) {
            if (navigationDispatcher == null) {
                return;
            }
            String destination = host != null && !host.isBlank() ? host : (url != null ? url : "");
            if (destination.isBlank()) {
                return;
            }
            navigationDispatcher.report(new NavigationEvent(
                    applicationId,
                    modeName,
                    destination,
                    url != null ? url : destination,
                    Instant.now(),
                    clientIp));
        }

        private HttpResponse buildBlockResponse(String url, String host, String reason, String modeName) {
            Map<String, String> placeholders = new HashMap<>();
            placeholders.put("mode", modeName);
            placeholders.put("original_url", url != null ? url : "");
            placeholders.put("original_host", host != null ? host : "");
            placeholders.put("reason", reason);
            placeholders.put("application_id", applicationId);
            placeholders.put("year", String.valueOf(java.time.Year.now().getValue()));
            placeholders.put("version", Main.AGENT_VERSION);
            String html = renderer.renderBlockPage(placeholders);

            byte[] bytes = html.getBytes(StandardCharsets.UTF_8);
            DefaultFullHttpResponse response = new DefaultFullHttpResponse(HttpVersion.HTTP_1_1, HttpResponseStatus.OK,
                    Unpooled.wrappedBuffer(bytes));
            HttpHeaders headers = response.headers();
            headers.set(HttpHeaderNames.CONTENT_TYPE, "text/html; charset=UTF-8");
            headers.setInt(HttpHeaderNames.CONTENT_LENGTH, bytes.length);
            headers.set("Content-Security-Policy", "default-src 'none'; style-src 'unsafe-inline';");
            headers.set(HttpHeaderNames.CACHE_CONTROL, "no-store");
            headers.set("X-RemoteAccesor-Blocked", "1");
            headers.set(HttpHeaderNames.CONNECTION, HttpHeaderValues.CLOSE);
            return response;
        }
    }

    private final class OfflineResponseFilter implements ResponseFilter {
        @Override
        public void filterResponse(HttpResponse response, HttpMessageContents contents, HttpMessageInfo messageInfo) {
            if (response == null || messageInfo == null) {
                return;
            }
            if (response.headers().contains("X-RemoteAccesor-Blocked")) {
                return;
            }
            if (!shouldRenderOffline(response)) {
                return;
            }
            HttpResponseStatus originalStatus = response.getStatus();
            String url = messageInfo.getOriginalUrl();
            HttpRequest originalRequest = messageInfo.getOriginalRequest();
            String host = resolveHost(originalRequest);
            String details = response.headers().get("X-LittleProxy-Cause");
            if (details == null || details.isBlank()) {
                details = "Brak dodatkowych informacji";
            }
            if (details.toLowerCase(Locale.ROOT).contains("certificate_unknown")
                    && host != null && !host.isBlank() && mitmManager != null) {
                mitmManager.markHostAsPassthrough(host);
            }

            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się nawiązać połączenia z " + (host != null ? host : (url != null ? url : ""))
                            + ": " + details);

            Map<String, String> placeholders = new HashMap<>();
            placeholders.put("original_url", url != null ? url : "");
            placeholders.put("original_host", host != null ? host : "");
            placeholders.put("application_id", applicationId);
            placeholders.put("version", Main.AGENT_VERSION);
            placeholders.put("year", String.valueOf(java.time.Year.now().getValue()));
            placeholders.put("status_code", String.valueOf(originalStatus != null ? originalStatus.code() : 502));
            placeholders.put("error_details", details);
            String html = renderer.renderOfflinePage(placeholders);

            contents.setTextContents(html);
            response.setStatus(HttpResponseStatus.SERVICE_UNAVAILABLE);
            byte[] bytes = html.getBytes(StandardCharsets.UTF_8);
            HttpHeaders headers = response.headers();
            headers.set(HttpHeaderNames.CONTENT_TYPE, "text/html; charset=UTF-8");
            headers.setInt(HttpHeaderNames.CONTENT_LENGTH, bytes.length);
            headers.set(HttpHeaderNames.CACHE_CONTROL, "no-store");
            headers.set(HttpHeaderNames.CONNECTION, HttpHeaderValues.CLOSE);
            headers.set("X-RemoteAccesor-Offline", "1");
        }

        private boolean shouldRenderOffline(HttpResponse response) {
            int statusCode = response.getStatus().code();
            if (statusCode == HttpResponseStatus.BAD_GATEWAY.code()
                    || statusCode == HttpResponseStatus.GATEWAY_TIMEOUT.code()
                    || statusCode == HttpResponseStatus.SERVICE_UNAVAILABLE.code()) {
                return true;
            }
            String via = response.headers().get(HttpHeaderNames.VIA);
            return via != null && via.toLowerCase(Locale.ROOT).contains("littleproxy") && statusCode >= 520 && statusCode < 530;
        }
    }
}

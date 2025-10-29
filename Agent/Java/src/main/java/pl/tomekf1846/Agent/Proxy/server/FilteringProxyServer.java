package pl.tomekf1846.Agent.Proxy.server;

import com.browserup.bup.BrowserUpProxyServer;
import com.fasterxml.jackson.core.JsonProcessingException;
import com.fasterxml.jackson.databind.ObjectMapper;
import io.netty.buffer.Unpooled;
import io.netty.channel.ChannelHandlerContext;
import io.netty.handler.codec.http.*;
import io.netty.util.ReferenceCountUtil;
import org.littleshoot.proxy.HttpFilters;
import org.littleshoot.proxy.HttpFiltersAdapter;
import org.littleshoot.proxy.HttpFiltersSourceAdapter;
import org.littleshoot.proxy.impl.ProxyUtils;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Main;
import pl.tomekf1846.Agent.Proxy.FilterMode;
import pl.tomekf1846.Agent.Proxy.alerts.BlockAlertDispatcher;
import pl.tomekf1846.Agent.Proxy.alerts.BlockEvent;
import pl.tomekf1846.Agent.Proxy.events.NavigationEvent;
import pl.tomekf1846.Agent.Proxy.events.NavigationEventDispatcher;
import pl.tomekf1846.Agent.Proxy.logging.FilteringAuditLog;
import pl.tomekf1846.Agent.Proxy.mode.ModeManager;
import pl.tomekf1846.Agent.Proxy.network.ClientIpResolver;
import pl.tomekf1846.Agent.Proxy.rules.RuleEngine;
import pl.tomekf1846.Agent.Proxy.rules.RuleMatch;
import pl.tomekf1846.Agent.Proxy.rules.RuleSynchronizer;
import pl.tomekf1846.Agent.Proxy.tls.RemoteAccesorMitmManager;
import pl.tomekf1846.Agent.Proxy.tls.RootCertificateAuthority;
import pl.tomekf1846.Agent.Proxy.web.BlockTemplateEngine;

import java.net.InetAddress;
import java.net.UnknownHostException;
import java.nio.charset.StandardCharsets;
import java.time.Instant;
import java.time.Year;
import java.util.HashMap;
import java.util.LinkedHashMap;
import java.util.Locale;
import java.util.Map;
import java.util.Optional;

public final class FilteringProxyServer implements AutoCloseable {
    private final RuleEngine ruleEngine;
    private final BlockAlertDispatcher alertDispatcher;
    private final NavigationEventDispatcher navigationDispatcher;
    private final FilteringAuditLog auditLog;
    private static final ObjectMapper JSON_MAPPER = new ObjectMapper();
    private static final HttpResponseStatus BLOCK_HTTP_STATUS = HttpResponseStatus.valueOf(451,
            "Unavailable For Legal Reasons");

    private final BlockTemplateEngine templates;
    private final ModeManager modeManager;
    private final RuleSynchronizer synchronizer;
    private final String applicationId;
    private final int port;
    private BrowserUpProxyServer server;
    private RemoteAccesorMitmManager mitmManager;

    public FilteringProxyServer(RuleEngine ruleEngine, BlockAlertDispatcher alertDispatcher,
            NavigationEventDispatcher navigationDispatcher, FilteringAuditLog auditLog, BlockTemplateEngine templates,
            ModeManager modeManager, RuleSynchronizer synchronizer, String applicationId, int port) {
        this.ruleEngine = ruleEngine;
        this.alertDispatcher = alertDispatcher;
        this.navigationDispatcher = navigationDispatcher;
        this.auditLog = auditLog;
        this.templates = templates;
        this.modeManager = modeManager;
        this.synchronizer = synchronizer;
        this.applicationId = applicationId;
        this.port = port;
    }

    public synchronized void start() throws Exception {
        if (server != null) {
            return;
        }
        RootCertificateAuthority authority = new RootCertificateAuthority();
        mitmManager = new RemoteAccesorMitmManager(authority, ruleEngine::isHostWhitelisted);
        modeManager.addListener(synchronizer);
        modeManager.start();
        synchronizer.bootstrap(modeManager.currentMode());

        server = buildProxyServer();
        InetAddress bindAddress = resolveBindAddress();
        server.start(port, bindAddress, bindAddress);
        AgentLogger.log(LogCategory.INFO, "Uruchomiono serwer proxy RemoteAccesor na porcie " + port);
    }

    private BrowserUpProxyServer buildProxyServer() {
        BrowserUpProxyServer proxyServer = new BrowserUpProxyServer();
        proxyServer.setMitmManager(mitmManager);
        proxyServer.setTrustAllServers(true);
        proxyServer.addFirstHttpFilterFactory(new Source());
        proxyServer.setUseEcc(false);
        return proxyServer;
    }

    private InetAddress resolveBindAddress() throws UnknownHostException {
        return InetAddress.getByName("0.0.0.0");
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

    private final class Source extends HttpFiltersSourceAdapter {
        @Override
        public int getMaximumRequestBufferSizeInBytes() {
            return 16 * 1024;
        }

        @Override
        public HttpFilters filterRequest(HttpRequest originalRequest, ChannelHandlerContext ctx) {
            return new Filters(originalRequest, ctx);
        }
    }

    private final class Filters extends HttpFiltersAdapter {
        private final String clientIp = ClientIpResolver.resolveLocalIp();
        private boolean offlineResponseActive;
        private final ChannelHandlerContext channelContext;
        private final boolean httpsTunnel;

        Filters(HttpRequest originalRequest, ChannelHandlerContext ctx) {
            super(originalRequest, ctx);
            this.channelContext = ctx;
            this.httpsTunnel = originalRequest != null && HttpMethod.CONNECT.equals(originalRequest.getMethod());
        }

        @Override
        public HttpResponse clientToProxyRequest(HttpObject httpObject) {
            if (httpObject instanceof HttpRequest request) {
                handleMitmPassthrough(request);
                offlineResponseActive = false;
                if (HttpMethod.CONNECT.equals(request.getMethod())) {
                    return null;
                }
                return evaluateStandardRequest(request);
            }
            return null;
        }

        private void handleMitmPassthrough(HttpRequest request) {
            if (mitmManager == null) {
                return;
            }
            if (HttpMethod.CONNECT.equals(request.getMethod())) {
                String host = hostFromRequest(request);
                if (host != null && ruleEngine.isHostWhitelisted(host)) {
                    mitmManager.markHostAsPassthrough(host);
                }
            }
        }

        @Override
        public void proxyToServerConnectionFailed() {
            handleProxyToServerFailure();
            super.proxyToServerConnectionFailed();
        }

        private void handleProxyToServerFailure() {
            if (!httpsTunnel || mitmManager == null) {
                return;
            }
            String host = hostFromRequest(originalRequest);
            if (host == null || host.isBlank()) {
                return;
            }
            var failure = mitmManager.consumeCertificateFailure(host);
            if (failure.isEmpty()) {
                return;
            }
            mitmManager.markHostAsPassthrough(host);
            AgentLogger.log(LogCategory.WARNING,
                    "Błąd weryfikacji certyfikatu TLS z " + host
                            + ". Włączono tryb passthrough dla tego hosta.",
                    failure.get());
            if (channelContext != null && channelContext.channel().isOpen()) {
                channelContext.channel().close();
            }
        }

        private HttpResponse evaluateStandardRequest(HttpRequest request) {
            String host = hostFromRequest(request);
            String url = buildDisplayUrl(request, host);
            Optional<RuleMatch> match = ruleEngine.shouldBlock(url, host);
            FilterMode mode = modeManager.currentMode();
            if (match.isPresent()) {
                RuleMatch rule = match.get();
                auditLog.log(applicationId, mode != null ? mode.displayName() : "nieznany", url, "blocked");
                AgentLogger.log(LogCategory.INFO, "Zablokowano " + url + " przez regułę " + rule.rule());
                alertDispatcher.dispatch(new BlockEvent(applicationId,
                        mode != null ? mode.displayName() : "", url != null ? url : "",
                        host != null ? host : "", Instant.now(), clientIp, rule.reason()));
                return buildBlockResponse(request, url, host, rule.reason(), mode);
            }
            auditLog.log(applicationId, mode != null ? mode.displayName() : "nieznany", url, "allowed");
            AgentLogger.log(LogCategory.INFO, "Przepuszczono " + url);
            reportNavigation(mode, url, host);
            return null;
        }

        private String buildDisplayUrl(HttpRequest request, String host) {
            String uri = request.uri();
            if (uri == null || uri.isBlank()) {
                return buildUrlFromHost(host);
            }
            if (uri.startsWith("http://") || uri.startsWith("https://")) {
                return uri;
            }
            if (host == null || host.isBlank()) {
                return uri;
            }
            String scheme = isHttpsTunnel() ? "https" : "http";
            if (uri.startsWith("/")) {
                return scheme + "://" + host + uri;
            }
            return scheme + "://" + host + "/" + uri;
        }

        private String buildUrlFromHost(String host) {
            if (host == null || host.isBlank()) {
                return "";
            }
            String scheme = isHttpsTunnel() ? "https" : "http";
            return scheme + "://" + host;
        }

        private boolean isHttpsTunnel() {
            return originalRequest != null && HttpMethod.CONNECT.equals(originalRequest.getMethod());
        }

        private void reportNavigation(FilterMode mode, String url, String host) {
            if (navigationDispatcher == null) {
                return;
            }
            String destination = host != null && !host.isBlank()
                    ? host
                    : (url != null ? url : "");
            if (destination.isBlank()) {
                return;
            }
            navigationDispatcher.report(new NavigationEvent(
                    applicationId,
                    mode != null ? mode.displayName() : "",
                    destination,
                    url != null ? url : destination,
                    Instant.now(),
                    clientIp));
        }

        private String hostFromRequest(HttpRequest request) {
            if (HttpMethod.CONNECT.equals(request.getMethod())) {
                String uri = request.uri();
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
            String uri = request.uri();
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

        private HttpResponse buildBlockResponse(HttpRequest request, String url, String host, String reason, FilterMode mode) {
            Map<String, String> placeholders = new HashMap<>();
            String sanitizedReason = safeValue(reason);
            placeholders.put("mode", safeValue(mode != null ? mode.displayName() : ""));
            placeholders.put("original_url", safeValue(url));
            placeholders.put("original_host", safeValue(host));
            placeholders.put("reason", sanitizedReason);
            placeholders.put("application_id", applicationId);
            placeholders.put("year", String.valueOf(Year.now().getValue()));
            placeholders.put("version", Main.AGENT_VERSION);

            BlockResponseFormat format = determineBlockResponseFormat(request);
            return switch (format) {
                case JSON -> buildJsonBlockResponse(placeholders, sanitizedReason);
                case TEXT -> buildTextBlockResponse(placeholders, sanitizedReason);
                case HTML -> buildHtmlBlockResponse(placeholders);
            };
        }

        private BlockResponseFormat determineBlockResponseFormat(HttpRequest request) {
            if (request == null) {
                return BlockResponseFormat.HTML;
            }
            String accept = request.headers().get(HttpHeaderNames.ACCEPT);
            if (accept == null || accept.isBlank()) {
                return BlockResponseFormat.HTML;
            }
            String normalized = accept.toLowerCase(Locale.ROOT);
            if (normalized.contains("application/json")
                    || normalized.contains("text/json")
                    || normalized.contains("application/problem+json")) {
                return BlockResponseFormat.JSON;
            }
            if (normalized.contains("text/html")
                    || normalized.contains("application/xhtml+xml")
                    || normalized.contains("*/*")) {
                return BlockResponseFormat.HTML;
            }
            if (normalized.contains("text/plain")
                    || normalized.contains("application/xml")
                    || normalized.contains("text/xml")) {
                return BlockResponseFormat.TEXT;
            }
            return BlockResponseFormat.TEXT;
        }

        private HttpResponse buildHtmlBlockResponse(Map<String, String> placeholders) {
            String html = templates.renderBlockPage(placeholders);
            byte[] bytes = html.getBytes(StandardCharsets.UTF_8);
            DefaultFullHttpResponse response = new DefaultFullHttpResponse(HttpVersion.HTTP_1_1, BLOCK_HTTP_STATUS,
                    Unpooled.wrappedBuffer(bytes));
            response.headers().set(HttpHeaderNames.CONTENT_TYPE, "text/html; charset=UTF-8");
            response.headers().setInt(HttpHeaderNames.CONTENT_LENGTH, bytes.length);
            response.headers().set("Content-Security-Policy", "default-src 'none'; style-src 'unsafe-inline';");
            response.headers().set("Cache-Control", "no-store");
            response.headers().set("X-RemoteAccesor-Blocked", "1");
            response.headers().set(HttpHeaderNames.CONNECTION, HttpHeaderValues.CLOSE);
            return response;
        }

        private HttpResponse buildJsonBlockResponse(Map<String, String> placeholders, String reason) {
            Map<String, Object> payload = new LinkedHashMap<>();
            payload.put("blocked", Boolean.TRUE);
            payload.put("status", BLOCK_HTTP_STATUS.code());
            payload.put("application_id", placeholders.getOrDefault("application_id", ""));
            payload.put("mode", placeholders.getOrDefault("mode", ""));
            payload.put("reason", reason);
            payload.put("original_url", placeholders.getOrDefault("original_url", ""));
            payload.put("original_host", placeholders.getOrDefault("original_host", ""));
            payload.put("timestamp", Instant.now().toString());
            try {
                byte[] jsonBytes = JSON_MAPPER.writeValueAsBytes(payload);
                DefaultFullHttpResponse response = new DefaultFullHttpResponse(HttpVersion.HTTP_1_1, BLOCK_HTTP_STATUS,
                        Unpooled.wrappedBuffer(jsonBytes));
                response.headers().set(HttpHeaderNames.CONTENT_TYPE, "application/json; charset=UTF-8");
                response.headers().setInt(HttpHeaderNames.CONTENT_LENGTH, jsonBytes.length);
                response.headers().set("Cache-Control", "no-store");
                response.headers().set("X-RemoteAccesor-Blocked", "1");
                response.headers().set("X-Content-Type-Options", "nosniff");
                response.headers().set(HttpHeaderNames.CONNECTION, HttpHeaderValues.CLOSE);
                return response;
            } catch (JsonProcessingException error) {
                AgentLogger.log(LogCategory.WARNING,
                        "Nie udało się zbudować blokady w formacie JSON: " + error.getMessage(), error);
                return buildTextBlockResponse(placeholders, reason);
            }
        }

        private HttpResponse buildTextBlockResponse(Map<String, String> placeholders, String reason) {
            String host = placeholders.getOrDefault("original_host", "");
            String url = placeholders.getOrDefault("original_url", "");
            StringBuilder builder = new StringBuilder();
            builder.append("RemoteAccesor zablokował dostęp.");
            if (!host.isBlank()) {
                builder.append('\n').append("Host: ").append(host);
            }
            if (!url.isBlank() && !url.equals(host)) {
                builder.append('\n').append("Adres: ").append(url);
            }
            if (!reason.isBlank()) {
                builder.append('\n').append("Powód: ").append(reason);
            }
            String mode = placeholders.getOrDefault("mode", "");
            if (!mode.isBlank()) {
                builder.append('\n').append("Tryb: ").append(mode);
            }
            builder.append('\n').append("Kod: ").append(BLOCK_HTTP_STATUS.code());
            builder.append('\n').append("Agent: ").append(placeholders.getOrDefault("version", Main.AGENT_VERSION));
            byte[] bytes = builder.toString().getBytes(StandardCharsets.UTF_8);
            DefaultFullHttpResponse response = new DefaultFullHttpResponse(HttpVersion.HTTP_1_1, BLOCK_HTTP_STATUS,
                    Unpooled.wrappedBuffer(bytes));
            response.headers().set(HttpHeaderNames.CONTENT_TYPE, "text/plain; charset=UTF-8");
            response.headers().setInt(HttpHeaderNames.CONTENT_LENGTH, bytes.length);
            response.headers().set("Cache-Control", "no-store");
            response.headers().set("X-RemoteAccesor-Blocked", "1");
            response.headers().set("X-Content-Type-Options", "nosniff");
            response.headers().set(HttpHeaderNames.CONNECTION, HttpHeaderValues.CLOSE);
            return response;
        }

        private String safeValue(String value) {
            return value != null ? value : "";
        }

        private enum BlockResponseFormat {
            HTML,
            JSON,
            TEXT
        }

        @Override
        public HttpObject serverToProxyResponse(HttpObject httpObject) {
            if (offlineResponseActive) {
                ReferenceCountUtil.release(httpObject);
                if (ProxyUtils.isLastChunk(httpObject)) {
                    offlineResponseActive = false;
                }
                return null;
            }

            if (httpObject instanceof HttpResponse response) {
                if (shouldRenderOffline(response)) {
                    offlineResponseActive = true;
                    ReferenceCountUtil.release(httpObject);
                    return buildOfflineResponse(response.getStatus(), response.headers());
                }
            }
            return super.serverToProxyResponse(httpObject);
        }

        private boolean shouldRenderOffline(HttpResponse response) {
            if (response == null) {
                return false;
            }
            int statusCode = response.getStatus().code();
            if (statusCode == HttpResponseStatus.BAD_GATEWAY.code()
                    || statusCode == HttpResponseStatus.GATEWAY_TIMEOUT.code()
                    || statusCode == HttpResponseStatus.SERVICE_UNAVAILABLE.code()) {
                return true;
            }
            String via = response.headers().get(HttpHeaderNames.VIA);
            if (via == null) {
                return false;
            }
            String normalizedVia = via.toLowerCase(Locale.ROOT);
            boolean fromLittleProxy = normalizedVia.contains("littleproxy");
            boolean fromBrowserUp = normalizedVia.contains(BrowserUpProxyServer.VIA_HEADER_ALIAS.toLowerCase(Locale.ROOT));
            return (fromLittleProxy || fromBrowserUp) && statusCode >= 520 && statusCode < 530;
        }

        private HttpResponse buildOfflineResponse(HttpResponseStatus status, HttpHeaders headers) {
            String url = originalRequest != null ? originalRequest.uri() : "";
            String host = originalRequest != null ? hostFromRequest(originalRequest) : null;
            String details = extractProxyFailureCause(headers);
            if (details == null || details.isBlank()) {
                details = "Brak dodatkowych informacji";
            }

            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się nawiązać połączenia z " + (host != null ? host : url)
                            + ": " + details);

            Map<String, String> placeholders = new HashMap<>();
            placeholders.put("original_url", url != null ? url : "");
            placeholders.put("original_host", host != null ? host : "");
            placeholders.put("application_id", applicationId);
            placeholders.put("version", Main.AGENT_VERSION);
            placeholders.put("year", String.valueOf(java.time.Year.now().getValue()));
            placeholders.put("status_code", String.valueOf(status != null ? status.code() : 502));
            placeholders.put("error_details", details);
            String html = templates.renderOfflinePage(placeholders);

            DefaultFullHttpResponse response = new DefaultFullHttpResponse(HttpVersion.HTTP_1_1, HttpResponseStatus.SERVICE_UNAVAILABLE,
                    Unpooled.wrappedBuffer(html.getBytes(java.nio.charset.StandardCharsets.UTF_8)));
            response.headers().set(HttpHeaderNames.CONTENT_TYPE, "text/html; charset=UTF-8");
            response.headers().setInt(HttpHeaderNames.CONTENT_LENGTH, response.content().readableBytes());
            response.headers().set("Cache-Control", "no-store");
            response.headers().set(HttpHeaderNames.CONNECTION, HttpHeaderValues.CLOSE);
            response.headers().set("X-RemoteAccesor-Offline", "1");
            return response;
        }

        private String extractProxyFailureCause(HttpHeaders headers) {
            if (headers == null) {
                return null;
            }
            String[] keys = new String[] {
                    "X-Proxy-Cause",
                    "X-LittleProxy-Cause",
                    "X-BrowserUp-Proxy-Cause"
            };
            for (String key : keys) {
                String value = headers.get(key);
                if (value != null && !value.isBlank()) {
                    return value;
                }
            }
            return null;
        }
    }
}

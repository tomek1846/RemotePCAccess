package pl.tomekf1846.Agent.Proxy.server;

import io.netty.buffer.Unpooled;
import io.netty.channel.ChannelHandlerContext;
import io.netty.handler.codec.http.*;
import org.littleshoot.proxy.HttpFiltersAdapter;
import org.littleshoot.proxy.HttpFiltersSourceAdapter;
import org.littleshoot.proxy.HttpProxyServer;
import org.littleshoot.proxy.impl.DefaultHttpProxyServer;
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
import pl.tomekf1846.Agent.Proxy.web.BlockPageRenderer;

import java.net.InetSocketAddress;
import java.time.Instant;
import java.util.HashMap;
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
    private HttpProxyServer server;
    private RemoteAccesorMitmManager mitmManager;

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
        RootCertificateAuthority authority = new RootCertificateAuthority();
        mitmManager = new RemoteAccesorMitmManager(authority, ruleEngine::isHostWhitelisted);
        modeManager.addListener(synchronizer);
        modeManager.start();
        synchronizer.bootstrap(modeManager.currentMode());

        server = DefaultHttpProxyServer.bootstrap()
                .withName("RemoteAccesorFilteringProxy")
                .withAddress(new InetSocketAddress("0.0.0.0", port))
                .withAllowLocalOnly(false)
                .withManInTheMiddle(mitmManager)
                .withFiltersSource(new Source())
                .start();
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

    private final class Source extends HttpFiltersSourceAdapter {
        @Override
        public int getMaximumRequestBufferSizeInBytes() {
            return 16 * 1024;
        }

        @Override
        public org.littleshoot.proxy.HttpFilters filterRequest(HttpRequest originalRequest, ChannelHandlerContext ctx) {
            return new Filters(originalRequest, ctx);
        }
    }

    private final class Filters extends HttpFiltersAdapter {
        private final String clientIp = ClientIpResolver.resolveLocalIp();

        Filters(HttpRequest originalRequest, ChannelHandlerContext ctx) {
            super(originalRequest, ctx);
        }

        @Override
        public HttpResponse clientToProxyRequest(HttpObject httpObject) {
            if (httpObject instanceof HttpRequest request) {
                handleMitmPassthrough(request);
                return evaluateRequest(request);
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

        private HttpResponse evaluateRequest(HttpRequest request) {
            String url = request.getUri();
            String host = hostFromRequest(request);
            Optional<RuleMatch> match = ruleEngine.shouldBlock(url, host);
            FilterMode mode = modeManager.currentMode();
            if (match.isPresent()) {
                RuleMatch rule = match.get();
                auditLog.log(applicationId, mode != null ? mode.displayName() : "nieznany", url, "blocked");
                AgentLogger.log(LogCategory.INFO, "Zablokowano " + url + " przez regułę " + rule.rule());
                alertDispatcher.dispatch(new BlockEvent(applicationId,
                        mode != null ? mode.displayName() : "", url != null ? url : "",
                        host != null ? host : "", Instant.now(), clientIp, rule.reason()));
                return buildBlockResponse(url, host, rule.reason(), mode);
            }
            auditLog.log(applicationId, mode != null ? mode.displayName() : "nieznany", url, "allowed");
            AgentLogger.log(LogCategory.INFO, "Przepuszczono " + url);
            reportNavigation(mode, url, host);
            return null;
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
                String uri = request.getUri();
                if (uri != null) {
                    int colon = uri.indexOf(':');
                    if (colon > 0) {
                        return uri.substring(0, colon);
                    }
                    return uri;
                }
            }
            String hostHeader = request.headers().get(HttpHeaders.Names.HOST);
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

        private HttpResponse buildBlockResponse(String url, String host, String reason, FilterMode mode) {
            Map<String, String> placeholders = new HashMap<>();
            placeholders.put("mode", mode != null ? mode.displayName() : "");
            placeholders.put("original_url", url != null ? url : "");
            placeholders.put("original_host", host != null ? host : "");
            placeholders.put("reason", reason);
            placeholders.put("application_id", applicationId);
            placeholders.put("year", String.valueOf(java.time.Year.now().getValue()));
            placeholders.put("version", Main.AGENT_VERSION);
            String html = renderer.render(placeholders);

            DefaultFullHttpResponse response = new DefaultFullHttpResponse(HttpVersion.HTTP_1_1, HttpResponseStatus.OK,
                    Unpooled.wrappedBuffer(html.getBytes(java.nio.charset.StandardCharsets.UTF_8)));
            response.headers().set(HttpHeaders.Names.CONTENT_TYPE, "text/html; charset=UTF-8");
            response.headers().set(HttpHeaders.Names.CONTENT_LENGTH, response.content().readableBytes());
            response.headers().set("Content-Security-Policy", "default-src 'none'; style-src 'unsafe-inline';");
            response.headers().set("Cache-Control", "no-store");
            response.headers().set("X-RemoteAccesor-Blocked", "1");
            response.headers().set(HttpHeaders.Names.CONNECTION, HttpHeaders.Values.CLOSE);
            return response;
        }
    }
}

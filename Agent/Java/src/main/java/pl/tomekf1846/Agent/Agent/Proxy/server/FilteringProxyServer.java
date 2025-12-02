package pl.tomekf1846.Agent.Agent.Proxy.server;

import com.browserup.bup.BrowserUpProxyServer;
import io.netty.buffer.Unpooled;
import io.netty.channel.ChannelHandlerContext;
import io.netty.handler.codec.http.*;
import org.jetbrains.annotations.NotNull;
import org.littleshoot.proxy.HttpFilters;
import org.littleshoot.proxy.HttpFiltersAdapter;
import org.littleshoot.proxy.HttpFiltersSourceAdapter;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Runtime.AgentRuntimeInfo;
import pl.tomekf1846.Agent.Agent.Proxy.FilterMode;
import pl.tomekf1846.Agent.Agent.Proxy.alerts.BlockAlertDispatcher;
import pl.tomekf1846.Agent.Agent.Proxy.alerts.BlockEvent;
import pl.tomekf1846.Agent.Agent.Proxy.events.NavigationEvent;
import pl.tomekf1846.Agent.Agent.Proxy.events.NavigationEventDispatcher;
import pl.tomekf1846.Agent.Agent.Proxy.logging.FilteringAuditLog;
import pl.tomekf1846.Agent.Agent.Proxy.mode.ModeManager;
import pl.tomekf1846.Agent.Agent.Proxy.network.ClientIpResolver;
import pl.tomekf1846.Agent.Agent.Proxy.network.TcpProcessInspector;
import pl.tomekf1846.Agent.Agent.Proxy.admin.AdminActionClient;
import pl.tomekf1846.Agent.Agent.Proxy.rules.RuleEngine;
import pl.tomekf1846.Agent.Agent.Proxy.rules.RuleMatch;
import pl.tomekf1846.Agent.Agent.Proxy.rules.RuleSynchronizer;
import pl.tomekf1846.Agent.Agent.Proxy.ui.BlockNotificationWindow;
import pl.tomekf1846.Agent.Agent.Proxy.ui.BlockNotificationWindow.ActionResult;
import pl.tomekf1846.Agent.Agent.Proxy.ui.BlockNotificationWindow.AdminActionHandler;

import java.net.URI;
import java.net.URISyntaxException;
import java.net.InetAddress;
import java.net.UnknownHostException;
import java.time.Instant;
import java.util.Optional;

public final class FilteringProxyServer implements AutoCloseable {
    private final RuleEngine ruleEngine;
    private final BlockAlertDispatcher alertDispatcher;
    private final NavigationEventDispatcher navigationDispatcher;
    private final FilteringAuditLog auditLog;
    private static final HttpResponseStatus BLOCK_HTTP_STATUS = HttpResponseStatus.valueOf(444, "Connection Reset");
    private final ModeManager modeManager;
    private final RuleSynchronizer synchronizer;
    private final String applicationId;
    private final AdminActionClient adminActionClient;
    private final int port;
    private BrowserUpProxyServer server;
    private final TcpProcessInspector processInspector = new TcpProcessInspector();

    public FilteringProxyServer(RuleEngine ruleEngine, BlockAlertDispatcher alertDispatcher,
            NavigationEventDispatcher navigationDispatcher, FilteringAuditLog auditLog, ModeManager modeManager,
            RuleSynchronizer synchronizer, String baseUrl, String applicationId, int port) {
        this.ruleEngine = ruleEngine;
        this.alertDispatcher = alertDispatcher;
        this.navigationDispatcher = navigationDispatcher;
        this.auditLog = auditLog;
        this.modeManager = modeManager;
        this.synchronizer = synchronizer;
        this.applicationId = applicationId;
        this.adminActionClient = new AdminActionClient(baseUrl, applicationId);
        this.port = port;
    }

    public synchronized void start() throws Exception {
        if (server != null) {
            return;
        }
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
        proxyServer.setMitmDisabled(true);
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
        public HttpFilters filterRequest(@NotNull HttpRequest originalRequest, @NotNull ChannelHandlerContext ctx) {
            return new Filters(originalRequest, ctx);
        }
    }

    private final class Filters extends HttpFiltersAdapter {
        private final String clientIp = ClientIpResolver.resolveLocalIp();
        private final boolean httpsTunnel;
        private final ChannelHandlerContext context;

        Filters(HttpRequest originalRequest, ChannelHandlerContext ctx) {
            super(originalRequest, ctx);
            this.context = ctx;
            this.httpsTunnel = originalRequest != null && HttpMethod.CONNECT.equals(originalRequest.getMethod());
        }

        @Override
        public HttpResponse clientToProxyRequest(@NotNull HttpObject httpObject) {
            if (httpObject instanceof HttpRequest request) {
                if (HttpMethod.CONNECT.equals(request.getMethod())) {
                    return evaluateConnectRequest(request);
                }
                return evaluateStandardRequest(request);
            }
            return null;
        }

        @Override
        public HttpObject proxyToClientResponse(@NotNull HttpObject httpObject) {
            if (httpObject instanceof HttpResponse response) {
                HttpResponse blockResponse = evaluateRedirectResponse(response);
                if (blockResponse != null) {
                    return blockResponse;
                }
            }
            return super.proxyToClientResponse(httpObject);
        }

        private HttpResponse evaluateStandardRequest(HttpRequest request) {
            String host = hostFromRequest(request);
            String url = buildDisplayUrl(request, host);
            String userName = resolveActiveUser();
            TcpProcessInspector.ProcessDetails processDetails = resolveProcessDetails();
            Optional<RuleMatch> match = ruleEngine.shouldBlock(url, host);
            FilterMode mode = modeManager.currentMode();
            if (match.isPresent()) {
                return blockRequest(request, url, host, match.get(), mode, processDetails, userName);
            }
            auditLog.log(applicationId, mode != null ? mode.displayName() : "nieznany", url, "allowed", userName,
                    safeProcessName(processDetails), safeProcessPath(processDetails));
            AgentLogger.log(LogCategory.INFO, "Przepuszczono " + url);
            reportNavigation(mode, url, host, userName, processDetails);
            return null;
        }

        private HttpResponse evaluateConnectRequest(HttpRequest request) {
            String host = hostFromRequest(request);
            String url = buildUrlFromHost(host);
            String userName = resolveActiveUser();
            TcpProcessInspector.ProcessDetails processDetails = resolveProcessDetails();
            FilterMode mode = modeManager.currentMode();
            Optional<RuleMatch> match = ruleEngine.shouldBlock(url, host);
            if (match.isPresent()) {
                return blockRequest(request, url, host, match.get(), mode, processDetails, userName);
            }
            auditLog.log(applicationId, mode != null ? mode.displayName() : "nieznany", url, "allowed", userName,
                    safeProcessName(processDetails), safeProcessPath(processDetails));
            AgentLogger.log(LogCategory.INFO, "Przepuszczono tunel CONNECT do " + url);
            reportNavigation(mode, url, host, userName, processDetails);
            return null;
        }

        private HttpResponse evaluateRedirectResponse(HttpResponse response) {
            if (!isRedirectResponse(response)) {
                return null;
            }
            String location = response.headers().get(HttpHeaderNames.LOCATION);
            RedirectTarget target = resolveRedirectTarget(location);
            if (target == null) {
                return null;
            }
            Optional<RuleMatch> match = ruleEngine.shouldBlock(target.url(), target.host());
            if (match.isEmpty()) {
                return null;
            }
            FilterMode mode = modeManager.currentMode();
            TcpProcessInspector.ProcessDetails processDetails = resolveProcessDetails();
            String userName = resolveActiveUser();
            return blockRequest(originalRequest, target.url(), target.host(), match.get(), mode, processDetails,
                    userName);
        }

        private RedirectTarget resolveRedirectTarget(String locationHeader) {
            if (locationHeader == null || locationHeader.isBlank()) {
                return null;
            }
            String trimmed = locationHeader.trim();
            try {
                URI uri = new URI(trimmed);
                String host = uri.getHost();
                if (host != null) {
                    String scheme = uri.getScheme();
                    String url = scheme != null ? trimmed : (defaultScheme() + "://" + trimmed);
                    return new RedirectTarget(url, host.split(":")[0]);
                }
            } catch (URISyntaxException ignored) {
            }

            if (trimmed.startsWith("//")) {
                String target = trimmed.substring(2);
                String host = extractHostFromAuthority(target);
                if (host != null) {
                    String url = defaultScheme() + ":" + trimmed;
                    return new RedirectTarget(url, host);
                }
            }

            String requestHost = originalRequest != null ? hostFromRequest(originalRequest) : null;
            if (requestHost == null || requestHost.isBlank()) {
                return null;
            }
            String path = trimmed.startsWith("/") ? trimmed : "/" + trimmed;
            String url = defaultScheme() + "://" + requestHost + path;
            return new RedirectTarget(url, requestHost);
        }

        private String extractHostFromAuthority(String authority) {
            String target = authority;
            int slash = target.indexOf('/');
            if (slash >= 0) {
                target = target.substring(0, slash);
            }
            return target.split(":")[0];
        }

        private boolean isRedirectResponse(HttpResponse response) {
            int statusCode = response.status().code();
            if (statusCode < 300 || statusCode >= 400) {
                return false;
            }
            return response.headers().contains(HttpHeaderNames.LOCATION);
        }

        private HttpResponse blockRequest(HttpRequest request, String url, String host, RuleMatch rule, FilterMode mode,
                TcpProcessInspector.ProcessDetails processDetails, String userName) {
            String processName = safeProcessName(processDetails);
            String processPath = safeProcessPath(processDetails);
            auditLog.log(applicationId, mode != null ? mode.displayName() : "nieznany", url, "blocked", userName,
                    processName, processPath);
            AgentLogger.log(LogCategory.INFO, "Zablokowano " + url + " przez regułę " + rule.rule()
                    + describeProcessDetails(processDetails));
            logProcessAttempt(processDetails, url);
            alertDispatcher.dispatch(new BlockEvent(applicationId,
                    mode != null ? mode.displayName() : "", url,
                    host != null ? host : "", Instant.now(), clientIp, rule.reason(), userName,
                    processDetails.name(), processDetails.path()));
            return interruptConnection(request, url, host, rule.reason(), mode, processDetails, userName);
        }

        private String defaultScheme() {
            return isHttpsTunnel() ? "https" : "http";
        }

        private record RedirectTarget(String url, String host) {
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

        private void reportNavigation(FilterMode mode, String url, String host, String userName,
                TcpProcessInspector.ProcessDetails processDetails) {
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
                    clientIp,
                    userName,
                    processDetails != null ? processDetails.name() : "",
                    processDetails != null ? processDetails.path() : ""));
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

        private HttpResponse interruptConnection(HttpRequest request, String url, String host, String reason, FilterMode mode,
                TcpProcessInspector.ProcessDetails processDetails, String userName) {
            BlockNotificationWindow.showBlockedDialog(url, host, reason, mode, processDetails, userName,
                    buildAdminActions(host, url));
            HttpResponse response = buildConnectionInterruptedResponse();
            closeClientChannel();
            return response;
        }

        private String safeProcessName(TcpProcessInspector.ProcessDetails processDetails) {
            if (processDetails == null || processDetails.name() == null) {
                return "";
            }
            return processDetails.name();
        }

        private String safeProcessPath(TcpProcessInspector.ProcessDetails processDetails) {
            if (processDetails == null || processDetails.path() == null) {
                return "";
            }
            return processDetails.path();
        }

        private HttpResponse buildConnectionInterruptedResponse() {
            DefaultFullHttpResponse response = new DefaultFullHttpResponse(HttpVersion.HTTP_1_1, BLOCK_HTTP_STATUS,
                    Unpooled.buffer(0));
            response.headers().setInt(HttpHeaderNames.CONTENT_LENGTH, 0);
            response.headers().set(HttpHeaderNames.CONNECTION, HttpHeaderValues.CLOSE);
            response.headers().set(HttpHeaderNames.PROXY_CONNECTION, HttpHeaderValues.CLOSE);
            response.headers().set("X-RemoteAccesor-Blocked", "1");
            return response;
        }
        private String valueOrFallback(String value, String fallback) {
            if (value == null || value.isBlank()) {
                return fallback;
            }
            return value;
        }

        private void closeClientChannel() {
            if (context != null && context.channel() != null && context.channel().isOpen()) {
                try {
                    context.channel().config().setAutoRead(false);
                } catch (Exception ignored) {
                }
                context.close();
            }
        }

        private AdminActionHandler buildAdminActions(String host, String url) {
            return new AdminActionHandler() {
                @Override
                public ActionResult validatePassword(String password) {
                    ActionResult server = adminActionClient.verifyPassword(password);
                    if (server == null) {
                        return new ActionResult(false, "Nie udało się zweryfikować hasła administratora.");
                    }
                    return server;
                }

                @Override
                public ActionResult allowOnce(String targetHost, String targetUrl, String password) {
                    String effectiveHost = targetHost == null || targetHost.isBlank() ? host : targetHost;
                    if (effectiveHost == null || effectiveHost.isBlank()) {
                        return new ActionResult(false, "Brak hosta do odblokowania.");
                    }
                    ruleEngine.allowOnce(effectiveHost);
                    ActionResult server = adminActionClient.allowOnce(password, effectiveHost, targetUrl);
                    if (server != null && server.success()) {
                        return server;
                    }
                    String reason = server != null && server.message() != null ? server.message()
                            : "Nie udało się zapisać obejścia na serwerze.";
                    return new ActionResult(false,
                            "Lokalne obejście włączone, ale zapis na serwerze nie powiódł się: " + reason);
                }

                @Override
                public ActionResult whitelist(String targetHost, String password) {
                    String effectiveHost = targetHost == null || targetHost.isBlank() ? host : targetHost;
                    if (effectiveHost == null || effectiveHost.isBlank()) {
                        return new ActionResult(false, "Podaj adres do białej listy.");
                    }
                    ruleEngine.addManualWhitelist(effectiveHost);
                    ActionResult server = adminActionClient.whitelist(password, effectiveHost);
                    if (server != null && server.success()) {
                        return server;
                    }
                    String reason = server != null && server.message() != null ? server.message()
                            : "Nie udało się zapisać białej listy na serwerze.";
                    return new ActionResult(false,
                            "Dodano do wyjątków lokalnie, ale serwer zwrócił błąd: " + reason);
                }

                @Override
                public ActionResult changeMode(FilterMode newMode, String password) {
                    if (newMode == null) {
                        return new ActionResult(false, "Wybierz docelowy tryb filtrowania.");
                    }
                    modeManager.overrideMode(newMode);
                    ActionResult server = adminActionClient.changeMode(password, newMode);
                    if (server != null && server.success()) {
                        return server;
                    }
                    String reason = server != null && server.message() != null ? server.message()
                            : "Nie udało się zapisać trybu na serwerze.";
                    return new ActionResult(false,
                            "Tryb zmieniony lokalnie, ale zapis na serwerze nie powiódł się: " + reason);
                }
            };
        }

        private void logProcessAttempt(TcpProcessInspector.ProcessDetails processDetails, String url) {
            String readableUrl = (url == null || url.isBlank()) ? "nieznany adres" : url;
            String applicationName = valueOrFallback(processDetails != null ? processDetails.name() : null,
                    "Nieznana aplikacja");
            String applicationPath = valueOrFallback(processDetails != null ? processDetails.path() : null, "");
            if (applicationPath.isBlank()) {
                AgentLogger.log(LogCategory.INFO,
                        "Aplikacja próbująca otworzyć zablokowaną stronę (" + readableUrl + "): " + applicationName);
                return;
            }
            AgentLogger.log(LogCategory.INFO,
                    "Aplikacja próbująca otworzyć zablokowaną stronę (" + readableUrl + "): " + applicationName
                            + " - " + applicationPath);
        }

        private String describeProcessDetails(TcpProcessInspector.ProcessDetails processDetails) {
            if (processDetails == null || processDetails.isEmpty()) {
                return " (aplikacja: Nieznana aplikacja)";
            }
            String name = valueOrFallback(processDetails.name(), "Nieznana aplikacja");
            String path = valueOrFallback(processDetails.path(), "");
            if (path.isBlank()) {
                return " (aplikacja: " + name + ")";
            }
            return " (aplikacja: " + name + " - " + path + ")";
        }

        private TcpProcessInspector.ProcessDetails resolveProcessDetails() {
            if (context == null) {
                return TcpProcessInspector.ProcessDetails.empty();
            }
            return processInspector.findProcess(context.channel())
                    .orElse(TcpProcessInspector.ProcessDetails.empty());
        }

        private String resolveActiveUser() {
            return AgentRuntimeInfo.detectActiveUser();
        }

    }
}

package pl.tomekf1846.Agent.Proxy;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Proxy.alerts.BlockAlertDispatcher;
import pl.tomekf1846.Agent.Proxy.events.NavigationEventDispatcher;
import pl.tomekf1846.Agent.Proxy.logging.FilteringAuditLog;
import pl.tomekf1846.Agent.Proxy.mode.ModeManager;
import pl.tomekf1846.Agent.Proxy.network.SystemProxyManager;
import pl.tomekf1846.Agent.Proxy.rules.RuleEngine;
import pl.tomekf1846.Agent.Proxy.rules.RuleService;
import pl.tomekf1846.Agent.Proxy.rules.RuleSynchronizer;
import pl.tomekf1846.Agent.Proxy.server.FilteringProxyServer;
import pl.tomekf1846.Agent.Proxy.web.BlockTemplateEngine;

public final class WebFilteringModule implements AutoCloseable {
    private final FilteringProxyServer proxyServer;
    private final SystemProxyManager proxyManager;
    private final NavigationEventDispatcher navigationDispatcher;

    public WebFilteringModule(String baseApiUrl, String applicationId) throws Exception {
        RuleEngine engine = new RuleEngine();
        BlockAlertDispatcher dispatcher = new BlockAlertDispatcher(baseApiUrl);
        this.navigationDispatcher = new NavigationEventDispatcher(baseApiUrl);
        FilteringAuditLog auditLog = new FilteringAuditLog();
        BlockTemplateEngine renderer = new BlockTemplateEngine();
        ModeManager modeManager = new ModeManager(baseApiUrl, applicationId);
        RuleService ruleService = new RuleService(baseApiUrl, applicationId);
        RuleSynchronizer synchronizer = new RuleSynchronizer(ruleService, engine);
        this.proxyManager = new SystemProxyManager(3128);
        this.proxyServer = new FilteringProxyServer(engine, dispatcher, navigationDispatcher, auditLog, renderer,
                modeManager, synchronizer, applicationId, 3128);
    }

    public void start() {
        try {
            proxyManager.apply();
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się skonfigurować systemowego proxy: " + e.getMessage(), e);
        }
        try {
            proxyServer.start();
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Nie udało się uruchomić modułu filtrowania: " + e.getMessage(), e);
        }
    }

    @Override
    public void close() {
        proxyServer.close();
        try {
            proxyManager.close();
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się przywrócić ustawień proxy systemowego: " + e.getMessage(), e);
        }
    }
}

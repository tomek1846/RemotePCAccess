package pl.tomekf1846.Agent.Agent.Proxy;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Proxy.alerts.BlockAlertDispatcher;
import pl.tomekf1846.Agent.Agent.Proxy.events.NavigationEventDispatcher;
import pl.tomekf1846.Agent.Agent.Proxy.logging.FilteringAuditLog;
import pl.tomekf1846.Agent.Agent.Proxy.mode.ModeManager;
import pl.tomekf1846.Agent.Agent.Proxy.network.SystemProxyManager;
import pl.tomekf1846.Agent.Agent.Proxy.rules.RuleEngine;
import pl.tomekf1846.Agent.Agent.Proxy.rules.RuleService;
import pl.tomekf1846.Agent.Agent.Proxy.rules.RuleSynchronizer;
import pl.tomekf1846.Agent.Agent.Proxy.server.FilteringProxyServer;

public final class WebFilteringModule implements AutoCloseable {
    private final FilteringProxyServer proxyServer;
    private final SystemProxyManager proxyManager;

    public WebFilteringModule(String baseApiUrl, String applicationId) throws Exception {
        RuleEngine engine = new RuleEngine();
        BlockAlertDispatcher dispatcher = new BlockAlertDispatcher(baseApiUrl);
        NavigationEventDispatcher navigationDispatcher = new NavigationEventDispatcher(baseApiUrl);
        FilteringAuditLog auditLog = new FilteringAuditLog();
        ModeManager modeManager = new ModeManager(baseApiUrl, applicationId);
        RuleService ruleService = new RuleService(baseApiUrl, applicationId);
        RuleSynchronizer synchronizer = new RuleSynchronizer(ruleService, engine);
        this.proxyManager = new SystemProxyManager(3128);
        this.proxyServer = new FilteringProxyServer(engine, dispatcher, navigationDispatcher, auditLog, modeManager,
                synchronizer, baseApiUrl, applicationId, 3128);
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
        } catch (IllegalStateException e) {
            AgentLogger.log(LogCategory.INFO,
                    "Pominięto uruchomienie modułu filtrowania podczas zamykania aplikacji: " + e.getMessage());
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

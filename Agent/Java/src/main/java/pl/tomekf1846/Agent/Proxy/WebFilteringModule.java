package pl.tomekf1846.Agent.Proxy;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Proxy.alerts.BlockAlertDispatcher;
import pl.tomekf1846.Agent.Proxy.logging.FilteringAuditLog;
import pl.tomekf1846.Agent.Proxy.mode.ModeManager;
import pl.tomekf1846.Agent.Proxy.rules.RuleEngine;
import pl.tomekf1846.Agent.Proxy.rules.RuleService;
import pl.tomekf1846.Agent.Proxy.rules.RuleSynchronizer;
import pl.tomekf1846.Agent.Proxy.server.FilteringProxyServer;
import pl.tomekf1846.Agent.Proxy.web.BlockPageRenderer;

public final class WebFilteringModule implements AutoCloseable {
    private final FilteringProxyServer proxyServer;

    public WebFilteringModule(String baseApiUrl, String applicationId) throws Exception {
        RuleEngine engine = new RuleEngine();
        BlockAlertDispatcher dispatcher = new BlockAlertDispatcher(baseApiUrl);
        FilteringAuditLog auditLog = new FilteringAuditLog();
        BlockPageRenderer renderer = new BlockPageRenderer();
        ModeManager modeManager = new ModeManager(baseApiUrl, applicationId);
        RuleService ruleService = new RuleService(baseApiUrl, applicationId);
        RuleSynchronizer synchronizer = new RuleSynchronizer(ruleService, engine);
        this.proxyServer = new FilteringProxyServer(engine, dispatcher, auditLog, renderer, modeManager, synchronizer,
                applicationId, 3128);
    }

    public void start() {
        try {
            proxyServer.start();
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Nie udało się uruchomić modułu filtrowania: " + e.getMessage(), e);
        }
    }

    @Override
    public void close() {
        proxyServer.close();
    }
}

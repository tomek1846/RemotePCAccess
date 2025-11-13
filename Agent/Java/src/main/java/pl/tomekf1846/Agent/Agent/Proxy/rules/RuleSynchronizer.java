package pl.tomekf1846.Agent.Agent.Proxy.rules;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Proxy.FilterMode;
import pl.tomekf1846.Agent.Agent.Proxy.mode.ModeChangeListener;

import java.util.Objects;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

public final class RuleSynchronizer implements ModeChangeListener, AutoCloseable {
    private final RuleService ruleService;
    private final RuleEngine ruleEngine;
    private final ExecutorService executor = Executors.newSingleThreadExecutor(r -> {
        Thread t = new Thread(r, "rule-sync");
        t.setDaemon(true);
        return t;
    });

    public RuleSynchronizer(RuleService ruleService, RuleEngine ruleEngine) {
        this.ruleService = Objects.requireNonNull(ruleService, "ruleService");
        this.ruleEngine = Objects.requireNonNull(ruleEngine, "ruleEngine");
    }

    public void bootstrap(FilterMode initialMode) {
        executor.submit(() -> refreshRules(initialMode));
    }

    @Override
    public void onModeChanged(FilterMode newMode) {
        executor.submit(() -> refreshRules(newMode));
    }

    private void refreshRules(FilterMode mode) {
        if (mode == null) {
            return;
        }
        try {
            RuleSet global = ruleService.fetchGlobalRules();
            RuleSet modeRules = ruleService.fetchModeRules(mode.displayName());
            RuleSet deviceRules = ruleService.fetchDeviceRules();

            RuleSet combined = global.merge(modeRules).merge(deviceRules);
            if (mode == FilterMode.BRAK_INTERNETU) {
                combined = combined.merge(noInternetDefaults());
            }
            ruleEngine.loadRuleSet(combined);
            AgentLogger.log(LogCategory.INFO, "Zaktualizowano reguły filtrowania dla trybu " + mode.displayName());
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Błąd aktualizacji reguł filtrowania: " + e.getMessage(), e);
        }
    }

    private static RuleSet noInternetDefaults() {
        return RuleSet.of("Brak internetu",
                java.util.List.of(new RuleDefinition(RuleType.WILDCARD, "*")),
                java.util.List.of("tomekf1846.com.pl", "*.tomekf1846.com.pl", "tomekf1846.pl", "*.tomekf1846.pl"),
                "Automatyczne reguły trybu Brak internetu");
    }

    @Override
    public void close() {
        executor.shutdownNow();
    }
}

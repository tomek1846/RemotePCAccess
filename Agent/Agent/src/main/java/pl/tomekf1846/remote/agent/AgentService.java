package pl.tomekf1846.remote.agent;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import pl.tomekf1846.remote.common.HealthCheck;
import pl.tomekf1846.remote.common.RuntimeConfig;

import java.time.Duration;
import java.util.concurrent.Executors;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.TimeUnit;

class AgentService implements AutoCloseable {
    private static final Logger LOGGER = LoggerFactory.getLogger(AgentService.class);
    private final RuntimeConfig config;
    private final HealthCheck healthCheck = new HealthCheck();
    private final ScheduledExecutorService executor = Executors.newSingleThreadScheduledExecutor(r -> {
        Thread thread = new Thread(r, "remote-agent-heartbeat");
        thread.setDaemon(true);
        return thread;
    });

    AgentService(RuntimeConfig config) {
        this.config = config;
    }

    void start() {
        LOGGER.info("Starting agent in {} mode", config.getEnvironment());
        executor.scheduleAtFixedRate(healthCheck::heartbeat, 0,
            config.getHeartbeatInterval().toSeconds(), TimeUnit.SECONDS);
    }

    boolean isHealthy() {
        return healthCheck.isAlive(Duration.ofSeconds(3 * config.getHeartbeatInterval().toSeconds()));
    }

    @Override
    public void close() {
        executor.shutdownNow();
    }
}

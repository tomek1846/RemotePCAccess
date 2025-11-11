package pl.tomekf1846.remote.agent;

import org.apache.commons.lang3.StringUtils;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import pl.tomekf1846.remote.common.ModuleDescriptor;
import pl.tomekf1846.remote.common.RuntimeConfig;

import java.nio.file.Path;
import java.time.Duration;
import java.util.Locale;
import java.util.Objects;

public final class AgentApplication {
    private static final Logger LOGGER = LoggerFactory.getLogger(AgentApplication.class);
    private static final ModuleDescriptor DESCRIPTOR = new ModuleDescriptor(
        "Agent", resolveVersion(), "Headless client responsible for maintaining the remote connection.");

    private AgentApplication() {
    }

    public static void main(String[] args) {
        RuntimeConfig config = RuntimeConfig.builder()
            .environment(resolveEnvironment(args))
            .workDirectory(Path.of(System.getProperty("user.dir")))
            .heartbeatInterval(Duration.ofSeconds(5))
            .build();

        LOGGER.info("Starting {} {}", DESCRIPTOR.name(), DESCRIPTOR.version());

        try (AgentService service = new AgentService(config)) {
            service.start();
            Runtime.getRuntime().addShutdownHook(new Thread(service::close));
            while (service.isHealthy()) {
                Thread.sleep(1000L);
            }
        } catch (InterruptedException ex) {
            Thread.currentThread().interrupt();
            LOGGER.warn("Agent interrupted", ex);
        }
    }

    private static String resolveEnvironment(String[] args) {
        if (args.length == 0) {
            return "production";
        }
        String env = args[0];
        if (StringUtils.isBlank(env)) {
            return "production";
        }
        return env.toLowerCase(Locale.ROOT);
    }

    private static String resolveVersion() {
        return Objects.requireNonNullElse(AgentApplication.class.getPackage().getImplementationVersion(), "${project.version}");
    }

    public static ModuleDescriptor descriptor() {
        return DESCRIPTOR;
    }
}

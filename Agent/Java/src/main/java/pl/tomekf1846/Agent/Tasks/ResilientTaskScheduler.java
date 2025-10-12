package pl.tomekf1846.Agent.Tasks;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.util.Objects;
import java.util.concurrent.Executors;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.ScheduledFuture;
import java.util.concurrent.ThreadFactory;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicInteger;

final class ResilientTaskScheduler implements AutoCloseable {
    private final ScheduledExecutorService executor;

    ResilientTaskScheduler(int poolSize, String threadPrefix) {
        this.executor = Executors.newScheduledThreadPool(poolSize, new NamedThreadFactory(threadPrefix));
    }

    ScheduledFuture<?> scheduleWithFixedDelay(String name,
                                              Runnable task,
                                              long initialDelay,
                                              long delay,
                                              TimeUnit unit) {
        Objects.requireNonNull(task, "task");
        Runnable wrapped = () -> {
            try {
                task.run();
            } catch (Throwable t) {
                if (t instanceof InterruptedException ie) {
                    Thread.currentThread().interrupt();
                    return;
                }
                AgentLogger.log(LogCategory.ERROR, "Task '" + name + "' failed: " + t.getMessage(), t);
            }
        };
        return executor.scheduleWithFixedDelay(wrapped, initialDelay, delay, unit);
    }

    ScheduledFuture<?> scheduleAtFixedRate(String name,
                                           Runnable task,
                                           long initialDelay,
                                           long period,
                                           TimeUnit unit) {
        Objects.requireNonNull(task, "task");
        Runnable wrapped = () -> {
            try {
                task.run();
            } catch (Throwable t) {
                if (t instanceof InterruptedException ie) {
                    Thread.currentThread().interrupt();
                    return;
                }
                AgentLogger.log(LogCategory.ERROR, "Task '" + name + "' failed: " + t.getMessage(), t);
            }
        };
        return executor.scheduleAtFixedRate(wrapped, initialDelay, period, unit);
    }

    void submitAsync(String name, Runnable task) {
        Objects.requireNonNull(task, "task");
        executor.submit(() -> {
            try {
                task.run();
            } catch (Throwable t) {
                if (t instanceof InterruptedException ie) {
                    Thread.currentThread().interrupt();
                    return;
                }
                AgentLogger.log(LogCategory.ERROR, "Async task '" + name + "' failed: " + t.getMessage(), t);
            }
        });
    }

    @Override
    public void close() {
        executor.shutdownNow();
        try {
            if (!executor.awaitTermination(5, TimeUnit.SECONDS)) {
                AgentLogger.log(LogCategory.WARNING, "Scheduler did not terminate in time");
            }
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }

    private static final class NamedThreadFactory implements ThreadFactory {
        private final AtomicInteger sequence = new AtomicInteger(1);
        private final String prefix;

        private NamedThreadFactory(String prefix) {
            this.prefix = prefix == null || prefix.isBlank() ? "agent-task" : prefix;
        }

        @Override
        public Thread newThread(Runnable r) {
            Thread thread = new Thread(r);
            thread.setName(prefix + '-' + sequence.getAndIncrement());
            thread.setDaemon(true);
            return thread;
        }
    }
}
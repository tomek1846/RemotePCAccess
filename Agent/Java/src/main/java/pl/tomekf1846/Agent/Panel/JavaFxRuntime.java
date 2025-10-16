package pl.tomekf1846.Agent.Panel;

import javafx.application.Platform;

import javax.swing.SwingUtilities;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Helper responsible for managing the lifecycle of the JavaFX platform when
 * the agent is started only with the admin panel.
 */
public final class JavaFxRuntime {
    private static final AtomicBoolean INITIALIZED = new AtomicBoolean(false);
    private static final AtomicBoolean SHUTDOWN = new AtomicBoolean(false);

    private JavaFxRuntime() {
    }

    public static void ensureInitialized() {
        if (INITIALIZED.compareAndSet(false, true)) {
            CountDownLatch latch = new CountDownLatch(1);
            Runnable initializer = () -> {
                try {
                    new javafx.embed.swing.JFXPanel();
                    Platform.setImplicitExit(false);
                } finally {
                    latch.countDown();
                }
            };

            if (SwingUtilities.isEventDispatchThread()) {
                initializer.run();
            } else {
                SwingUtilities.invokeLater(initializer);
            }
            await(latch);
        }
    }

    public static void runLater(Runnable action) {
        ensureInitialized();
        Platform.runLater(action);
    }

    public static void shutdown() {
        if (INITIALIZED.get() && SHUTDOWN.compareAndSet(false, true)) {
            Platform.runLater(Platform::exit);
        }
    }

    private static void await(CountDownLatch latch) {
        try {
            latch.await();
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }
}

package pl.tomekf1846.Agent.Streaming;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.awt.Dimension;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
import java.awt.Rectangle;
import java.io.BufferedReader;
import java.io.IOException;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.nio.charset.StandardCharsets;
import java.time.Duration;
import java.util.Locale;
import java.util.Objects;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Coordinates the lifecycle of the FFmpeg desktop stream.
 */
public final class DesktopStreamCoordinator implements AutoCloseable {

    private static final Duration RESTART_DELAY = Duration.ofSeconds(5);

    private final String apiBaseUrl;
    private final String applicationId;
    private final GraphicsAdapterDetector detector;
    private final FfmpegProcessLauncher launcher;
    private final AtomicBoolean running = new AtomicBoolean();
    private final ExecutorService ioExecutor = Executors.newCachedThreadPool(runnable -> {
        Thread thread = new Thread(runnable, "ffmpeg-stream-io");
        thread.setDaemon(true);
        return thread;
    });

    private Thread workerThread;
    private volatile Process currentProcess;

    public DesktopStreamCoordinator(String apiBaseUrl, String applicationId) {
        this.apiBaseUrl = Objects.requireNonNull(apiBaseUrl, "apiBaseUrl");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.detector = new GraphicsAdapterDetector();
        this.launcher = new FfmpegProcessLauncher();
    }

    /**
     * Starts the coordinator if it is not already running.
     */
    public void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }
        workerThread = new Thread(this::runLoop, "ffmpeg-stream-coordinator");
        workerThread.setDaemon(true);
        workerThread.start();
        AgentLogger.log(LogCategory.INFO,
                "Desktop streaming coordinator initialised for application " + applicationId);
    }

    private void runLoop() {
        while (running.get()) {
            try {
                StreamConfiguration configuration = StreamConfiguration.loadOrDefaults(apiBaseUrl);
                StreamingBackend backend = detector.detect();
                int fps = backend == StreamingBackend.CPU_FALLBACK
                        ? Math.min(30, configuration.targetFps())
                        : configuration.targetFps();
                Rectangle region = determineCaptureRegion(configuration);
                if (region.width <= 0 || region.height <= 0) {
                    AgentLogger.log(LogCategory.ERROR,
                            "Unable to determine capture region – pausing streaming attempts");
                    sleep(RESTART_DELAY);
                    continue;
                }

                Process process = launcher.launch(backend, configuration, region, fps);
                currentProcess = process;
                AgentLogger.log(LogCategory.TASK,
                        String.format(Locale.ROOT,
                                "FFmpeg stream started (%s, %dx%d@%dfps, target=%s)",
                                backend,
                                region.width,
                                region.height,
                                fps,
                                configuration.udpTarget()));

                Future<?> stdout = ioExecutor.submit(() -> pumpLogs(process.getInputStream()));
                Future<?> stderr = ioExecutor.submit(() -> pumpLogs(process.getErrorStream()));

                int exitCode = process.waitFor();
                stdout.cancel(true);
                stderr.cancel(true);
                AgentLogger.log(LogCategory.WARNING,
                        "FFmpeg process exited with code " + exitCode + ". Restarting soon…");
            } catch (InterruptedException interrupted) {
                Thread.currentThread().interrupt();
                break;
            } catch (IOException io) {
                AgentLogger.log(LogCategory.ERROR, "Failed to launch FFmpeg: " + io.getMessage(), io);
                sleep(RESTART_DELAY);
            } catch (Throwable error) {
                AgentLogger.log(LogCategory.ERROR,
                        "Streaming coordinator encountered an unexpected error: " + error.getMessage(), error);
                sleep(RESTART_DELAY);
            } finally {
                Process process = currentProcess;
                if (process != null && process.isAlive()) {
                    process.destroy();
                }
                currentProcess = null;
            }
            sleep(RESTART_DELAY);
        }
    }

    private Rectangle determineCaptureRegion(StreamConfiguration configuration) {
        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            GraphicsDevice[] devices = environment.getScreenDevices();
            int index = Math.max(0, Math.min(configuration.screenId(), devices.length - 1));
            if (devices.length == 0) {
                return defaultRegion(configuration.targetResolution());
            }
            Rectangle bounds = devices[index].getDefaultConfiguration().getBounds();
            Dimension target = configuration.targetResolution();
            int width = Math.min(bounds.width, target.width);
            int height = Math.min(bounds.height, target.height);
            if (width <= 0 || height <= 0) {
                return defaultRegion(target);
            }
            return new Rectangle(bounds.x, bounds.y, width, height);
        } catch (HeadlessException ignored) {
            return defaultRegion(configuration.targetResolution());
        }
    }

    private Rectangle defaultRegion(Dimension resolution) {
        Dimension target = resolution == null ? new Dimension(1920, 1080) : resolution;
        return new Rectangle(0, 0, Math.max(1, target.width), Math.max(1, target.height));
    }

    private void pumpLogs(InputStream inputStream) {
        try (BufferedReader reader = new BufferedReader(new InputStreamReader(inputStream, StandardCharsets.UTF_8))) {
            String line;
            while ((line = reader.readLine()) != null) {
                AgentLogger.log(LogCategory.INFO, "[FFMPEG] " + line);
            }
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING, "FFmpeg log pump terminated: " + e.getMessage());
        }
    }

    private void sleep(Duration duration) {
        try {
            Thread.sleep(duration.toMillis());
        } catch (InterruptedException interrupted) {
            Thread.currentThread().interrupt();
        }
    }

    @Override
    public void close() {
        if (!running.compareAndSet(true, false)) {
            return;
        }
        Process process = currentProcess;
        if (process != null) {
            process.destroy();
            try {
                if (!process.waitFor(5, java.util.concurrent.TimeUnit.SECONDS)) {
                    process.destroyForcibly();
                }
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
            }
        }
        if (workerThread != null) {
            workerThread.interrupt();
            try {
                workerThread.join(2000L);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
            }
        }
        ioExecutor.shutdownNow();
        AgentLogger.log(LogCategory.INFO, "Desktop streaming coordinator stopped");
    }
}

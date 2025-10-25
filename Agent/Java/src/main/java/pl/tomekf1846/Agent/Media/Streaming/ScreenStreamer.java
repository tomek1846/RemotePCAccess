package pl.tomekf1846.Agent.Media.Streaming;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.io.IOException;
import java.nio.file.DirectoryStream;
import java.nio.file.Files;
import java.nio.file.Path;
import java.time.Duration;
import java.util.Locale;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicReference;

final class ScreenStreamer implements AutoCloseable {
    private static final Duration RESTART_DELAY = Duration.ofSeconds(2);

    private final MonitorDescriptor descriptor;
    private final Path streamDirectory;
    private final Path logFile;
    private final int targetWidth;
    private final int targetHeight;
    private final int fps;
    private final String bitrate;

    private final AtomicBoolean running = new AtomicBoolean(false);
    private final AtomicReference<MonitorStatus> statusRef;

    private volatile Thread workerThread;

    ScreenStreamer(MonitorDescriptor descriptor,
                   Path streamDirectory,
                   Path logFile,
                   int targetWidth,
                   int targetHeight,
                   int fps,
                   String bitrate) {
        this.descriptor = descriptor;
        this.streamDirectory = streamDirectory;
        this.logFile = logFile;
        this.targetWidth = targetWidth;
        this.targetHeight = targetHeight;
        this.fps = fps;
        this.bitrate = bitrate;
        this.statusRef = new AtomicReference<>(new MonitorStatus(descriptor.id(), false, fps,
                descriptor.width(), descriptor.height(), System.currentTimeMillis()));
    }

    void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }
        workerThread = new Thread(this::runLoop, "ffmpeg-streamer-" + descriptor.id());
        workerThread.setDaemon(true);
        workerThread.start();
    }

    MonitorDescriptor descriptor() {
        return descriptor;
    }

    MonitorStatus status() {
        return statusRef.get();
    }

    @Override
    public void close() {
        running.set(false);
        Thread thread = workerThread;
        if (thread != null) {
            thread.interrupt();
            try {
                thread.join(1500L);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
            }
        }
        workerThread = null;
    }

    private void runLoop() {
        while (running.get()) {
            StreamProcess process = null;
            try {
                cleanupSegments();
                process = new StreamProcess(descriptor, streamDirectory, logFile, targetWidth, targetHeight, fps, bitrate);
                process.start();
                statusRef.set(new MonitorStatus(descriptor.id(), true, fps, descriptor.width(), descriptor.height(),
                        System.currentTimeMillis()));
                int exitCode = process.waitFor();
                AgentLogger.log(LogCategory.WARNING,
                        String.format(Locale.ROOT,
                                "FFmpeg process for monitor %d exited with code %d",
                                descriptor.id(),
                                exitCode));
            } catch (InterruptedException interrupted) {
                Thread.currentThread().interrupt();
                break;
            } catch (IOException io) {
                AgentLogger.log(LogCategory.ERROR,
                        String.format(Locale.ROOT,
                                "Unable to start FFmpeg for monitor %d: %s",
                                descriptor.id(),
                                io.getMessage()),
                        io);
            } catch (Throwable error) {
                AgentLogger.log(LogCategory.ERROR,
                        String.format(Locale.ROOT,
                                "FFmpeg process for monitor %d failed: %s",
                                descriptor.id(),
                                error.getMessage()),
                        error);
            } finally {
                if (process != null) {
                    process.stop();
                }
                statusRef.set(new MonitorStatus(descriptor.id(), false, fps, descriptor.width(), descriptor.height(),
                        System.currentTimeMillis()));
            }

            if (!running.get()) {
                break;
            }
            try {
                Thread.sleep(RESTART_DELAY.toMillis());
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                break;
            }
        }
    }

    private void cleanupSegments() {
        try {
            Files.createDirectories(streamDirectory);
            try (DirectoryStream<Path> stream = Files.newDirectoryStream(streamDirectory)) {
                for (Path path : stream) {
                    if (Files.isRegularFile(path)) {
                        Files.deleteIfExists(path);
                    }
                }
            }
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Unable to clean stream directory for monitor %d: %s",
                            descriptor.id(),
                            e.getMessage()));
        }
    }
}

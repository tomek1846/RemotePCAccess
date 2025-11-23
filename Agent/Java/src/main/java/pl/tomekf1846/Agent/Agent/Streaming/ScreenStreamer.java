package pl.tomekf1846.Agent.Agent.Streaming;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.io.IOException;
import java.net.http.HttpClient;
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
    private final int latencyMs;
    private final int segmentDurationMs;
    private final HttpClient httpClient;
    private final String baseUrl;
    private final String applicationId;
    private final String token;

    private final AtomicBoolean running = new AtomicBoolean(false);
    private final AtomicReference<MonitorStatus> statusRef;

    private volatile Thread workerThread;
    private volatile StreamSegmentUploader segmentUploader;

    ScreenStreamer(MonitorDescriptor descriptor,
                   Path streamDirectory,
                   Path logFile,
                   int targetWidth,
                   int targetHeight,
                   int fps,
                   String bitrate,
                   int latencyMs,
                   int segmentDurationMs,
                   HttpClient httpClient,
                   String baseUrl,
                   String applicationId,
                   String token) {
        this.descriptor = descriptor;
        this.streamDirectory = streamDirectory;
        this.logFile = logFile;
        this.targetWidth = Math.max(16, targetWidth);
        this.targetHeight = Math.max(16, targetHeight);
        this.fps = Math.max(1, fps);
        this.bitrate = bitrate == null || bitrate.isBlank() ? "6M" : bitrate;
        this.latencyMs = Math.max(0, latencyMs);
        this.segmentDurationMs = selectSegmentDurationMs(segmentDurationMs, this.latencyMs, this.fps);
        this.httpClient = httpClient;
        this.baseUrl = baseUrl;
        this.applicationId = applicationId;
        this.token = token;
        this.statusRef = new AtomicReference<>(new MonitorStatus(descriptor.id(), false, this.fps,
                this.targetWidth, this.targetHeight, System.currentTimeMillis(), this.latencyMs));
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
        StreamSegmentUploader uploader = segmentUploader;
        if (uploader != null) {
            uploader.close();
        }
        segmentUploader = null;
    }

    private void runLoop() {
        while (running.get()) {
            StreamProcess process = null;
            try {
                cleanupSegments();
                process = new StreamProcess(descriptor,
                        streamDirectory,
                        logFile,
                        targetWidth,
                        targetHeight,
                        fps,
                        bitrate,
                        segmentDurationMs);
                process.start();
                startSegmentUploader();
                statusRef.set(new MonitorStatus(descriptor.id(), true, fps, targetWidth, targetHeight,
                        System.currentTimeMillis(), latencyMs));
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
                StreamSegmentUploader uploader = segmentUploader;
                if (uploader != null) {
                    uploader.close();
                    segmentUploader = null;
                }
                statusRef.set(new MonitorStatus(descriptor.id(), false, fps, targetWidth, targetHeight,
                        System.currentTimeMillis(), latencyMs));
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

    private void startSegmentUploader() {
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Skipping segment upload for monitor %d – missing credentials.",
                            descriptor.id()));
            return;
        }
        if (httpClient == null || baseUrl == null || baseUrl.isBlank()) {
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Skipping segment upload for monitor %d – missing configuration.",
                            descriptor.id()));
            return;
        }
        StreamSegmentUploader uploader = new StreamSegmentUploader(httpClient,
                baseUrl,
                applicationId,
                token,
                descriptor.id(),
                streamDirectory,
                targetWidth,
                targetHeight,
                fps,
                bitrate,
                segmentDurationMs);
        uploader.start();
        segmentUploader = uploader;
    }

    private static int selectSegmentDurationMs(int configuredDurationMs, int latencyMs, int fps) {
        int fallbackDuration = latencyMs > 0 ? Math.max(500, latencyMs / 2) : 1000;
        int effective = configuredDurationMs > 0 ? configuredDurationMs : fallbackDuration;
        int minDuration = Math.max(500, Math.round(1000f / Math.max(1, fps)));
        int maxDuration = 10_000;
        return Math.max(minDuration, Math.min(effective, maxDuration));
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

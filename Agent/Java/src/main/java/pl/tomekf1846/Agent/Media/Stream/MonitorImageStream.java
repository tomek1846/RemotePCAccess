package pl.tomekf1846.Agent.Media.Stream;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import javax.imageio.IIOImage;
import javax.imageio.ImageIO;
import javax.imageio.ImageWriteParam;
import javax.imageio.ImageWriter;
import javax.imageio.stream.ImageOutputStream;
import java.awt.AWTException;
import java.awt.Graphics2D;
import java.awt.GraphicsDevice;
import java.awt.Rectangle;
import java.awt.Robot;
import java.awt.image.BufferedImage;
import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.time.Instant;
import java.time.Duration;
import java.util.Locale;
import java.util.Objects;
import java.util.Optional;
import java.util.Iterator;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicReference;
import java.util.concurrent.TimeUnit;
import java.util.function.Supplier;

final class MonitorImageStream implements AutoCloseable {
    private final ScreenStreamerConfig config;
    private final HttpClient httpClient;
    private final String endpointBase;
    private final String applicationId;
    private final String token;
    private final Supplier<Boolean> runningSupplier;
    private final AtomicReference<MonitorInfo> infoRef = new AtomicReference<>();
    private final AtomicBoolean running = new AtomicBoolean(false);

    private volatile Thread workerThread;
    private volatile long lastSuccessfulUpload = 0L;

    MonitorImageStream(ScreenStreamerConfig config,
                       HttpClient httpClient,
                       String endpointBase,
                       String applicationId,
                       String token,
                       MonitorInfo info,
                       Supplier<Boolean> runningSupplier) {
        this.config = Objects.requireNonNull(config, "config");
        this.httpClient = Objects.requireNonNull(httpClient, "httpClient");
        this.endpointBase = Objects.requireNonNull(endpointBase, "endpointBase");
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
        this.runningSupplier = Objects.requireNonNull(runningSupplier, "runningSupplier");
        this.infoRef.set(Objects.requireNonNull(info, "info"));
    }

    void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }
        lastSuccessfulUpload = System.currentTimeMillis();
        workerThread = new Thread(this::runLoop, "monitor-image-stream-" + infoRef.get().id());
        workerThread.setDaemon(true);
        workerThread.start();
    }

    void update(MonitorInfo info) {
        if (info != null) {
            infoRef.set(info);
        }
    }

    boolean isHealthy() {
        long now = System.currentTimeMillis();
        return running.get() && (now - lastSuccessfulUpload) < config.metadataRefreshInterval().toMillis();
    }

    @Override
    public void close() {
        if (!running.compareAndSet(true, false)) {
            running.set(false);
        }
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
        Robot robot;
        try {
            robot = createRobot(infoRef.get());
        } catch (AWTException error) {
            AgentLogger.log(LogCategory.ERROR,
                    "Unable to initialise screen capture for monitor " + infoRef.get().id() + ": " + error.getMessage(),
                    error);
            running.set(false);
            return;
        }

        ImageWriter writer = null;
        ImageWriteParam writeParam = null;
        ByteArrayOutputStream buffer = new ByteArrayOutputStream(262_144);

        long frameIntervalNanos = Math.max(1L, Math.round(1_000_000_000D / config.targetFps()));

        while (running.get() && Boolean.TRUE.equals(runningSupplier.get())) {
            long frameStart = System.nanoTime();
            MonitorInfo info = infoRef.get();
            Rectangle bounds = new Rectangle(info.bounds());
            BufferedImage captured;
            try {
                captured = robot.createScreenCapture(bounds);
            } catch (Exception captureError) {
                AgentLogger.log(LogCategory.ERROR,
                        "Screen capture failed for monitor " + info.id() + ": " + captureError.getMessage(),
                        captureError);
                sleep(config.uploadRetryDelay());
                continue;
            }

            BufferedImage processed = prepareFrame(captured, bounds);

            if (writer == null) {
                Iterator<ImageWriter> writers = ImageIO.getImageWritersByFormatName("jpeg");
                if (!writers.hasNext()) {
                    AgentLogger.log(LogCategory.ERROR,
                            "No JPEG writers available on this platform. Stopping capture.");
                    break;
                }
                writer = writers.next();
                writeParam = writer.getDefaultWriteParam();
                if (writeParam.canWriteCompressed()) {
                    writeParam.setCompressionMode(ImageWriteParam.MODE_EXPLICIT);
                    writeParam.setCompressionQuality(config.jpegQuality());
                }
            }

            buffer.reset();
            try (ImageOutputStream ios = ImageIO.createImageOutputStream(buffer)) {
                writer.setOutput(ios);
                writer.write(null, new IIOImage(processed, null, null), writeParam);
            } catch (IOException e) {
                AgentLogger.log(LogCategory.ERROR,
                        "Failed to encode frame for monitor " + info.id() + ": " + e.getMessage(), e);
                sleep(config.uploadRetryDelay());
                continue;
            }

            byte[] payload = buffer.toByteArray();
            URI uri = buildUploadUri(info, processed.getWidth(), processed.getHeight());
            HttpRequest request = HttpRequest.newBuilder(uri)
                    .timeout(config.requestTimeout())
                    .header("Content-Type", "image/jpeg")
                    .POST(HttpRequest.BodyPublishers.ofByteArray(payload))
                    .build();
            try {
                HttpResponse<Void> response = httpClient.send(request, HttpResponse.BodyHandlers.discarding());
                if (response.statusCode() >= 200 && response.statusCode() < 300) {
                    lastSuccessfulUpload = System.currentTimeMillis();
                } else {
                    AgentLogger.log(LogCategory.WARNING,
                            String.format(Locale.ROOT,
                                    "Frame upload for monitor %s failed with HTTP %d", info.id(), response.statusCode()));
                    sleep(config.uploadRetryDelay());
                }
            } catch (InterruptedException interrupted) {
                Thread.currentThread().interrupt();
                break;
            } catch (Exception error) {
                AgentLogger.log(LogCategory.WARNING,
                        "Frame upload failed for monitor " + info.id() + ": " + error.getMessage(), error);
                sleep(config.uploadRetryDelay());
            }

            long elapsed = System.nanoTime() - frameStart;
            long sleepNanos = frameIntervalNanos - elapsed;
            if (sleepNanos > 0) {
                try {
                    TimeUnit.NANOSECONDS.sleep(sleepNanos);
                } catch (InterruptedException e) {
                    Thread.currentThread().interrupt();
                    break;
                }
            }
        }

        if (writer != null) {
            writer.dispose();
        }
        running.set(false);
    }

    private Robot createRobot(MonitorInfo info) throws AWTException {
        GraphicsDevice device = info.device();
        if (device != null) {
            return new Robot(device);
        }
        return new Robot();
    }

    private BufferedImage prepareFrame(BufferedImage source, Rectangle bounds) {
        int maxWidth = config.maxFrameWidth();
        int maxHeight = config.maxFrameHeight();
        double scale = Math.min(1.0,
                Math.min(maxWidth / (double) Math.max(1, bounds.width),
                        maxHeight / (double) Math.max(1, bounds.height)));
        int targetWidth = Math.max(2, (int) Math.round(bounds.width * scale));
        int targetHeight = Math.max(2, (int) Math.round(bounds.height * scale));

        if (targetWidth == source.getWidth() && targetHeight == source.getHeight()) {
            if (source.getType() == BufferedImage.TYPE_INT_RGB) {
                return source;
            }
            BufferedImage converted = new BufferedImage(targetWidth, targetHeight, BufferedImage.TYPE_INT_RGB);
            Graphics2D g = converted.createGraphics();
            g.drawImage(source, 0, 0, null);
            g.dispose();
            return converted;
        }

        BufferedImage scaled = new BufferedImage(targetWidth, targetHeight, BufferedImage.TYPE_INT_RGB);
        Graphics2D graphics = scaled.createGraphics();
        graphics.setRenderingHint(java.awt.RenderingHints.KEY_INTERPOLATION,
                java.awt.RenderingHints.VALUE_INTERPOLATION_BICUBIC);
        graphics.drawImage(source, 0, 0, targetWidth, targetHeight, null);
        graphics.dispose();
        return scaled;
    }

    private URI buildUploadUri(MonitorInfo info, int width, int height) {
        StringBuilder builder = new StringBuilder(endpointBase);
        builder.append("?application_id=").append(encode(applicationId));
        builder.append("&token=").append(encode(token));
        builder.append("&monitor=").append(encode(info.id()));
        builder.append("&width=").append(width);
        builder.append("&height=").append(height);
        builder.append("&quality=").append(String.format(Locale.ROOT, "%.2f", config.jpegQuality()));
        builder.append("&fps=").append(config.targetFps());
        builder.append("&captured_at=")
                .append(encode(Instant.now().toString()));
        return URI.create(builder.toString());
    }

    private String encode(String value) {
        return URLEncoder.encode(Optional.ofNullable(value).orElse(""), StandardCharsets.UTF_8);
    }

    private void sleep(Duration duration) {
        try {
            Thread.sleep(duration.toMillis());
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }
}

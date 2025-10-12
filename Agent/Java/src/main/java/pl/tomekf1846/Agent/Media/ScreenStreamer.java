package pl.tomekf1846.Agent.Media;

import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import javax.imageio.IIOImage;
import javax.imageio.ImageIO;
import javax.imageio.ImageWriteParam;
import javax.imageio.ImageWriter;
import javax.imageio.stream.MemoryCacheImageOutputStream;
import java.awt.AWTException;
import java.awt.Graphics2D;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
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
import java.text.DecimalFormat;
import java.time.Duration;
import java.time.Instant;
import java.util.ArrayList;
import java.util.Collection;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.ScheduledFuture;
import java.util.concurrent.ScheduledThreadPoolExecutor;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicInteger;

public final class ScreenStreamer implements AutoCloseable {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final AtomicInteger THREAD_COUNTER = new AtomicInteger();
    private static final String USER_AGENT = "SysInfoJava/1.0";
    private static final int FRAME_INTERVAL_MS;
    private static final float JPEG_QUALITY;
    private static final double TARGET_FPS;
    private static final long METADATA_REFRESH_INTERVAL_MS = 30_000L;
    private static final int MAX_IN_FLIGHT_FRAMES = 4;
    private static final Duration REQUEST_TIMEOUT = Duration.ofSeconds(8);
    private static final DecimalFormat FPS_FORMAT = new DecimalFormat("0.0");

    static {
        int interval = Integer.getInteger("systeminfo.media.frame_interval_ms", 20);
        if (interval < 12) {
            interval = 12;
        } else if (interval > 400) {
            interval = 400;
        }
        FRAME_INTERVAL_MS = interval;
        float quality;
        try {
            quality = Float.parseFloat(System.getProperty("systeminfo.media.jpeg_quality", "0.92"));
        } catch (NumberFormatException e) {
            quality = 0.92f;
        }
        if (quality < 0.5f) {
            quality = 0.5f;
        } else if (quality > 0.98f) {
            quality = 0.98f;
        }
        JPEG_QUALITY = quality;
        TARGET_FPS = 1000d / FRAME_INTERVAL_MS;
        FPS_FORMAT.setMaximumFractionDigits(1);
        FPS_FORMAT.setMinimumFractionDigits(1);
    }

    private final String endpointBase;
    private final String applicationId;
    private final String token;
    private final HttpClient httpClient;
    private final AtomicBoolean running = new AtomicBoolean();
    private final Map<String, MonitorStream> streams = new ConcurrentHashMap<>();
    private final Object monitorLock = new Object();

    private ScheduledThreadPoolExecutor executor;
    private ScheduledFuture<?> metadataFuture;
    private volatile String lastMetadataSignature = "";
    private volatile long lastMetadataSentAt = 0L;

    public ScreenStreamer(String baseUrl, String applicationId, String token) {
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
        String normalized = baseUrl.endsWith("/") ? baseUrl : baseUrl + "/";
        this.endpointBase = normalized + "media_stream.php";
        this.httpClient = HttpClient.newBuilder()
                .connectTimeout(Duration.ofSeconds(5))
                .version(HttpClient.Version.HTTP_1_1)
                .build();
    }

    public void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }
        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            if (GraphicsEnvironment.isHeadless()) {
                AgentLogger.log(LogCategory.WARNING, "Screen streaming disabled: environment is headless.");
                sendMetadata(Collections.emptyList(), false, true);
                running.set(false);
                return;
            }
            this.executor = createExecutor(environment);
            AgentLogger.log(LogCategory.INFO, String.format(Locale.ROOT,
                    "Screen streamer started (interval=%dms, quality=%.0f%%)",
                    FRAME_INTERVAL_MS,
                    JPEG_QUALITY * 100));
            refreshMonitors();
            metadataFuture = executor.scheduleWithFixedDelay(this::refreshMonitors, 10, 10, TimeUnit.SECONDS);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Unable to start screen streamer: " + e.getMessage(), e);
            running.set(false);
            if (executor != null) {
                executor.shutdownNow();
                executor = null;
            }
            sendMetadata(Collections.emptyList(), false, true);
        }
    }

    private ScheduledThreadPoolExecutor createExecutor(GraphicsEnvironment environment) {
        int monitors = 0;
        try {
            monitors = environment.getScreenDevices().length;
        } catch (HeadlessException ignored) {
            monitors = 0;
        }
        int poolSize = Math.max(2, monitors + 1);
        ScheduledThreadPoolExecutor exec = new ScheduledThreadPoolExecutor(poolSize, runnable -> {
            Thread thread = new Thread(runnable, "media-stream-" + THREAD_COUNTER.incrementAndGet());
            thread.setDaemon(true);
            return thread;
        });
        exec.setRemoveOnCancelPolicy(true);
        return exec;
    }

    private void refreshMonitors() {
        if (!running.get()) {
            return;
        }
        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            GraphicsDevice[] devices = environment.getScreenDevices();
            Map<String, MonitorInfo> discovered = new LinkedHashMap<>();
            GraphicsDevice primaryDevice = null;
            try {
                primaryDevice = environment.getDefaultScreenDevice();
            } catch (HeadlessException ignored) {
                primaryDevice = null;
            }
            for (int index = 0; index < devices.length; index++) {
                GraphicsDevice device = devices[index];
                Rectangle bounds = device.getDefaultConfiguration().getBounds();
                if (bounds == null || bounds.width <= 0 || bounds.height <= 0) {
                    continue;
                }
                String id = Integer.toString(index);
                String label = "Monitor " + (index + 1);
                String deviceId = device.getIDstring();
                boolean primary = primaryDevice != null && device.equals(primaryDevice);
                MonitorInfo info = new MonitorInfo(
                        id,
                        label,
                        deviceId,
                        device,
                        new Rectangle(bounds),
                        bounds.width,
                        bounds.height,
                        safeRefreshRate(device),
                        primary
                );
                discovered.put(id, info);
            }
            updateStreams(discovered);
            sendMetadata(discovered.values(), running.get(), false);
        } catch (HeadlessException e) {
            AgentLogger.log(LogCategory.WARNING, "Screen streaming stopped: headless graphics environment.");
            stopAllStreams();
            sendMetadata(Collections.emptyList(), false, true);
            running.set(false);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to refresh monitors: " + e.getMessage(), e);
        }
    }

    private int safeRefreshRate(GraphicsDevice device) {
        try {
            return device.getDisplayMode() != null && device.getDisplayMode().getRefreshRate() > 0
                    ? device.getDisplayMode().getRefreshRate()
                    : 0;
        } catch (Exception e) {
            return 0;
        }
    }

    private void updateStreams(Map<String, MonitorInfo> discovered) {
        synchronized (monitorLock) {
            streams.entrySet().removeIf(entry -> {
                if (!discovered.containsKey(entry.getKey())) {
                    entry.getValue().stop();
                    return true;
                }
                return false;
            });
            discovered.forEach((id, info) -> {
                MonitorStream existing = streams.get(id);
                if (existing != null) {
                    existing.update(info);
                    return;
                }
                MonitorStream stream = instantiateStream(info);
                if (stream != null) {
                    stream.start();
                    streams.put(id, stream);
                }
            });
        }
    }

    private MonitorStream instantiateStream(MonitorInfo info) {
        try {
            Robot robot = new Robot(info.device());
            robot.setAutoWaitForIdle(false);
            return new MonitorStream(info, robot);
        } catch (AWTException e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Unable to initialize screen capture for monitor " + info.id() + ": " + e.getMessage(), e);
            return null;
        }
    }

    private void sendMetadata(Collection<MonitorInfo> monitors, boolean streaming, boolean force) {
        long now = System.currentTimeMillis();
        String signature = computeMetadataSignature(monitors, streaming);
        if (!force && signature.equals(lastMetadataSignature)
                && (now - lastMetadataSentAt) < METADATA_REFRESH_INTERVAL_MS) {
            return;
        }
        lastMetadataSignature = signature;
        lastMetadataSentAt = now;

        Map<String, Object> payload = new LinkedHashMap<>();
        payload.put("streaming", streaming);
        payload.put("target_fps", TARGET_FPS);
        payload.put("quality", JPEG_QUALITY);
        List<Map<String, Object>> monitorPayload = new ArrayList<>();
        for (MonitorInfo monitor : monitors) {
            Map<String, Object> descriptor = new LinkedHashMap<>();
            descriptor.put("id", monitor.id());
            descriptor.put("label", monitor.label());
            descriptor.put("device_id", monitor.deviceId());
            descriptor.put("width", monitor.width());
            descriptor.put("height", monitor.height());
            descriptor.put("refresh_hz", monitor.refreshRate());
            descriptor.put("primary", monitor.primary());
            monitorPayload.add(descriptor);
        }
        payload.put("monitors", monitorPayload);
        postJson(payload);
    }

    private String computeMetadataSignature(Collection<MonitorInfo> monitors, boolean streaming) {
        StringBuilder builder = new StringBuilder(streaming ? '1' : '0');
        for (MonitorInfo monitor : monitors) {
            builder.append('|').append(monitor.id())
                    .append(':').append(monitor.width())
                    .append('x').append(monitor.height())
                    .append('@').append(monitor.refreshRate());
        }
        return builder.toString();
    }

    private void postJson(Map<String, Object> payload) {
        try {
            String json = MAPPER.writeValueAsString(payload);
            URI uri = buildUri(Collections.emptyMap());
            HttpRequest request = HttpRequest.newBuilder(uri)
                    .timeout(REQUEST_TIMEOUT)
                    .header("User-Agent", USER_AGENT)
                    .header("Content-Type", "application/json")
                    .POST(HttpRequest.BodyPublishers.ofString(json))
                    .build();
            httpClient.sendAsync(request, HttpResponse.BodyHandlers.discarding())
                    .exceptionally(error -> {
                        AgentLogger.log(LogCategory.ERROR, "Failed to send stream metadata: " + error.getMessage(), error);
                        return null;
                    });
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Failed to encode stream metadata: " + e.getMessage(), e);
        }
    }

    private URI buildUri(Map<String, String> extraParams) {
        StringBuilder builder = new StringBuilder(endpointBase);
        Map<String, String> params = new LinkedHashMap<>();
        params.put("application_id", applicationId);
        params.put("token", token);
        params.putAll(extraParams);
        boolean first = true;
        for (Map.Entry<String, String> entry : params.entrySet()) {
            if (entry.getValue() == null) {
                continue;
            }
            builder.append(first ? '?' : '&');
            first = false;
            builder.append(URLEncoder.encode(entry.getKey(), StandardCharsets.UTF_8));
            builder.append('=');
            builder.append(URLEncoder.encode(entry.getValue(), StandardCharsets.UTF_8));
        }
        return URI.create(builder.toString());
    }

    private static byte[] encodeAsJpeg(BufferedImage source) throws IOException {
        BufferedImage image = source;
        if (source.getType() != BufferedImage.TYPE_INT_RGB) {
            image = new BufferedImage(source.getWidth(), source.getHeight(), BufferedImage.TYPE_INT_RGB);
            Graphics2D g2d = image.createGraphics();
            try {
                g2d.drawImage(source, 0, 0, null);
            } finally {
                g2d.dispose();
            }
        }
        try (ByteArrayOutputStream baos = new ByteArrayOutputStream();
             MemoryCacheImageOutputStream output = new MemoryCacheImageOutputStream(baos)) {
            ImageWriter writer = null;
            try {
                writer = ImageIO.getImageWritersByFormatName("jpeg").next();
                ImageWriteParam param = writer.getDefaultWriteParam();
                if (param.canWriteCompressed()) {
                    param.setCompressionMode(ImageWriteParam.MODE_EXPLICIT);
                    param.setCompressionQuality(JPEG_QUALITY);
                }
                writer.setOutput(output);
                writer.write(null, new IIOImage(image, null, null), param);
            } finally {
                if (writer != null) {
                    writer.dispose();
                }
            }
            return baos.toByteArray();
        }
    }

    private void uploadFrame(MonitorInfo monitor, byte[] payload, int width, int height, AtomicInteger counter) {
        try {
            Map<String, String> params = new LinkedHashMap<>();
            params.put("monitor", monitor.id());
            params.put("width", Integer.toString(width));
            params.put("height", Integer.toString(height));
            params.put("captured_at", Instant.now().toString());
            params.put("quality", String.format(Locale.ROOT, "%.2f", JPEG_QUALITY));
            params.put("fps", FPS_FORMAT.format(TARGET_FPS));
            URI uri = buildUri(params);
            HttpRequest request = HttpRequest.newBuilder(uri)
                    .timeout(REQUEST_TIMEOUT)
                    .header("User-Agent", USER_AGENT)
                    .header("Content-Type", "image/jpeg")
                    .POST(HttpRequest.BodyPublishers.ofByteArray(payload))
                    .build();
            httpClient.sendAsync(request, HttpResponse.BodyHandlers.discarding())
                    .orTimeout(REQUEST_TIMEOUT.toMillis(), TimeUnit.MILLISECONDS)
                    .whenComplete((response, error) -> {
                        counter.decrementAndGet();
                        if (error != null) {
                            AgentLogger.log(LogCategory.ERROR,
                                    "Failed to upload frame for monitor " + monitor.id() + ": " + error.getMessage(), error);
                            return;
                        }
                        if (response != null && response.statusCode() >= 400) {
                            AgentLogger.log(LogCategory.ERROR,
                                    "Server rejected frame for monitor " + monitor.id() + " (status " + response.statusCode() + ")");
                        }
                    });
        } catch (Exception e) {
            counter.decrementAndGet();
            AgentLogger.log(LogCategory.ERROR,
                    "Failed to enqueue frame for monitor " + monitor.id() + ": " + e.getMessage(), e);
        }
    }

    private void stopAllStreams() {
        synchronized (monitorLock) {
            streams.values().forEach(MonitorStream::stop);
            streams.clear();
        }
    }

    @Override
    public void close() {
        if (!running.compareAndSet(true, false)) {
            running.set(false);
        }
        if (metadataFuture != null) {
            metadataFuture.cancel(true);
            metadataFuture = null;
        }
        stopAllStreams();
        if (executor != null) {
            executor.shutdownNow();
            executor = null;
        }
        sendMetadata(Collections.emptyList(), false, true);
    }

    private final class MonitorStream implements Runnable {
        private final AtomicInteger inFlight = new AtomicInteger();
        private final Robot robot;
        private final String id;
        private ScheduledFuture<?> future;
        private volatile MonitorInfo info;
        private volatile long lastErrorAt = 0L;

        private MonitorStream(MonitorInfo info, Robot robot) {
            this.info = info;
            this.robot = robot;
            this.id = info.id();
        }

        void start() {
            if (executor == null) {
                return;
            }
            future = executor.scheduleAtFixedRate(this, 0L, FRAME_INTERVAL_MS, TimeUnit.MILLISECONDS);
        }

        void update(MonitorInfo updated) {
            this.info = updated;
        }

        void stop() {
            if (future != null) {
                future.cancel(true);
                future = null;
            }
        }

        @Override
        public void run() {
            if (!running.get()) {
                return;
            }
            try {
                if (inFlight.get() >= MAX_IN_FLIGHT_FRAMES) {
                    return;
                }
                MonitorInfo monitor = this.info;
                if (monitor == null) {
                    return;
                }
                Rectangle bounds = monitor.bounds();
                if (bounds == null || bounds.width <= 0 || bounds.height <= 0) {
                    return;
                }
                BufferedImage capture = robot.createScreenCapture(bounds);
                if (capture == null) {
                    return;
                }
                byte[] jpeg = encodeAsJpeg(capture);
                if (jpeg.length == 0) {
                    return;
                }
                inFlight.incrementAndGet();
                uploadFrame(monitor, jpeg, capture.getWidth(), capture.getHeight(), inFlight);
            } catch (Exception e) {
                long now = System.currentTimeMillis();
                if (now - lastErrorAt > 10_000L) {
                    AgentLogger.log(LogCategory.ERROR,
                            "Screen capture failed for monitor " + id + ": " + e.getMessage(), e);
                    lastErrorAt = now;
                }
            }
        }
    }
}

package pl.tomekf1846.Agent.Agent.Streaming;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.io.IOException;
import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.attribute.FileTime;
import java.time.Duration;
import java.util.ArrayList;
import java.util.Comparator;
import java.util.List;
import java.util.Locale;
import java.util.Objects;
import java.util.concurrent.Executors;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

public final class StreamSegmentUploader implements AutoCloseable {

    private static final Pattern SEGMENT_PATTERN = Pattern.compile("segment-(\\d{5})\\.m4s");
    private static final Duration POLL_INTERVAL = Duration.ofMillis(500);

    private final HttpClient httpClient;
    private final URI baseEndpoint;
    private final String applicationId;
    private final String token;
    private final int monitorId;
    private final Path streamDirectory;
    private final int streamWidth;
    private final int streamHeight;
    private final int fps;
    private final String bitrate;
    private final int latencyMs;
    private final int segmentDurationMs;

    private final ScheduledExecutorService executor;

    private final AtomicBoolean running = new AtomicBoolean(false);

    private volatile boolean initUploaded;
    private volatile long lastInitModified;
    private volatile int lastUploadedSequence;

    StreamSegmentUploader(HttpClient httpClient,
                          String baseUrl,
                          String applicationId,
                          String token,
                          int monitorId,
                          Path streamDirectory,
                          int streamWidth,
                          int streamHeight,
                          int fps,
                          String bitrate,
                          int latencyMs,
                          int segmentDurationMs) {
        this.httpClient = Objects.requireNonNull(httpClient, "httpClient");
        this.baseEndpoint = buildEndpoint(baseUrl);
        this.applicationId = Objects.requireNonNull(applicationId, "applicationId");
        this.token = Objects.requireNonNull(token, "token");
        this.monitorId = monitorId;
        this.streamDirectory = Objects.requireNonNull(streamDirectory, "streamDirectory");
        this.streamWidth = streamWidth;
        this.streamHeight = streamHeight;
        this.fps = fps;
        this.bitrate = bitrate;
        this.latencyMs = latencyMs;
        this.segmentDurationMs = segmentDurationMs;
        this.executor = Executors.newSingleThreadScheduledExecutor(runnable -> {
            Thread thread = new Thread(runnable, "segment-uploader-" + this.monitorId);
            thread.setDaemon(true);
            return thread;
        });
    }

    void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }
        executor.scheduleWithFixedDelay(this::pollSegments, 0L, POLL_INTERVAL.toMillis(), TimeUnit.MILLISECONDS);
    }

    @Override
    public void close() {
        running.set(false);
        executor.shutdownNow();
    }

    private void pollSegments() {
        if (!running.get()) {
            return;
        }
        try {
            uploadInitIfNeeded();
            if (!initUploaded) {
                return;
            }
            List<Path> segments = listSegments();
            for (Path segment : segments) {
                int sequence = extractSequence(segment.getFileName().toString());
                if (sequence <= 0 || sequence <= lastUploadedSequence) {
                    continue;
                }
                if (uploadSegment(segment, sequence)) {
                    lastUploadedSequence = sequence;
                } else {
                    break;
                }
            }
        } catch (Exception error) {
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Segment uploader for monitor %d failed: %s",
                            monitorId,
                            error.getMessage()),
                    error);
        }
    }

    private void uploadInitIfNeeded() {
        Path initFile = streamDirectory.resolve("init.m4s");
        if (!Files.isRegularFile(initFile)) {
            return;
        }
        try {
            FileTime modified = Files.getLastModifiedTime(initFile);
            long lastModified = modified.toMillis();
            if (initUploaded && lastModified <= lastInitModified) {
                return;
            }
            byte[] payload = Files.readAllBytes(initFile);
            if (payload.length == 0) {
                return;
            }
            if (sendRequest(buildInitUri(), payload)) {
                initUploaded = true;
                lastInitModified = lastModified;
                AgentLogger.log(LogCategory.TASK,
                        String.format(Locale.ROOT,
                                "Uploaded init segment for monitor %d (%d bytes)",
                                monitorId,
                                payload.length));
            }
        } catch (IOException error) {
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Unable to upload init segment for monitor %d: %s",
                            monitorId,
                            error.getMessage()));
        }
    }

    private List<Path> listSegments() throws IOException {
        List<Path> segments = new ArrayList<>();
        try (var stream = Files.newDirectoryStream(streamDirectory, "segment-*.m4s")) {
            for (Path path : stream) {
                if (Files.isRegularFile(path)) {
                    segments.add(path);
                }
            }
        }
        segments.sort(Comparator.comparing(Path::getFileName));
        return segments;
    }

    private int extractSequence(String filename) {
        Matcher matcher = SEGMENT_PATTERN.matcher(filename);
        if (!matcher.matches()) {
            return -1;
        }
        return Integer.parseInt(matcher.group(1));
    }

    private boolean uploadSegment(Path file, int sequence) {
        try {
            long size = Files.size(file);
            if (size <= 0) {
                return false;
            }
            byte[] payload = Files.readAllBytes(file);
            if (payload.length == 0) {
                return false;
            }
            if (sendRequest(buildSegmentUri(sequence), payload)) {
                AgentLogger.log(LogCategory.TASK,
                        String.format(Locale.ROOT,
                                "Uploaded segment %d for monitor %d (%d bytes)",
                                sequence,
                                monitorId,
                                payload.length));
                return true;
            }
        } catch (IOException error) {
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Failed to upload segment %d for monitor %d: %s",
                            sequence,
                            monitorId,
                            error.getMessage()));
        }
        return false;
    }

    private boolean sendRequest(URI uri, byte[] payload) {
        HttpRequest request = HttpRequest.newBuilder(uri)
                .timeout(Duration.ofSeconds(15))
                .header("Content-Type", "video/mp4")
                .POST(HttpRequest.BodyPublishers.ofByteArray(payload))
                .build();
        try {
            HttpResponse<Void> response = httpClient.send(request, HttpResponse.BodyHandlers.discarding());
            int status = response.statusCode();
            if (status >= 200 && status < 300) {
                return true;
            }
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Segment upload for monitor %d failed with status %d",
                            monitorId,
                            status));
        } catch (InterruptedException interrupted) {
            Thread.currentThread().interrupt();
        } catch (IOException error) {
            AgentLogger.log(LogCategory.WARNING,
                    String.format(Locale.ROOT,
                            "Segment upload request for monitor %d failed: %s",
                            monitorId,
                            error.getMessage()));
        }
        return false;
    }

    private URI buildInitUri() {
        return buildUri(List.of("init=1"));
    }

    private URI buildSegmentUri(int sequence) {
        String seqParam = "sequence=" + sequence;
        String timestamp = "timestamp=" + System.currentTimeMillis();
        return buildUri(List.of(seqParam, timestamp));
    }

    private URI buildUri(List<String> additionalParams) {
        StringBuilder builder = new StringBuilder(baseEndpoint.toString());
        builder.append("?action=push_segment");
        builder.append("&application_id=").append(encode(applicationId));
        builder.append("&token=").append(encode(token));
        builder.append("&monitor=").append(encode(Integer.toString(monitorId)));
        builder.append("&fps=").append(Math.max(1, fps));
        if (streamWidth > 0) {
            builder.append("&width=").append(streamWidth);
        }
        if (streamHeight > 0) {
            builder.append("&height=").append(streamHeight);
        }
        if (bitrate != null && !bitrate.isBlank()) {
            builder.append("&bitrate=").append(encode(bitrate));
        }
        if (latencyMs >= 0) {
            builder.append("&latency_ms=").append(latencyMs);
        }
        if (segmentDurationMs > 0) {
            builder.append("&segment_duration=").append(segmentDurationMs);
        }
        for (String param : additionalParams) {
            builder.append('&').append(param);
        }
        return URI.create(builder.toString());
    }

    private static String encode(String value) {
        return URLEncoder.encode(value, StandardCharsets.UTF_8);
    }

    private static URI buildEndpoint(String baseUrl) {
        Objects.requireNonNull(baseUrl, "baseUrl");
        String normalized = baseUrl.endsWith("/") ? baseUrl : baseUrl + "/";
        return URI.create(normalized + "media_stream.php");
    }
}


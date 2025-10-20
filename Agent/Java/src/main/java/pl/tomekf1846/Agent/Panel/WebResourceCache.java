package pl.tomekf1846.Agent.Panel;

import java.io.IOException;
import java.io.InputStream;
import java.io.ObjectInputStream;
import java.io.ObjectOutputStream;
import java.io.OutputStream;
import java.net.CacheRequest;
import java.net.CacheResponse;
import java.net.HttpURLConnection;
import java.net.ResponseCache;
import java.net.URI;
import java.net.URLConnection;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.time.Duration;
import java.time.Instant;
import java.time.ZoneOffset;
import java.time.format.DateTimeFormatter;
import java.time.format.DateTimeParseException;
import java.util.ArrayList;
import java.util.Collections;
import java.util.Comparator;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.OptionalLong;
import java.util.Set;

/**
 * {@link ResponseCache} implementation that persists GET responses to disk so
 * that static resources (CSS, fonts, images) requested by the embedded web view
 * can be reused between sessions.
 */
final class WebResourceCache extends ResponseCache {
    private static final DateTimeFormatter RFC_1123 = DateTimeFormatter.RFC_1123_DATE_TIME.withLocale(Locale.US)
            .withZone(ZoneOffset.UTC);

    private static final Set<String> BLOCKED_SCHEMES = Set.of("data", "file", "jar");

    private final Path cacheDir;
    private final long maxSizeBytes;
    private final ResponseCache delegate;
    private final Object lock = new Object();

    WebResourceCache(Path cacheDir, long maxSizeBytes, ResponseCache delegate) {
        this.cacheDir = Objects.requireNonNull(cacheDir, "cacheDir");
        this.maxSizeBytes = maxSizeBytes;
        this.delegate = delegate;
    }

    @Override
    public CacheResponse get(URI uri, String requestMethod, Map<String, List<String>> requestHeaders) throws IOException {
        if (!"GET".equalsIgnoreCase(requestMethod) || uri == null || isBlockedScheme(uri)) {
            return delegateGet(uri, requestMethod, requestHeaders);
        }

        CacheEntry entry;
        synchronized (lock) {
            entry = loadEntry(uri);
            if (entry == null) {
                return delegateGet(uri, requestMethod, requestHeaders);
            }
            if (entry.metadata().isExpired()) {
                deleteEntry(entry);
                return delegateGet(uri, requestMethod, requestHeaders);
            }
            try {
                updateLastAccess(entry, System.currentTimeMillis());
            } catch (IOException e) {
                deleteEntry(entry);
                return delegateGet(uri, requestMethod, requestHeaders);
            }
        }

        return new CacheResponse() {
            @Override
            public Map<String, List<String>> getHeaders() {
                return entry.metadata().headers();
            }

            @Override
            public InputStream getBody() throws IOException {
                return Files.newInputStream(entry.bodyPath());
            }
        };
    }

    @Override
    public CacheRequest put(URI uri, URLConnection connection) throws IOException {
        CacheRequest delegateRequest = delegatePut(uri, connection);
        if (uri == null || !(connection instanceof HttpURLConnection http)) {
            return delegateRequest;
        }
        if (!"GET".equalsIgnoreCase(http.getRequestMethod()) || isBlockedScheme(uri)) {
            return delegateRequest;
        }

        int responseCode = http.getResponseCode();
        if (responseCode >= 400) {
            return delegateRequest;
        }

        Map<String, List<String>> headers = copyHeaders(connection.getHeaderFields());
        CachePolicy policy = determinePolicy(headers, http.getContentLengthLong());
        if (!policy.cacheable()) {
            return delegateRequest;
        }

        Path entryDir = entryDir(uri);
        Files.createDirectories(entryDir);
        Path bodyPath = entryDir.resolve("body");
        Path tempBodyPath = entryDir.resolve("body.part");
        Path metaPath = entryDir.resolve("meta");

        CacheEntryMetadata metadata = new CacheEntryMetadata(headers, policy.expiresAt(), System.currentTimeMillis(), responseCode, -1L);

        return new CachingRequest(uri, tempBodyPath, bodyPath, metaPath, metadata, delegateRequest);
    }

    private CacheResponse delegateGet(URI uri, String requestMethod, Map<String, List<String>> requestHeaders) throws IOException {
        return delegate != null ? delegate.get(uri, requestMethod, requestHeaders) : null;
    }

    private CacheRequest delegatePut(URI uri, URLConnection connection) throws IOException {
        return delegate != null ? delegate.put(uri, connection) : null;
    }

    private boolean isBlockedScheme(URI uri) {
        String scheme = uri.getScheme();
        return scheme != null && BLOCKED_SCHEMES.contains(scheme.toLowerCase(Locale.ROOT));
    }

    private Map<String, List<String>> copyHeaders(Map<String, List<String>> source) {
        if (source == null || source.isEmpty()) {
            return Map.of();
        }
        Map<String, List<String>> copy = new LinkedHashMap<>();
        for (Map.Entry<String, List<String>> entry : source.entrySet()) {
            String key = entry.getKey();
            if (key == null) {
                continue;
            }
            List<String> values = entry.getValue();
            if (values == null) {
                continue;
            }
            copy.put(key, List.copyOf(values));
        }
        return Collections.unmodifiableMap(copy);
    }

    private CachePolicy determinePolicy(Map<String, List<String>> headers, long reportedLength) {
        String cacheControl = firstHeaderValue(headers, "Cache-Control");
        if (cacheControl != null) {
            String normalized = cacheControl.toLowerCase(Locale.ROOT);
            if (normalized.contains("no-store") || normalized.contains("no-cache")) {
                return CachePolicy.notCacheable();
            }
            OptionalLong maxAge = parseMaxAge(normalized);
            if (maxAge.isPresent()) {
                long seconds = maxAge.getAsLong();
                if (seconds <= 0) {
                    return CachePolicy.notCacheable();
                }
                return CachePolicy.cacheUntil(System.currentTimeMillis() + Duration.ofSeconds(seconds).toMillis());
            }
        }

        String pragma = firstHeaderValue(headers, "Pragma");
        if (pragma != null && pragma.toLowerCase(Locale.ROOT).contains("no-cache")) {
            return CachePolicy.notCacheable();
        }

        String expiresHeader = firstHeaderValue(headers, "Expires");
        if (expiresHeader != null) {
            try {
                Instant instant = Instant.from(RFC_1123.parse(expiresHeader));
                if (instant.isBefore(Instant.now())) {
                    return CachePolicy.notCacheable();
                }
                return CachePolicy.cacheUntil(instant.toEpochMilli());
            } catch (DateTimeParseException ignored) {
                /* Ignore malformed header and fall back to default policy. */
            }
        }

        if (reportedLength > 0 && maxSizeBytes > 0 && reportedLength > maxSizeBytes) {
            return CachePolicy.notCacheable();
        }

        long defaultExpiry = System.currentTimeMillis() + Duration.ofDays(7).toMillis();
        return CachePolicy.cacheUntil(defaultExpiry);
    }

    private OptionalLong parseMaxAge(String cacheControl) {
        String[] parts = cacheControl.split(",");
        for (String part : parts) {
            String trimmed = part.trim();
            if (trimmed.startsWith("max-age")) {
                int idx = trimmed.indexOf('=');
                if (idx > 0 && idx + 1 < trimmed.length()) {
                    try {
                        long value = Long.parseLong(trimmed.substring(idx + 1).trim());
                        return OptionalLong.of(value);
                    } catch (NumberFormatException ignored) {
                        return OptionalLong.empty();
                    }
                }
            }
        }
        return OptionalLong.empty();
    }

    private String firstHeaderValue(Map<String, List<String>> headers, String name) {
        if (headers == null || headers.isEmpty()) {
            return null;
        }
        for (Map.Entry<String, List<String>> entry : headers.entrySet()) {
            if (entry.getKey() != null && entry.getKey().equalsIgnoreCase(name)) {
                List<String> values = entry.getValue();
                if (values != null && !values.isEmpty()) {
                    return values.get(0);
                }
            }
        }
        return null;
    }

    private CacheEntry loadEntry(URI uri) throws IOException {
        Path entryDir = entryDir(uri);
        Path metaPath = entryDir.resolve("meta");
        Path bodyPath = entryDir.resolve("body");
        if (!Files.exists(metaPath) || !Files.exists(bodyPath)) {
            return null;
        }
        try (ObjectInputStream input = new ObjectInputStream(Files.newInputStream(metaPath))) {
            Object obj = input.readObject();
            if (!(obj instanceof CacheEntryMetadata metadata)) {
                return null;
            }
            return new CacheEntry(entryDir, bodyPath, metaPath, metadata);
        } catch (ClassNotFoundException e) {
            deleteEntry(entryDir);
            return null;
        }
    }

    private void updateLastAccess(CacheEntry entry, long timestamp) throws IOException {
        CacheEntryMetadata metadata = entry.metadata();
        CacheEntryMetadata updated = metadata.withLastAccess(timestamp);
        writeMetadata(entry.metaPath(), updated);
    }

    private void writeMetadata(Path metaPath, CacheEntryMetadata metadata) throws IOException {
        try (ObjectOutputStream output = new ObjectOutputStream(Files.newOutputStream(metaPath))) {
            output.writeObject(metadata);
        }
    }

    private Path entryDir(URI uri) {
        return cacheDir.resolve(hashUri(uri));
    }

    private String hashUri(URI uri) {
        try {
            MessageDigest digest = MessageDigest.getInstance("SHA-256");
            byte[] hash = digest.digest(uri.toString().getBytes(java.nio.charset.StandardCharsets.UTF_8));
            StringBuilder builder = new StringBuilder(hash.length * 2);
            for (byte b : hash) {
                builder.append(String.format(Locale.ROOT, "%02x", b));
            }
            return builder.toString();
        } catch (NoSuchAlgorithmException e) {
            throw new IllegalStateException("SHA-256 not available", e);
        }
    }

    private void deleteEntry(CacheEntry entry) {
        deleteEntry(entry.directory());
    }

    private void deleteEntry(Path directory) {
        try {
            Files.deleteIfExists(directory.resolve("body"));
            Files.deleteIfExists(directory.resolve("body.part"));
            Files.deleteIfExists(directory.resolve("meta"));
            Files.deleteIfExists(directory);
        } catch (IOException ignored) {
            /* Ignore cleanup failures. */
        }
    }

    private void trimCacheIfNeeded() {
        if (maxSizeBytes <= 0) {
            return;
        }
        try {
            List<CacheEntryInfo> entries = listEntries();
            long totalSize = entries.stream().mapToLong(CacheEntryInfo::size).sum();
            if (totalSize <= maxSizeBytes) {
                return;
            }
            entries.sort(Comparator.comparingLong(info -> info.metadata().lastAccess()));
            for (CacheEntryInfo info : entries) {
                if (totalSize <= maxSizeBytes) {
                    break;
                }
                deleteEntry(info.directory());
                totalSize -= info.size();
            }
        } catch (IOException ignored) {
            /* Best-effort cleanup only. */
        }
    }

    private List<CacheEntryInfo> listEntries() throws IOException {
        if (!Files.isDirectory(cacheDir)) {
            return List.of();
        }
        List<CacheEntryInfo> entries = new ArrayList<>();
        try (var stream = Files.list(cacheDir)) {
            stream.filter(Files::isDirectory).forEach(dir -> {
                Path meta = dir.resolve("meta");
                Path body = dir.resolve("body");
                if (Files.exists(meta) && Files.exists(body)) {
                    try (ObjectInputStream input = new ObjectInputStream(Files.newInputStream(meta))) {
                        Object obj = input.readObject();
                        if (obj instanceof CacheEntryMetadata metadata) {
                            long size = Files.size(body);
                            entries.add(new CacheEntryInfo(dir, metadata, size));
                        }
                    } catch (IOException | ClassNotFoundException ignored) {
                        deleteEntry(dir);
                    }
                }
            });
        }
        return entries;
    }

    private final class CachingRequest extends CacheRequest {
        private final URI uri;
        private final Path tempBodyPath;
        private final Path bodyPath;
        private final Path metaPath;
        private final CacheEntryMetadata metadata;
        private final CacheRequest delegateRequest;
        private boolean bodyObtained;
        private boolean aborted;

        private CachingRequest(URI uri, Path tempBodyPath, Path bodyPath, Path metaPath,
                               CacheEntryMetadata metadata, CacheRequest delegateRequest) {
            this.uri = uri;
            this.tempBodyPath = tempBodyPath;
            this.bodyPath = bodyPath;
            this.metaPath = metaPath;
            this.metadata = metadata;
            this.delegateRequest = delegateRequest;
        }

        @Override
        public synchronized OutputStream getBody() throws IOException {
            if (bodyObtained) {
                throw new IllegalStateException("Body output stream already obtained");
            }
            if (aborted) {
                throw new IOException("Cache request aborted");
            }
            bodyObtained = true;
            OutputStream fileOut = Files.newOutputStream(tempBodyPath);
            OutputStream delegateOut = delegateRequest != null ? delegateRequest.getBody() : null;
            OutputStream tee = new TeeOutputStream(fileOut, delegateOut);
            return new CachingOutputStream(tee);
        }

        @Override
        public synchronized void abort() {
            if (aborted) {
                return;
            }
            aborted = true;
            try {
                Files.deleteIfExists(tempBodyPath);
            } catch (IOException ignored) {
            }
            if (delegateRequest != null) {
                delegateRequest.abort();
            }
        }

        private final class CachingOutputStream extends OutputStream {
            private final OutputStream delegateOut;
            private boolean closed;

            private CachingOutputStream(OutputStream delegateOut) {
                this.delegateOut = delegateOut;
            }

            @Override
            public void write(int b) throws IOException {
                delegateOut.write(b);
            }

            @Override
            public void write(byte[] b) throws IOException {
                delegateOut.write(b);
            }

            @Override
            public void write(byte[] b, int off, int len) throws IOException {
                delegateOut.write(b, off, len);
            }

            @Override
            public void flush() throws IOException {
                delegateOut.flush();
            }

            @Override
            public void close() throws IOException {
                if (closed) {
                    return;
                }
                closed = true;
                IOException closeError = null;
                try {
                    delegateOut.close();
                } catch (IOException e) {
                    closeError = e;
                }

                synchronized (lock) {
                    if (!aborted && closeError == null) {
                        try {
                            Files.move(tempBodyPath, bodyPath, StandardCopyOption.ATOMIC_MOVE);
                        } catch (IOException e) {
                            Files.move(tempBodyPath, bodyPath, StandardCopyOption.REPLACE_EXISTING);
                        }
                        try {
                            long size = Files.size(bodyPath);
                            CacheEntryMetadata completed = metadata.withLastAccess(System.currentTimeMillis()).withContentLength(size);
                            writeMetadata(metaPath, completed);
                            trimCacheIfNeeded();
                        } catch (IOException e) {
                            closeError = append(closeError, e);
                            deleteEntry(bodyPath.getParent());
                        }
                    } else {
                        deleteEntry(bodyPath.getParent());
                    }
                }

                if (closeError != null) {
                    throw closeError;
                }
            }

            private IOException append(IOException original, IOException additional) {
                if (original == null) {
                    return additional;
                }
                original.addSuppressed(additional);
                return original;
            }
        }
    }

    private static final class TeeOutputStream extends OutputStream {
        private final OutputStream primary;
        private final OutputStream secondary;

        private TeeOutputStream(OutputStream primary, OutputStream secondary) {
            this.primary = primary;
            this.secondary = secondary;
        }

        @Override
        public void write(int b) throws IOException {
            if (primary != null) {
                primary.write(b);
            }
            if (secondary != null) {
                secondary.write(b);
            }
        }

        @Override
        public void write(byte[] b) throws IOException {
            if (primary != null) {
                primary.write(b);
            }
            if (secondary != null) {
                secondary.write(b);
            }
        }

        @Override
        public void write(byte[] b, int off, int len) throws IOException {
            if (primary != null) {
                primary.write(b, off, len);
            }
            if (secondary != null) {
                secondary.write(b, off, len);
            }
        }

        @Override
        public void flush() throws IOException {
            if (primary != null) {
                primary.flush();
            }
            if (secondary != null) {
                secondary.flush();
            }
        }

        @Override
        public void close() throws IOException {
            IOException error = null;
            try {
                if (primary != null) {
                    primary.close();
                }
            } catch (IOException e) {
                error = e;
            }
            try {
                if (secondary != null) {
                    secondary.close();
                }
            } catch (IOException e) {
                if (error == null) {
                    error = e;
                } else {
                    error.addSuppressed(e);
                }
            }
            if (error != null) {
                throw error;
            }
        }
    }

    private record CacheEntry(Path directory, Path bodyPath, Path metaPath, CacheEntryMetadata metadata) {
    }

    private record CacheEntryInfo(Path directory, CacheEntryMetadata metadata, long size) {
    }

    private static final class CachePolicy {
        private final boolean cacheable;
        private final long expiresAt;

        private CachePolicy(boolean cacheable, long expiresAt) {
            this.cacheable = cacheable;
            this.expiresAt = expiresAt;
        }

        static CachePolicy cacheUntil(long timestamp) {
            return new CachePolicy(true, timestamp);
        }

        static CachePolicy notCacheable() {
            return new CachePolicy(false, -1);
        }

        boolean cacheable() {
            return cacheable;
        }

        long expiresAt() {
            return expiresAt;
        }
    }

    private static final class CacheEntryMetadata implements java.io.Serializable {
        private static final long serialVersionUID = 1L;

        private final Map<String, List<String>> headers;
        private final long expiresAt;
        private final long lastAccess;
        private final int statusCode;
        private final long contentLength;

        CacheEntryMetadata(Map<String, List<String>> headers, long expiresAt, long lastAccess, int statusCode, long contentLength) {
            this.headers = headers;
            this.expiresAt = expiresAt;
            this.lastAccess = lastAccess;
            this.statusCode = statusCode;
            this.contentLength = contentLength;
        }

        Map<String, List<String>> headers() {
            return headers;
        }

        boolean isExpired() {
            return expiresAt > 0 && System.currentTimeMillis() > expiresAt;
        }

        long lastAccess() {
            return lastAccess;
        }

        CacheEntryMetadata withLastAccess(long timestamp) {
            return new CacheEntryMetadata(headers, expiresAt, timestamp, statusCode, contentLength);
        }

        CacheEntryMetadata withContentLength(long length) {
            return new CacheEntryMetadata(headers, expiresAt, System.currentTimeMillis(), statusCode, length);
        }
    }
}

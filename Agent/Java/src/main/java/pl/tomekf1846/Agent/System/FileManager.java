package pl.tomekf1846.Agent.System;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.nio.charset.StandardCharsets;
import java.nio.file.*;
import java.nio.file.attribute.BasicFileAttributes;
import java.nio.file.attribute.FileTime;
import java.time.Instant;
import java.time.ZoneId;
import java.time.format.DateTimeFormatter;
import java.util.*;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.ConcurrentMap;
import java.util.concurrent.TimeUnit;
import java.util.stream.Collectors;
import java.util.stream.Stream;

public final class FileManager {
    private static final DateTimeFormatter ISO_FORMATTER = DateTimeFormatter.ISO_OFFSET_DATE_TIME;
    private static final long DIRECTORY_CACHE_TTL_MILLIS = TimeUnit.SECONDS.toMillis(5);
    private static final int DIRECTORY_CACHE_MAX_SIZE = 128;
    private static final ConcurrentMap<String, DirectoryCacheEntry> DIRECTORY_CACHE = new ConcurrentHashMap<>();

    private FileManager() {
    }

    public enum Operation {
        LIST,
        DELETE,
        RENAME,
        DOWNLOAD,
        UPLOAD,
        PREVIEW,
        CREATE_DIRECTORY,
        SAVE_TEXT;

        public static Operation fromAction(String actionType) {
            if (actionType == null) {
                return LIST;
            }
            String normalized = actionType.trim().toUpperCase(Locale.ROOT);
            if (normalized.startsWith("FILE_")) {
                normalized = normalized.substring(5);
            }
            try {
                return Operation.valueOf(normalized);
            } catch (IllegalArgumentException ignored) {
                return LIST;
            }
        }
    }

    public record Entry(String name,
                        String path,
                        boolean directory,
                        boolean file,
                        boolean readable,
                        boolean writable,
                        boolean hidden,
                        Long size,
                        String modifiedAt,
                        String extension) {
        public Map<String, Object> toMap() {
            Map<String, Object> map = new LinkedHashMap<>();
            map.put("name", name);
            map.put("path", path);
            map.put("is_directory", directory);
            map.put("is_file", file);
            map.put("is_readable", readable);
            map.put("is_writable", writable);
            map.put("is_hidden", hidden);
            if (size != null) {
                map.put("size", size);
            }
            if (modifiedAt != null) {
                map.put("modified_at", modifiedAt);
            }
            if (extension != null) {
                map.put("extension", extension);
            }
            return map;
        }
    }

    public record Result(boolean success,
                         Operation operation,
                         String message,
                         Path path,
                         String parentPath,
                         List<Entry> entries,
                         String fileName,
                         String base64Content,
                         Long fileSize,
                         String contentType) {
        public Map<String, Object> toMap() {
            Map<String, Object> map = new LinkedHashMap<>();
            map.put("success", success);
            map.put("operation", operation.name().toLowerCase(Locale.ROOT));
            if (message != null && !message.isBlank()) {
                map.put("message", message);
            }
            if (path != null) {
                map.put("path", path.toString());
            }
            if (parentPath != null && !parentPath.isBlank()) {
                map.put("parent_path", parentPath);
            }
            if (entries != null) {
                map.put("entries", entries.stream().map(Entry::toMap).collect(Collectors.toList()));
            }
            if (fileName != null) {
                map.put("file_name", fileName);
            }
            if (base64Content != null) {
                map.put("file", base64Content);
            }
            if (fileSize != null) {
                map.put("file_size", fileSize);
            }
            if (contentType != null) {
                map.put("content_type", contentType);
            }
            return map;
        }
    }

    public static Result execute(Operation op, Map<String, Object> payload) {
        try {
            return switch (op) {
                case LIST -> listDirectory(payload);
                case DELETE -> deletePath(payload);
                case RENAME -> renamePath(payload);
                case DOWNLOAD -> downloadFile(payload);
                case UPLOAD -> uploadFile(payload);
                case PREVIEW -> previewFile(payload);
                case CREATE_DIRECTORY -> createDirectory(payload);
                case SAVE_TEXT -> saveTextFile(payload);
            };
        } catch (AccessDeniedException denied) {
            AgentLogger.log(LogCategory.WARNING, "File manager access denied: " + denied.getMessage(), denied);
            Path deniedPath = safeResolve(denied.getFile());
            return permissionDenied(op, deniedPath);
        } catch (IOException ioException) {
            AgentLogger.log(LogCategory.ERROR, "File manager I/O error: " + ioException.getMessage(), ioException);
            return new Result(false, op, ioException.getMessage(), null, null, null, null, null, null, null);
        } catch (Exception exception) {
            AgentLogger.log(LogCategory.ERROR, "File manager error: " + exception.getMessage(), exception);
            return new Result(false, op, exception.getMessage(), null, null, null, null, null, null, null);
        }
    }

    private static Result listDirectory(Map<String, Object> payload) throws IOException {
        Path target = resolvePath(payload.get("path"));
        if (target == null) {
            target = defaultRoot();
        }
        Path normalized = target.toAbsolutePath().normalize();
        if (!Files.exists(normalized)) {
            return new Result(false, Operation.LIST, "Katalog nie istnieje", normalized, null, null, null, null, null, null);
        }
        if (!Files.isDirectory(normalized)) {
            return new Result(false, Operation.LIST, "Ścieżka nie jest katalogiem", normalized, parentOf(normalized), null, null, null, null, null);
        }

        if (!Files.isReadable(normalized)) {
            return permissionDenied(Operation.LIST, normalized);
        }

        FileTime lastModified = readDirectoryTimestamp(normalized);
        List<Entry> cached = getCachedDirectoryEntries(normalized, lastModified);
        if (cached != null) {
            return new Result(true, Operation.LIST, null, normalized, parentOf(normalized), cached, null, null, null, null);
        }

        List<Entry> entries;
        try (Stream<Path> stream = Files.list(normalized)) {
            entries = stream
                    .sorted((left, right) -> comparePaths(normalized, left, right))
                    .map(FileManager::toEntry)
                    .collect(Collectors.toList());
        } catch (AccessDeniedException denied) {
            return permissionDenied(Operation.LIST, normalized);
        }

        FileTime refreshedTimestamp = lastModified != null ? lastModified : readDirectoryTimestamp(normalized);
        storeDirectoryInCache(normalized, entries, refreshedTimestamp);

        return new Result(true, Operation.LIST, null, normalized, parentOf(normalized), entries, null, null, null, null);
    }

    private static Result deletePath(Map<String, Object> payload) throws IOException {
        Path target = resolvePath(payload.get("path"));
        if (target == null) {
            return new Result(false, Operation.DELETE, "Nieprawidłowa ścieżka", null, null, null, null, null, null, null);
        }
        Path normalized = target.toAbsolutePath().normalize();
        if (!Files.exists(normalized)) {
            invalidateDirectoryCacheBranch(normalized);
            return new Result(false, Operation.DELETE, "Plik lub katalog nie istnieje", normalized, parentOf(normalized), null, null, null, null, null);
        }

        if (!Files.isWritable(normalized)) {
            return permissionDenied(Operation.DELETE, normalized);
        }

        if (Files.isDirectory(normalized)) {
            Files.walkFileTree(normalized, new SimpleFileVisitor<>() {
                @Override
                public FileVisitResult visitFile(Path file, BasicFileAttributes attrs) throws IOException {
                    Files.deleteIfExists(file);
                    return FileVisitResult.CONTINUE;
                }

                @Override
                public FileVisitResult postVisitDirectory(Path dir, IOException exc) throws IOException {
                    Files.deleteIfExists(dir);
                    return FileVisitResult.CONTINUE;
                }
            });
        } else {
            Files.deleteIfExists(normalized);
        }

        invalidateDirectoryCacheBranch(normalized);
        return new Result(true, Operation.DELETE, "Usunięto", normalized, parentOf(normalized), null, null, null, null, null);
    }

    private static Result renamePath(Map<String, Object> payload) throws IOException {
        Path target = resolvePath(payload.get("path"));
        if (target == null) {
            return new Result(false, Operation.RENAME, "Nieprawidłowa ścieżka", null, null, null, null, null, null, null);
        }
        String newName = Objects.toString(payload.get("new_name"), "").trim();
        if (newName.isEmpty()) {
            return new Result(false, Operation.RENAME, "Brak nowej nazwy", target, parentOf(target), null, null, null, null, null);
        }
        Path normalized = target.toAbsolutePath().normalize();
        if (!Files.exists(normalized)) {
            invalidateDirectoryCacheBranch(normalized);
            return new Result(false, Operation.RENAME, "Plik lub katalog nie istnieje", normalized, parentOf(normalized), null, null, null, null, null);
        }
        if (!Files.isWritable(normalized)) {
            return permissionDenied(Operation.RENAME, normalized);
        }
        Path parent = normalized.getParent();
        if (parent == null) {
            return new Result(false, Operation.RENAME, "Nie można zmienić nazwy katalogu głównego", normalized, parentOf(normalized), null, null, null, null, null);
        }
        Path destination = parent.resolve(newName).normalize();
        Files.move(normalized, destination, StandardCopyOption.REPLACE_EXISTING);
        invalidateDirectoryCacheBranch(normalized);
        invalidateDirectoryCacheBranch(destination);
        return new Result(true, Operation.RENAME, "Zmieniono nazwę", destination, parentOf(destination), null, null, null, null, null);
    }

    private static Result downloadFile(Map<String, Object> payload) throws IOException {
        return fetchFile(payload, Operation.DOWNLOAD);
    }

    private static Result previewFile(Map<String, Object> payload) throws IOException {
        return fetchFile(payload, Operation.PREVIEW);
    }

    private static Result fetchFile(Map<String, Object> payload, Operation operation) throws IOException {
        Path target = resolvePath(payload.get("path"));
        if (target == null) {
            return new Result(false, operation, "Nieprawidłowa ścieżka", null, null, null, null, null, null, null);
        }
        Path normalized = target.toAbsolutePath().normalize();
        if (!Files.exists(normalized) || !Files.isRegularFile(normalized)) {
            return new Result(false, operation, "Plik nie istnieje", normalized, parentOf(normalized), null, null, null, null, null);
        }
        if (!Files.isReadable(normalized)) {
            return permissionDenied(operation, normalized);
        }
        long fileSize = Files.size(normalized);
        Base64.Encoder encoder = Base64.getEncoder();
        String base64;
        try (InputStream input = Files.newInputStream(normalized, StandardOpenOption.READ)) {
            int expectedSize = fileSize > 0 && fileSize < Integer.MAX_VALUE / 2
                    ? (int) Math.min(Integer.MAX_VALUE, (fileSize * 4L / 3L) + 8L)
                    : 0;
            ByteArrayOutputStream buffer = expectedSize > 0 ? new ByteArrayOutputStream(expectedSize) : new ByteArrayOutputStream();
            try (OutputStream output = encoder.wrap(buffer)) {
                input.transferTo(output);
            }
            base64 = buffer.toString(StandardCharsets.ISO_8859_1);
        }
        String fileName = normalized.getFileName() != null ? normalized.getFileName().toString() : "download.bin";
        String contentType = Files.probeContentType(normalized);
        if (contentType == null || contentType.isBlank()) {
            contentType = "application/octet-stream";
        }
        return new Result(true, operation, null, normalized, parentOf(normalized), null, fileName, base64, fileSize, contentType);
    }

    private static Result uploadFile(Map<String, Object> payload) throws IOException {
        Path targetDirectory = resolvePath(payload.get("path"));
        if (targetDirectory == null) {
            targetDirectory = defaultRoot();
        }
        Path normalizedDir = targetDirectory.toAbsolutePath().normalize();
        if (!Files.exists(normalizedDir)) {
            return new Result(false, Operation.UPLOAD, "Katalog docelowy nie istnieje", normalizedDir, parentOf(normalizedDir), null, null, null, null, null);
        }
        if (!Files.isDirectory(normalizedDir)) {
            return new Result(false, Operation.UPLOAD, "Ścieżka docelowa nie jest katalogiem", normalizedDir, parentOf(normalizedDir), null, null, null, null, null);
        }
        if (!Files.isWritable(normalizedDir)) {
            return permissionDenied(Operation.UPLOAD, normalizedDir);
        }
        String fileName = Objects.toString(payload.get("file_name"), "").trim();
        if (fileName.isEmpty()) {
            return new Result(false, Operation.UPLOAD, "Brak nazwy pliku", normalizedDir, parentOf(normalizedDir), null, null, null, null, null);
        }
        Object overwriteValue = payload.get("overwrite");
        boolean overwrite = overwriteValue instanceof Boolean ? (Boolean) overwriteValue
                : Objects.toString(overwriteValue, "false").equalsIgnoreCase("true");
        String base64 = Objects.toString(payload.get("data"), "").trim();
        if (base64.isEmpty()) {
            return new Result(false, Operation.UPLOAD, "Brak danych pliku", normalizedDir, parentOf(normalizedDir), null, null, null, null, null);
        }
        byte[] bytes = Base64.getDecoder().decode(base64);
        long writtenBytes = bytes.length;
        Path destination = normalizedDir.resolve(fileName).normalize();
        Files.createDirectories(destination.getParent());
        OpenOption[] options = overwrite
                ? new OpenOption[]{StandardOpenOption.CREATE, StandardOpenOption.TRUNCATE_EXISTING, StandardOpenOption.WRITE}
                : new OpenOption[]{StandardOpenOption.CREATE_NEW, StandardOpenOption.WRITE};
        Files.write(destination, bytes, options);
        invalidateDirectoryCacheBranch(destination);
        return new Result(true, Operation.UPLOAD, "Wysłano", destination, parentOf(destination), null, fileName, null,
                Long.valueOf(writtenBytes), null);
    }

    private static Result createDirectory(Map<String, Object> payload) throws IOException {
        Path targetDirectory = resolvePath(payload.get("path"));
        if (targetDirectory == null) {
            targetDirectory = defaultRoot();
        }
        Path normalizedDir = targetDirectory.toAbsolutePath().normalize();
        if (!Files.exists(normalizedDir)) {
            return new Result(false, Operation.CREATE_DIRECTORY, "Katalog nadrzędny nie istnieje", normalizedDir,
                    parentOf(normalizedDir), null, null, null, null, null);
        }
        if (!Files.isDirectory(normalizedDir)) {
            return new Result(false, Operation.CREATE_DIRECTORY, "Ścieżka nadrzędna nie jest katalogiem", normalizedDir,
                    parentOf(normalizedDir), null, null, null, null, null);
        }
        if (!Files.isWritable(normalizedDir)) {
            return permissionDenied(Operation.CREATE_DIRECTORY, normalizedDir);
        }
        String name = Objects.toString(payload.get("name"), "").trim();
        if (name.isEmpty()) {
            return new Result(false, Operation.CREATE_DIRECTORY, "Brak nazwy katalogu", normalizedDir,
                    parentOf(normalizedDir), null, null, null, null, null);
        }
        Path newDirectory = normalizedDir.resolve(name).normalize();
        if (!newDirectory.startsWith(normalizedDir)) {
            return new Result(false, Operation.CREATE_DIRECTORY, "Nazwa katalogu jest nieprawidłowa", normalizedDir,
                    parentOf(normalizedDir), null, null, null, null, null);
        }
        if (Files.exists(newDirectory)) {
            return new Result(false, Operation.CREATE_DIRECTORY, "Katalog o podanej nazwie już istnieje", newDirectory,
                    parentOf(newDirectory), null, null, null, null, null);
        }
        Files.createDirectory(newDirectory);
        invalidateDirectoryCacheBranch(newDirectory);
        return new Result(true, Operation.CREATE_DIRECTORY, "Utworzono katalog", newDirectory,
                parentOf(normalizedDir), null, null, null, null, null);
    }

    private static Result saveTextFile(Map<String, Object> payload) throws IOException {
        Path target = resolvePath(payload.get("path"));
        if (target == null) {
            return new Result(false, Operation.SAVE_TEXT, "Nieprawidłowa ścieżka pliku", null, null, null, null, null, null, null);
        }
        Path normalized = target.toAbsolutePath().normalize();
        Path parent = normalized.getParent();
        if (parent != null) {
            if (!Files.exists(parent)) {
                Files.createDirectories(parent);
            }
            if (!Files.isDirectory(parent)) {
                return new Result(false, Operation.SAVE_TEXT, "Ścieżka nadrzędna nie jest katalogiem", normalized,
                        parentOf(normalized), null, null, null, null, null);
            }
            if (!Files.isWritable(parent)) {
                return permissionDenied(Operation.SAVE_TEXT, parent);
            }
        }
        if (Files.exists(normalized) && !Files.isWritable(normalized)) {
            return permissionDenied(Operation.SAVE_TEXT, normalized);
        }
        String content = Objects.toString(payload.get("content"), "");
        Files.writeString(normalized, content, StandardCharsets.UTF_8,
                StandardOpenOption.CREATE, StandardOpenOption.TRUNCATE_EXISTING, StandardOpenOption.WRITE);
        invalidateDirectoryCacheBranch(normalized);
        return new Result(true, Operation.SAVE_TEXT, "Zapisano plik tekstowy", normalized,
                parentOf(normalized), null,
                normalized.getFileName() != null ? normalized.getFileName().toString() : null,
                null, null, "text/plain; charset=utf-8");
    }

    private static Entry toEntry(Path path) {
        try {
            boolean isDirectory = Files.isDirectory(path);
            boolean isFile = Files.isRegularFile(path);
            boolean isReadable = Files.isReadable(path);
            boolean isWritable = Files.isWritable(path);
            boolean isHidden;
            try {
                isHidden = Files.isHidden(path);
            } catch (IOException ignored) {
                isHidden = false;
            }
            Long size = null;
            if (isFile) {
                try {
                    size = Files.size(path);
                } catch (IOException ignored) {
                    size = null;
                }
            }
            String modified = null;
            try {
                FileTime fileTime = Files.getLastModifiedTime(path);
                Instant instant = fileTime.toInstant();
                modified = ISO_FORMATTER.withZone(ZoneId.systemDefault()).format(instant);
            } catch (IOException ignored) {
                modified = null;
            }
            String extension = null;
            String name = path.getFileName() != null ? path.getFileName().toString() : path.toString();
            int dotIndex = name.lastIndexOf('.');
            if (dotIndex > 0 && dotIndex < name.length() - 1) {
                extension = name.substring(dotIndex + 1);
            }
            return new Entry(name, path.toAbsolutePath().normalize().toString(), isDirectory, isFile,
                    isReadable, isWritable, isHidden, size, modified, extension);
        } catch (Exception ignored) {
            return new Entry(path.getFileName() != null ? path.getFileName().toString() : path.toString(),
                    path.toAbsolutePath().normalize().toString(), Files.isDirectory(path), Files.isRegularFile(path),
                    Files.isReadable(path), Files.isWritable(path), false, null, null, null);
        }
    }

    private static int comparePaths(Path root, Path left, Path right) {
        boolean leftDir = Files.isDirectory(left);
        boolean rightDir = Files.isDirectory(right);
        if (leftDir && !rightDir) {
            return -1;
        }
        if (!leftDir && rightDir) {
            return 1;
        }
        return left.getFileName().toString().compareToIgnoreCase(right.getFileName().toString());
    }

    private static String parentOf(Path path) {
        if (path == null) {
            return null;
        }
        Path parent = path.getParent();
        if (parent == null) {
            String text = path.toString();
            if (text.length() >= 2 && Character.isLetter(text.charAt(0)) && text.charAt(1) == ':') {
                return text.substring(0, 2) + "\\";
            }
            if (text.startsWith("\\\\")) {
                return text;
            }
            if ("/".equals(text)) {
                return "/";
            }
            return null;
        }
        return parent.toString();
    }

    private static FileTime readDirectoryTimestamp(Path path) {
        if (path == null) {
            return null;
        }
        try {
            return Files.getLastModifiedTime(path);
        } catch (IOException ignored) {
            return null;
        }
    }

    private static List<Entry> getCachedDirectoryEntries(Path normalized, FileTime candidateTimestamp) {
        if (normalized == null) {
            return null;
        }
        DirectoryCacheEntry entry = DIRECTORY_CACHE.get(normalized.toString());
        if (entry == null) {
            return null;
        }
        if (!entry.isFresh(candidateTimestamp, Instant.now())) {
            DIRECTORY_CACHE.remove(normalized.toString(), entry);
            return null;
        }
        return entry.entries();
    }

    private static void storeDirectoryInCache(Path normalized, List<Entry> entries, FileTime timestamp) {
        if (normalized == null || entries == null) {
            return;
        }
        FileTime effectiveTimestamp = timestamp != null ? timestamp : readDirectoryTimestamp(normalized);
        DirectoryCacheEntry cacheEntry = new DirectoryCacheEntry(List.copyOf(entries), effectiveTimestamp, Instant.now());
        DIRECTORY_CACHE.put(normalized.toString(), cacheEntry);
        trimDirectoryCache();
    }

    private static void trimDirectoryCache() {
        int size = DIRECTORY_CACHE.size();
        if (size <= DIRECTORY_CACHE_MAX_SIZE) {
            return;
        }
        List<Map.Entry<String, DirectoryCacheEntry>> entries = new ArrayList<>(DIRECTORY_CACHE.entrySet());
        entries.sort(Comparator.comparing(e -> e.getValue().cachedAt()));
        for (int i = 0; i < entries.size() - DIRECTORY_CACHE_MAX_SIZE; i++) {
            Map.Entry<String, DirectoryCacheEntry> candidate = entries.get(i);
            DIRECTORY_CACHE.remove(candidate.getKey(), candidate.getValue());
        }
    }

    private static void invalidateDirectoryCache(Path path) {
        if (path == null) {
            return;
        }
        try {
            Path normalized = path.toAbsolutePath().normalize();
            DIRECTORY_CACHE.remove(normalized.toString());
        } catch (Exception ignored) {
        }
    }

    private static void invalidateDirectoryCacheBranch(Path path) {
        if (path == null) {
            return;
        }
        invalidateDirectoryCache(path);
        Path parent = path.getParent();
        if (parent != null) {
            invalidateDirectoryCache(parent);
        }
    }

    private record DirectoryCacheEntry(List<Entry> entries, FileTime lastModified, Instant cachedAt) {
        boolean isFresh(FileTime candidateTimestamp, Instant now) {
            if (cachedAt == null || cachedAt.plusMillis(DIRECTORY_CACHE_TTL_MILLIS).isBefore(now)) {
                return false;
            }
            if (lastModified == null && candidateTimestamp == null) {
                return true;
            }
            if (lastModified != null && candidateTimestamp != null) {
                return lastModified.equals(candidateTimestamp);
            }
            return false;
        }
    }

    private static Result permissionDenied(Operation operation, Path target) {
        Path normalized = target != null ? target.toAbsolutePath().normalize() : null;
        String message = switch (operation) {
            case LIST -> "Brak dostępu do katalogu. Wymagane uprawnienia administratora.";
            case DOWNLOAD, PREVIEW -> "Brak dostępu do pliku. Wymagane uprawnienia administratora.";
            case DELETE -> "Brak uprawnień do usunięcia wskazanego elementu. Wymagane uprawnienia administratora.";
            case RENAME -> "Brak uprawnień do zmiany nazwy. Wymagane uprawnienia administratora.";
            case UPLOAD, CREATE_DIRECTORY, SAVE_TEXT -> "Brak uprawnień do zapisu w tym katalogu. Wymagane uprawnienia administratora.";
        };
        return new Result(false, operation, message, normalized, parentOf(normalized), null, null, null, null, null);
    }

    private static Path safeResolve(Object value) {
        try {
            return resolvePath(value);
        } catch (RuntimeException ignored) {
            return null;
        }
    }

    private static Path resolvePath(Object value) {
        if (value == null) {
            return null;
        }
        String text = Objects.toString(value, "").trim();
        if (text.isEmpty()) {
            return null;
        }
        if (text.startsWith("\\\\")) {
            return Paths.get(text);
        }
        return Paths.get(text);
    }

    private static Path defaultRoot() {
        String home = System.getProperty("user.home");
        if (home != null && !home.isBlank()) {
            return Paths.get(home);
        }
        return Paths.get("/");
    }
}
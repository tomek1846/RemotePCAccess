package pl.tomekf1846.Agent.Agent.Notifications;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import org.jetbrains.annotations.NotNull;
import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.Map;

public final class PersistentNotificationStore {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final TypeReference<LinkedHashMap<String, NotificationPayload>> TYPE =
            new TypeReference<>() { };

    private final Path storageFile;

    public PersistentNotificationStore(Path directory) {
        Path base = directory;
        if (base == null) {
            base = AgentDirectories.resolveConfigDir();
        }
        this.storageFile = base.resolve("PersistentNotifications.json");
    }

    public synchronized Map<Integer, NotificationPayload> loadAll() {
        if (!Files.exists(storageFile)) {
            return Collections.emptyMap();
        }
        try {
            byte[] data = Files.readAllBytes(storageFile);
            if (data.length == 0) {
                return Collections.emptyMap();
            }
            Map<String, NotificationPayload> raw = MAPPER.readValue(data, TYPE);
            if (raw == null || raw.isEmpty()) {
                return Collections.emptyMap();
            }
            return getIntegerNotificationPayloadMap(raw);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Failed to load persistent notifications: " + e.getMessage(), e);
            return Collections.emptyMap();
        }
    }

    @NotNull
    private static Map<Integer, NotificationPayload> getIntegerNotificationPayloadMap(Map<String, NotificationPayload> raw) {
        Map<Integer, NotificationPayload> result = new LinkedHashMap<>();
        for (Map.Entry<String, NotificationPayload> entry : raw.entrySet()) {
            if (entry.getValue() == null) {
                continue;
            }
            try {
                int id = Integer.parseInt(entry.getKey());
                result.put(id, entry.getValue());
            } catch (NumberFormatException ignored) {
            }
        }
        return result;
    }

    public synchronized void save(int messageId, NotificationPayload payload) {
        if (payload == null) {
            return;
        }
        Map<String, NotificationPayload> raw = loadRaw();
        raw.put(String.valueOf(messageId), payload);
        writeRaw(raw);
    }

    public synchronized void remove(int messageId) {
        Map<String, NotificationPayload> raw = loadRaw();
        if (raw.remove(String.valueOf(messageId)) != null) {
            writeRaw(raw);
        } else if (raw.isEmpty() && Files.exists(storageFile)) {
            try {
                Files.deleteIfExists(storageFile);
            } catch (IOException ignored) {
                // Ignored: best-effort cleanup.
            }
        }
    }

    private Map<String, NotificationPayload> loadRaw() {
        if (!Files.exists(storageFile)) {
            return new LinkedHashMap<>();
        }
        try {
            byte[] data = Files.readAllBytes(storageFile);
            if (data.length == 0) {
                return new LinkedHashMap<>();
            }
            Map<String, NotificationPayload> parsed = MAPPER.readValue(data, TYPE);
            if (parsed == null) {
                return new LinkedHashMap<>();
            }
            return new LinkedHashMap<>(parsed);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Failed to parse persistent notification cache: " + e.getMessage(), e);
            return new LinkedHashMap<>();
        }
    }

    private void writeRaw(Map<String, NotificationPayload> raw) {
        try {
            Path parent = storageFile.getParent();
            if (parent != null) {
                Files.createDirectories(parent);
            }
            if (raw.isEmpty()) {
                Files.deleteIfExists(storageFile);
                return;
            }
            byte[] encoded = MAPPER.writerWithDefaultPrettyPrinter().writeValueAsBytes(raw);
            Files.write(storageFile, encoded);
        } catch (IOException e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Failed to persist notification cache: " + e.getMessage(), e);
        }
    }
}

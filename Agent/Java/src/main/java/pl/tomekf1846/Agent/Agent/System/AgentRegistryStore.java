package pl.tomekf1846.Agent.Agent.System;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.sun.jna.Platform;
import com.sun.jna.platform.win32.Advapi32Util;
import com.sun.jna.platform.win32.WinReg;
import pl.tomekf1846.Agent.AgentDirectories;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.HashMap;
import java.util.Map;

/**
 * Stores and retrieves agent credentials from the Windows registry. When the registry
 * is unavailable (for example on non-Windows systems), a file-based fallback is used
 * to preserve existing behaviour for development and testing environments.
 */
public final class AgentRegistryStore {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final TypeReference<HashMap<String, String>> TYPE = new TypeReference<>() { };

    private static final String BASE_REGISTRY_KEY = "Software\\RemoteAccesor";
    private static final String AGENT_REGISTRY_KEY = BASE_REGISTRY_KEY + "\\Agent";
    private static final String VALUE_APPLICATION_ID = "ApplicationId";
    private static final String VALUE_TOKEN = "Token";
    private static final String VALUE_PANEL_TOKEN = "PanelToken";

    private static final String LEGACY_FILE_NAME = "AgentDetails.json";

    private AgentRegistryStore() {
    }

    public static AgentCredentials loadCredentials() {
        if (Platform.isWindows()) {
            try {
                if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY)) {
                    return AgentCredentials.empty();
                }
                String applicationId = readRegistryString(VALUE_APPLICATION_ID);
                String token = readRegistryString(VALUE_TOKEN);
                return new AgentCredentials(applicationId, token);
            } catch (RuntimeException e) {
                System.err.println("[AgentRegistryStore] Failed to read credentials from registry: " + e.getMessage());
                return AgentCredentials.empty();
            }
        }
        return readFromFallback();
    }

    public static boolean saveCredentials(String applicationId, String token) {
        if (Platform.isWindows()) {
            try {
                ensureRegistryKey();
                writeRegistryValue(VALUE_APPLICATION_ID, applicationId);
                writeRegistryValue(VALUE_TOKEN, token);
                return true;
            } catch (RuntimeException e) {
                System.err.println("[AgentRegistryStore] Failed to persist credentials to registry: " + e.getMessage());
                return false;
            }
        }
        return writeFallback(applicationId, token);
    }

    public static boolean clearCredentials() {
        if (Platform.isWindows()) {
            try {
                if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY)) {
                    return true;
                }
                deleteRegistryValue(VALUE_APPLICATION_ID);
                deleteRegistryValue(VALUE_TOKEN);
                try {
                    Advapi32Util.registryDeleteKey(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY);
                } catch (RuntimeException ignored) {
                    // Key might still contain subkeys or be already removed – ignore silently.
                }
                return true;
            } catch (RuntimeException e) {
                System.err.println("[AgentRegistryStore] Failed to clear registry credentials: " + e.getMessage());
                return false;
            }
        }
        return deleteFallbackFile();
    }

    public static PanelToken loadPanelToken() {
        if (Platform.isWindows()) {
            try {
                if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY)) {
                    return PanelToken.empty();
                }
                String token = readRegistryString(VALUE_PANEL_TOKEN);
                return new PanelToken(token);
            } catch (RuntimeException e) {
                System.err.println("[AgentRegistryStore] Failed to read panel token from registry: " + e.getMessage());
                return PanelToken.empty();
            }
        }
        return readPanelTokenFromFallback();
    }

    public static boolean savePanelToken(String token) {
        if (Platform.isWindows()) {
            try {
                ensureRegistryKey();
                writeRegistryValue(VALUE_PANEL_TOKEN, token);
                return true;
            } catch (RuntimeException e) {
                System.err.println("[AgentRegistryStore] Failed to persist panel token to registry: " + e.getMessage());
                return false;
            }
        }
        return writeFallbackPanelToken(token);
    }

    public static boolean clearPanelToken() {
        if (Platform.isWindows()) {
            try {
                if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY)) {
                    return true;
                }
                deleteRegistryValue(VALUE_PANEL_TOKEN);
                return true;
            } catch (RuntimeException e) {
                System.err.println("[AgentRegistryStore] Failed to clear panel token from registry: " + e.getMessage());
                return false;
            }
        }
        return writeFallbackPanelToken(null);
    }

    public static boolean migrateConfigFile(Path configFile) {
        if (configFile == null || !Files.isRegularFile(configFile)) {
            return false;
        }
        try {
            Map<String, String> raw = MAPPER.readValue(configFile.toFile(), TYPE);
            String applicationId = raw.get("id");
            String token = raw.get("token");
            AgentCredentials credentials = new AgentCredentials(applicationId, token);
            if (!credentials.isValid()) {
                return false;
            }
            boolean persisted = saveCredentials(credentials.applicationId(), credentials.token());
            if (persisted && (Platform.isWindows() || !configFile.equals(fallbackFile()))) {
                Files.deleteIfExists(configFile);
            }
            return persisted;
        } catch (IOException e) {
            System.err.println("[AgentRegistryStore] Failed to migrate credentials from file " + configFile + ": "
                    + e.getMessage());
            return false;
        }
    }

    private static void ensureRegistryKey() {
        if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, BASE_REGISTRY_KEY)) {
            Advapi32Util.registryCreateKey(WinReg.HKEY_CURRENT_USER, BASE_REGISTRY_KEY);
        }
        if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY)) {
            Advapi32Util.registryCreateKey(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY);
        }
    }

    private static void writeRegistryValue(String valueName, String value) {
        if (value == null || value.isBlank()) {
            deleteRegistryValue(valueName);
            return;
        }
        Advapi32Util.registrySetStringValue(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY, valueName, value.trim());
    }

    private static void deleteRegistryValue(String valueName) {
        try {
            if (Advapi32Util.registryValueExists(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY, valueName)) {
                Advapi32Util.registryDeleteValue(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY, valueName);
            }
        } catch (RuntimeException ignored) {
            // Ignore – the value might already be missing or the key may not exist.
        }
    }

    private static String readRegistryString(String valueName) {
        try {
            if (!Advapi32Util.registryValueExists(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY, valueName)) {
                return null;
            }
            return Advapi32Util.registryGetStringValue(WinReg.HKEY_CURRENT_USER, AGENT_REGISTRY_KEY, valueName);
        } catch (RuntimeException e) {
            return null;
        }
    }

    private static AgentCredentials readFromFallback() {
        Map<String, String> raw = readFallbackValues();
        if (raw.isEmpty()) {
            return AgentCredentials.empty();
        }
        return new AgentCredentials(raw.get("id"), raw.get("token"));
    }

    private static PanelToken readPanelTokenFromFallback() {
        Map<String, String> raw = readFallbackValues();
        if (raw.isEmpty()) {
            return PanelToken.empty();
        }
        return new PanelToken(raw.get("panelToken"));
    }

    private static Map<String, String> readFallbackValues() {
        Path file = fallbackFile();
        if (!Files.isRegularFile(file)) {
            return new HashMap<>();
        }
        try {
            return MAPPER.readValue(file.toFile(), TYPE);
        } catch (IOException e) {
            System.err.println("[AgentRegistryStore] Failed to read fallback credentials: " + e.getMessage());
            return new HashMap<>();
        }
    }

    private static boolean writeFallback(String applicationId, String token) {
        Map<String, String> raw = readFallbackValues();
        if (applicationId == null || applicationId.isBlank() || token == null || token.isBlank()) {
            raw.remove("id");
            raw.remove("token");
        } else {
            raw.put("id", applicationId);
            raw.put("token", token);
        }
        return writeFallbackValues(raw);
    }

    private static boolean writeFallbackPanelToken(String token) {
        Map<String, String> raw = readFallbackValues();
        if (token == null || token.isBlank()) {
            raw.remove("panelToken");
        } else {
            raw.put("panelToken", token.trim());
        }
        return writeFallbackValues(raw);
    }

    private static boolean writeFallbackValues(Map<String, String> raw) {
        Path file = fallbackFile();
        try {
            if (raw.isEmpty()) {
                Files.deleteIfExists(file);
                return true;
            }
            Path parent = file.getParent();
            if (parent != null) {
                Files.createDirectories(parent);
            }
            MAPPER.writerWithDefaultPrettyPrinter().writeValue(file.toFile(), raw);
            return true;
        } catch (IOException e) {
            System.err.println("[AgentRegistryStore] Failed to write fallback credentials: " + e.getMessage());
            return false;
        }
    }

    private static boolean deleteFallbackFile() {
        Path file = fallbackFile();
        try {
            Files.deleteIfExists(file);
            return true;
        } catch (IOException e) {
            System.err.println("[AgentRegistryStore] Failed to remove fallback credentials: " + e.getMessage());
            return false;
        }
    }

    private static Path fallbackFile() {
        return AgentDirectories.resolveConfigDir().resolve(LEGACY_FILE_NAME);
    }

    public record AgentCredentials(String applicationId, String token) {
        public static AgentCredentials empty() {
            return new AgentCredentials(null, null);
        }

        public boolean isValid() {
            return applicationId != null && !applicationId.isBlank()
                    && token != null && !token.isBlank();
        }
    }

    public record PanelToken(String token) {
        public static PanelToken empty() {
            return new PanelToken(null);
        }

        public boolean isPresent() {
            return token != null && !token.isBlank();
        }

        public String preview() {
            if (!isPresent()) {
                return null;
            }
            String trimmed = token.trim();
            if (trimmed.length() <= 8) {
                return trimmed;
            }
            return trimmed.substring(0, 8);
        }
    }
}

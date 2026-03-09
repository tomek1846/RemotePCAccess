package pl.tomekf1846.Agent.Panel.System;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.sun.jna.Platform;
import com.sun.jna.platform.win32.Advapi32Util;
import com.sun.jna.platform.win32.WinReg;
import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Panel.Config.PanelDirectories;
import pl.tomekf1846.Agent.Panel.System.PanelFeatureToggles;

import static pl.tomekf1846.Agent.Panel.System.PanelFeatureToggles.Flag.PERSIST_PANEL_TOKEN;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.HashMap;
import java.util.Map;

/**
 * Persists the admin panel login token either in the Windows registry or in a
 * portable JSON file when running on non-Windows systems. Legacy locations from
 * older builds are migrated on first access so that existing installations keep
 * working without manual user interaction.
 */
public final class PanelRegistryStore {
    private static final ObjectMapper MAPPER = new ObjectMapper();
    private static final TypeReference<HashMap<String, String>> TYPE = new TypeReference<>() { };

    private static final String BASE_REGISTRY_KEY = "Software\\RemoteAccessor";
    private static final String PANEL_REGISTRY_KEY = BASE_REGISTRY_KEY + "\\Panel";
    private static final String LEGACY_AGENT_REGISTRY_KEY = BASE_REGISTRY_KEY + "\\Agent";
    private static final String VALUE_PANEL_TOKEN = "PanelToken";

    private static final String FALLBACK_FILE_NAME = "PanelToken.json";
    private static final String LEGACY_FALLBACK_FILE_NAME = "AgentDetails.json";

    private PanelRegistryStore() {
    }

    public static PanelToken loadPanelToken() {
        if (!PanelFeatureToggles.isEnabled(PERSIST_PANEL_TOKEN)) {
            return PanelToken.empty();
        }
        if (Platform.isWindows()) {
            PanelToken registryToken = loadFromRegistry();
            if (registryToken.isPresent()) {
                writeFallbackToken(registryToken.token());
                return registryToken;
            }
        }

        PanelToken stored = readFallbackToken();
        if (stored.isPresent()) {
            return stored;
        }

        PanelToken legacy = migrateLegacyFallbackToken();
        if (legacy.isPresent()) {
            savePanelToken(legacy.token());
            return legacy;
        }

        return PanelToken.empty();
    }

    public static boolean savePanelToken(String token) {
        if (!PanelFeatureToggles.isEnabled(PERSIST_PANEL_TOKEN)) {
            return true;
        }
        String normalized = token != null ? token.trim() : null;
        if (normalized == null || normalized.isEmpty()) {
            return clearPanelToken();
        }

        boolean registryPersisted = false;
        if (Platform.isWindows()) {
            try {
                ensureRegistryKey();
                Advapi32Util.registrySetStringValue(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY, VALUE_PANEL_TOKEN, normalized);
                registryPersisted = true;
            } catch (RuntimeException e) {
                System.err.println("[PanelRegistryStore] Failed to persist panel token to registry: " + e.getMessage());
            }
        }

        boolean fallbackPersisted = writeFallbackToken(normalized);
        return registryPersisted || fallbackPersisted;
    }

    public static boolean clearPanelToken() {
        boolean registryCleared = true;
        if (Platform.isWindows()) {
            registryCleared = false;
            try {
                if (Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY)
                        && Advapi32Util.registryValueExists(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY, VALUE_PANEL_TOKEN)) {
                    Advapi32Util.registryDeleteValue(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY, VALUE_PANEL_TOKEN);
                }
                registryCleared = true;
            } catch (RuntimeException e) {
                System.err.println("[PanelRegistryStore] Failed to clear panel token from registry: " + e.getMessage());
            }
            try {
                if (Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, LEGACY_AGENT_REGISTRY_KEY)
                        && Advapi32Util.registryValueExists(WinReg.HKEY_CURRENT_USER, LEGACY_AGENT_REGISTRY_KEY, VALUE_PANEL_TOKEN)) {
                    Advapi32Util.registryDeleteValue(WinReg.HKEY_CURRENT_USER, LEGACY_AGENT_REGISTRY_KEY, VALUE_PANEL_TOKEN);
                }
            } catch (RuntimeException ignored) {
                // best-effort cleanup of the legacy location
            }
        }

        boolean fallbackCleared = writeFallbackToken(null);
        return registryCleared && fallbackCleared;
    }

    private static PanelToken loadFromRegistry() {
        try {
            if (Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY)
                    && Advapi32Util.registryValueExists(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY, VALUE_PANEL_TOKEN)) {
                String token = Advapi32Util.registryGetStringValue(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY, VALUE_PANEL_TOKEN);
                if (token != null && !token.isBlank()) {
                    return new PanelToken(token);
                }
            }
        } catch (RuntimeException e) {
            System.err.println("[PanelRegistryStore] Failed to read panel token from registry: " + e.getMessage());
        }

        return migrateLegacyRegistryToken();
    }

    private static PanelToken migrateLegacyRegistryToken() {
        try {
            if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, LEGACY_AGENT_REGISTRY_KEY)
                    || !Advapi32Util.registryValueExists(WinReg.HKEY_CURRENT_USER, LEGACY_AGENT_REGISTRY_KEY, VALUE_PANEL_TOKEN)) {
                return PanelToken.empty();
            }

            String token = Advapi32Util.registryGetStringValue(WinReg.HKEY_CURRENT_USER, LEGACY_AGENT_REGISTRY_KEY, VALUE_PANEL_TOKEN);
            if (token == null || token.isBlank()) {
                try {
                    Advapi32Util.registryDeleteValue(WinReg.HKEY_CURRENT_USER, LEGACY_AGENT_REGISTRY_KEY, VALUE_PANEL_TOKEN);
                } catch (RuntimeException ignored) {
                }
                return PanelToken.empty();
            }

            ensureRegistryKey();
            Advapi32Util.registrySetStringValue(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY, VALUE_PANEL_TOKEN, token.trim());
            try {
                Advapi32Util.registryDeleteValue(WinReg.HKEY_CURRENT_USER, LEGACY_AGENT_REGISTRY_KEY, VALUE_PANEL_TOKEN);
            } catch (RuntimeException ignored) {
                // ignore – the legacy key might be protected or removed already
            }
            return new PanelToken(token);
        } catch (RuntimeException e) {
            System.err.println("[PanelRegistryStore] Failed to migrate legacy registry token: " + e.getMessage());
            return PanelToken.empty();
        }
    }

    private static PanelToken readFallbackToken() {
        Path file = fallbackFile();
        if (!Files.isRegularFile(file)) {
            return PanelToken.empty();
        }

        try {
            Map<String, String> raw = MAPPER.readValue(file.toFile(), TYPE);
            String token = raw.get("token");
            if (token == null || token.isBlank()) {
                return PanelToken.empty();
            }
            return new PanelToken(token);
        } catch (IOException e) {
            System.err.println("[PanelRegistryStore] Failed to read fallback panel token: " + e.getMessage());
            return PanelToken.empty();
        }
    }

    private static PanelToken migrateLegacyFallbackToken() {
        Path legacyFile = AgentDirectories.resolveConfigDir().resolve(LEGACY_FALLBACK_FILE_NAME);
        if (!Files.isRegularFile(legacyFile)) {
            return PanelToken.empty();
        }

        try {
            Map<String, String> raw = MAPPER.readValue(legacyFile.toFile(), TYPE);
            String token = raw.get("panelToken");
            if (token == null || token.isBlank()) {
                return PanelToken.empty();
            }
            raw.remove("panelToken");
            if (raw.isEmpty()) {
                Files.deleteIfExists(legacyFile);
            } else {
                MAPPER.writerWithDefaultPrettyPrinter().writeValue(legacyFile.toFile(), raw);
            }
            return new PanelToken(token);
        } catch (IOException e) {
            System.err.println("[PanelRegistryStore] Failed to migrate fallback panel token: " + e.getMessage());
            return PanelToken.empty();
        }
    }

    private static void ensureRegistryKey() {
        if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, BASE_REGISTRY_KEY)) {
            Advapi32Util.registryCreateKey(WinReg.HKEY_CURRENT_USER, BASE_REGISTRY_KEY);
        }
        if (!Advapi32Util.registryKeyExists(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY)) {
            Advapi32Util.registryCreateKey(WinReg.HKEY_CURRENT_USER, PANEL_REGISTRY_KEY);
        }
    }

    private static boolean writeFallbackToken(String token) {
        Path file = fallbackFile();
        try {
            if (token == null || token.isBlank()) {
                Files.deleteIfExists(file);
                return true;
            }
            Path parent = file.getParent();
            if (parent != null) {
                Files.createDirectories(parent);
            }
            Map<String, String> payload = new HashMap<>();
            payload.put("token", token.trim());
            MAPPER.writerWithDefaultPrettyPrinter().writeValue(file.toFile(), payload);
            return true;
        } catch (IOException e) {
            System.err.println("[PanelRegistryStore] Failed to write fallback panel token: " + e.getMessage());
            return false;
        }
    }

    private static Path fallbackFile() {
        return PanelDirectories.resolveConfigDir().resolve(FALLBACK_FILE_NAME);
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

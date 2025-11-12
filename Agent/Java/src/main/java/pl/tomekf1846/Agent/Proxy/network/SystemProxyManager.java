package pl.tomekf1846.Agent.Proxy.network;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.MapperFeature;
import com.fasterxml.jackson.databind.ObjectMapper;
import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Runtime.AgentRuntimeInfo;
import pl.tomekf1846.Agent.Shell.CmdRunner;
import pl.tomekf1846.Agent.Shell.PowershellRunner;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Locale;

public final class SystemProxyManager implements AutoCloseable {
    private static final ObjectMapper MAPPER = createMapper();
    private static final String USER_PROXY_PATH = "HKCU:\\Software\\Microsoft\\Windows\\CurrentVersion\\Internet Settings";
    private static final String MACHINE_PROXY_PATH = "HKLM:\\Software\\Microsoft\\Windows\\CurrentVersion\\Internet Settings";
    private static final String WOW6432_PROXY_PATH = "HKLM:\\Software\\WOW6432Node\\Microsoft\\Windows\\CurrentVersion\\Internet Settings";
    private final int port;
    private final Path stateFile;
    private final boolean allowMachineProxy;
    private ProxySnapshot persistedSnapshot;
    private boolean applied;
    private boolean warnedAboutWinHttpPermissions;

    public SystemProxyManager(int port) throws IOException {
        this.port = port;
        Path configDir = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveConfigDir(), "WebFiltering");
        this.stateFile = configDir.resolve("proxy-state.json");
        this.allowMachineProxy = isWindows() && AgentRuntimeInfo.isRunningAsAdmin();
        if (!allowMachineProxy && isWindows()) {
            AgentLogger.log(LogCategory.INFO,
                    "Pominięto globalną konfigurację proxy — wymagane są uprawnienia administratora.");
        }
    }

    public synchronized void apply() throws Exception {
        if (!isWindows()) {
            return;
        }
        ProxySnapshot existing = readPersistedSnapshot();
        if (existing != null) {
            persistedSnapshot = existing;
        } else {
            persistedSnapshot = readCurrentSnapshot();
            writeStateFile(persistedSnapshot);
        }

        String proxyServer = "127.0.0.1:" + port;
        applyProxySettings(proxyServer, "<local>");
        importWinHttpSettings();
        applied = true;
        AgentLogger.log(LogCategory.INFO, "Włączono systemowy serwer proxy RemoteAccesor na porcie " + port);
    }

    @Override
    public synchronized void close() {
        if (!isWindows()) {
            return;
        }
        try {
            ProxySnapshot snapshot = persistedSnapshot;
            if (snapshot == null) {
                snapshot = readPersistedSnapshot();
            }
            if (snapshot != null) {
                restoreProxySettings(snapshot);
            } else if (applied) {
                restoreProxySettings(new ProxySnapshot());
            }
            importWinHttpSettings();
        } catch (Exception error) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się przywrócić ustawień proxy: " + error.getMessage(), error);
        }

        try {
            Files.deleteIfExists(stateFile);
        } catch (IOException ignored) {
        }
        applied = false;
        persistedSnapshot = null;
    }

    private void applyProxySettings(String server, String override) {
        applyProxyToPath(USER_PROXY_PATH, 1, server, override);
        if (allowMachineProxy) {
            applyProxyToPath(MACHINE_PROXY_PATH, 1, server, override);
            applyProxyToPath(WOW6432_PROXY_PATH, 1, server, override);
        }
    }

    private void applyProxyToPath(String path, int enabled, String server, String override) {
        try {
            configureProxy(path, enabled, server, override);
        } catch (Exception error) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się ustawić proxy dla " + path + ": " + error.getMessage(), error);
        }
    }

    private void restoreProxySettings(ProxySnapshot snapshot) {
        restoreProxyPath(USER_PROXY_PATH, snapshot.user);
        if (allowMachineProxy) {
            restoreProxyPath(MACHINE_PROXY_PATH, snapshot.machine);
            restoreProxyPath(WOW6432_PROXY_PATH, snapshot.wow6432);
        }
    }

    private void restoreProxyPath(String path, ProxyState state) {
        int enabled = state != null ? state.proxyEnable : 0;
        String server = state != null ? state.proxyServer : null;
        String override = state != null ? state.proxyOverride : null;
        try {
            configureProxy(path, enabled, server, override);
        } catch (Exception error) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się przywrócić ustawień proxy dla " + path + ": " + error.getMessage(), error);
        }
    }

    private void configureProxy(String registryPath, int enabled, String server, String override) throws Exception {
        String pathLiteral = quote(registryPath);
        String serverLiteral = server != null ? quote(escape(server)) : "$null";
        String overrideLiteral = override != null ? quote(escape(override)) : "$null";
        String ensurePath = "if (!(Test-Path " + pathLiteral + ")) { New-Item -Path " + pathLiteral + " -Force | Out-Null }";
        String setEnable = "New-ItemProperty -Path " + pathLiteral
                + " -Name ProxyEnable -PropertyType DWord -Value " + enabled + " -Force | Out-Null";
        String setServer = serverLiteral.equals("$null")
                ? "Remove-ItemProperty -Path " + pathLiteral + " -Name ProxyServer -ErrorAction SilentlyContinue"
                : "New-ItemProperty -Path " + pathLiteral + " -Name ProxyServer -PropertyType String -Value " + serverLiteral
                        + " -Force | Out-Null";
        String setOverride = overrideLiteral.equals("$null")
                ? "Remove-ItemProperty -Path " + pathLiteral + " -Name ProxyOverride -ErrorAction SilentlyContinue"
                : "New-ItemProperty -Path " + pathLiteral + " -Name ProxyOverride -PropertyType String -Value " + overrideLiteral
                        + " -Force | Out-Null";

        String script = String.join("; ", ensurePath, setEnable, setServer, setOverride);

        PowershellRunner.Result result = PowershellRunner.runCommand(script);
        if (!result.isSuccess()) {
            throw new IOException("Polecenie PowerShell zakończyło się kodem " + result.exitCode());
        }
    }

    private ProxySnapshot readCurrentSnapshot() {
        ProxySnapshot snapshot = new ProxySnapshot();
        snapshot.user = safeReadState(USER_PROXY_PATH);
        if (allowMachineProxy) {
            snapshot.machine = safeReadState(MACHINE_PROXY_PATH);
            snapshot.wow6432 = safeReadState(WOW6432_PROXY_PATH);
        }
        return snapshot;
    }

    private ProxyState safeReadState(String path) {
        try {
            return readState(path);
        } catch (Exception error) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się odczytać ustawień proxy z " + path + ": " + error.getMessage(), error);
            return null;
        }
    }

    private ProxyState readState(String registryPath) throws Exception {
        String pathLiteral = quote(registryPath);
        String script = String.join("; ",
                "$path = " + pathLiteral,
                "$props = if (Test-Path $path) { Get-ItemProperty -Path $path -Name ProxyEnable,ProxyServer,ProxyOverride -ErrorAction SilentlyContinue } else { $null }",
                "$value = [PSCustomObject]@{ ProxyEnable = if ($props -and $props.ProxyEnable -ne $null) { [int]$props.ProxyEnable } else { 0 }; ProxyServer = if ($props) { $props.ProxyServer } else { $null }; ProxyOverride = if ($props) { $props.ProxyOverride } else { $null } }",
                "$value | ConvertTo-Json -Compress"
        );
        PowershellRunner.Result result = PowershellRunner.runCommand(script);
        if (!result.isSuccess()) {
            throw new IOException("Nie udało się odczytać ustawień proxy (kod " + result.exitCode() + ")");
        }
        String output = result.output() != null ? result.output().trim() : "";
        if (output.isEmpty() || output.equalsIgnoreCase("null")) {
            return new ProxyState();
        }
        return MAPPER.readValue(output, ProxyState.class);
    }

    private ProxySnapshot readPersistedSnapshot() {
        if (!Files.isRegularFile(stateFile)) {
            return null;
        }
        try {
            JsonNode node = MAPPER.readTree(stateFile.toFile());
            if (node == null) {
                return null;
            }
            if (node.has("user") || node.has("machine") || node.has("wow6432")) {
                return MAPPER.treeToValue(node, ProxySnapshot.class);
            }
            ProxyState legacy = MAPPER.treeToValue(node, ProxyState.class);
            ProxySnapshot snapshot = new ProxySnapshot();
            snapshot.user = legacy;
            return snapshot;
        } catch (IOException error) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się odczytać zapisanego stanu proxy: " + error.getMessage(), error);
            return null;
        }
    }

    public synchronized void restorePersistedState() {
        if (!isWindows()) {
            return;
        }
        try {
            ProxySnapshot snapshot = readPersistedSnapshot();
            if (snapshot != null) {
                restoreProxySettings(snapshot);
            } else {
                restoreProxySettings(new ProxySnapshot());
            }
            importWinHttpSettings();
            Files.deleteIfExists(stateFile);
        } catch (Exception error) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się przywrócić zapisanego stanu proxy: " + error.getMessage(), error);
        }
    }

    private void writeStateFile(ProxySnapshot snapshot) {
        try {
            MAPPER.writerWithDefaultPrettyPrinter().writeValue(stateFile.toFile(), snapshot);
        } catch (IOException error) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się zapisać kopii ustawień proxy: " + error.getMessage(), error);
        }
    }

    private void importWinHttpSettings() throws Exception {
        if (!isWindows()) {
            return;
        }
        if (!allowMachineProxy) {
            if (!warnedAboutWinHttpPermissions) {
                AgentLogger.log(LogCategory.INFO,
                        "Pominięto synchronizację ustawień WinHTTP — wymagane są uprawnienia administratora.");
                warnedAboutWinHttpPermissions = true;
            }
            return;
        }
        PowershellRunner.Result result = CmdRunner.runCommand("netsh winhttp import proxy source=ie");
        if (!result.isSuccess()) {
            AgentLogger.log(LogCategory.WARNING,
                    "Polecenie netsh winhttp zwróciło kod " + result.exitCode() + ": " + result.output());
        }
    }

    private static boolean isWindows() {
        String os = System.getProperty("os.name", "");
        return os != null && os.toLowerCase(Locale.ROOT).contains("windows");
    }

    private static ObjectMapper createMapper() {
        ObjectMapper mapper = new ObjectMapper();
        mapper.configure(MapperFeature.ACCEPT_CASE_INSENSITIVE_PROPERTIES, true);
        return mapper;
    }

    private static String escape(String value) {
        return value.replace("'", "''");
    }

    private static String quote(String value) {
        return "'" + value + "'";
    }

    private static final class ProxyState {
        public int proxyEnable;
        public String proxyServer;
        public String proxyOverride;
    }

    private static final class ProxySnapshot {
        public ProxyState user;
        public ProxyState machine;
        public ProxyState wow6432;
    }
}

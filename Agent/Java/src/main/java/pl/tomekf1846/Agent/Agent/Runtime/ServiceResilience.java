package pl.tomekf1846.Agent.Agent.Runtime;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.System.AgentRegistryStore;
import pl.tomekf1846.Agent.Agent.System.AgentRegistryStore.AgentCredentials;
import pl.tomekf1846.Agent.AgentDirectories;

import javax.swing.JOptionPane;
import java.awt.GraphicsEnvironment;
import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.time.Instant;
import java.time.format.DateTimeFormatter;
import java.util.Locale;

public final class ServiceResilience {
    private static final String GUARD_FILE_NAME = "service.guard";

    private ServiceResilience() {
    }

    public static void install() {
        Path guardFile = AgentDirectories.resolveConfigDir().resolve(GUARD_FILE_NAME);
        boolean unexpectedStop = Files.exists(guardFile);

        try {
            writeGuardFile(guardFile);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się zapisać pliku strażnika procesu: " + e.getMessage(), e);
        }

        Runtime.getRuntime().addShutdownHook(new Thread(() -> removeGuardFile(guardFile), "AgentGuardCleanup"));

        if (unexpectedStop && AutostartManager.detect().mode() == AutostartManager.Mode.ADMIN) {
            AgentLogger.log(LogCategory.WARNING,
                    "Wykryto nieoczekiwane zatrzymanie agenta w trybie usługi. Przywracam działanie i wymagany będzie kod jednorazowy, aby go zatrzymać.");
            promptForOneTimeCode(guardFile);
        }
    }

    private static void writeGuardFile(Path guardFile) throws IOException {
        Files.createDirectories(guardFile.getParent());
        String content = "started_at=" + DateTimeFormatter.ISO_INSTANT.format(Instant.now());
        Files.writeString(guardFile, content, StandardCharsets.UTF_8);
    }

    private static void removeGuardFile(Path guardFile) {
        try {
            Files.deleteIfExists(guardFile);
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się usunąć pliku strażnika procesu: " + e.getMessage(), e);
        }
    }

    private static void promptForOneTimeCode(Path guardFile) {
        if (GraphicsEnvironment.isHeadless()) {
            AgentLogger.log(LogCategory.WARNING, "Środowisko nie obsługuje wyświetlania okien. Blokuję wyłączenie agenta.");
            return;
        }

        String expectedCode = resolveExpectedCode();
        if (expectedCode == null || expectedCode.length() != 6) {
            AgentLogger.log(LogCategory.WARNING,
                    "Brak prawidłowego kodu jednorazowego w konfiguracji (zmienna REMOTEACCESOR_ONE_TIME_CODE). Agent pozostaje uruchomiony.");
            return;
        }

        while (true) {
            String input = JOptionPane.showInputDialog(
                    null,
                    "Wykryto próbę zakończenia działania agenta. \n" +
                            "Aby kontynuować wyłączenie, wprowadź 6-cyfrowy kod logowania z RemoteAccessor.",
                    "Ochrona agenta",
                    JOptionPane.WARNING_MESSAGE);

            if (input == null) {
                AgentLogger.log(LogCategory.INFO, "Anulowano wyłączenie agenta po nieudanym zatrzymaniu procesu.");
                return;
            }

            String normalized = input.trim();
            if (!normalized.matches("\\d{6}")) {
                JOptionPane.showMessageDialog(null,
                        "Kod musi składać się z 6 cyfr.",
                        "Nieprawidłowy kod",
                        JOptionPane.ERROR_MESSAGE);
                continue;
            }

            if (expectedCode.equals(normalized)) {
                AgentLogger.log(LogCategory.INFO, "Poprawny kod jednorazowy. Agent zostanie wyłączony na żądanie użytkownika.");
                removeGuardFile(guardFile);
                System.exit(0);
            }

            JOptionPane.showMessageDialog(null,
                    "Nieprawidłowy kod. Agent nadal działa.",
                    "Błędny kod",
                    JOptionPane.ERROR_MESSAGE);
        }
    }

    private static String resolveExpectedCode() {
        String systemProperty = System.getProperty("remoteaccessor.one_time_code");
        if (systemProperty != null && systemProperty.matches("\\d{6}")) {
            return systemProperty;
        }

        String environment = System.getenv("REMOTEACCESOR_ONE_TIME_CODE");
        if (environment != null && environment.matches("\\d{6}")) {
            return environment;
        }

        AgentCredentials credentials = AgentRegistryStore.loadCredentials();
        if (credentials != null && credentials.token() != null) {
            int hash = Math.abs(credentials.token().hashCode());
            String derived = String.format(Locale.ROOT, "%06d", hash % 1_000_000);
            return derived;
        }

        return null;
    }
}

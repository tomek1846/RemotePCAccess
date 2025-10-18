package pl.tomekf1846.Agent.Panel;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import javax.swing.JOptionPane;
import javax.swing.SwingUtilities;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicReference;

/**
 * Coordinates authentication for the standalone admin panel. The current
 * implementation requires the operator to verify their identity using Windows
 * Hello before the panel window is displayed.
 */
public final class PanelAuthenticator {
    private static final String TITLE = "Panel agenta - Windows Hello";
    private final WindowsHelloAuthenticator windowsHelloAuthenticator;

    public PanelAuthenticator(String panelUrl) {
        this.windowsHelloAuthenticator = new WindowsHelloAuthenticator(panelUrl);
    }

    public PanelAuthenticator() {
        this(null);
    }

    public boolean authenticateWithWindowsHello() {
        if (!windowsHelloAuthenticator.isSupported()) {
            AgentLogger.log(LogCategory.ERROR, "Windows Hello nie jest wspierane na tym systemie. Panel nie zostanie uruchomiony.");
            if (allowWithoutWindowsHello(
                    "Windows Hello jest dostępne wyłącznie w systemie Windows. Czy chcesz kontynuować bez dodatkowej weryfikacji?"
            )) {
                AgentLogger.log(LogCategory.INFO, "Kontynuowanie bez uwierzytelnienia Windows Hello na niewspieranym systemie");
                return true;
            }
            return false;
        }

        while (true) {
            WindowsHelloAuthenticator.Result result = windowsHelloAuthenticator.authenticate();
            WindowsHelloAuthenticator.Status status = result.status();
            String diagnostic = Objects.requireNonNullElse(result.diagnostic(), "").trim();

            switch (status) {
                case SUCCESS -> {
                    AgentLogger.log(LogCategory.INFO, "Pomyślne uwierzytelnienie Windows Hello");
                    return true;
                }
                case USER_CANCELLED -> {
                    AgentLogger.log(LogCategory.WARNING, "Użytkownik anulował logowanie Windows Hello" + suffix(diagnostic));
                    showMessage("Proces logowania Windows Hello został anulowany. Panel zostanie zamknięty.", JOptionPane.WARNING_MESSAGE);
                    return false;
                }
                case UNAVAILABLE -> {
                    AgentLogger.log(LogCategory.ERROR, "Windows Hello jest niedostępne" + suffix(diagnostic));
                    if (allowWithoutWindowsHello(
                            "System Windows Hello nie jest skonfigurowany na tym urządzeniu. Czy chcesz kontynuować bez dodatkowej weryfikacji?"
                    )) {
                        AgentLogger.log(LogCategory.INFO, "Kontynuowanie bez uwierzytelnienia Windows Hello na żądanie użytkownika");
                        return true;
                    }
                    return false;
                }
                case RETRY -> {
                    AgentLogger.log(LogCategory.WARNING, "Windows Hello zgłosiło konieczność ponowienia próby" + suffix(diagnostic));
                    if (!showRetryDialog("Windows Hello jest chwilowo niedostępne lub wymaga ponowienia próby. Czy chcesz spróbować ponownie?")) {
                        return false;
                    }
                }
                case FAILED -> {
                    AgentLogger.log(LogCategory.WARNING, "Nie udało się potwierdzić tożsamości Windows Hello" + suffix(diagnostic));
                    if (!showRetryDialog("Nie udało się potwierdzić tożsamości przy użyciu Windows Hello. Czy chcesz spróbować ponownie?")) {
                        return false;
                    }
                }
                case ERROR -> {
                    AgentLogger.log(LogCategory.ERROR, "Wystąpił błąd podczas logowania Windows Hello" + suffix(diagnostic));
                    showMessage("Wystąpił nieoczekiwany błąd podczas logowania Windows Hello. Panel zostanie zamknięty." +
                            detailsSuffix(diagnostic), JOptionPane.ERROR_MESSAGE);
                    return false;
                }
            }
        }
    }

    private String suffix(String message) {
        if (message == null || message.isBlank()) {
            return "";
        }
        return ": " + message;
    }

    private String detailsSuffix(String message) {
        if (message == null || message.isBlank()) {
            return "";
        }
        return "\nSzczegóły: " + message;
    }

    private void showMessage(String message, int messageType) {
        runOnEdt(() -> JOptionPane.showMessageDialog(null, message, TITLE, messageType));
    }

    private boolean showRetryDialog(String message) {
        AtomicReference<Integer> choice = new AtomicReference<>(JOptionPane.NO_OPTION);
        runOnEdt(() -> {
            Object[] options = {"Ponów", "Zamknij"};
            int selected = JOptionPane.showOptionDialog(null, message, TITLE, JOptionPane.YES_NO_OPTION,
                    JOptionPane.QUESTION_MESSAGE, null, options, options[0]);
            choice.set(selected);
        });
        return choice.get() != null && choice.get() == JOptionPane.YES_OPTION;
    }

    private boolean allowWithoutWindowsHello(String message) {
        AtomicReference<Integer> choice = new AtomicReference<>(JOptionPane.NO_OPTION);
        runOnEdt(() -> {
            Object[] options = {"Kontynuuj", "Zamknij"};
            int selected = JOptionPane.showOptionDialog(null, message, TITLE, JOptionPane.YES_NO_OPTION,
                    JOptionPane.WARNING_MESSAGE, null, options, options[0]);
            choice.set(selected);
        });
        return choice.get() != null && choice.get() == JOptionPane.YES_OPTION;
    }

    private void runOnEdt(Runnable runnable) {
        if (SwingUtilities.isEventDispatchThread()) {
            runnable.run();
            return;
        }
        try {
            SwingUtilities.invokeAndWait(runnable);
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR, "Nie udało się wyświetlić okna dialogowego Windows Hello", e);
        }
    }
}

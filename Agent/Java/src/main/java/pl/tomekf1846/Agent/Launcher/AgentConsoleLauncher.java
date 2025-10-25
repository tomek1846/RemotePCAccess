package pl.tomekf1846.Agent.Launcher;

import pl.tomekf1846.Agent.Main;

import javax.swing.JOptionPane;
import javax.swing.SwingUtilities;
import java.awt.Image;
import java.io.OutputStream;
import java.io.PrintStream;
import java.nio.charset.StandardCharsets;

/**
 * Utilities for starting the agent either silently or with the embedded log console.
 */
public final class AgentConsoleLauncher {
    private AgentConsoleLauncher() {
    }

    public static void launchAgentSilently() {
        startAgentThread(false);
    }

    public static void launchAgentWithConsole() {
        SwingUtilities.invokeLater(() -> {
            LauncherUi.installSystemLookAndFeel();
            ConsoleWindow window = new ConsoleWindow();
            Image logo = LauncherUi.loadLogoImage();
            window.setWindowIcon(logo);

            PrintStream originalOut = System.out;
            PrintStream originalErr = System.err;
            OutputStream outStream = new ConsoleOutputStream(window, originalOut);
            OutputStream errStream = new ConsoleOutputStream(window, originalErr);
            PrintStream consoleOut = new PrintStream(outStream, true, StandardCharsets.UTF_8);
            PrintStream consoleErr = new PrintStream(errStream, true, StandardCharsets.UTF_8);
            System.setOut(consoleOut);
            System.setErr(consoleErr);

            window.setOnClosed(() -> {
                System.setOut(originalOut);
                System.setErr(originalErr);
            });

            window.setVisible(true);
            startAgentThread(true);
        });
    }

    private static void startAgentThread(boolean reportErrors) {
        Thread thread = new Thread(() -> {
            try {
                Main.main(new String[0]);
            } catch (Exception exception) {
                if (reportErrors) {
                    SwingUtilities.invokeLater(() -> JOptionPane.showMessageDialog(
                            null,
                            "Nie udało się uruchomić agenta: " + exception.getMessage(),
                            "RemoteAccesor",
                            JOptionPane.ERROR_MESSAGE
                    ));
                } else {
                    exception.printStackTrace(System.err);
                }
            }
        }, reportErrors ? "remoteaccesor-agent-console" : "remoteaccesor-agent");
        thread.setDaemon(false);
        thread.start();
    }
}

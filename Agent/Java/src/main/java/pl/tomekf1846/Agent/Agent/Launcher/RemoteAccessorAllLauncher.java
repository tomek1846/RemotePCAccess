package pl.tomekf1846.Agent.Agent.Launcher;

import org.jetbrains.annotations.NotNull;
import pl.tomekf1846.Agent.Main;
import pl.tomekf1846.Agent.Panel.Startup.PanelBootstrap;

import javax.swing.BorderFactory;
import javax.swing.JButton;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.SwingConstants;
import javax.swing.SwingUtilities;
import javax.swing.WindowConstants;
import java.awt.BorderLayout;
import java.awt.Dimension;
import java.awt.GridLayout;
import java.awt.Image;

public final class RemoteAccessorAllLauncher {
    private RemoteAccessorAllLauncher() {
    }

    public static void main(String[] args) {
        SwingUtilities.invokeLater(() -> {
            LauncherUi.installSystemLookAndFeel();
            showChooserWindow();
        });
    }

    private static void showChooserWindow() {
        JFrame frame = new JFrame("RemoteAccessor Starter");
        frame.setDefaultCloseOperation(WindowConstants.DISPOSE_ON_CLOSE);
        frame.setLayout(new BorderLayout(12, 12));
        frame.getRootPane().setBorder(BorderFactory.createEmptyBorder(12, 12, 12, 12));

        JLabel header = new JLabel("Wybierz komponent do uruchomienia", SwingConstants.CENTER);
        header.setBorder(BorderFactory.createEmptyBorder(0, 0, 12, 0));
        frame.add(header, BorderLayout.NORTH);

        JPanel buttons = getJPanel(frame);

        frame.add(buttons, BorderLayout.CENTER);

        JLabel versionLabel = new JLabel("Wersja: " + Main.AGENT_VERSION, SwingConstants.CENTER);
        versionLabel.setBorder(BorderFactory.createEmptyBorder(12, 0, 0, 0));
        frame.add(versionLabel, BorderLayout.SOUTH);

        Image icon = LauncherUi.loadLogoImage();
        if (icon != null) {
            frame.setIconImage(icon);
        }

        frame.setPreferredSize(new Dimension(360, 240));
        frame.pack();
        frame.setLocationRelativeTo(null);
        frame.setVisible(true);
    }

    @NotNull
    private static JPanel getJPanel(JFrame frame) {
        JPanel buttons = new JPanel(new GridLayout(3, 1, 8, 8));

        JButton agentButton = new JButton("Agent");
        agentButton.addActionListener(e -> {
            frame.dispose();
            AgentConsoleLauncher.launchAgentSilently();
        });
        buttons.add(agentButton);

        JButton panelButton = new JButton("Panel administracyjny");
        panelButton.addActionListener(e -> {
            frame.dispose();
            startPanel();
        });
        buttons.add(panelButton);

        JButton consoleButton = new JButton("Agent z konsolą (logi)");
        consoleButton.addActionListener(e -> {
            frame.dispose();
            AgentConsoleLauncher.launchAgentWithConsole();
        });
        buttons.add(consoleButton);
        return buttons;
    }

    private static void startPanel() {
        Thread thread = new Thread(() -> {
            try {
                PanelBootstrap.launchStandalone();
            } catch (Exception exception) {
                SwingUtilities.invokeLater(() -> javax.swing.JOptionPane.showMessageDialog(
                        null,
                        "Nie udało się uruchomić panelu: " + exception.getMessage(),
                        "RemoteAccessor",
                        javax.swing.JOptionPane.ERROR_MESSAGE
                ));
            }
        }, "remoteaccessor-panel");
        thread.setDaemon(false);
        thread.start();
    }
}

package pl.tomekf1846.Agent.Panel;

import pl.tomekf1846.Agent.Launcher.LauncherUi;
import pl.tomekf1846.Agent.Main;

import javax.swing.BorderFactory;
import javax.swing.JButton;
import javax.swing.JCheckBox;
import javax.swing.JFileChooser;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JOptionPane;
import javax.swing.JPanel;
import javax.swing.JTextField;
import javax.swing.SwingUtilities;
import javax.swing.WindowConstants;
import java.awt.BorderLayout;
import java.awt.Dimension;
import java.awt.FlowLayout;
import java.awt.Image;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;

/**
 * Simple Swing-based installer that copies the panel binaries to the desired location
 * and optionally creates a desktop shortcut.
 */
public final class PanelInstallerMain {
    private static final String PANEL_EXE = "RemoteAccesor-Panel-" + Main.AGENT_VERSION + ".exe";
    private static final String PANEL_JAR = "RemoteAccesor-Panel-" + Main.AGENT_VERSION + ".jar";

    private PanelInstallerMain() {
    }

    public static void main(String[] args) {
        SwingUtilities.invokeLater(() -> {
            LauncherUi.installSystemLookAndFeel();
            showInstallerWindow();
        });
    }

    private static void showInstallerWindow() {
        JFrame frame = new JFrame("Instalator panelu RemoteAccesor");
        frame.setDefaultCloseOperation(WindowConstants.DISPOSE_ON_CLOSE);
        frame.setLayout(new BorderLayout(12, 12));
        frame.getRootPane().setBorder(BorderFactory.createEmptyBorder(12, 12, 12, 12));

        Image logo = LauncherUi.loadLogoImage();
        if (logo != null) {
            frame.setIconImage(logo);
        }

        JLabel description = new JLabel("Wskaż folder docelowy instalacji panelu administracyjnego.");
        frame.add(description, BorderLayout.NORTH);

        JPanel center = new JPanel(new BorderLayout(8, 8));
        JTextField pathField = new JTextField(resolveDefaultInstallDir().toString());
        JButton browse = new JButton("Przeglądaj...");
        browse.addActionListener(e -> chooseTargetDirectory(frame, pathField));
        center.add(pathField, BorderLayout.CENTER);
        center.add(browse, BorderLayout.EAST);
        frame.add(center, BorderLayout.CENTER);

        JCheckBox shortcut = new JCheckBox("Utwórz skrót na pulpicie", true);

        JPanel footer = new JPanel(new BorderLayout(8, 8));
        footer.add(shortcut, BorderLayout.NORTH);

        JPanel buttons = new JPanel(new FlowLayout(FlowLayout.RIGHT));
        JButton install = new JButton("Zainstaluj");
        buttons.add(install);
        footer.add(buttons, BorderLayout.SOUTH);
        frame.add(footer, BorderLayout.SOUTH);

        install.addActionListener(e -> runInstallation(frame, pathField.getText(), shortcut.isSelected(), install));

        frame.setPreferredSize(new Dimension(520, 180));
        frame.pack();
        frame.setLocationRelativeTo(null);
        frame.setVisible(true);
    }

    private static void chooseTargetDirectory(JFrame frame, JTextField field) {
        JFileChooser chooser = new JFileChooser();
        chooser.setDialogTitle("Wybierz folder instalacji");
        chooser.setFileSelectionMode(JFileChooser.DIRECTORIES_ONLY);
        try {
            Path current = Path.of(field.getText());
            if (Files.exists(current)) {
                chooser.setCurrentDirectory(current.toFile());
            }
        } catch (Exception ignored) {
            // Ignore invalid paths and fall back to the chooser default directory.
        }
        if (chooser.showOpenDialog(frame) == JFileChooser.APPROVE_OPTION) {
            field.setText(chooser.getSelectedFile().getAbsolutePath());
        }
    }

    private static void runInstallation(JFrame frame, String pathText, boolean createShortcut, JButton installButton) {
        if (pathText == null || pathText.isBlank()) {
            JOptionPane.showMessageDialog(frame, "Podaj poprawną ścieżkę instalacji.", "RemoteAccesor", JOptionPane.WARNING_MESSAGE);
            return;
        }
        Path targetDir = Path.of(pathText.trim());
        installButton.setEnabled(false);

        new Thread(() -> {
            try {
                Files.createDirectories(targetDir);
                Path sourceExe = locateDistributionFile(PANEL_EXE);
                Path copiedExe = copyIfPresent(sourceExe, targetDir.resolve(PANEL_EXE));
                if (copiedExe == null) {
                    throw new IllegalStateException("Nie znaleziono pliku " + PANEL_EXE + " w katalogu instalatora.");
                }

                Path sourceJar = locateDistributionFile(PANEL_JAR);
                if (sourceJar != null) {
                    copyIfPresent(sourceJar, targetDir.resolve(PANEL_JAR));
                }

                if (createShortcut && copiedExe != null) {
                    createDesktopShortcut(copiedExe);
                }

                SwingUtilities.invokeLater(() -> {
                    JOptionPane.showMessageDialog(frame, "Panel został zainstalowany w: " + targetDir, "RemoteAccesor", JOptionPane.INFORMATION_MESSAGE);
                    frame.dispose();
                });
            } catch (Exception exception) {
                SwingUtilities.invokeLater(() -> {
                    installButton.setEnabled(true);
                    JOptionPane.showMessageDialog(frame, "Instalacja nie powiodła się: " + exception.getMessage(), "RemoteAccesor", JOptionPane.ERROR_MESSAGE);
                });
            }
        }, "remoteaccesor-panel-installer").start();
    }

    private static Path locateDistributionFile(String fileName) {
        if (fileName == null) {
            return null;
        }
        Path currentDir = Path.of("").toAbsolutePath();
        Path candidate = currentDir.resolve(fileName);
        if (Files.exists(candidate)) {
            return candidate;
        }
        return null;
    }

    private static Path copyIfPresent(Path source, Path target) throws Exception {
        if (source == null) {
            return null;
        }
        Files.copy(source, target, StandardCopyOption.REPLACE_EXISTING);
        return target;
    }

    private static void createDesktopShortcut(Path executable) {
        try {
            Path desktop = resolveDesktopDir();
            if (desktop == null) {
                return;
            }
            Files.createDirectories(desktop);
            Path shortcut = desktop.resolve("RemoteAccesor Panel.url");
            String content = "[InternetShortcut]\n" +
                    "URL=file:///" + executable.toAbsolutePath().toString().replace("\\", "/") + "\n" +
                    "IconFile=" + executable.toAbsolutePath().toString().replace("\\", "/") + "\n" +
                    "IconIndex=0\n";
            Files.writeString(shortcut, content, StandardCharsets.UTF_8);
        } catch (Exception ignored) {
            // Creating the shortcut is optional; ignore failures silently.
        }
    }

    private static Path resolveDesktopDir() {
        String userHome = System.getProperty("user.home");
        if (userHome == null || userHome.isBlank()) {
            return null;
        }
        return Path.of(userHome, "Desktop");
    }

    private static Path resolveDefaultInstallDir() {
        String programFiles = System.getenv("ProgramFiles");
        if (programFiles != null && !programFiles.isBlank()) {
            return Path.of(programFiles, "RemoteAccesor", "Panel");
        }
        String userHome = System.getProperty("user.home", ".");
        return Path.of(userHome, "RemoteAccesor", "Panel");
    }
}

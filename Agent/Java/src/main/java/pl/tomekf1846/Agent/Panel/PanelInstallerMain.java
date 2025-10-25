package pl.tomekf1846.Agent.Panel;

import pl.tomekf1846.Agent.Launcher.LauncherUi;
import pl.tomekf1846.Agent.Main;

import javax.swing.BorderFactory;
import javax.swing.ButtonGroup;
import javax.swing.JButton;
import javax.swing.JCheckBox;
import javax.swing.JFileChooser;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JOptionPane;
import javax.swing.JPanel;
import javax.swing.JProgressBar;
import javax.swing.JRadioButton;
import javax.swing.SwingUtilities;
import javax.swing.WindowConstants;
import java.awt.BorderLayout;
import java.awt.CardLayout;
import java.awt.Component;
import java.awt.Dimension;
import java.awt.FlowLayout;
import java.awt.Font;
import java.awt.Image;
import java.awt.event.WindowAdapter;
import java.awt.event.WindowEvent;
import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.nio.file.DirectoryStream;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;
import java.util.Objects;

/**
 * Swing-based installer that mimics the classic Windows setup wizard and
 * registers the application in Apps & Features with support for repair and uninstall.
 */
public final class PanelInstallerMain {
    private static final String PANEL_EXE = "RemoteAccesor-Panel-" + Main.AGENT_VERSION + ".exe";
    private static final String PANEL_JAR = "RemoteAccesor-Panel-" + Main.AGENT_VERSION + ".jar";
    private static final String INSTALLER_COPY_NAME = "RemoteAccesor Panel Setup.exe";
    private static final String REGISTRY_KEY = "HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Uninstall\\RemoteAccesorPanel";

    private PanelInstallerMain() {
    }

    public static void main(String[] args) {
        LaunchMode launchMode = parseLaunchMode(args);
        InstallerState state = loadInstallerState();

        if (launchMode != LaunchMode.GUI) {
            LauncherUi.installSystemLookAndFeel();
            runHeadlessMaintenance(launchMode, state);
            return;
        }

        SwingUtilities.invokeLater(() -> {
            LauncherUi.installSystemLookAndFeel();
            InstallerFrame frame = new InstallerFrame(state);
            frame.setLocationRelativeTo(null);
            frame.setVisible(true);
        });
    }

    private static LaunchMode parseLaunchMode(String[] args) {
        if (args == null) {
            return LaunchMode.GUI;
        }
        List<String> normalized = new ArrayList<>();
        Arrays.stream(args).filter(Objects::nonNull).forEach(arg -> normalized.add(arg.toLowerCase()));
        if (normalized.contains("--uninstall") || normalized.contains("/uninstall")) {
            return LaunchMode.UNINSTALL;
        }
        if (normalized.contains("--repair") || normalized.contains("/repair") || normalized.contains("/modify")) {
            return LaunchMode.REPAIR;
        }
        return LaunchMode.GUI;
    }

    private static void runHeadlessMaintenance(LaunchMode launchMode, InstallerState state) {
        ActionType action = launchMode == LaunchMode.UNINSTALL ? ActionType.UNINSTALL : ActionType.REPAIR;
        try {
            if (action == ActionType.UNINSTALL) {
                performUninstall(state);
                JOptionPane.showMessageDialog(null, "Panel został odinstalowany.", "RemoteAccesor", JOptionPane.INFORMATION_MESSAGE);
            } else {
                if (state.installDir() == null) {
                    throw new IllegalStateException("Panel nie jest zainstalowany.");
                }
                performInstallation(state.installDir(), true, true);
                JOptionPane.showMessageDialog(null, "Instalacja została naprawiona.", "RemoteAccesor", JOptionPane.INFORMATION_MESSAGE);
            }
        } catch (Exception exception) {
            JOptionPane.showMessageDialog(null, "Operacja nie powiodła się: " + exception.getMessage(), "RemoteAccesor", JOptionPane.ERROR_MESSAGE);
        } finally {
            System.exit(0);
        }
    }

    private static InstallerState loadInstallerState() {
        Path stateFile = resolveStateFile();
        if (Files.exists(stateFile)) {
            try {
                String content = Files.readString(stateFile, StandardCharsets.UTF_8).trim();
                if (!content.isEmpty()) {
                    return new InstallerState(Path.of(content));
                }
            } catch (Exception ignored) {
                // Ignore corrupted installer state and fall back to default behaviour.
            }
        }
        return new InstallerState(null);
    }

    private static void saveInstallerState(Path installDir) {
        Path stateFile = resolveStateFile();
        try {
            Files.createDirectories(stateFile.getParent());
            Files.writeString(stateFile, installDir.toString(), StandardCharsets.UTF_8);
        } catch (IOException ignored) {
            // Persisting the state is best-effort only.
        }
    }

    private static void clearInstallerState() {
        Path stateFile = resolveStateFile();
        try {
            Files.deleteIfExists(stateFile);
        } catch (IOException ignored) {
            // Ignore cleanup errors silently.
        }
    }

    private static Path resolveStateFile() {
        String localAppData = System.getenv("LOCALAPPDATA");
        if (localAppData != null && !localAppData.isBlank()) {
            return Path.of(localAppData, "RemoteAccesor", "panel-installation.json");
        }
        String userHome = System.getProperty("user.home", ".");
        return Path.of(userHome, "RemoteAccesor", "panel-installation.json");
    }

    private static void performInstallation(Path targetDir, boolean createShortcut, boolean repair) throws Exception {
        if (targetDir == null) {
            throw new IllegalArgumentException("Brak docelowego katalogu instalacji.");
        }
        Files.createDirectories(targetDir);

        Path sourceExe = locateDistributionFile(PANEL_EXE);
        Path copiedExe = copyIfPresent(sourceExe, targetDir.resolve(PANEL_EXE));
        if (copiedExe == null) {
            throw new IllegalStateException("Nie znaleziono pliku " + PANEL_EXE + " w katalogu instalatora.");
        }

        Path sourceJar = locateDistributionFile(PANEL_JAR);
        copyIfPresent(sourceJar, targetDir.resolve(PANEL_JAR));

        Path installerCopy = copyInstallerBinary(targetDir);

        if (createShortcut) {
            createDesktopShortcut(copiedExe);
        }

        saveInstallerState(targetDir);
        registerApplication(targetDir, copiedExe, installerCopy != null ? installerCopy : copiedExe, repair);
    }

    private static void performUninstall(InstallerState state) throws Exception {
        Path installDir = state.installDir();
        if (installDir == null || Files.notExists(installDir)) {
            throw new IllegalStateException("Panel nie jest zainstalowany.");
        }
        deleteRecursively(installDir);
        clearInstallerState();
        unregisterApplication();
    }

    private static void deleteRecursively(Path root) throws IOException {
        if (root == null || Files.notExists(root)) {
            return;
        }
        if (Files.isDirectory(root)) {
            try (DirectoryStream<Path> children = Files.newDirectoryStream(root)) {
                for (Path child : children) {
                    deleteRecursively(child);
                }
            }
        }
        Files.deleteIfExists(root);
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

    private static Path copyInstallerBinary(Path installDir) {
        Path source = resolveInstallerBinary();
        if (source == null || !Files.exists(source)) {
            return null;
        }
        String fileName = source.getFileName().toString();
        String targetName = fileName.endsWith(".exe") ? INSTALLER_COPY_NAME : fileName;
        Path target = installDir.resolve(targetName);
        try {
            if (Files.exists(target)) {
                try {
                    if (Files.isSameFile(source, target)) {
                        return target;
                    }
                } catch (IOException ignored) {
                    // Fall back to overwriting the file.
                }
            }
            Files.copy(source, target, StandardCopyOption.REPLACE_EXISTING);
            return target;
        } catch (IOException ignored) {
            return null;
        }
    }

    private static Path resolveInstallerBinary() {
        String exeDir = System.getProperty("launch4j.exedir");
        String exeFile = System.getProperty("launch4j.exefile");
        if (exeDir != null && exeFile != null) {
            Path launch4jPath = Path.of(exeDir, exeFile);
            if (Files.exists(launch4jPath)) {
                return launch4jPath;
            }
        }
        try {
            return Path.of(PanelInstallerMain.class.getProtectionDomain().getCodeSource().getLocation().toURI());
        } catch (Exception ignored) {
            return null;
        }
    }

    private static void registerApplication(Path installDir, Path executable, Path maintenanceLauncher, boolean repair) {
        if (!isWindows()) {
            return;
        }
        try {
            runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "DisplayName", "/d", "RemoteAccesor Panel", "/f"));
            runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "DisplayVersion", "/d", Main.AGENT_VERSION, "/f"));
            runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "Publisher", "/d", "RemoteAccesor", "/f"));
            runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "InstallLocation", "/d", installDir.toString(), "/f"));
            if (executable != null) {
                runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "DisplayIcon", "/d", executable.toString(), "/f"));
            }
            if (maintenanceLauncher != null && maintenanceLauncher.toString().toLowerCase().endsWith(".exe")) {
                String quoted = quoteForCmd(maintenanceLauncher) + " --uninstall";
                runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "UninstallString", "/d", quoted, "/f"));
                String modify = quoteForCmd(maintenanceLauncher) + " --repair";
                runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "ModifyPath", "/d", modify, "/f"));
                runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "NoModify", "/t", "REG_DWORD", "/d", "0", "/f"));
                runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "NoRepair", "/t", "REG_DWORD", "/d", "0", "/f"));
            }
            if (repair) {
                // Force Windows to pick up updated information.
                runRegCommand(List.of("reg", "add", REGISTRY_KEY, "/v", "InstallDate", "/d", currentDateString(), "/f"));
            }
        } catch (Exception ignored) {
            // Registration is best-effort only; ignore registry failures silently.
        }
    }

    private static String currentDateString() {
        java.time.LocalDate date = java.time.LocalDate.now();
        return String.format("%04d%02d%02d", date.getYear(), date.getMonthValue(), date.getDayOfMonth());
    }

    private static void unregisterApplication() {
        if (!isWindows()) {
            return;
        }
        try {
            runRegCommand(List.of("reg", "delete", REGISTRY_KEY, "/f"));
        } catch (Exception ignored) {
            // Ignore cleanup errors silently.
        }
    }

    private static String quoteForCmd(Path path) {
        return '\"' + path.toAbsolutePath().toString() + '\"';
    }

    private static void runRegCommand(List<String> command) throws IOException, InterruptedException {
        Process process = new ProcessBuilder(command).redirectErrorStream(true).start();
        try (InputStream inputStream = process.getInputStream()) {
            inputStream.transferTo(OutputStreamHolder.NULL);
        }
        process.waitFor();
    }

    private static boolean isWindows() {
        return System.getProperty("os.name", "").toLowerCase().contains("win");
    }

    private static void createDesktopShortcut(Path executable) {
        if (executable == null) {
            return;
        }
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

    private enum LaunchMode {
        GUI,
        UNINSTALL,
        REPAIR
    }

    private enum ActionType {
        INSTALL,
        REPAIR,
        UNINSTALL
    }

    private record InstallerState(Path installDir) {
        boolean isInstalled() {
            return installDir != null && Files.exists(installDir);
        }
    }

    private static final class InstallerFrame extends JFrame {
        private final CardLayout cardLayout = new CardLayout();
        private final JPanel cards = new JPanel(cardLayout);
        private final JButton backButton = new JButton("Wstecz");
        private final JButton nextButton = new JButton("Dalej");
        private final JButton cancelButton = new JButton("Anuluj");
        private final JCheckBox shortcutCheck = new JCheckBox("Utwórz skrót na pulpicie", true);
        private final JLabel pathValueLabel = new JLabel();
        private final JProgressBar progressBar = new JProgressBar();
        private final JLabel progressLabel = new JLabel("Trwa instalacja...");
        private final JLabel finishedLabel = new JLabel("Operacja została pomyślnie zakończona.");
        private final JRadioButton repairRadio = new JRadioButton("Napraw instalację (reinstalacja)", true);
        private final JRadioButton uninstallRadio = new JRadioButton("Odinstaluj panel z tego komputera");
        private final InstallerState initialState;
        private Step currentStep = Step.WELCOME;
        private Path selectedDirectory;

        private InstallerFrame(InstallerState state) {
            super("Instalator panelu RemoteAccesor");
            this.initialState = state;
            setDefaultCloseOperation(WindowConstants.DO_NOTHING_ON_CLOSE);
            setLayout(new BorderLayout(12, 12));
            getRootPane().setBorder(BorderFactory.createEmptyBorder(12, 12, 12, 12));
            Image logo = LauncherUi.loadLogoImage();
            if (logo != null) {
                setIconImage(logo);
            }

            this.selectedDirectory = state.isInstalled() ? state.installDir() : resolveDefaultInstallDir();

            cards.add(buildWelcomePanel(state), Step.WELCOME.name());
            cards.add(buildInstallOptionsPanel(), Step.INSTALL_OPTIONS.name());
            cards.add(buildMaintenancePanel(state), Step.MAINTENANCE_OPTIONS.name());
            cards.add(buildProgressPanel(), Step.PROGRESS.name());
            cards.add(buildFinishedPanel(), Step.FINISHED.name());

            add(cards, BorderLayout.CENTER);
            add(buildFooter(state), BorderLayout.SOUTH);

            setMinimumSize(new Dimension(560, 320));
            pack();
            updateNavigationButtons(state);

            addWindowListener(new WindowAdapter() {
                @Override
                public void windowClosing(WindowEvent e) {
                    if (currentStep == Step.PROGRESS) {
                        return;
                    }
                    dispose();
                }
            });
        }

        private JPanel buildWelcomePanel(InstallerState state) {
            JPanel panel = new JPanel(new BorderLayout(12, 12));
            JLabel title = new JLabel("Witamy w instalatorze panelu RemoteAccesor");
            title.setFont(title.getFont().deriveFont(Font.BOLD, title.getFont().getSize() + 2f));
            panel.add(title, BorderLayout.NORTH);

            StringBuilder description = new StringBuilder();
            description.append("Ten kreator pomoże Ci ");
            if (state.isInstalled()) {
                description.append("naprawić lub odinstalować ");
            } else {
                description.append("zainstalować ");
            }
            description.append("panel administracyjny RemoteAccesor na Twoim komputerze.");

            JLabel body = new JLabel("<html><p style='width:420px;'>" + escapeHtml(description.toString()) + "</p></html>");
            panel.add(body, BorderLayout.CENTER);
            return panel;
        }

        private JPanel buildInstallOptionsPanel() {
            JPanel panel = new JPanel(new BorderLayout(8, 8));

            JLabel info = new JLabel("Panel zostanie zainstalowany w poniższej lokalizacji.");
            panel.add(info, BorderLayout.NORTH);

            JPanel center = new JPanel(new BorderLayout(8, 8));
            JLabel label = new JLabel("Folder docelowy:");
            center.add(label, BorderLayout.WEST);
            updatePathLabel();
            center.add(pathValueLabel, BorderLayout.CENTER);

            JButton changeButton = new JButton("Zmień...");
            changeButton.addActionListener(e -> onChangeDirectory());
            center.add(changeButton, BorderLayout.EAST);

            panel.add(center, BorderLayout.CENTER);

            JPanel options = new JPanel(new FlowLayout(FlowLayout.LEFT));
            options.add(shortcutCheck);
            panel.add(options, BorderLayout.SOUTH);
            return panel;
        }

        private JPanel buildMaintenancePanel(InstallerState state) {
            JPanel panel = new JPanel(new BorderLayout(8, 8));
            JLabel info = new JLabel("<html><p style='width:420px;'>Panel jest już zainstalowany w: "
                    + escapeHtml(state.installDir() != null ? state.installDir().toString() : "brak informacji")
                    + "</p></html>");
            panel.add(new JLabel("<html><p style='width:420px;'>Wybierz czynność, którą chcesz wykonać.</p></html>"), BorderLayout.NORTH);

            JPanel options = new JPanel(new BorderLayout());
            ButtonGroup group = new ButtonGroup();
            group.add(repairRadio);
            group.add(uninstallRadio);

            JPanel radios = new JPanel(new BorderLayout(0, 6));
            radios.add(repairRadio, BorderLayout.NORTH);
            radios.add(uninstallRadio, BorderLayout.CENTER);

            panel.add(info, BorderLayout.CENTER);
            panel.add(radios, BorderLayout.SOUTH);
            return panel;
        }

        private JPanel buildProgressPanel() {
            JPanel panel = new JPanel(new BorderLayout(8, 8));
            progressBar.setIndeterminate(true);
            panel.add(progressLabel, BorderLayout.NORTH);
            panel.add(progressBar, BorderLayout.CENTER);
            return panel;
        }

        private JPanel buildFinishedPanel() {
            JPanel panel = new JPanel(new BorderLayout(8, 8));
            finishedLabel.setFont(finishedLabel.getFont().deriveFont(Font.BOLD));
            panel.add(finishedLabel, BorderLayout.NORTH);
            panel.add(new JLabel("Możesz zamknąć instalator, klikając przycisk \"Zakończ\"."), BorderLayout.CENTER);
            return panel;
        }

        private JPanel buildFooter(InstallerState state) {
            JPanel footer = new JPanel(new BorderLayout());
            JPanel buttons = new JPanel(new FlowLayout(FlowLayout.RIGHT));

            backButton.addActionListener(e -> onBack(state));
            nextButton.addActionListener(e -> onNext(state));
            cancelButton.addActionListener(e -> onCancel());

            buttons.add(backButton);
            buttons.add(nextButton);
            buttons.add(cancelButton);
            footer.add(buttons, BorderLayout.EAST);
            return footer;
        }

        private void onBack(InstallerState state) {
            if (currentStep == Step.INSTALL_OPTIONS || currentStep == Step.MAINTENANCE_OPTIONS) {
                showStep(Step.WELCOME, state);
            }
        }

        private void onNext(InstallerState state) {
            switch (currentStep) {
                case WELCOME -> {
                    if (state.isInstalled()) {
                        showStep(Step.MAINTENANCE_OPTIONS, state);
                    } else {
                        showStep(Step.INSTALL_OPTIONS, state);
                    }
                }
                case INSTALL_OPTIONS -> startAction(ActionType.INSTALL, state);
                case MAINTENANCE_OPTIONS -> startAction(uninstallRadio.isSelected() ? ActionType.UNINSTALL : ActionType.REPAIR, state);
                case FINISHED -> dispose();
                default -> {
                }
            }
        }

        private void onCancel() {
            if (currentStep == Step.PROGRESS) {
                return;
            }
            dispose();
        }

        private void onChangeDirectory() {
            Path chosen = chooseDirectory(this, selectedDirectory);
            if (chosen != null) {
                selectedDirectory = chosen;
                updatePathLabel();
            }
        }

        private void updatePathLabel() {
            pathValueLabel.setText("<html><span style='font-family:monospace;'>" + escapeHtml(selectedDirectory.toString()) + "</span></html>");
        }

        private void showStep(Step step, InstallerState state) {
            currentStep = step;
            cardLayout.show(cards, step.name());
            updateNavigationButtons(state);
        }

        private void updateNavigationButtons(InstallerState state) {
            switch (currentStep) {
                case WELCOME -> {
                    backButton.setEnabled(false);
                    nextButton.setText("Dalej");
                    cancelButton.setEnabled(true);
                }
                case INSTALL_OPTIONS, MAINTENANCE_OPTIONS -> {
                    backButton.setEnabled(true);
                    nextButton.setText(currentStep == Step.INSTALL_OPTIONS ? "Instaluj" : "Dalej");
                    cancelButton.setEnabled(true);
                }
                case PROGRESS -> {
                    backButton.setEnabled(false);
                    nextButton.setEnabled(false);
                    cancelButton.setEnabled(false);
                }
                case FINISHED -> {
                    backButton.setEnabled(false);
                    nextButton.setEnabled(true);
                    nextButton.setText("Zakończ");
                    cancelButton.setEnabled(false);
                }
            }
            nextButton.setEnabled(currentStep != Step.PROGRESS);
        }

        private void startAction(ActionType action, InstallerState state) {
            showStep(Step.PROGRESS, state);
            if (action == ActionType.UNINSTALL) {
                progressLabel.setText("Trwa odinstalowywanie panelu...");
            } else if (action == ActionType.REPAIR) {
                progressLabel.setText("Trwa naprawa instalacji panelu...");
            } else {
                progressLabel.setText("Trwa instalacja panelu...");
            }

            progressBar.setIndeterminate(true);
            new Thread(() -> {
                Exception failure = null;
                try {
                    if (action == ActionType.UNINSTALL) {
                        performUninstall(state);
                    } else {
                        performInstallation(selectedDirectory, shortcutCheck.isSelected(), action == ActionType.REPAIR);
                    }
                } catch (Exception ex) {
                    failure = ex;
                }
                Exception finalFailure = failure;
                SwingUtilities.invokeLater(() -> onActionCompleted(finalFailure, action));
            }, "remoteaccesor-panel-installer").start();
        }

        private void onActionCompleted(Exception failure, ActionType action) {
            if (failure != null) {
                JOptionPane.showMessageDialog(this, "Operacja nie powiodła się: " + failure.getMessage(), "RemoteAccesor", JOptionPane.ERROR_MESSAGE);
                showStep(initialState.isInstalled() ? Step.MAINTENANCE_OPTIONS : Step.INSTALL_OPTIONS, initialState);
                return;
            }
            if (action == ActionType.UNINSTALL) {
                progressLabel.setText("Panel został pomyślnie odinstalowany.");
                finishedLabel.setText("Panel został pomyślnie odinstalowany.");
            } else if (action == ActionType.REPAIR) {
                progressLabel.setText("Instalacja została naprawiona.");
                finishedLabel.setText("Instalacja została naprawiona.");
            } else {
                progressLabel.setText("Panel został zainstalowany w wybranym folderze.");
                finishedLabel.setText("Panel został zainstalowany w wybranym folderze.");
            }
            showStep(Step.FINISHED, initialState);
        }
    }

    private enum Step {
        WELCOME,
        INSTALL_OPTIONS,
        MAINTENANCE_OPTIONS,
        PROGRESS,
        FINISHED
    }

    private static Path chooseDirectory(Component parent, Path current) {
        JFileChooser chooser = new JFileChooser();
        chooser.setDialogTitle("Wybierz folder instalacji");
        chooser.setFileSelectionMode(JFileChooser.DIRECTORIES_ONLY);
        if (current != null && Files.exists(current)) {
            chooser.setCurrentDirectory(current.toFile());
        }
        int result = chooser.showOpenDialog(parent);
        if (result == JFileChooser.APPROVE_OPTION) {
            return chooser.getSelectedFile().toPath();
        }
        return null;
    }

    private static String escapeHtml(String text) {
        return text.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;");
    }

    private static final class OutputStreamHolder extends java.io.OutputStream {
        private static final OutputStreamHolder NULL = new OutputStreamHolder();

        @Override
        public void write(int b) {
            // Discard output from the reg.exe process.
        }
    }
}

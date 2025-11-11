package pl.tomekf1846.remote.installer;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import pl.tomekf1846.remote.common.ModuleDescriptor;
import pl.tomekf1846.remote.common.RuntimeConfig;

import javax.swing.JButton;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.JProgressBar;
import javax.swing.SwingUtilities;
import java.awt.BorderLayout;
import java.awt.FlowLayout;
import java.nio.file.Path;
import java.time.Duration;
import java.util.Objects;

public final class InstallerApplication {
    private static final Logger LOGGER = LoggerFactory.getLogger(InstallerApplication.class);
    private static final ModuleDescriptor DESCRIPTOR = new ModuleDescriptor(
        "Installer", resolveVersion(), "Installs and repairs Remote Accessor components.");

    private InstallerApplication() {
    }

    public static void main(String[] args) {
        LOGGER.info("Launching {} {}", DESCRIPTOR.name(), DESCRIPTOR.version());
        RuntimeConfig config = RuntimeConfig.builder()
            .environment("installer")
            .workDirectory(Path.of(System.getProperty("user.dir")))
            .heartbeatInterval(Duration.ofSeconds(4))
            .build();
        LOGGER.debug("Installer config: {}", config);
        SwingUtilities.invokeLater(InstallerApplication::showInstaller);
    }

    private static void showInstaller() {
        JFrame frame = new JFrame("Remote Accessor Installer");
        frame.setDefaultCloseOperation(JFrame.EXIT_ON_CLOSE);
        frame.setLayout(new BorderLayout());

        JPanel top = new JPanel(new FlowLayout(FlowLayout.LEFT));
        top.add(new JLabel("Remote Accessor Installer"));
        top.add(new JLabel("Version: " + DESCRIPTOR.version()));

        JProgressBar progressBar = new JProgressBar(0, 100);
        progressBar.setValue(0);
        progressBar.setStringPainted(true);

        JButton installButton = new JButton("Install");
        installButton.addActionListener(event -> {
            LOGGER.info("Installing agent and panel components");
            progressBar.setValue(100);
        });

        JButton repairButton = new JButton("Repair");
        repairButton.addActionListener(event -> {
            LOGGER.info("Repairing installation");
            progressBar.setValue(60);
        });

        JPanel actions = new JPanel(new FlowLayout(FlowLayout.CENTER));
        actions.add(installButton);
        actions.add(repairButton);

        frame.add(top, BorderLayout.NORTH);
        frame.add(progressBar, BorderLayout.CENTER);
        frame.add(actions, BorderLayout.SOUTH);

        frame.pack();
        frame.setLocationRelativeTo(null);
        frame.setVisible(true);
    }

    private static String resolveVersion() {
        return Objects.requireNonNullElse(InstallerApplication.class.getPackage().getImplementationVersion(), "${project.version}");
    }

    public static ModuleDescriptor descriptor() {
        return DESCRIPTOR;
    }
}

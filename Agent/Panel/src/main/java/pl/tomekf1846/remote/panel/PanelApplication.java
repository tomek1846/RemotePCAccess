package pl.tomekf1846.remote.panel;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import pl.tomekf1846.remote.common.ModuleDescriptor;
import pl.tomekf1846.remote.common.RuntimeConfig;

import javax.swing.JButton;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.SwingUtilities;
import java.awt.BorderLayout;
import java.awt.FlowLayout;
import java.nio.file.Path;
import java.time.Duration;
import java.util.Objects;

public final class PanelApplication {
    private static final Logger LOGGER = LoggerFactory.getLogger(PanelApplication.class);
    private static final ModuleDescriptor DESCRIPTOR = new ModuleDescriptor(
        "Panel", resolveVersion(), "Operator console used to manage remote agents.");

    private PanelApplication() {
    }

    public static void main(String[] args) {
        LOGGER.info("Starting {} {}", DESCRIPTOR.name(), DESCRIPTOR.version());
        RuntimeConfig config = RuntimeConfig.builder()
            .environment("console")
            .workDirectory(Path.of(System.getProperty("user.dir")))
            .heartbeatInterval(Duration.ofSeconds(2))
            .build();
        LOGGER.debug("Panel runtime configuration: {}", config);
        SwingUtilities.invokeLater(PanelApplication::showFrame);
    }

    private static void showFrame() {
        JFrame frame = new JFrame("Remote Accessor Panel");
        frame.setDefaultCloseOperation(JFrame.EXIT_ON_CLOSE);

        JPanel header = new JPanel(new BorderLayout());
        header.add(new JLabel("Remote Accessor Panel"), BorderLayout.NORTH);
        header.add(new JLabel("Version: " + DESCRIPTOR.version()), BorderLayout.SOUTH);

        JPanel content = new JPanel(new FlowLayout(FlowLayout.CENTER));
        JButton refreshButton = new JButton("Refresh agents");
        refreshButton.addActionListener(event -> LOGGER.info("Refreshing agent list"));
        JButton connectButton = new JButton("Connect");
        connectButton.addActionListener(event -> LOGGER.info("Attempting to connect to the selected agent"));
        content.add(refreshButton);
        content.add(connectButton);

        frame.add(header, BorderLayout.NORTH);
        frame.add(content, BorderLayout.CENTER);

        frame.pack();
        frame.setLocationRelativeTo(null);
        frame.setVisible(true);
    }

    private static String resolveVersion() {
        return Objects.requireNonNullElse(PanelApplication.class.getPackage().getImplementationVersion(), "${project.version}");
    }

    public static ModuleDescriptor descriptor() {
        return DESCRIPTOR;
    }
}

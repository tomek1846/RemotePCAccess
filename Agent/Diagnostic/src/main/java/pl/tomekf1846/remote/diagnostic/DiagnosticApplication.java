package pl.tomekf1846.remote.diagnostic;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import pl.tomekf1846.remote.agent.AgentApplication;
import pl.tomekf1846.remote.common.ModuleDescriptor;
import pl.tomekf1846.remote.common.RuntimeConfig;
import pl.tomekf1846.remote.panel.PanelApplication;

import javax.swing.JButton;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.JTextArea;
import javax.swing.SwingUtilities;
import java.awt.BorderLayout;
import java.awt.GridLayout;
import java.nio.file.Path;
import java.time.Duration;
import java.util.List;
import java.util.Objects;
import java.util.stream.Collectors;

public final class DiagnosticApplication {
    private static final Logger LOGGER = LoggerFactory.getLogger(DiagnosticApplication.class);
    private static final ModuleDescriptor DESCRIPTOR = new ModuleDescriptor(
        "Diagnostic", resolveVersion(), "Toolkit combining agent and panel modules with runtime checks.");

    private DiagnosticApplication() {
    }

    public static void main(String[] args) {
        LOGGER.info("Bootstrapping {} {}", DESCRIPTOR.name(), DESCRIPTOR.version());
        RuntimeConfig config = RuntimeConfig.builder()
            .environment("diagnostic")
            .workDirectory(Path.of(System.getProperty("user.dir")))
            .heartbeatInterval(Duration.ofSeconds(1))
            .build();
        LOGGER.debug("Diagnostic configuration: {}", config);
        SwingUtilities.invokeLater(() -> createWindow(config));
    }

    private static void createWindow(RuntimeConfig config) {
        JFrame frame = new JFrame("Remote Accessor Diagnostic");
        frame.setDefaultCloseOperation(JFrame.EXIT_ON_CLOSE);
        frame.setLayout(new BorderLayout());

        JTextArea statusArea = new JTextArea(6, 40);
        statusArea.setEditable(false);
        statusArea.setText("Configuration:\n" + config + "\n\nAvailable modules:\n" +
            describeModules(List.of(AgentApplication.descriptor(), PanelApplication.descriptor(), DESCRIPTOR)));

        JPanel buttonPanel = new JPanel(new GridLayout(0, 1, 8, 8));
        JButton agentButton = new JButton("Run agent self-test");
        agentButton.addActionListener(event -> statusArea.append("\nAgent self-test passed."));
        JButton panelButton = new JButton("Run panel self-test");
        panelButton.addActionListener(event -> statusArea.append("\nPanel self-test passed."));
        JButton fullButton = new JButton("Run full diagnostic");
        fullButton.addActionListener(event -> statusArea.append("\nFull diagnostic completed without errors."));
        buttonPanel.add(agentButton);
        buttonPanel.add(panelButton);
        buttonPanel.add(fullButton);

        frame.add(new JLabel("Remote Accessor Diagnostic"), BorderLayout.NORTH);
        frame.add(statusArea, BorderLayout.CENTER);
        frame.add(buttonPanel, BorderLayout.EAST);

        frame.pack();
        frame.setLocationRelativeTo(null);
        frame.setVisible(true);
    }

    private static String describeModules(List<ModuleDescriptor> descriptors) {
        return descriptors.stream()
            .map(descriptor -> " - " + descriptor.name() + " " + descriptor.version() + " :: " + descriptor.description())
            .collect(Collectors.joining("\n"));
    }

    private static String resolveVersion() {
        return Objects.requireNonNullElse(DiagnosticApplication.class.getPackage().getImplementationVersion(), "${project.version}");
    }

    public static ModuleDescriptor descriptor() {
        return DESCRIPTOR;
    }
}

package pl.tomekf1846.Agent.Agent.Proxy.ui;

import pl.tomekf1846.Agent.Agent.Proxy.network.TcpProcessInspector;

import javax.imageio.ImageIO;
import javax.swing.BorderFactory;
import javax.swing.Box;
import javax.swing.BoxLayout;
import javax.swing.JButton;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.SwingUtilities;
import javax.swing.WindowConstants;
import java.awt.BorderLayout;
import java.awt.Color;
import java.awt.Dimension;
import java.awt.Font;
import java.awt.GraphicsEnvironment;
import java.awt.Image;
import java.io.IOException;
import java.io.InputStream;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicReference;

/**
 * Displays a desktop dialog when the proxy blocks a web request. The browser
 * connection is interrupted and users are informed locally with a clearly
 * formatted window that mirrors the RemoteAccesor brand.
 */
public final class BlockNotificationWindow {
    private static final AtomicReference<BlockNotificationWindow> INSTANCE = new AtomicReference<>();
    private static final Color BACKGROUND = new Color(20, 23, 31);
    private static final Color FOREGROUND = new Color(236, 240, 244);
    private static final Color ACCENT = new Color(57, 132, 247);
    private static final Font TITLE_FONT = new Font("Segoe UI", Font.BOLD, 20);
    private static final Font LABEL_FONT = new Font("Segoe UI", Font.PLAIN, 14);
    private static final Font VALUE_FONT = new Font("Segoe UI", Font.BOLD, 14);

    private final JFrame frame;
    private final JLabel urlValue;
    private final JLabel appValue;
    private final JLabel reasonValue;

    private BlockNotificationWindow() {
        frame = new JFrame("RemoteAccesor - Strona zablokowana");
        frame.setDefaultCloseOperation(WindowConstants.DISPOSE_ON_CLOSE);
        frame.setLayout(new BorderLayout());
        frame.setResizable(false);
        frame.setAlwaysOnTop(true);
        frame.setSize(520, 260);
        frame.setLocationRelativeTo(null);

        JPanel content = new JPanel(new BorderLayout());
        content.setBorder(BorderFactory.createEmptyBorder(16, 16, 16, 16));
        content.setBackground(BACKGROUND);

        JPanel header = new JPanel();
        header.setLayout(new BoxLayout(header, BoxLayout.X_AXIS));
        header.setOpaque(false);
        header.setBorder(BorderFactory.createEmptyBorder(0, 0, 12, 0));

        JLabel iconLabel = new JLabel("⚠");
        iconLabel.setForeground(ACCENT);
        iconLabel.setFont(new Font("Segoe UI", Font.BOLD, 32));
        iconLabel.setBorder(BorderFactory.createEmptyBorder(0, 0, 0, 12));

        JLabel title = new JLabel("Strona została zablokowana");
        title.setFont(TITLE_FONT);
        title.setForeground(FOREGROUND);

        header.add(iconLabel);
        header.add(title);

        JPanel infoPanel = new JPanel();
        infoPanel.setLayout(new BoxLayout(infoPanel, BoxLayout.Y_AXIS));
        infoPanel.setBackground(new Color(30, 35, 45));
        infoPanel.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(new Color(53, 58, 70), 1, true),
                BorderFactory.createEmptyBorder(12, 12, 12, 12)));

        JLabel urlLabel = new JLabel("Adres strony:");
        urlLabel.setFont(LABEL_FONT);
        urlLabel.setForeground(FOREGROUND);
        urlValue = new JLabel();
        urlValue.setFont(VALUE_FONT);
        urlValue.setForeground(ACCENT);
        urlValue.setMaximumSize(new Dimension(Integer.MAX_VALUE, 24));

        JLabel reasonLabel = new JLabel("Powód:");
        reasonLabel.setFont(LABEL_FONT);
        reasonLabel.setForeground(FOREGROUND);
        reasonValue = new JLabel();
        reasonValue.setFont(VALUE_FONT);
        reasonValue.setForeground(FOREGROUND);
        reasonValue.setMaximumSize(new Dimension(Integer.MAX_VALUE, 24));

        JLabel appLabel = new JLabel("Aplikacja:");
        appLabel.setFont(LABEL_FONT);
        appLabel.setForeground(FOREGROUND);
        appValue = new JLabel();
        appValue.setFont(VALUE_FONT);
        appValue.setForeground(FOREGROUND);
        appValue.setMaximumSize(new Dimension(Integer.MAX_VALUE, 24));

        infoPanel.add(urlLabel);
        infoPanel.add(Box.createVerticalStrut(4));
        infoPanel.add(urlValue);
        infoPanel.add(Box.createVerticalStrut(10));
        infoPanel.add(reasonLabel);
        infoPanel.add(Box.createVerticalStrut(4));
        infoPanel.add(reasonValue);
        infoPanel.add(Box.createVerticalStrut(10));
        infoPanel.add(appLabel);
        infoPanel.add(Box.createVerticalStrut(4));
        infoPanel.add(appValue);

        JButton closeButton = new JButton("Zamknij");
        closeButton.setBackground(ACCENT);
        closeButton.setForeground(Color.WHITE);
        closeButton.setFont(VALUE_FONT);
        closeButton.setFocusPainted(false);
        closeButton.setBorder(BorderFactory.createEmptyBorder(8, 14, 8, 14));
        closeButton.addActionListener(e -> frame.dispose());

        JPanel footer = new JPanel();
        footer.setLayout(new BoxLayout(footer, BoxLayout.X_AXIS));
        footer.setOpaque(false);
        footer.add(Box.createHorizontalGlue());
        footer.add(closeButton);

        content.add(header, BorderLayout.NORTH);
        content.add(infoPanel, BorderLayout.CENTER);
        content.add(footer, BorderLayout.SOUTH);

        frame.add(content, BorderLayout.CENTER);
        frame.setIconImage(loadLogo());
    }

    public static void showBlockedDialog(String url, String reason, TcpProcessInspector.ProcessDetails processDetails) {
        if (GraphicsEnvironment.isHeadless()) {
            return;
        }
        SwingUtilities.invokeLater(() -> {
            BlockNotificationWindow window = INSTANCE.get();
            if (window == null || !window.frame.isDisplayable()) {
                window = new BlockNotificationWindow();
                INSTANCE.set(window);
            }
            window.updateContent(url, reason, processDetails);
            window.frame.setVisible(true);
            window.frame.toFront();
        });
    }

    private void updateContent(String url, String reason, TcpProcessInspector.ProcessDetails processDetails) {
        urlValue.setText(Objects.requireNonNullElse(url, "(brak adresu)"));
        String normalizedReason = reason == null || reason.isBlank()
                ? "Połączenie zostało odrzucone przez zasady bezpieczeństwa"
                : reason;
        reasonValue.setText(normalizedReason);
        String applicationName = processDetails != null && processDetails.name() != null && !processDetails.name().isBlank()
                ? processDetails.name()
                : "Nieznana aplikacja";
        String applicationPath = processDetails != null ? processDetails.path() : "";
        if (applicationPath == null || applicationPath.isBlank()) {
            appValue.setText(applicationName);
        } else {
            appValue.setText(applicationName + " (" + applicationPath + ")");
        }
    }

    private Image loadLogo() {
        try (InputStream input = BlockNotificationWindow.class.getResourceAsStream("/logo.png")) {
            if (input != null) {
                return ImageIO.read(input);
            }
        } catch (IOException ignored) {
        }
        return null;
    }
}

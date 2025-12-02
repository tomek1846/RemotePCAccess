package pl.tomekf1846.Agent.Agent.Proxy.ui;

import com.sun.jna.platform.win32.Advapi32;
import com.sun.jna.platform.win32.Kernel32;
import com.sun.jna.platform.win32.WinBase;
import com.sun.jna.platform.win32.WinNT;
import pl.tomekf1846.Agent.Agent.Proxy.FilterMode;
import pl.tomekf1846.Agent.Agent.Proxy.network.TcpProcessInspector;

import javax.imageio.ImageIO;
import javax.swing.BorderFactory;
import javax.swing.Box;
import javax.swing.BoxLayout;
import javax.swing.JButton;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JOptionPane;
import javax.swing.JPanel;
import javax.swing.JPasswordField;
import javax.swing.SwingUtilities;
import javax.swing.Timer;
import javax.swing.WindowConstants;
import java.awt.BasicStroke;
import java.awt.BorderLayout;
import java.awt.Color;
import java.awt.Dimension;
import java.awt.Font;
import java.awt.FontMetrics;
import java.awt.GradientPaint;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.GraphicsEnvironment;
import java.awt.Image;
import java.awt.RenderingHints;
import java.awt.geom.Ellipse2D;
import java.io.IOException;
import java.io.InputStream;
import java.time.LocalDateTime;
import java.time.format.DateTimeFormatter;
import java.util.Arrays;
import java.util.Locale;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicReference;

/**
 * Displays a desktop dialog when the proxy blocks a web request. The browser
 * connection is interrupted and users are informed locally with a clearly
 * formatted window that mirrors the RemoteAccesor brand.
 */
public final class BlockNotificationWindow {
    private static final AtomicReference<BlockNotificationWindow> INSTANCE = new AtomicReference<>();
    private static final Color BACKGROUND = new Color(11, 16, 26);
    private static final Color CARD = new Color(24, 30, 43);
    private static final Color FOREGROUND = new Color(236, 240, 244);
    private static final Color MUTED = new Color(169, 176, 189);
    private static final Color ACCENT = new Color(255, 92, 92);
    private static final Color ACCENT_DARK = new Color(213, 47, 47);
    private static final Font TITLE_FONT = new Font("Segoe UI", Font.BOLD, 22);
    private static final Font LABEL_FONT = new Font("Segoe UI", Font.PLAIN, 14);
    private static final Font VALUE_FONT = new Font("Segoe UI", Font.BOLD, 15);
    private static final DateTimeFormatter DATE_FORMATTER = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");

    private final JFrame frame;
    private final JLabel urlValue;
    private final JLabel appValue;
    private final JLabel reasonValue;
    private final JLabel modeValue;
    private final JLabel userValue;
    private final JLabel timeValue;

    private BlockNotificationWindow() {
        frame = new JFrame();
        frame.setUndecorated(true);
        frame.setDefaultCloseOperation(WindowConstants.DISPOSE_ON_CLOSE);
        frame.setLayout(new BorderLayout());
        frame.setAlwaysOnTop(true);
        frame.setBackground(new Color(0, 0, 0, 0));

        JPanel content = new JPanel(new BorderLayout(22, 0));
        content.setBackground(BACKGROUND);
        content.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(ACCENT, 2, true),
                BorderFactory.createEmptyBorder(22, 24, 22, 24)));

        StopSignPanel stopSignPanel = new StopSignPanel();
        content.add(stopSignPanel, BorderLayout.WEST);

        JPanel details = new JPanel();
        details.setOpaque(false);
        details.setLayout(new BoxLayout(details, BoxLayout.Y_AXIS));
        details.setBorder(BorderFactory.createEmptyBorder(6, 12, 6, 0));

        JLabel title = new JLabel("Połączenie zostało zablokowane");
        title.setFont(TITLE_FONT);
        title.setForeground(FOREGROUND);

        JLabel subtitle = new JLabel("Dostęp do strony został zatrzymany. Zdarzenie zapisano w dzienniku.");
        subtitle.setFont(LABEL_FONT);
        subtitle.setForeground(MUTED);

        JPanel infoCard = new JPanel();
        infoCard.setLayout(new BoxLayout(infoCard, BoxLayout.Y_AXIS));
        infoCard.setBackground(CARD);
        infoCard.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(new Color(52, 60, 76), 1, true),
                BorderFactory.createEmptyBorder(14, 14, 14, 14)));

        urlValue = createValueLabel();
        reasonValue = createValueLabel();
        appValue = createValueLabel();
        modeValue = createValueLabel();
        userValue = createValueLabel();
        timeValue = createValueLabel();

        infoCard.add(createRow("Adres strony", urlValue));
        infoCard.add(Box.createVerticalStrut(10));
        infoCard.add(createRow("Powód blokady", reasonValue));
        infoCard.add(Box.createVerticalStrut(10));
        infoCard.add(createRow("Aplikacja", appValue));
        infoCard.add(Box.createVerticalStrut(10));
        infoCard.add(createRow("Tryb", modeValue));
        infoCard.add(Box.createVerticalStrut(10));
        infoCard.add(createRow("Użytkownik", userValue));
        infoCard.add(Box.createVerticalStrut(10));
        infoCard.add(createRow("Czas", timeValue));

        JPanel buttonRow = new JPanel();
        buttonRow.setOpaque(false);
        buttonRow.setLayout(new BoxLayout(buttonRow, BoxLayout.X_AXIS));
        buttonRow.setBorder(BorderFactory.createEmptyBorder(16, 0, 0, 0));

        JButton adminButton = buildButton("Dostęp administratora", true);
        adminButton.addActionListener(e -> requestAdminAccess());
        JButton closeButton = buildButton("Zamknij", false);
        closeButton.addActionListener(e -> frame.dispose());

        buttonRow.add(adminButton);
        buttonRow.add(Box.createHorizontalStrut(12));
        buttonRow.add(closeButton);
        buttonRow.add(Box.createHorizontalGlue());

        details.add(title);
        details.add(Box.createVerticalStrut(6));
        details.add(subtitle);
        details.add(Box.createVerticalStrut(12));
        details.add(infoCard);
        details.add(buttonRow);

        content.add(details, BorderLayout.CENTER);

        frame.add(content, BorderLayout.CENTER);
        frame.setSize(820, 360);
        frame.setLocationRelativeTo(null);
        frame.setIconImage(loadLogo());
    }

    public static void showBlockedDialog(String url, String reason, FilterMode mode,
            TcpProcessInspector.ProcessDetails processDetails, String userName) {
        if (GraphicsEnvironment.isHeadless()) {
            return;
        }
        SwingUtilities.invokeLater(() -> {
            BlockNotificationWindow window = INSTANCE.get();
            if (window == null || !window.frame.isDisplayable()) {
                window = new BlockNotificationWindow();
                INSTANCE.set(window);
            }
            window.updateContent(url, reason, mode, processDetails, userName);
            window.frame.setVisible(true);
            window.frame.toFront();
        });
    }

    private void updateContent(String url, String reason, FilterMode mode,
            TcpProcessInspector.ProcessDetails processDetails, String userName) {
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

        modeValue.setText(mode != null ? mode.displayName() : "Tryb nieznany");
        userValue.setText(userName != null && !userName.isBlank() ? userName : "(nieznany użytkownik)");
        timeValue.setText(LocalDateTime.now().format(DATE_FORMATTER));
    }

    private JPanel createRow(String labelText, JLabel valueLabel) {
        JPanel row = new JPanel(new BorderLayout());
        row.setOpaque(false);

        JLabel label = new JLabel(labelText);
        label.setFont(LABEL_FONT);
        label.setForeground(MUTED);

        row.add(label, BorderLayout.NORTH);
        row.add(valueLabel, BorderLayout.CENTER);
        return row;
    }

    private JLabel createValueLabel() {
        JLabel label = new JLabel();
        label.setFont(VALUE_FONT);
        label.setForeground(FOREGROUND);
        label.setMaximumSize(new Dimension(Integer.MAX_VALUE, 28));
        return label;
    }

    private JButton buildButton(String text, boolean primary) {
        JButton button = new JButton(text);
        button.setFont(VALUE_FONT);
        button.setFocusPainted(false);
        button.setBorder(BorderFactory.createEmptyBorder(10, 16, 10, 16));
        if (primary) {
            button.setBackground(ACCENT);
            button.setForeground(Color.WHITE);
        } else {
            button.setBackground(new Color(43, 51, 68));
            button.setForeground(FOREGROUND);
        }
        return button;
    }

    private void requestAdminAccess() {
        JPasswordField passwordField = new JPasswordField();
        int choice = JOptionPane.showConfirmDialog(frame, passwordField, "Podaj hasło administratora",
                JOptionPane.OK_CANCEL_OPTION, JOptionPane.PLAIN_MESSAGE);
        if (choice == JOptionPane.OK_OPTION) {
            char[] raw = passwordField.getPassword();
            boolean granted = validateSystemPassword(new String(raw));
            Arrays.fill(raw, '\0');
            if (granted) {
                JOptionPane.showMessageDialog(frame, "Dostęp administratora przyznany.",
                        "Zweryfikowano", JOptionPane.INFORMATION_MESSAGE);
                frame.dispose();
            } else {
                JOptionPane.showMessageDialog(frame, "Błędne hasło lub brak uprawnień.",
                        "Odmowa", JOptionPane.ERROR_MESSAGE);
            }
        }
    }

    private static boolean validateSystemPassword(String password) {
        if (password == null || password.isBlank()) {
            return false;
        }
        String os = System.getProperty("os.name", "").toLowerCase(Locale.ROOT);
        if (!os.contains("windows")) {
            return false;
        }
        String username = System.getProperty("user.name", "");
        String domain = System.getenv("USERDOMAIN");
        WinNT.HANDLEByReference userHandle = new WinNT.HANDLEByReference();
        boolean success = Advapi32.INSTANCE.LogonUser(username, domain, password,
                WinBase.LOGON32_LOGON_INTERACTIVE, WinBase.LOGON32_PROVIDER_DEFAULT, userHandle);
        if (success && userHandle.getValue() != null) {
            Kernel32.INSTANCE.CloseHandle(userHandle.getValue());
            return true;
        }
        return false;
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

    private static final class StopSignPanel extends JPanel {
        private static final int PREFERRED_SIZE = 240;
        private static final Font STOP_FONT = new Font("Segoe UI Black", Font.BOLD, 72);
        private double pulsePhase = 0.0;

        StopSignPanel() {
            setPreferredSize(new Dimension(PREFERRED_SIZE, PREFERRED_SIZE));
            setOpaque(false);
            Timer timer = new Timer(32, e -> {
                pulsePhase += 0.08;
                repaint();
            });
            timer.start();
        }

        @Override
        protected void paintComponent(Graphics g) {
            super.paintComponent(g);
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);

            int size = Math.min(getWidth(), getHeight());
            double scale = 1 + 0.06 * Math.sin(pulsePhase);
            int signSize = (int) (size * 0.78 * scale);
            int centerX = getWidth() / 2;
            int centerY = getHeight() / 2;
            int radius = signSize / 2;

            g2.setPaint(new GradientPaint(0, 0, new Color(255, 117, 117, 90), getWidth(), getHeight(),
                    new Color(255, 117, 117, 10)));
            int glowSize = (int) (signSize * 1.4);
            g2.fill(new Ellipse2D.Double(centerX - glowSize / 2.0, centerY - glowSize / 2.0, glowSize, glowSize));

            int[] x = new int[8];
            int[] y = new int[8];
            for (int i = 0; i < 8; i++) {
                double angle = Math.toRadians(22.5 + i * 45);
                x[i] = centerX + (int) (radius * Math.cos(angle));
                y[i] = centerY + (int) (radius * Math.sin(angle));
            }

            g2.setColor(ACCENT);
            g2.fillPolygon(x, y, 8);
            g2.setColor(ACCENT_DARK);
            g2.setStroke(new BasicStroke(10f, BasicStroke.CAP_ROUND, BasicStroke.JOIN_ROUND));
            g2.drawPolygon(x, y, 8);

            g2.setFont(STOP_FONT);
            g2.setColor(Color.WHITE);
            FontMetrics fm = g2.getFontMetrics();
            String text = "STOP";
            int textWidth = fm.stringWidth(text);
            int textHeight = fm.getAscent();
            g2.drawString(text, centerX - textWidth / 2, centerY + textHeight / 3);

            g2.dispose();
        }
    }
}

package pl.tomekf1846.Agent.Agent.Proxy.ui;

import pl.tomekf1846.Agent.Agent.Proxy.FilterMode;
import pl.tomekf1846.Agent.Agent.Proxy.network.TcpProcessInspector;

import javax.imageio.ImageIO;
import javax.swing.BorderFactory;
import javax.swing.Box;
import javax.swing.BoxLayout;
import javax.swing.JButton;
import javax.swing.JComboBox;
import javax.swing.JDialog;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.JPasswordField;
import javax.swing.JTextField;
import javax.swing.SwingUtilities;
import javax.swing.Timer;
import javax.swing.WindowConstants;
import java.awt.BasicStroke;
import java.awt.BorderLayout;
import java.awt.Color;
import java.awt.Dimension;
import java.awt.Font;
import java.awt.GradientPaint;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.GraphicsEnvironment;
import java.awt.Image;
import java.awt.RenderingHints;
import java.awt.geom.Ellipse2D;
import java.awt.Desktop;
import java.io.IOException;
import java.io.InputStream;
import java.net.URI;
import java.time.Duration;
import java.time.Instant;
import java.time.LocalDateTime;
import java.time.format.DateTimeFormatter;
import java.util.Arrays;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.atomic.AtomicReference;

/**
 * Displays a desktop dialog when the proxy blocks a web request. The browser
 * connection is interrupted and users are informed locally with a clearly
 * formatted window that mirrors the RemoteAccessor brand.
 */
public final class BlockNotificationWindow {
    public record ActionResult(boolean success, String message) { }

    public interface AdminActionHandler {
        ActionResult validatePassword(String password);
        ActionResult allowOnce(String host, String url, String password);
        ActionResult whitelist(String host, String password);
        ActionResult changeMode(FilterMode mode, String password);
    }

    private static final AtomicReference<BlockNotificationWindow> INSTANCE = new AtomicReference<>();
    private static final Color CARD = new Color(15, 23, 42, 238);
    private static final Color CARD_MUTED = new Color(30, 41, 59, 245);
    private static final Color FOREGROUND = new Color(240, 244, 248);
    private static final Color MUTED = new Color(178, 190, 204);
    private static final Color ACCENT = new Color(94, 234, 212);
    private static final Color ACCENT_DARK = new Color(16, 185, 129);
    private static final Color ACCENT_MUTED = new Color(94, 234, 212, 40);
    private static final Font TITLE_FONT = new Font("Segoe UI", Font.BOLD, 28);
    private static final Font LABEL_FONT = new Font("Segoe UI", Font.PLAIN, 14);
    private static final Font VALUE_FONT = new Font("Segoe UI", Font.BOLD, 16);
    private static final DateTimeFormatter DATE_FORMATTER = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");
    private static final Map<String, Instant> LAST_NOTIFICATIONS = new ConcurrentHashMap<>();
    private static final Duration NOTIFICATION_COOLDOWN = Duration.ofMinutes(3);

    private final JFrame frame;
    private final JLabel urlValue;
    private final JLabel appValue;
    private final JLabel reasonValue;
    private final JLabel processPathValue;
    private final JLabel hostValue;
    private final JLabel modeValue;
    private final JLabel userValue;
    private final JLabel timeValue;
    private String currentHost;
    private String currentUrl;
    private FilterMode currentMode;
    private AdminActionHandler actionHandler;
    private char[] adminPassword;

    private BlockNotificationWindow() {
        frame = new JFrame();
        frame.setUndecorated(true);
        frame.setDefaultCloseOperation(WindowConstants.DISPOSE_ON_CLOSE);
        frame.setLayout(new BorderLayout());
        frame.setAlwaysOnTop(true);
        frame.setBackground(new Color(0, 0, 0, 0));

        JPanel wrapper = new JPanel(new BorderLayout());
        wrapper.setBorder(BorderFactory.createEmptyBorder(26, 26, 26, 26));
        wrapper.setBackground(new Color(0, 0, 0, 0));

        GradientPanel backdrop = new GradientPanel();
        backdrop.setLayout(new BorderLayout());
        backdrop.setBorder(BorderFactory.createEmptyBorder(18, 18, 18, 18));

        JPanel content = new JPanel(new BorderLayout(28, 0));
        content.setBackground(CARD);
        content.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(new Color(255, 255, 255, 22), 1, true),
                BorderFactory.createEmptyBorder(22, 22, 22, 22)));

        StopSignPanel stopSignPanel = new StopSignPanel();
        stopSignPanel.setBorder(BorderFactory.createEmptyBorder(8, 6, 8, 6));
        content.add(stopSignPanel, BorderLayout.WEST);

        JPanel details = new JPanel();
        details.setOpaque(false);
        details.setLayout(new BoxLayout(details, BoxLayout.Y_AXIS));
        details.setBorder(BorderFactory.createEmptyBorder(4, 18, 4, 4));

        JLabel title = new JLabel("Dostęp do witryny został zablokowany");
        title.setFont(TITLE_FONT);
        title.setForeground(FOREGROUND);

        JLabel subtitle = new JLabel("Połączenie zatrzymano przez ochronę Internetu. Sprawdź szczegóły lub zarządzaj blokadą.");
        subtitle.setFont(LABEL_FONT);
        subtitle.setForeground(MUTED);

        JPanel badges = new JPanel();
        badges.setOpaque(false);
        badges.setLayout(new BoxLayout(badges, BoxLayout.X_AXIS));
        badges.add(createBadge("Filtr aktywny", ACCENT_MUTED, ACCENT_DARK));
        badges.add(Box.createHorizontalStrut(8));
        badges.add(createBadge("Bezpieczne połączenie", new Color(59, 130, 246, 30), new Color(125, 196, 255)));
        badges.add(Box.createHorizontalGlue());

        JPanel infoCard = new JPanel();
        infoCard.setLayout(new BoxLayout(infoCard, BoxLayout.Y_AXIS));
        infoCard.setBackground(CARD_MUTED);
        infoCard.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(new Color(255, 255, 255, 28), 1, true),
                BorderFactory.createEmptyBorder(18, 18, 18, 18)));

        urlValue = createValueLabel();
        reasonValue = createValueLabel();
        hostValue = createValueLabel();
        appValue = createValueLabel();
        processPathValue = createValueLabel();
        modeValue = createValueLabel();
        userValue = createValueLabel();
        timeValue = createValueLabel();

        infoCard.add(createRow("Adres strony", urlValue));
        infoCard.add(Box.createVerticalStrut(12));
        infoCard.add(createRow("Powód blokady", reasonValue));
        infoCard.add(Box.createVerticalStrut(12));
        infoCard.add(createRow("Host docelowy", hostValue));
        infoCard.add(Box.createVerticalStrut(12));
        infoCard.add(createRow("Aplikacja", appValue));
        infoCard.add(Box.createVerticalStrut(12));
        infoCard.add(createRow("Ścieżka procesu", processPathValue));
        infoCard.add(Box.createVerticalStrut(12));
        infoCard.add(createRow("Tryb filtrowania", modeValue));
        infoCard.add(Box.createVerticalStrut(12));
        infoCard.add(createRow("Użytkownik", userValue));
        infoCard.add(Box.createVerticalStrut(12));
        infoCard.add(createRow("Czas zdarzenia", timeValue));

        JPanel buttonRow = new JPanel();
        buttonRow.setOpaque(false);
        buttonRow.setLayout(new BoxLayout(buttonRow, BoxLayout.X_AXIS));
        buttonRow.setBorder(BorderFactory.createEmptyBorder(16, 0, 0, 0));

        JButton closeButton = buildButton("Zamknij", false);
        closeButton.addActionListener(e -> frame.dispose());
        JButton adminButton = buildButton("Zarządzanie administratorskie", true);
        adminButton.addActionListener(e -> openAdminFlow());

        buttonRow.add(adminButton);
        buttonRow.add(Box.createHorizontalStrut(12));
        buttonRow.add(closeButton);
        buttonRow.add(Box.createHorizontalGlue());

        details.add(title);
        details.add(Box.createVerticalStrut(6));
        details.add(subtitle);
        details.add(Box.createVerticalStrut(8));
        details.add(badges);
        details.add(Box.createVerticalStrut(12));
        details.add(infoCard);
        details.add(Box.createVerticalStrut(10));
        details.add(buttonRow);

        content.add(details, BorderLayout.CENTER);
        backdrop.add(content, BorderLayout.CENTER);
        wrapper.add(backdrop, BorderLayout.CENTER);

        frame.add(wrapper, BorderLayout.CENTER);
        frame.setMinimumSize(new Dimension(880, 460));
        frame.pack();
        frame.setLocationRelativeTo(null);
        frame.setIconImage(loadLogo());
    }

    public static void showBlockedDialog(String url, String host, String reason, FilterMode mode,
            TcpProcessInspector.ProcessDetails processDetails, String userName, AdminActionHandler actions) {
        if (GraphicsEnvironment.isHeadless()) {
            return;
        }
        String normalizedHost = normalizeForCooldown(host);
        if (shouldSkipNotification(normalizedHost)) {
            return;
        }
        SwingUtilities.invokeLater(() -> {
            BlockNotificationWindow window = INSTANCE.get();
            if (window == null || !window.frame.isDisplayable()) {
                window = new BlockNotificationWindow();
                INSTANCE.set(window);
            }
            window.updateContent(url, host, reason, mode, processDetails, userName, actions);
            if (normalizedHost != null) {
                LAST_NOTIFICATIONS.put(normalizedHost, Instant.now());
            }
            window.frame.setVisible(true);
            window.frame.toFront();
        });
    }

    private void updateContent(String url, String host, String reason, FilterMode mode,
            TcpProcessInspector.ProcessDetails processDetails, String userName, AdminActionHandler actions) {
        currentHost = host;
        currentUrl = url;
        currentMode = mode;
        actionHandler = actions;

        urlValue.setText(Objects.requireNonNullElse(url, "(brak adresu)"));
        String normalizedReason = reason == null || reason.isBlank()
                ? "Połączenie zostało odrzucone przez zasady bezpieczeństwa"
                : reason;
        reasonValue.setText(normalizedReason);

        hostValue.setText(host != null && !host.isBlank() ? host : "(brak hosta)");

        String applicationName = processDetails != null && processDetails.name() != null && !processDetails.name().isBlank()
                ? processDetails.name()
                : "Nieznana aplikacja";
        String applicationPath = processDetails != null ? processDetails.path() : "";
        if (applicationPath == null || applicationPath.isBlank()) {
            applicationPath = "Ścieżka procesu nieznana";
        }
        appValue.setText(applicationName);
        processPathValue.setText(applicationPath);

        modeValue.setText(mode != null ? mode.displayName() : "Tryb nieznany");
        userValue.setText(userName != null && !userName.isBlank() ? userName : "(nieznany użytkownik)");
        timeValue.setText(LocalDateTime.now().format(DATE_FORMATTER));
    }

    private static boolean shouldSkipNotification(String normalizedHost) {
        if (normalizedHost == null) {
            return false;
        }
        Instant lastShown = LAST_NOTIFICATIONS.get(normalizedHost);
        if (lastShown == null) {
            return false;
        }
        return Duration.between(lastShown, Instant.now()).compareTo(NOTIFICATION_COOLDOWN) < 0;
    }

    private static String normalizeForCooldown(String host) {
        if (host == null || host.isBlank()) {
            return null;
        }
        String sanitized = host.split(":")[0].toLowerCase(Locale.ROOT).trim();
        if (sanitized.isBlank()) {
            return null;
        }
        String[] parts = sanitized.split("\\.");
        if (parts.length < 2) {
            return sanitized;
        }
        String secondLevel = parts[parts.length - 2];
        String topLevel = parts[parts.length - 1];
        return secondLevel + "." + topLevel;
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

    private JPanel createBadge(String text, Color background, Color foreground) {
        JPanel badge = new JPanel();
        badge.setOpaque(true);
        badge.setBackground(background);
        badge.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(new Color(foreground.getRed(), foreground.getGreen(), foreground.getBlue(), 120), 1, true),
                BorderFactory.createEmptyBorder(6, 12, 6, 12)));
        JLabel label = new JLabel(text);
        label.setFont(LABEL_FONT);
        label.setForeground(foreground);
        badge.add(label);
        return badge;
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
        button.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(primary ? ACCENT_DARK : new Color(99, 115, 139), 1, true),
                BorderFactory.createEmptyBorder(12, 18, 12, 18)));
        if (primary) {
            button.setBackground(ACCENT);
            button.setForeground(Color.WHITE);
        } else {
            button.setBackground(new Color(43, 51, 68));
            button.setForeground(FOREGROUND);
        }
        return button;
    }

    private void openAdminFlow() {
        if (actionHandler == null) {
            return;
        }
        char[] password = requestAdminPassword();
        if (password == null) {
            return;
        }
        clearAdminPassword();
        adminPassword = password;
        showActionDialog();
    }

    private char[] requestAdminPassword() {
        JDialog dialog = new JDialog(frame, "Dostęp administratorski", true);
        dialog.setLayout(new BorderLayout());
        dialog.setResizable(false);
        final char[][] accepted = {null};

        JPanel panel = new JPanel();
        panel.setLayout(new BoxLayout(panel, BoxLayout.Y_AXIS));
        panel.setBorder(BorderFactory.createEmptyBorder(16, 18, 16, 18));
        panel.setBackground(CARD);

        JLabel title = new JLabel("Podaj hasło do panelu administratorskiego");
        title.setFont(VALUE_FONT);
        title.setForeground(FOREGROUND);
        JLabel info = new JLabel("Hasło administratora jest wymagane, aby wykonać akcje specjalne.");
        info.setFont(LABEL_FONT);
        info.setForeground(MUTED);
        JPasswordField passwordField = new JPasswordField();
        passwordField.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(new Color(78, 86, 110), 1, true),
                BorderFactory.createEmptyBorder(10, 12, 10, 12)));
        JLabel errorLabel = new JLabel(" ");
        errorLabel.setFont(LABEL_FONT);
        errorLabel.setForeground(Color.PINK);

        JPanel buttons = new JPanel();
        buttons.setOpaque(false);
        JButton cancel = buildButton("Anuluj", false);
        JButton confirm = buildButton("Kontynuuj", true);

        cancel.addActionListener(e -> {
            accepted[0] = null;
            dialog.dispose();
        });
        confirm.addActionListener(e -> {
            char[] raw = passwordField.getPassword();
            String password = new String(raw);
            ActionResult validation = actionHandler.validatePassword(password);
            Arrays.fill(raw, '\0');
            if (validation != null && validation.success) {
                accepted[0] = password.toCharArray();
                dialog.dispose();
            } else {
                errorLabel.setText(validation != null && validation.message != null
                        ? validation.message
                        : "Błędne hasło lub brak uprawnień.");
                passwordField.setText("");
            }
        });

        buttons.add(confirm);
        buttons.add(Box.createHorizontalStrut(8));
        buttons.add(cancel);

        panel.add(title);
        panel.add(Box.createVerticalStrut(6));
        panel.add(info);
        panel.add(Box.createVerticalStrut(12));
        panel.add(passwordField);
        panel.add(Box.createVerticalStrut(8));
        panel.add(errorLabel);
        panel.add(Box.createVerticalStrut(10));
        panel.add(buttons);

        dialog.add(panel, BorderLayout.CENTER);
        dialog.pack();
        dialog.setLocationRelativeTo(frame);
        dialog.setVisible(true);

        return accepted[0];
    }

    private void showActionDialog() {
        if (actionHandler == null) {
            return;
        }
        JDialog dialog = new JDialog(frame, "Akcje administratora", true);
        dialog.setLayout(new BorderLayout());
        dialog.setResizable(false);
        dialog.addWindowListener(new java.awt.event.WindowAdapter() {
            @Override
            public void windowClosed(java.awt.event.WindowEvent e) {
                clearAdminPassword();
            }

            @Override
            public void windowClosing(java.awt.event.WindowEvent e) {
                clearAdminPassword();
            }
        });

        JPanel panel = new JPanel();
        panel.setLayout(new BoxLayout(panel, BoxLayout.Y_AXIS));
        panel.setBorder(BorderFactory.createEmptyBorder(18, 18, 18, 18));
        panel.setBackground(CARD);

        JLabel title = new JLabel("Wybierz działanie administratorskie");
        title.setFont(VALUE_FONT);
        title.setForeground(FOREGROUND);
        JLabel hostLabel = new JLabel("Aktualny host: " + Objects.requireNonNullElse(currentHost, "(nieznany)"));
        hostLabel.setFont(LABEL_FONT);
        hostLabel.setForeground(MUTED);

        JLabel status = new JLabel(" ");
        status.setFont(LABEL_FONT);
        status.setForeground(new Color(180, 255, 180));

        JButton allowOnce = buildButton("Jednorazowe otwarcie", true);
        allowOnce.addActionListener(e -> {
            ActionResult result = actionHandler.allowOnce(currentHost, currentUrl, passwordAsString());
            updateStatus(status, result);
            if (result != null && result.success) {
                boolean reopened = reopenBlockedUrl();
                if (!reopened) {
                    status.setForeground(new Color(255, 230, 180));
                    status.setText("Strona odblokowana. Otwórz ponownie w przeglądarce.");
                }
            }
        });

        JTextField whitelistField = new JTextField(currentHost != null ? currentHost : "");
        whitelistField.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(new Color(78, 86, 110), 1, true),
                BorderFactory.createEmptyBorder(8, 10, 8, 10)));
        JButton whitelistButton = buildButton("Dodaj do białej listy", false);
        whitelistButton.addActionListener(e -> {
            ActionResult result = actionHandler.whitelist(whitelistField.getText(), passwordAsString());
            updateStatus(status, result);
        });

        JComboBox<FilterMode> modeSelect = new JComboBox<>(FilterMode.values());
        if (currentMode != null) {
            modeSelect.setSelectedItem(currentMode);
        }
        JButton modeButton = buildButton("Zmień tryb", false);
        modeButton.addActionListener(e -> {
            FilterMode selected = (FilterMode) modeSelect.getSelectedItem();
            ActionResult result = actionHandler.changeMode(selected, passwordAsString());
            updateStatus(status, result);
        });

        JPanel allowRow = rowWithDescription("Przepuść jednorazowo",
                "Odblokuj stronę tylko dla tego podejścia.", allowOnce);
        JPanel whitelistRow = rowWithField("Dodaj do białej listy",
                "Strona zawsze będzie pomijana przez filtr.", whitelistField, whitelistButton);
        JPanel modeRow = rowWithSelector("Zmień tryb urządzenia",
                "Wymuś inny profil blokady na tym komputerze.", modeSelect, modeButton);

        JButton closeButton = buildButton("Zamknij", false);
        closeButton.addActionListener(e -> dialog.dispose());

        panel.add(title);
        panel.add(Box.createVerticalStrut(6));
        panel.add(hostLabel);
        panel.add(Box.createVerticalStrut(14));
        panel.add(allowRow);
        panel.add(Box.createVerticalStrut(12));
        panel.add(whitelistRow);
        panel.add(Box.createVerticalStrut(12));
        panel.add(modeRow);
        panel.add(Box.createVerticalStrut(10));
        panel.add(status);
        panel.add(Box.createVerticalStrut(12));
        panel.add(closeButton);

        dialog.add(panel, BorderLayout.CENTER);
        dialog.pack();
        dialog.setLocationRelativeTo(frame);
        dialog.setVisible(true);
    }

    private JPanel rowWithDescription(String title, String description, JButton button) {
        JPanel row = new JPanel();
        row.setOpaque(false);
        row.setLayout(new BorderLayout(10, 0));

        JPanel texts = new JPanel();
        texts.setOpaque(false);
        texts.setLayout(new BoxLayout(texts, BoxLayout.Y_AXIS));
        JLabel t = new JLabel(title);
        t.setFont(VALUE_FONT);
        t.setForeground(FOREGROUND);
        JLabel d = new JLabel(description);
        d.setFont(LABEL_FONT);
        d.setForeground(MUTED);
        texts.add(t);
        texts.add(Box.createVerticalStrut(4));
        texts.add(d);

        row.add(texts, BorderLayout.CENTER);
        row.add(button, BorderLayout.EAST);
        return row;
    }

    private JPanel rowWithField(String title, String description, JTextField field, JButton button) {
        JPanel row = rowWithDescription(title, description, button);
        row.add(field, BorderLayout.SOUTH);
        return row;
    }

    private JPanel rowWithSelector(String title, String description, JComboBox<FilterMode> selector, JButton button) {
        JPanel row = new JPanel(new BorderLayout(10, 0));
        row.setOpaque(false);

        JPanel texts = new JPanel();
        texts.setOpaque(false);
        texts.setLayout(new BoxLayout(texts, BoxLayout.Y_AXIS));
        JLabel t = new JLabel(title);
        t.setFont(VALUE_FONT);
        t.setForeground(FOREGROUND);
        JLabel d = new JLabel(description);
        d.setFont(LABEL_FONT);
        d.setForeground(MUTED);
        texts.add(t);
        texts.add(Box.createVerticalStrut(4));
        texts.add(d);

        JPanel controls = new JPanel();
        controls.setOpaque(false);
        controls.setLayout(new BoxLayout(controls, BoxLayout.X_AXIS));
        controls.add(selector);
        controls.add(Box.createHorizontalStrut(8));
        controls.add(button);

        row.add(texts, BorderLayout.CENTER);
        row.add(controls, BorderLayout.EAST);
        return row;
    }

    private void updateStatus(JLabel target, ActionResult result) {
        if (result == null) {
            target.setText(" ");
            return;
        }
        target.setForeground(result.success ? new Color(180, 255, 180) : new Color(255, 180, 180));
        target.setText(result.message != null ? result.message : "");
    }

    private String passwordAsString() {
        if (adminPassword == null || adminPassword.length == 0) {
            return null;
        }
        return new String(adminPassword);
    }

    private void clearAdminPassword() {
        if (adminPassword != null) {
            Arrays.fill(adminPassword, '\0');
            adminPassword = null;
        }
    }

    private boolean reopenBlockedUrl() {
        if (currentUrl == null || currentUrl.isBlank()) {
            return false;
        }
        if (!Desktop.isDesktopSupported()) {
            return false;
        }
        try {
            Desktop.getDesktop().browse(new URI(currentUrl));
            return true;
        } catch (Exception ignored) {
            return false;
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

    private static final class GradientPanel extends JPanel {
        GradientPanel() {
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            super.paintComponent(g);
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            GradientPaint paint = new GradientPaint(0, 0, new Color(15, 23, 42), getWidth(), getHeight(), new Color(2, 6, 23));
            g2.setPaint(paint);
            g2.fillRoundRect(0, 0, getWidth(), getHeight(), 32, 32);
            g2.dispose();
        }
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
            String text = "STOP";
            int textWidth = g2.getFontMetrics().stringWidth(text);
            int textHeight = g2.getFontMetrics().getAscent();
            g2.drawString(text, centerX - textWidth / 2, centerY + textHeight / 3);

            g2.dispose();
        }
    }
}

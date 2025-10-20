package pl.tomekf1846.Agent.Notifications;

import javax.imageio.ImageIO;
import javax.swing.BorderFactory;
import javax.swing.Box;
import javax.swing.BoxLayout;
import javax.swing.JButton;
import javax.swing.JComponent;
import javax.swing.JDialog;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.JTextArea;
import javax.swing.SwingConstants;
import javax.swing.SwingUtilities;
import javax.swing.WindowConstants;
import java.awt.BorderLayout;
import java.awt.Color;
import java.awt.Component;
import java.awt.Cursor;
import java.awt.Dimension;
import java.awt.Font;
import java.awt.GradientPaint;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
import java.awt.Rectangle;
import java.awt.RenderingHints;
import java.awt.Toolkit;
import java.awt.Window;
import java.awt.event.ActionEvent;
import java.awt.event.KeyEvent;
import java.awt.event.WindowAdapter;
import java.awt.event.WindowEvent;
import java.awt.image.BufferedImage;
import java.net.URI;
import java.net.URL;
import java.util.List;
import java.util.concurrent.atomic.AtomicBoolean;

public final class NotificationWindow {
    private final NotificationPayload payload;
    private JDialog dialog;
    private Runnable onClosed;
    private final AtomicBoolean closed = new AtomicBoolean(false);

    public NotificationWindow(NotificationPayload payload) {
        this.payload = payload;
    }

    public void setOnClosed(Runnable onClosed) {
        this.onClosed = onClosed;
    }

    public void show() {
        SwingUtilities.invokeLater(() -> {
            if (dialog != null) {
                return;
            }
            dialog = new JDialog((Window) null);
            dialog.setUndecorated(true);
            dialog.setModalityType(JDialog.ModalityType.MODELESS);
            dialog.setAlwaysOnTop(payload.alwaysOnTop());
            dialog.setDefaultCloseOperation(WindowConstants.DO_NOTHING_ON_CLOSE);
            dialog.setResizable(false);
            dialog.setBackground(new Color(0, 0, 0, 0));
            dialog.addWindowListener(new WindowAdapter() {
                @Override
                public void windowClosed(WindowEvent e) {
                    notifyClosed();
                }
            });

            JComponent content = buildContent();
            dialog.setContentPane(content);
            dialog.pack();

            Dimension size = dialog.getSize();
            if (payload.width() != null) {
                size.width = Math.max(payload.width(), 300);
            }
            if (payload.height() != null) {
                size.height = Math.max(payload.height(), 200);
            }
            dialog.setSize(size);

            if (payload.closable()) {
                dialog.getRootPane().registerKeyboardAction(
                        (ActionEvent e) -> close(),
                        javax.swing.KeyStroke.getKeyStroke(KeyEvent.VK_ESCAPE, 0),
                        JComponent.WHEN_IN_FOCUSED_WINDOW
                );
            }

            placeWindow(dialog, size);

            dialog.setVisible(true);
        });
    }

    public void close() {
        SwingUtilities.invokeLater(() -> {
            if (dialog != null) {
                dialog.dispose();
                dialog = null;
            }
            notifyClosed();
        });
    }

    private void notifyClosed() {
        if (closed.compareAndSet(false, true) && onClosed != null) {
            onClosed.run();
        }
    }

    private JComponent buildContent() {
        NotificationTheme theme = NotificationTheme.resolve(payload.theme(), payload.type(), payload.gradientStart(), payload.gradientEnd());
        RoundedPanel wrapper = new RoundedPanel(theme);
        wrapper.setLayout(new BorderLayout());
        wrapper.setBorder(BorderFactory.createEmptyBorder(18, 22, 22, 22));

        JPanel content = new JPanel();
        content.setOpaque(false);
        content.setLayout(new BoxLayout(content, BoxLayout.Y_AXIS));

        JPanel header = buildHeader(theme);
        content.add(header);

        if (payload.imageUrl() != null) {
            content.add(Box.createVerticalStrut(14));
            content.add(buildImage(theme));
        }

        JTextArea messageArea = buildMessageArea(theme);
        content.add(Box.createVerticalStrut(12));
        content.add(messageArea);

        if (!payload.buttons().isEmpty()) {
            content.add(Box.createVerticalStrut(16));
            content.add(buildButtons(theme));
        }

        wrapper.add(content, BorderLayout.CENTER);
        return wrapper;
    }

    private JPanel buildHeader(NotificationTheme theme) {
        JPanel header = new JPanel(new BorderLayout(12, 0));
        header.setOpaque(false);
        header.setAlignmentX(Component.LEFT_ALIGNMENT);

        BadgeLabel badge = new BadgeLabel(payload.type(), theme.badgeBackground(), theme.badgeBorder(), theme.textPrimary(), true);
        header.add(badge, BorderLayout.WEST);

        JLabel titleLabel = new JLabel(payload.title());
        titleLabel.setOpaque(false);
        titleLabel.setForeground(theme.textPrimary());
        titleLabel.setFont(titleLabel.getFont().deriveFont(Font.BOLD, 18f));
        header.add(titleLabel, BorderLayout.CENTER);

        if (payload.closable()) {
            JButton closeButton = buildCloseButton(theme);
            header.add(closeButton, BorderLayout.EAST);
        }

        return header;
    }

    private JButton buildCloseButton(NotificationTheme theme) {
        StyledButton button = new StyledButton("X", theme.buttonGhostStart(), theme.buttonGhostEnd(), theme.buttonGhostBorder(), theme.textPrimary());
        button.setPreferredSize(new Dimension(36, 32));
        button.setFont(button.getFont().deriveFont(Font.BOLD, 14f));
        button.addActionListener(e -> close());
        button.setToolTipText("Zamknij powiadomienie");
        return button;
    }

    private JTextArea buildMessageArea(NotificationTheme theme) {
        JTextArea area = new JTextArea(payload.message());
        area.setLineWrap(true);
        area.setWrapStyleWord(true);
        area.setEditable(false);
        area.setOpaque(false);
        area.setForeground(theme.textSecondary());
        area.setFont(area.getFont().deriveFont(Font.PLAIN, 14f));
        area.setAlignmentX(Component.LEFT_ALIGNMENT);
        area.setBorder(BorderFactory.createEmptyBorder());
        return area;
    }

    private JPanel buildButtons(NotificationTheme theme) {
        JPanel buttonsPanel = new JPanel();
        buttonsPanel.setOpaque(false);
        buttonsPanel.setLayout(new BoxLayout(buttonsPanel, BoxLayout.X_AXIS));
        buttonsPanel.setAlignmentX(Component.LEFT_ALIGNMENT);

        List<NotificationButton> buttons = payload.buttons();
        for (int i = 0; i < buttons.size(); i++) {
            NotificationButton button = buttons.get(i);
            StyledButton swingButton;
            String style = button.normalizedStyle();
            if ("danger".equals(style)) {
                swingButton = new StyledButton(button.label(), theme.buttonDangerStart(), theme.buttonDangerEnd(), theme.buttonDangerBorder(), Color.WHITE);
            } else if ("ghost".equals(style)) {
                swingButton = new StyledButton(button.label(), theme.buttonGhostStart(), theme.buttonGhostEnd(), theme.buttonGhostBorder(), theme.textPrimary());
            } else {
                swingButton = new StyledButton(button.label(), theme.buttonPrimaryStart(), theme.buttonPrimaryEnd(), theme.buttonPrimaryBorder(), Color.WHITE);
            }
            swingButton.setAlignmentX(Component.LEFT_ALIGNMENT);
            swingButton.addActionListener(e -> handleButtonClick(button));
            buttonsPanel.add(swingButton);
            if (i < buttons.size() - 1) {
                buttonsPanel.add(Box.createHorizontalStrut(8));
            }
        }
        return buttonsPanel;
    }

    private void handleButtonClick(NotificationButton button) {
        if (button.opensLink()) {
            openLink(button.href());
        }
    }

    private void openLink(String href) {
        if (href == null || href.isBlank()) {
            return;
        }
        try {
            if (java.awt.Desktop.isDesktopSupported()) {
                java.awt.Desktop.getDesktop().browse(URI.create(href));
            }
        } catch (Exception ignored) {
        }
    }

    private Component buildImage(NotificationTheme theme) {
        JLabel imageLabel = new JLabel("Wczytywanie obrazu...", SwingConstants.CENTER);
        imageLabel.setOpaque(false);
        imageLabel.setForeground(theme.textSecondary());
        imageLabel.setAlignmentX(Component.LEFT_ALIGNMENT);
        imageLabel.setBorder(BorderFactory.createLineBorder(theme.imageBorder(), 1, true));
        int baseWidth = payload.width() != null ? Math.max(payload.width() - 80, 220) : 320;
        int targetWidth = Math.min(Math.max(baseWidth, 240), 640);
        int baseHeight = payload.height() != null ? Math.max(payload.height() - 160, 160) : 200;
        int targetHeight = Math.min(Math.max(baseHeight, 160), 360);
        imageLabel.setPreferredSize(new Dimension(targetWidth, targetHeight));

        String url = payload.imageUrl();
        if (url == null || url.isBlank()) {
            imageLabel.setText("Brak obrazu");
            return imageLabel;
        }

        Thread loader = new Thread(() -> {
            try {
                BufferedImage image = ImageIO.read(new URL(url));
                if (image != null) {
                    int scaledWidth = imageLabel.getPreferredSize().width;
                    int scaledHeight = imageLabel.getPreferredSize().height;
                    java.awt.Image scaled = image.getScaledInstance(scaledWidth, scaledHeight, java.awt.Image.SCALE_SMOOTH);
                    SwingUtilities.invokeLater(() -> {
                        imageLabel.setText(null);
                        imageLabel.setIcon(new javax.swing.ImageIcon(scaled));
                    });
                } else {
                    SwingUtilities.invokeLater(() -> imageLabel.setText("Nie udało się wczytać obrazu"));
                }
            } catch (Exception ex) {
                SwingUtilities.invokeLater(() -> imageLabel.setText("Nie udało się wczytać obrazu"));
            }
        }, "NotificationImageLoader-" + payload.id());
        loader.setDaemon(true);
        loader.start();

        return imageLabel;
    }

    private void placeWindow(Window window, Dimension size) {
        Rectangle bounds = resolveScreenBounds(payload.screenTarget());
        int margin = 32;
        int x = bounds.x + (bounds.width - size.width) / 2;
        int y = bounds.y + (bounds.height - size.height) / 2;

        switch (payload.position()) {
            case "top-right" -> {
                x = bounds.x + bounds.width - size.width - margin;
                y = bounds.y + margin;
            }
            case "top-left" -> {
                x = bounds.x + margin;
                y = bounds.y + margin;
            }
            case "bottom-right" -> {
                x = bounds.x + bounds.width - size.width - margin;
                y = bounds.y + bounds.height - size.height - margin;
            }
            case "bottom-left" -> {
                x = bounds.x + margin;
                y = bounds.y + bounds.height - size.height - margin;
            }
            case "center" -> {
                /* Defaults already set. */
            }
            default -> {
                /* Use defaults. */
            }
        }

        window.setLocation(x, y);
    }

    private Rectangle resolveScreenBounds(String target) {
        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            GraphicsDevice[] devices = environment.getScreenDevices();
            if (devices.length == 0) {
                Dimension size = Toolkit.getDefaultToolkit().getScreenSize();
                return new Rectangle(0, 0, size.width, size.height);
            }

            if (target != null) {
                String normalized = target.toLowerCase();
                if (normalized.startsWith("display-")) {
                    try {
                        int index = Integer.parseInt(normalized.substring("display-".length())) - 1;
                        if (index >= 0 && index < devices.length) {
                            return devices[index].getDefaultConfiguration().getBounds();
                        }
                    } catch (NumberFormatException ignored) {
                    }
                } else if (normalized.equals("primary")) {
                    return environment.getDefaultScreenDevice().getDefaultConfiguration().getBounds();
                }
            }

            return devices[0].getDefaultConfiguration().getBounds();
        } catch (HeadlessException ex) {
            Dimension size = Toolkit.getDefaultToolkit().getScreenSize();
            return new Rectangle(0, 0, size.width, size.height);
        }
    }

    private static final class NotificationTheme {
        private final Color gradientStart;
        private final Color gradientEnd;
        private final Color border;
        private final Color shadow;
        private final Color textPrimary;
        private final Color textSecondary;
        private final Color badgeBackground;
        private final Color badgeBorder;
        private final Color tagBackground;
        private final Color tagBorder;
        private final Color buttonPrimaryStart;
        private final Color buttonPrimaryEnd;
        private final Color buttonPrimaryBorder;
        private final Color buttonGhostStart;
        private final Color buttonGhostEnd;
        private final Color buttonGhostBorder;
        private final Color buttonDangerStart;
        private final Color buttonDangerEnd;
        private final Color buttonDangerBorder;
        private final Color imageBorder;

        private NotificationTheme(Color gradientStart,
                                  Color gradientEnd,
                                  Color border,
                                  Color shadow,
                                  Color textPrimary,
                                  Color textSecondary,
                                  Color badgeBackground,
                                  Color badgeBorder,
                                  Color tagBackground,
                                  Color tagBorder,
                                  Color buttonPrimaryStart,
                                  Color buttonPrimaryEnd,
                                  Color buttonPrimaryBorder,
                                  Color buttonGhostStart,
                                  Color buttonGhostEnd,
                                  Color buttonGhostBorder,
                                  Color buttonDangerStart,
                                  Color buttonDangerEnd,
                                  Color buttonDangerBorder,
                                  Color imageBorder) {
            this.gradientStart = gradientStart;
            this.gradientEnd = gradientEnd;
            this.border = border;
            this.shadow = shadow;
            this.textPrimary = textPrimary;
            this.textSecondary = textSecondary;
            this.badgeBackground = badgeBackground;
            this.badgeBorder = badgeBorder;
            this.tagBackground = tagBackground;
            this.tagBorder = tagBorder;
            this.buttonPrimaryStart = buttonPrimaryStart;
            this.buttonPrimaryEnd = buttonPrimaryEnd;
            this.buttonPrimaryBorder = buttonPrimaryBorder;
            this.buttonGhostStart = buttonGhostStart;
            this.buttonGhostEnd = buttonGhostEnd;
            this.buttonGhostBorder = buttonGhostBorder;
            this.buttonDangerStart = buttonDangerStart;
            this.buttonDangerEnd = buttonDangerEnd;
            this.buttonDangerBorder = buttonDangerBorder;
            this.imageBorder = imageBorder;
        }

        static NotificationTheme resolve(String theme, String type, String customGradientStart, String customGradientEnd) {
            String normalized = theme == null ? "aurora" : theme.toLowerCase();
            return switch (normalized) {
                case "win-info" -> new NotificationTheme(
                        new Color(219, 234, 254, 230),
                        new Color(239, 246, 255, 230),
                        new Color(147, 197, 253, 220),
                        new Color(15, 23, 42, 170),
                        new Color(15, 23, 42),
                        new Color(71, 85, 105),
                        new Color(191, 219, 254, 180),
                        new Color(147, 197, 253, 200),
                        new Color(191, 219, 254, 160),
                        new Color(147, 197, 253, 160),
                        new Color(37, 99, 235),
                        new Color(37, 99, 235, 210),
                        new Color(29, 78, 216),
                        new Color(226, 232, 240, 200),
                        new Color(226, 232, 240, 160),
                        new Color(148, 163, 184, 160),
                        new Color(220, 38, 38),
                        new Color(248, 113, 113),
                        new Color(185, 28, 28),
                        new Color(147, 197, 253, 200)
                );
                case "win-warning" -> new NotificationTheme(
                        new Color(254, 243, 199, 230),
                        new Color(253, 230, 138, 230),
                        new Color(251, 191, 36, 220),
                        new Color(120, 53, 15, 120),
                        new Color(67, 20, 7),
                        new Color(146, 64, 14),
                        new Color(253, 224, 171, 200),
                        new Color(251, 191, 36, 200),
                        new Color(253, 224, 171, 160),
                        new Color(251, 191, 36, 160),
                        new Color(217, 119, 6),
                        new Color(234, 179, 8),
                        new Color(202, 138, 4),
                        new Color(253, 224, 171, 200),
                        new Color(253, 224, 171, 160),
                        new Color(250, 204, 21, 160),
                        new Color(220, 38, 38),
                        new Color(248, 113, 113),
                        new Color(185, 28, 28),
                        new Color(251, 191, 36, 200)
                );
                case "win-error" -> new NotificationTheme(
                        new Color(254, 226, 226, 230),
                        new Color(254, 202, 202, 230),
                        new Color(248, 113, 113, 220),
                        new Color(127, 29, 29, 140),
                        new Color(69, 10, 10),
                        new Color(153, 27, 27),
                        new Color(254, 202, 202, 200),
                        new Color(248, 113, 113, 210),
                        new Color(254, 202, 202, 160),
                        new Color(248, 113, 113, 160),
                        new Color(220, 38, 38),
                        new Color(239, 68, 68),
                        new Color(185, 28, 28),
                        new Color(254, 202, 202, 200),
                        new Color(254, 202, 202, 160),
                        new Color(148, 163, 184, 160),
                        new Color(220, 38, 38),
                        new Color(248, 113, 113),
                        new Color(185, 28, 28),
                        new Color(248, 113, 113, 200)
                );
                case "glass" -> new NotificationTheme(
                        new Color(255, 255, 255, 200),
                        new Color(186, 230, 253, 200),
                        new Color(148, 163, 184, 120),
                        new Color(15, 23, 42, 120),
                        new Color(15, 23, 42),
                        new Color(51, 65, 85),
                        new Color(241, 245, 249, 200),
                        new Color(148, 163, 184, 160),
                        new Color(226, 232, 240, 180),
                        new Color(148, 163, 184, 160),
                        new Color(59, 130, 246),
                        new Color(59, 130, 246, 180),
                        new Color(37, 99, 235),
                        new Color(255, 255, 255, 160),
                        new Color(226, 232, 240, 180),
                        new Color(148, 163, 184, 160),
                        new Color(239, 68, 68),
                        new Color(239, 68, 68, 200),
                        new Color(220, 38, 38),
                        new Color(148, 163, 184, 150)
                );
                case "terminal" -> new NotificationTheme(
                        new Color(15, 23, 42),
                        new Color(2, 6, 23),
                        new Color(34, 197, 94, 160),
                        new Color(15, 23, 42, 180),
                        new Color(190, 242, 100),
                        new Color(134, 239, 172),
                        new Color(34, 197, 94, 120),
                        new Color(22, 163, 74, 140),
                        new Color(22, 163, 74, 80),
                        new Color(34, 197, 94, 160),
                        new Color(34, 197, 94),
                        new Color(74, 222, 128),
                        new Color(21, 128, 61),
                        new Color(30, 41, 59, 180),
                        new Color(30, 41, 59, 160),
                        new Color(22, 101, 52, 160),
                        new Color(239, 68, 68),
                        new Color(248, 113, 113),
                        new Color(153, 27, 27),
                        new Color(34, 197, 94, 140)
                );
                case "sunset" -> new NotificationTheme(
                        new Color(251, 146, 60, 200),
                        new Color(244, 114, 182, 220),
                        new Color(236, 72, 153, 180),
                        new Color(76, 29, 149, 160),
                        new Color(255, 247, 237),
                        new Color(254, 215, 170),
                        new Color(236, 72, 153, 140),
                        new Color(219, 39, 119, 160),
                        new Color(249, 168, 212, 160),
                        new Color(219, 39, 119, 140),
                        new Color(249, 115, 22),
                        new Color(244, 114, 182),
                        new Color(217, 70, 239),
                        new Color(249, 250, 251, 160),
                        new Color(252, 231, 243, 180),
                        new Color(244, 114, 182, 180),
                        new Color(239, 68, 68),
                        new Color(252, 165, 165),
                        new Color(220, 38, 38),
                        new Color(244, 114, 182, 160)
                );
                case "custom" -> new NotificationTheme(
                        colorFromHex(customGradientStart, 220, new Color(37, 99, 235, 220)),
                        colorFromHex(customGradientEnd, 220, new Color(14, 165, 233, 220)),
                        new Color(96, 165, 250, 200),
                        new Color(15, 23, 42, 200),
                        new Color(226, 232, 240),
                        new Color(203, 213, 225),
                        new Color(96, 165, 250, 140),
                        new Color(59, 130, 246, 160),
                        new Color(59, 130, 246, 120),
                        new Color(37, 99, 235, 160),
                        new Color(14, 165, 233),
                        new Color(56, 189, 248),
                        new Color(2, 132, 199),
                        new Color(30, 64, 175, 180),
                        new Color(30, 64, 175, 160),
                        new Color(59, 130, 246, 180),
                        new Color(239, 68, 68),
                        new Color(248, 113, 113),
                        new Color(185, 28, 28),
                        new Color(96, 165, 250, 160)
                );
                default -> new NotificationTheme(
                        new Color(37, 99, 235, 220),
                        new Color(14, 165, 233, 220),
                        new Color(96, 165, 250, 200),
                        new Color(15, 23, 42, 200),
                        new Color(226, 232, 240),
                        new Color(203, 213, 225),
                        new Color(96, 165, 250, 140),
                        new Color(59, 130, 246, 160),
                        new Color(59, 130, 246, 120),
                        new Color(37, 99, 235, 160),
                        new Color(14, 165, 233),
                        new Color(56, 189, 248),
                        new Color(2, 132, 199),
                        new Color(30, 64, 175, 180),
                        new Color(30, 64, 175, 160),
                        new Color(59, 130, 246, 180),
                        new Color(239, 68, 68),
                        new Color(248, 113, 113),
                        new Color(185, 28, 28),
                        new Color(96, 165, 250, 160)
                );
            };
        }

        private static Color colorFromHex(String hex, int alpha, Color fallback) {
            if (hex == null || hex.isBlank()) {
                return fallback;
            }
            String normalized = hex.trim();
            if (normalized.startsWith("#")) {
                normalized = normalized.substring(1);
            }
            if (normalized.length() != 6) {
                return fallback;
            }
            try {
                int rgb = Integer.parseInt(normalized, 16);
                int red = (rgb >> 16) & 0xFF;
                int green = (rgb >> 8) & 0xFF;
                int blue = rgb & 0xFF;
                return new Color(red, green, blue, alpha);
            } catch (NumberFormatException ex) {
                return fallback;
            }
        }

        public Color gradientStart() {
            return gradientStart;
        }

        public Color gradientEnd() {
            return gradientEnd;
        }

        public Color border() {
            return border;
        }

        public Color shadow() {
            return shadow;
        }

        public Color textPrimary() {
            return textPrimary;
        }

        public Color textSecondary() {
            return textSecondary;
        }

        public Color badgeBackground() {
            return badgeBackground;
        }

        public Color badgeBorder() {
            return badgeBorder;
        }

        public Color tagBackground() {
            return tagBackground;
        }

        public Color tagBorder() {
            return tagBorder;
        }

        public Color buttonPrimaryStart() {
            return buttonPrimaryStart;
        }

        public Color buttonPrimaryEnd() {
            return buttonPrimaryEnd;
        }

        public Color buttonPrimaryBorder() {
            return buttonPrimaryBorder;
        }

        public Color buttonGhostStart() {
            return buttonGhostStart;
        }

        public Color buttonGhostEnd() {
            return buttonGhostEnd;
        }

        public Color buttonGhostBorder() {
            return buttonGhostBorder;
        }

        public Color buttonDangerStart() {
            return buttonDangerStart;
        }

        public Color buttonDangerEnd() {
            return buttonDangerEnd;
        }

        public Color buttonDangerBorder() {
            return buttonDangerBorder;
        }

        public Color imageBorder() {
            return imageBorder;
        }
    }

    private static final class RoundedPanel extends JPanel {
        private final NotificationTheme theme;

        private RoundedPanel(NotificationTheme theme) {
            this.theme = theme;
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();

            g2.setColor(theme.shadow());
            g2.fillRoundRect(6, 10, width - 12, height - 12, 24, 24);

            GradientPaint paint = new GradientPaint(0, 0, theme.gradientStart(), width, height, theme.gradientEnd());
            g2.setPaint(paint);
            g2.fillRoundRect(0, 0, width - 1, height - 1, 24, 24);

            g2.setColor(theme.border());
            g2.drawRoundRect(0, 0, width - 1, height - 1, 24, 24);

            g2.dispose();
            super.paintComponent(g);
        }
    }

    private static final class StyledButton extends JButton {
        private final Color start;
        private final Color end;
        private final Color border;

        private StyledButton(String text, Color start, Color end, Color border, Color foreground) {
            super(text);
            this.start = start;
            this.end = end;
            this.border = border;
            setFocusPainted(false);
            setContentAreaFilled(false);
            setOpaque(false);
            setForeground(foreground);
            setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
            setBorder(BorderFactory.createEmptyBorder(8, 18, 8, 18));
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();

            GradientPaint gradient = new GradientPaint(0, 0, start, width, height, end);
            g2.setPaint(gradient);
            g2.fillRoundRect(0, 0, width - 1, height - 1, height, height);

            g2.setColor(border);
            g2.drawRoundRect(0, 0, width - 1, height - 1, height, height);
            g2.dispose();

            super.paintComponent(g);
        }
    }

    private static final class BadgeLabel extends JLabel {
        private final Color background;
        private final Color border;

        private BadgeLabel(String text, Color background, Color border, Color foreground, boolean uppercase) {
            super(uppercase ? text.toUpperCase() : text);
            this.background = background;
            this.border = border;
            setForeground(foreground);
            setOpaque(false);
            setFont(getFont().deriveFont(Font.BOLD, 11f));
            setBorder(BorderFactory.createEmptyBorder(4, 10, 4, 10));
            setAlignmentX(Component.LEFT_ALIGNMENT);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();
            g2.setColor(background);
            g2.fillRoundRect(0, 0, width - 1, height - 1, height, height);
            g2.setColor(border);
            g2.drawRoundRect(0, 0, width - 1, height - 1, height, height);
            g2.dispose();
            super.paintComponent(g);
        }
    }
}
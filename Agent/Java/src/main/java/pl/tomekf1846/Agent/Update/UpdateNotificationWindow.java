package pl.tomekf1846.Agent.Update;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import javax.imageio.ImageIO;
import javax.swing.Box;
import javax.swing.BoxLayout;
import javax.swing.JButton;
import javax.swing.JComponent;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.JWindow;
import javax.swing.SwingConstants;
import javax.swing.SwingUtilities;
import javax.swing.Timer;
import java.awt.AlphaComposite;
import java.awt.BasicStroke;
import java.awt.Color;
import java.awt.Component;
import java.awt.Cursor;
import java.awt.Dimension;
import java.awt.Font;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.GraphicsConfiguration;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.GridBagConstraints;
import java.awt.GridBagLayout;
import java.awt.LinearGradientPaint;
import java.awt.RadialGradientPaint;
import java.awt.Rectangle;
import java.awt.RenderingHints;
import java.awt.Shape;
import java.awt.Toolkit;
import java.awt.event.ActionListener;
import java.awt.geom.AffineTransform;
import java.awt.geom.Ellipse2D;
import java.awt.geom.Point2D;
import java.awt.image.BufferedImage;
import java.io.IOException;
import java.io.InputStream;
import java.time.ZoneId;
import java.util.ArrayList;
import java.util.List;
import java.util.Objects;
import java.util.function.Consumer;

final class UpdateNotificationWindow {
    private static final int COUNTDOWN_SECONDS = 15;
    private static final Color PRIMARY_BUTTON_COLOR = new Color(45, 109, 229);
    private static final Color COUNTDOWN_BUTTON_COLOR = new Color(220, 38, 38);
    private static final Color TEXT_PRIMARY = new Color(241, 245, 249);
    private static final Color TEXT_MUTED = new Color(148, 163, 184);
    private static final Color ACCENT_COLOR = new Color(96, 165, 250);
    private static final BufferedImage LOGO_IMAGE = loadLogoImage();

    private final Object lock = new Object();
    private final List<OverlayWindow> overlays = new ArrayList<>();
    private Timer glowTimer;
    private Timer countdownTimer;
    private double glowAngle = Math.PI / 3;
    private float lastGlowPhase = 0.6f;
    private boolean countdownActive;
    private int countdownRemaining = COUNTDOWN_SECONDS;
    private Runnable dismissListener;
    private AgentUpdateInfo currentInfo;
    private ZoneId currentZone = ZoneId.systemDefault();
    private boolean visible;

    boolean isDisplaySupported() {
        return !GraphicsEnvironment.isHeadless();
    }

    boolean isVisible() {
        synchronized (lock) {
            return visible;
        }
    }

    String getDisplayedVersion() {
        synchronized (lock) {
            return currentInfo != null ? currentInfo.resolveVersionKey() : null;
        }
    }

    void show(AgentUpdateInfo info, ZoneId zone, Runnable onDismiss) {
        if (info == null || !isDisplaySupported()) {
            return;
        }
        ZoneId effectiveZone = zone != null ? zone : ZoneId.systemDefault();
        SwingUtilities.invokeLater(() -> {
            synchronized (lock) {
                boolean sameVersion = currentInfo != null
                        && Objects.equals(currentInfo.resolveVersionKey(), info.resolveVersionKey());
                currentInfo = info;
                currentZone = effectiveZone;
                dismissListener = onDismiss;
                ensureOverlays();
                if (overlays.isEmpty()) {
                    AgentLogger.log(LogCategory.WARNING,
                            "Brak monitorów do wyświetlenia powiadomienia o aktualizacji.");
                    return;
                }
                if (!sameVersion) {
                    cancelCountdown();
                } else {
                    updateCountdownPanels();
                }
                updatePanels(panel -> panel.updateInfo(info, currentZone));
                updatePanels(panel -> panel.setGlowPhase(lastGlowPhase));
                if (!visible) {
                    overlays.forEach(OverlayWindow::showOverlay);
                    visible = true;
                }
                startCountdown();
                startGlowTimer();
            }
        });
    }

    void hide() {
        SwingUtilities.invokeLater(this::hideInternal);
    }

    void dispose() {
        SwingUtilities.invokeLater(() -> {
            hideInternal();
            synchronized (lock) {
                for (OverlayWindow window : overlays) {
                    window.dispose();
                }
                overlays.clear();
            }
        });
    }

    private void ensureOverlays() {
        if (!overlays.isEmpty()) {
            return;
        }
        GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
        GraphicsDevice[] devices = environment.getScreenDevices();
        if (devices == null || devices.length == 0) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie znaleziono aktywnych monitorów dla powiadomienia o aktualizacji.");
            return;
        }
        for (GraphicsDevice device : devices) {
            GraphicsConfiguration configuration = device.getDefaultConfiguration();
            OverlayWindow window = new OverlayWindow(configuration);
            window.panel.setCloseAction(e -> toggleCountdown());
            window.panel.setGlowPhase(lastGlowPhase);
            window.panel.setCountdownState(countdownActive, countdownRemaining);
            overlays.add(window);
        }
    }

    private void hideInternal() {
        if (!SwingUtilities.isEventDispatchThread()) {
            SwingUtilities.invokeLater(this::hideInternal);
            return;
        }
        synchronized (lock) {
            if (!visible && overlays.isEmpty()) {
                stopGlowTimer();
                if (countdownTimer != null) {
                    countdownTimer.stop();
                    countdownTimer = null;
                }
                countdownActive = false;
                countdownRemaining = COUNTDOWN_SECONDS;
                return;
            }
            stopGlowTimer();
            if (countdownTimer != null) {
                countdownTimer.stop();
                countdownTimer = null;
            }
            countdownActive = false;
            countdownRemaining = COUNTDOWN_SECONDS;
            updateCountdownPanels();
            for (OverlayWindow overlay : overlays) {
                overlay.closeOverlay();
            }
            visible = false;
        }
    }

    private void toggleCountdown() {
        if (!SwingUtilities.isEventDispatchThread()) {
            SwingUtilities.invokeLater(this::toggleCountdown);
            return;
        }
        if (countdownActive) {
            cancelCountdown();
        } else {
            startCountdown();
        }
    }

    private void startCountdown() {
        if (countdownActive) {
            return;
        }
        countdownRemaining = COUNTDOWN_SECONDS;
        countdownActive = true;
        updateCountdownPanels();
        if (countdownTimer != null) {
            countdownTimer.stop();
        }
        countdownTimer = new Timer(1000, e -> {
            countdownRemaining -= 1;
            if (countdownRemaining <= 0) {
                countdownTimer.stop();
                countdownTimer = null;
                countdownActive = false;
                countdownRemaining = 0;
                updateCountdownPanels();
                completeCountdown();
            } else {
                updateCountdownPanels();
            }
        });
        countdownTimer.setInitialDelay(1000);
        countdownTimer.start();
    }

    private void cancelCountdown() {
        if (!countdownActive) {
            updateCountdownPanels();
            return;
        }
        if (countdownTimer != null) {
            countdownTimer.stop();
            countdownTimer = null;
        }
        countdownActive = false;
        countdownRemaining = COUNTDOWN_SECONDS;
        updateCountdownPanels();
    }

    private void completeCountdown() {
        hideInternal();
        notifyDismissed();
    }

    private void notifyDismissed() {
        Runnable listener;
        synchronized (lock) {
            listener = dismissListener;
        }
        if (listener != null) {
            listener.run();
        }
    }

    private void startGlowTimer() {
        if (glowTimer != null && glowTimer.isRunning()) {
            return;
        }
        glowTimer = new Timer(60, e -> updateGlowPhase());
        glowTimer.start();
    }

    private void stopGlowTimer() {
        if (glowTimer != null) {
            glowTimer.stop();
            glowTimer = null;
        }
    }

    private void updateGlowPhase() {
        glowAngle += 0.08;
        if (glowAngle > Math.PI * 2) {
            glowAngle -= Math.PI * 2;
        }
        float phase = (float) ((Math.sin(glowAngle) + 1.0) / 2.0);
        lastGlowPhase = Math.max(0f, Math.min(phase, 1f));
        updatePanels(panel -> panel.setGlowPhase(lastGlowPhase));
    }

    private void updateCountdownPanels() {
        final boolean active = countdownActive;
        final int remaining = countdownRemaining;
        updatePanels(panel -> panel.setCountdownState(active, remaining));
    }

    private void updatePanels(Consumer<OverlayPanel> consumer) {
        if (!SwingUtilities.isEventDispatchThread()) {
            SwingUtilities.invokeLater(() -> updatePanels(consumer));
            return;
        }
        for (OverlayWindow overlay : overlays) {
            consumer.accept(overlay.panel);
        }
    }

    private static BufferedImage loadLogoImage() {
        try (InputStream stream = UpdateNotificationWindow.class.getResourceAsStream("/logo.png")) {
            if (stream == null) {
                AgentLogger.log(LogCategory.WARNING, "Nie znaleziono zasobu logo dla powiadomienia aktualizacji.");
                return null;
            }
            BufferedImage image = ImageIO.read(stream);
            if (image == null) {
                AgentLogger.log(LogCategory.WARNING, "Nie udało się wczytać obrazu logo dla powiadomienia aktualizacji.");
                return null;
            }
            return image;
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Błąd podczas wczytywania logo do powiadomienia aktualizacji: " + e.getMessage(), e);
            return null;
        }
    }

    private final class OverlayWindow extends JWindow {
        private final OverlayPanel panel;

        OverlayWindow(GraphicsConfiguration configuration) {
            super(configuration);
            setAlwaysOnTop(true);
            setFocusableWindowState(false);
            setAutoRequestFocus(false);
            setBackground(new Color(0, 0, 0, 0));
            panel = new OverlayPanel();
            setContentPane(panel);
            Rectangle bounds = configuration != null ? configuration.getBounds() : new Rectangle(Toolkit.getDefaultToolkit().getScreenSize());
            setBounds(bounds);
        }

        void updateInfo(AgentUpdateInfo info, ZoneId zone) {
            panel.updateInfo(info, zone);
        }

        void showOverlay() {
            panel.updateInfo(currentInfo, currentZone);
            panel.setGlowPhase(lastGlowPhase);
            panel.setCountdownState(countdownActive, countdownRemaining);
            setVisible(true);
            toFront();
        }

        void closeOverlay() {
            setVisible(false);
        }
    }

    private static final class OverlayPanel extends JPanel {
        private final JPanel content;
        private final JLabel headlineLabel;
        private final JLabel releaseLabel;
        private final JLabel latestLabel;
        private final JLabel noteLabel;
        private final JPanel changelogPanel;
        private final JLabel countdownLabel;
        private final JButton closeButton;
        private final WarningBadge warningBadge;
        private final LogoPanel logoPanel;
        private float backgroundPhase = 0.6f;

        OverlayPanel() {
            setOpaque(false);
            setLayout(new GridBagLayout());

            content = new JPanel();
            content.setOpaque(false);
            content.setLayout(new BoxLayout(content, BoxLayout.Y_AXIS));
            content.setBorder(javax.swing.BorderFactory.createEmptyBorder(60, 80, 80, 80));
            content.setAlignmentX(Component.CENTER_ALIGNMENT);
            content.setMaximumSize(new Dimension(1024, Integer.MAX_VALUE));

            logoPanel = LOGO_IMAGE != null ? new LogoPanel(LOGO_IMAGE) : null;
            if (logoPanel != null) {
                logoPanel.setAlignmentX(Component.CENTER_ALIGNMENT);
                content.add(logoPanel);
                content.add(Box.createVerticalStrut(20));
            }

            JLabel brandLabel = createLabel(Font.BOLD, 58);
            setCenteredHtml(brandLabel, "RemoteAccesor");
            content.add(brandLabel);
            content.add(Box.createVerticalStrut(28));

            warningBadge = new WarningBadge();
            warningBadge.setAlignmentX(Component.CENTER_ALIGNMENT);
            content.add(warningBadge);
            content.add(Box.createVerticalStrut(32));

            headlineLabel = createLabel(Font.BOLD, 44);
            content.add(headlineLabel);
            content.add(Box.createVerticalStrut(20));

            releaseLabel = createLabel(Font.PLAIN, 24);
            content.add(releaseLabel);
            content.add(Box.createVerticalStrut(8));

            latestLabel = createLabel(Font.PLAIN, 24);
            content.add(latestLabel);
            content.add(Box.createVerticalStrut(18));

            noteLabel = createLabel(Font.PLAIN, 22);
            noteLabel.setForeground(TEXT_MUTED);
            content.add(noteLabel);
            content.add(Box.createVerticalStrut(32));

            JLabel changelogHeader = createLabel(Font.BOLD, 28);
            setCenteredHtml(changelogHeader, "Lista zmian");
            content.add(changelogHeader);
            content.add(Box.createVerticalStrut(16));

            changelogPanel = new JPanel();
            changelogPanel.setOpaque(false);
            changelogPanel.setLayout(new BoxLayout(changelogPanel, BoxLayout.Y_AXIS));
            changelogPanel.setAlignmentX(Component.CENTER_ALIGNMENT);
            changelogPanel.setMaximumSize(new Dimension(860, Integer.MAX_VALUE));
            content.add(changelogPanel);
            content.add(Box.createVerticalStrut(32));

            countdownLabel = createLabel(Font.PLAIN, 22);
            countdownLabel.setForeground(TEXT_MUTED);
            content.add(countdownLabel);
            content.add(Box.createVerticalStrut(24));

            closeButton = new JButton("Zamknij komunikat") {
                @Override
                protected void paintComponent(Graphics g) {
                    Graphics2D g2 = (Graphics2D) g.create();
                    g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
                    Color base = (Color) getClientProperty("buttonColor");
                    if (base == null) {
                        base = PRIMARY_BUTTON_COLOR;
                    }
                    Color top = lightenColor(base, 0.3f);
                    Color bottom = darkenColor(base, 0.15f);
                    LinearGradientPaint gradient = new LinearGradientPaint(
                            0f,
                            0f,
                            0f,
                            getHeight(),
                            new float[]{0f, 1f},
                            new Color[]{top, bottom}
                    );
                    int arc = Math.round(getHeight() * 0.7f);
                    g2.setColor(new Color(15, 23, 42, 160));
                    g2.fillRoundRect(6, 8, getWidth() - 12, getHeight() - 12, arc, arc);
                    g2.setPaint(gradient);
                    g2.fillRoundRect(0, 0, getWidth(), getHeight(), arc, arc);
                    g2.setColor(new Color(255, 255, 255, 80));
                    g2.drawRoundRect(1, 1, getWidth() - 3, getHeight() - 3, arc - 2, arc - 2);
                    if (getModel().isRollover()) {
                        g2.setColor(new Color(255, 255, 255, 45));
                        g2.fillRoundRect(0, 0, getWidth(), getHeight(), arc, arc);
                    }
                    g2.dispose();
                    super.paintComponent(g);
                }

                @Override
                public Dimension getPreferredSize() {
                    Dimension preferred = super.getPreferredSize();
                    int height = Math.max(preferred.height, 68);
                    int width = Math.max(preferred.width, 340);
                    return new Dimension(width, height);
                }
            };
            closeButton.setFont(new Font("Segoe UI", Font.BOLD, 24));
            closeButton.setForeground(Color.WHITE);
            closeButton.setContentAreaFilled(false);
            closeButton.setFocusPainted(false);
            closeButton.setBorder(javax.swing.BorderFactory.createEmptyBorder(18, 48, 18, 48));
            closeButton.setBorderPainted(false);
            closeButton.setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
            closeButton.setAlignmentX(Component.CENTER_ALIGNMENT);
            closeButton.setHorizontalAlignment(SwingConstants.CENTER);
            closeButton.putClientProperty("buttonColor", PRIMARY_BUTTON_COLOR);
            content.add(closeButton);

            GridBagConstraints gbc = new GridBagConstraints();
            gbc.gridx = 0;
            gbc.gridy = 0;
            gbc.anchor = GridBagConstraints.CENTER;
            add(content, gbc);

            setCountdownState(false, COUNTDOWN_SECONDS);
        }

        void updateInfo(AgentUpdateInfo info, ZoneId zone) {
            String version = info != null ? info.targetVersion() : null;
            if (version == null || version.isBlank()) {
                version = info != null ? info.latestVersion() : null;
            }
            if (version == null || version.isBlank()) {
                version = "—";
            }
            setCenteredHtml(headlineLabel,
                    "Wymagana aktualizacja agenta do wersji <span style='color:#60a5fa;'>" + escapeHtml(version) + "</span>");

            String targetRelease = info != null ? info.formatReleaseLabel(info.targetReleasedAt(), zone) : null;
            if (targetRelease != null && !targetRelease.isBlank()) {
                setCenteredHtml(releaseLabel,
                        "Data premiery wymaganej wersji: <span style='color:#bae6fd;'>" + escapeHtml(targetRelease) + "</span>");
            } else {
                setCenteredHtml(releaseLabel,
                        "Data premiery wymaganej wersji: <span style='color:#bae6fd;'>brak danych</span>");
            }

            String latestVersion = info != null ? info.latestVersion() : null;
            String latestRelease = info != null ? info.formatReleaseLabel(info.latestReleasedAt(), zone) : null;
            if (latestVersion != null && !latestVersion.isBlank()) {
                StringBuilder latestBuilder = new StringBuilder("Najnowsza dostępna wersja: <span style='color:#bae6fd;'>")
                        .append(escapeHtml(latestVersion)).append("</span>");
                if (latestRelease != null && !latestRelease.isBlank()) {
                    latestBuilder.append(" (premiera ").append(escapeHtml(latestRelease)).append(")");
                }
                setCenteredHtml(latestLabel, latestBuilder.toString());
            } else {
                setCenteredHtml(latestLabel,
                        "Najnowsza dostępna wersja: <span style='color:#bae6fd;'>brak danych</span>");
            }

            if (info != null && info.forceNotification()) {
                noteLabel.setForeground(new Color(252, 211, 77));
                setCenteredHtml(noteLabel,
                        "Aktualizacja została oznaczona jako <strong>wymagana</strong> przez administratora.");
            } else {
                noteLabel.setForeground(TEXT_MUTED);
                setCenteredHtml(noteLabel,
                        "Zainstaluj aktualizację, aby korzystać z najnowszych funkcji i poprawek.");
            }

            List<String> lines = info != null ? info.targetChangelog() : List.of();
            changelogPanel.removeAll();
            if (lines == null || lines.isEmpty()) {
                JLabel empty = createLabel(Font.ITALIC, 22);
                empty.setForeground(TEXT_MUTED);
                setCenteredHtml(empty, "Brak informacji o zmianach.");
                changelogPanel.add(empty);
            } else {
                for (String line : lines) {
                    changelogPanel.add(createChangelogItem(line));
                    changelogPanel.add(Box.createVerticalStrut(12));
                }
                if (changelogPanel.getComponentCount() > 0) {
                    changelogPanel.remove(changelogPanel.getComponentCount() - 1);
                }
            }
            changelogPanel.revalidate();
            changelogPanel.repaint();
        }

        void setCloseAction(ActionListener listener) {
            closeButton.addActionListener(listener);
        }

        void setGlowPhase(float phase) {
            backgroundPhase = Math.max(0f, Math.min(phase, 1f));
            warningBadge.setGlowPhase(backgroundPhase);
            if (logoPanel != null) {
                logoPanel.setPulse(backgroundPhase);
            }
            repaint();
        }

        void setCountdownState(boolean active, int remainingSeconds) {
            if (active) {
                closeButton.putClientProperty("buttonColor", COUNTDOWN_BUTTON_COLOR);
                closeButton.setText("Wstrzymaj odliczanie");
                setCenteredHtml(countdownLabel,
                        "Okno zamknie się automatycznie za <span style='color:#fca5a5;'>"
                                + Math.max(0, remainingSeconds) + " s</span>.");
                closeButton.setToolTipText("Kliknij, aby zatrzymać odliczanie i pozostawić komunikat otwarty.");
            } else {
                closeButton.putClientProperty("buttonColor", PRIMARY_BUTTON_COLOR);
                closeButton.setText("Zamknij komunikat");
                setCenteredHtml(countdownLabel,
                        "Kliknij przycisk, aby zamknąć powiadomienie, gdy będziesz gotowy.");
                closeButton.setToolTipText("Rozpocznij odliczanie i zamknij powiadomienie.");
            }
            closeButton.repaint();
        }

        @Override
        protected void paintComponent(Graphics g) {
            super.paintComponent(g);
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();

            float offset = 0.25f + (backgroundPhase * 0.45f);
            LinearGradientPaint gradient = new LinearGradientPaint(
                    0f,
                    0f,
                    width,
                    height,
                    new float[]{0f, offset, 1f},
                    new Color[]{new Color(8, 24, 68), new Color(30, 64, 175), new Color(37, 99, 235)}
            );
            g2.setPaint(gradient);
            g2.fillRect(0, 0, width, height);

            RadialGradientPaint upperGlow = new RadialGradientPaint(
                    new Point2D.Float(width * 0.3f, height * (0.3f + 0.1f * backgroundPhase)),
                    Math.max(width, height) * 0.75f,
                    new float[]{0f, 1f},
                    new Color[]{new Color(56, 189, 248, 160), new Color(56, 189, 248, 0)}
            );
            g2.setPaint(upperGlow);
            g2.fillRect(0, 0, width, height);

            RadialGradientPaint lowerGlow = new RadialGradientPaint(
                    new Point2D.Float(width * 0.75f, height * 0.85f),
                    Math.max(width, height) * 0.7f,
                    new float[]{0f, 1f},
                    new Color[]{new Color(79, 70, 229, 180), new Color(79, 70, 229, 0)}
            );
            g2.setPaint(lowerGlow);
            g2.fillRect(0, 0, width, height);

            g2.setComposite(AlphaComposite.SrcOver.derive(0.28f + 0.22f * backgroundPhase));
            Shape wave = new Ellipse2D.Double(-width * 0.35, height * 0.15, width * 1.4, height * 0.9);
            AffineTransform transform = AffineTransform.getRotateInstance(-0.35 + (backgroundPhase * 0.25),
                    width / 2.0,
                    height / 2.0);
            g2.setPaint(new Color(15, 23, 42, 150));
            g2.fill(transform.createTransformedShape(wave));

            g2.setComposite(AlphaComposite.SrcOver.derive(0.18f + 0.2f * backgroundPhase));
            Shape waveTwo = new Ellipse2D.Double(width * 0.2, -height * 0.45, width, height * 1.4);
            AffineTransform transformTwo = AffineTransform.getRotateInstance(0.25 - (backgroundPhase * 0.2),
                    width * 0.7,
                    height * 0.3);
            g2.setPaint(new Color(37, 99, 235, 180));
            g2.fill(transformTwo.createTransformedShape(waveTwo));

            g2.setComposite(AlphaComposite.SrcOver);
            g2.dispose();
        }

        private JLabel createLabel(int style, int size) {
            JLabel label = new JLabel();
            label.setFont(new Font("Segoe UI", style, size));
            label.setForeground(TEXT_PRIMARY);
            label.setAlignmentX(Component.CENTER_ALIGNMENT);
            label.setHorizontalAlignment(SwingConstants.CENTER);
            label.setMaximumSize(new Dimension(860, Integer.MAX_VALUE));
            return label;
        }

        private JComponent createChangelogItem(String text) {
            JPanel item = new JPanel() {
                @Override
                protected void paintComponent(Graphics g) {
                    Graphics2D g2 = (Graphics2D) g.create();
                    g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
                    g2.setColor(new Color(15, 23, 42, 180));
                    g2.fillRoundRect(0, 0, getWidth(), getHeight(), 26, 26);
                    g2.setColor(new Color(59, 130, 246, 130));
                    g2.setStroke(new BasicStroke(1.4f));
                    g2.drawRoundRect(1, 1, getWidth() - 3, getHeight() - 3, 24, 24);
                    g2.dispose();
                    super.paintComponent(g);
                }
            };
            item.setOpaque(false);
            item.setLayout(new BoxLayout(item, BoxLayout.X_AXIS));
            item.setAlignmentX(Component.CENTER_ALIGNMENT);
            item.setBorder(javax.swing.BorderFactory.createEmptyBorder(12, 18, 12, 18));

            JLabel bullet = new JLabel("•");
            bullet.setFont(new Font("Segoe UI", Font.BOLD, 30));
            bullet.setForeground(ACCENT_COLOR);
            bullet.setAlignmentY(Component.TOP_ALIGNMENT);

            JLabel contentLabel = new JLabel("<html><div style='font-size:18px; line-height:1.4;'>"
                    + escapeHtml(text) + "</div></html>");
            contentLabel.setFont(new Font("Segoe UI", Font.PLAIN, 20));
            contentLabel.setForeground(TEXT_PRIMARY);
            contentLabel.setAlignmentY(Component.TOP_ALIGNMENT);
            contentLabel.setMaximumSize(new Dimension(760, Integer.MAX_VALUE));

            item.add(bullet);
            item.add(Box.createHorizontalStrut(14));
            item.add(contentLabel);
            return item;
        }

        private static Color lightenColor(Color color, float factor) {
            factor = Math.max(0f, Math.min(factor, 1f));
            int red = color.getRed() + Math.round((255 - color.getRed()) * factor);
            int green = color.getGreen() + Math.round((255 - color.getGreen()) * factor);
            int blue = color.getBlue() + Math.round((255 - color.getBlue()) * factor);
            return new Color(Math.min(255, red), Math.min(255, green), Math.min(255, blue));
        }

        private static Color darkenColor(Color color, float factor) {
            factor = Math.max(0f, Math.min(factor, 1f));
            int red = Math.round(color.getRed() * (1f - factor));
            int green = Math.round(color.getGreen() * (1f - factor));
            int blue = Math.round(color.getBlue() * (1f - factor));
            return new Color(Math.max(0, red), Math.max(0, green), Math.max(0, blue));
        }

        private static String escapeHtml(String value) {
            if (value == null) {
                return "";
            }
            return value.replace("&", "&amp;")
                    .replace("<", "&lt;")
                    .replace(">", "&gt;")
                    .replace("\"", "&quot;")
                    .replace("'", "&#39;");
        }

        private static void setCenteredHtml(JLabel label, String content) {
            label.setText("<html><div style='text-align:center;'>" + content + "</div></html>");
        }
    }

    private static final class WarningBadge extends JComponent {
        private float glowPhase = 0.6f;

        WarningBadge() {
            setOpaque(false);
            setPreferredSize(new Dimension(240, 240));
            setMinimumSize(new Dimension(200, 200));
            setMaximumSize(new Dimension(280, 280));
        }

        void setGlowPhase(float phase) {
            glowPhase = Math.max(0f, Math.min(phase, 1f));
            repaint();
        }

        @Override
        protected void paintComponent(Graphics g) {
            super.paintComponent(g);
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();
            int size = Math.min(width, height);
            int centerX = width / 2;
            int centerY = height / 2;

            float haloRadius = size * (0.58f + glowPhase * 0.18f);
            Color haloColor = new Color(252, 165, 165, Math.min(255, Math.round(140 + glowPhase * 100)));
            RadialGradientPaint haloPaint = new RadialGradientPaint(
                    new Point2D.Float(centerX, centerY),
                    haloRadius,
                    new float[]{0f, 1f},
                    new Color[]{haloColor, new Color(haloColor.getRed(), haloColor.getGreen(), haloColor.getBlue(), 0)}
            );
            g2.setPaint(haloPaint);
            int haloDiameter = Math.round(haloRadius * 2);
            g2.fillOval(Math.round(centerX - haloRadius), Math.round(centerY - haloRadius), haloDiameter, haloDiameter);

            float outerRingRadius = size * (0.7f + glowPhase * 0.08f);
            RadialGradientPaint outerRingPaint = new RadialGradientPaint(
                    new Point2D.Float(centerX, centerY),
                    outerRingRadius,
                    new float[]{0f, 1f},
                    new Color[]{new Color(239, 68, 68, 120), new Color(239, 68, 68, 0)}
            );
            g2.setPaint(outerRingPaint);
            int outerDiameter = Math.round(outerRingRadius * 2);
            g2.fillOval(Math.round(centerX - outerRingRadius), Math.round(centerY - outerRingRadius), outerDiameter, outerDiameter);

            int circleSize = Math.round(size * 0.68f);
            int circleX = centerX - circleSize / 2;
            int circleY = centerY - circleSize / 2;
            RadialGradientPaint bodyPaint = new RadialGradientPaint(
                    new Point2D.Float(centerX, circleY + circleSize * 0.4f),
                    circleSize * 0.75f,
                    new float[]{0f, 1f},
                    new Color[]{new Color(254, 215, 170), new Color(248, 113, 113)}
            );
            g2.setPaint(bodyPaint);
            g2.fillOval(circleX, circleY, circleSize, circleSize);
            g2.setStroke(new BasicStroke(6f));
            g2.setColor(new Color(127, 29, 29));
            g2.drawOval(circleX, circleY, circleSize, circleSize);

            int markWidth = Math.round(circleSize * 0.2f);
            int markHeight = Math.round(circleSize * 0.5f);
            int markX = centerX - markWidth / 2;
            int markY = circleY + Math.round(circleSize * 0.16f);
            g2.setColor(new Color(88, 28, 28));
            g2.fillRoundRect(markX, markY, markWidth, markHeight, markWidth, markWidth);

            int dotDiameter = Math.round(circleSize * 0.17f);
            int dotX = centerX - dotDiameter / 2;
            int dotY = markY + markHeight + Math.round(circleSize * 0.12f);
            g2.fillOval(dotX, dotY, dotDiameter, dotDiameter);

            g2.dispose();
        }
    }

    private static final class LogoPanel extends JComponent {
        private final BufferedImage image;
        private float pulse;

        LogoPanel(BufferedImage image) {
            this.image = image;
            setOpaque(false);
            int baseSize = image != null ? Math.max(image.getWidth(), image.getHeight()) : 0;
            int dimension = Math.max(260, Math.min(420, baseSize));
            Dimension preferred = new Dimension(dimension, dimension);
            setPreferredSize(preferred);
            setMinimumSize(new Dimension(Math.min(220, dimension), Math.min(220, dimension)));
            setMaximumSize(new Dimension(Math.max(320, dimension), Math.max(320, dimension)));
        }

        void setPulse(float value) {
            pulse = Math.max(0f, Math.min(value, 1f));
            repaint();
        }

        @Override
        protected void paintComponent(Graphics g) {
            super.paintComponent(g);
            if (image == null) {
                return;
            }
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            g2.setRenderingHint(RenderingHints.KEY_INTERPOLATION, RenderingHints.VALUE_INTERPOLATION_BICUBIC);
            int width = getWidth();
            int height = getHeight();
            int size = Math.min(width, height);
            int centerX = width / 2;
            int centerY = height / 2;

            float glowStrength = 0.35f + pulse * 0.45f;
            float glowRadius = size * (0.55f + 0.15f * pulse);
            RadialGradientPaint glowPaint = new RadialGradientPaint(
                    new Point2D.Float(centerX, centerY),
                    glowRadius,
                    new float[]{0f, 1f},
                    new Color[]{new Color(59, 130, 246, (int) (160 + 70 * pulse)), new Color(59, 130, 246, 0)}
            );
            g2.setPaint(glowPaint);
            int glowDiameter = Math.round(glowRadius * 2);
            g2.fillOval(Math.round(centerX - glowRadius), Math.round(centerY - glowRadius), glowDiameter, glowDiameter);

            g2.setComposite(AlphaComposite.SrcOver.derive(0.4f * glowStrength));
            Shape outerRing = new Ellipse2D.Double(centerX - glowRadius, centerY - glowRadius,
                    glowDiameter, glowDiameter);
            g2.setColor(new Color(94, 234, 212, 180));
            g2.draw(outerRing);
            g2.setComposite(AlphaComposite.SrcOver);

            int imageSize = Math.round(size * 0.8f);
            float ratio = Math.min((float) imageSize / image.getWidth(), (float) imageSize / image.getHeight());
            int drawWidth = Math.round(image.getWidth() * ratio);
            int drawHeight = Math.round(image.getHeight() * ratio);
            int imageX = centerX - drawWidth / 2;
            int imageY = centerY - drawHeight / 2;
            g2.drawImage(image,
                    imageX,
                    imageY,
                    imageX + drawWidth,
                    imageY + drawHeight,
                    0,
                    0,
                    image.getWidth(),
                    image.getHeight(),
                    null);
            g2.dispose();
        }
    }
}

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
import javax.swing.SwingUtilities;
import javax.swing.Timer;
import java.awt.BasicStroke;
import java.awt.Color;
import java.awt.Component;
import java.awt.Dimension;
import java.awt.Font;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.GraphicsConfiguration;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.GridBagConstraints;
import java.awt.GridBagLayout;
import java.awt.Image;
import java.awt.LinearGradientPaint;
import java.awt.RadialGradientPaint;
import java.awt.Rectangle;
import java.awt.RenderingHints;
import java.awt.Toolkit;
import java.awt.event.ActionListener;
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
    private static final Color PRIMARY_BUTTON_COLOR = new Color(15, 76, 129);
    private static final Color COUNTDOWN_BUTTON_COLOR = new Color(185, 28, 28);
    private static final Color TEXT_PRIMARY = new Color(17, 24, 39);
    private static final Color TEXT_MUTED = new Color(75, 85, 99);
    private static final Color CARD_BACKGROUND = new Color(255, 255, 255, 235);
    private static final Image LOGO_IMAGE = loadLogoImage();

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

    private static Image loadLogoImage() {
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
            int size = Math.min(image.getWidth(), image.getHeight());
            int target = Math.max(96, Math.min(128, size));
            return image.getScaledInstance(target, target, Image.SCALE_SMOOTH);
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
        private final JPanel card;
        private final JLabel headlineLabel;
        private final JLabel releaseLabel;
        private final JLabel latestLabel;
        private final JLabel noteLabel;
        private final JPanel changelogPanel;
        private final JButton closeButton;
        private final WarningBadge warningBadge;

        OverlayPanel() {
            setOpaque(false);
            setLayout(new GridBagLayout());

            card = new JPanel();
            card.setOpaque(true);
            card.setBackground(CARD_BACKGROUND);
            card.setBorder(javax.swing.BorderFactory.createEmptyBorder(32, 40, 40, 40));
            card.setLayout(new BoxLayout(card, BoxLayout.Y_AXIS));
            card.setAlignmentX(Component.CENTER_ALIGNMENT);
            card.setMaximumSize(new Dimension(760, 680));

            JPanel brandRow = new JPanel();
            brandRow.setOpaque(false);
            brandRow.setLayout(new java.awt.FlowLayout(java.awt.FlowLayout.CENTER, 16, 0));
            if (LOGO_IMAGE != null) {
                JLabel logoLabel = new JLabel(new javax.swing.ImageIcon(LOGO_IMAGE));
                brandRow.add(logoLabel);
            }
            JLabel brandLabel = new JLabel("RemoteAccesor");
            brandLabel.setFont(new Font("Segoe UI", Font.BOLD, 36));
            brandLabel.setForeground(TEXT_PRIMARY);
            brandRow.add(brandLabel);

            warningBadge = new WarningBadge();
            warningBadge.setAlignmentX(Component.CENTER_ALIGNMENT);

            headlineLabel = new JLabel("Wymagana aktualizacja agenta");
            headlineLabel.setFont(new Font("Segoe UI", Font.BOLD, 24));
            headlineLabel.setForeground(TEXT_PRIMARY);
            headlineLabel.setAlignmentX(Component.CENTER_ALIGNMENT);

            releaseLabel = new JLabel();
            releaseLabel.setFont(new Font("Segoe UI", Font.PLAIN, 18));
            releaseLabel.setForeground(TEXT_PRIMARY);
            releaseLabel.setAlignmentX(Component.CENTER_ALIGNMENT);

            latestLabel = new JLabel();
            latestLabel.setFont(new Font("Segoe UI", Font.PLAIN, 18));
            latestLabel.setForeground(TEXT_PRIMARY);
            latestLabel.setAlignmentX(Component.CENTER_ALIGNMENT);

            noteLabel = new JLabel();
            noteLabel.setFont(new Font("Segoe UI", Font.PLAIN, 17));
            noteLabel.setForeground(new Color(180, 83, 9));
            noteLabel.setAlignmentX(Component.CENTER_ALIGNMENT);

            JLabel changelogHeader = new JLabel("Lista zmian");
            changelogHeader.setFont(new Font("Segoe UI", Font.BOLD, 20));
            changelogHeader.setForeground(TEXT_PRIMARY);
            changelogHeader.setAlignmentX(Component.LEFT_ALIGNMENT);

            changelogPanel = new JPanel();
            changelogPanel.setOpaque(false);
            changelogPanel.setLayout(new BoxLayout(changelogPanel, BoxLayout.Y_AXIS));
            changelogPanel.setAlignmentX(Component.LEFT_ALIGNMENT);

            closeButton = new JButton("Zamknij");
            closeButton.setAlignmentX(Component.CENTER_ALIGNMENT);
            closeButton.setFont(new Font("Segoe UI", Font.BOLD, 18));
            closeButton.setBackground(PRIMARY_BUTTON_COLOR);
            closeButton.setForeground(Color.WHITE);
            closeButton.setFocusPainted(false);
            closeButton.setCursor(java.awt.Cursor.getPredefinedCursor(java.awt.Cursor.HAND_CURSOR));
            closeButton.setBorder(javax.swing.BorderFactory.createEmptyBorder(12, 36, 12, 36));
            closeButton.setOpaque(true);

            card.add(brandRow);
            card.add(javax.swing.Box.createVerticalStrut(24));
            card.add(warningBadge);
            card.add(javax.swing.Box.createVerticalStrut(24));
            card.add(headlineLabel);
            card.add(javax.swing.Box.createVerticalStrut(12));
            card.add(releaseLabel);
            card.add(javax.swing.Box.createVerticalStrut(4));
            card.add(latestLabel);
            card.add(javax.swing.Box.createVerticalStrut(12));
            card.add(noteLabel);
            card.add(javax.swing.Box.createVerticalStrut(16));
            card.add(changelogHeader);
            card.add(javax.swing.Box.createVerticalStrut(8));
            card.add(changelogPanel);
            card.add(javax.swing.Box.createVerticalStrut(28));
            card.add(closeButton);

            GridBagConstraints gbc = new GridBagConstraints();
            gbc.gridx = 0;
            gbc.gridy = 0;
            gbc.fill = GridBagConstraints.NONE;
            add(card, gbc);
        }

        void updateInfo(AgentUpdateInfo info, ZoneId zone) {
            String version = info != null ? info.targetVersion() : null;
            if (version == null || version.isBlank()) {
                version = info != null ? info.latestVersion() : null;
            }
            if (version == null || version.isBlank()) {
                version = "—";
            }
            headlineLabel.setText("Wymagana aktualizacja agenta do wersji " + version);

            String targetRelease = info != null ? info.formatReleaseLabel(info.targetReleasedAt(), zone) : null;
            releaseLabel.setText(targetRelease != null
                    ? "Data premiery wymaganej wersji: " + targetRelease
                    : "Data premiery wymaganej wersji: brak danych");

            String latestVersion = info != null ? info.latestVersion() : null;
            String latestRelease = info != null ? info.formatReleaseLabel(info.latestReleasedAt(), zone) : null;
            if (latestVersion != null && !latestVersion.isBlank()) {
                StringBuilder builder = new StringBuilder("Najnowsza dostępna wersja: ")
                        .append(latestVersion);
                if (latestRelease != null && !latestRelease.isBlank()) {
                    builder.append(" (premiera ").append(latestRelease).append(')');
                }
                latestLabel.setText(builder.toString());
            } else {
                latestLabel.setText("Najnowsza dostępna wersja: brak danych");
            }

            if (info != null && info.forceNotification()) {
                noteLabel.setForeground(new Color(185, 83, 26));
                noteLabel.setText("Aktualizacja została oznaczona jako wymagana przez administratora.");
            } else {
                noteLabel.setForeground(TEXT_MUTED);
                noteLabel.setText("Zainstaluj aktualizację, aby korzystać z najnowszych funkcji i poprawek.");
            }

            List<String> lines = info != null ? info.targetChangelog() : List.of();
            changelogPanel.removeAll();
            if (lines == null || lines.isEmpty()) {
                JLabel empty = new JLabel("Brak informacji o zmianach.");
                empty.setFont(new Font("Segoe UI", Font.ITALIC, 16));
                empty.setForeground(TEXT_MUTED);
                empty.setAlignmentX(Component.LEFT_ALIGNMENT);
                changelogPanel.add(empty);
            } else {
                for (String line : lines) {
                    JLabel item = new JLabel("• " + line);
                    item.setFont(new Font("Segoe UI", Font.PLAIN, 16));
                    item.setForeground(TEXT_PRIMARY);
                    item.setAlignmentX(Component.LEFT_ALIGNMENT);
                    changelogPanel.add(item);
                }
            }
            changelogPanel.revalidate();
            changelogPanel.repaint();
        }

        void setCloseAction(ActionListener listener) {
            closeButton.addActionListener(listener);
        }

        void setGlowPhase(float phase) {
            warningBadge.setGlowPhase(phase);
        }

        void setCountdownState(boolean active, int remainingSeconds) {
            if (active) {
                closeButton.setBackground(COUNTDOWN_BUTTON_COLOR);
                int display = Math.max(0, remainingSeconds);
                closeButton.setText("Zamknij " + display + "s");
                closeButton.setToolTipText("Kliknij, aby anulować zamykanie powiadomienia.");
            } else {
                closeButton.setBackground(PRIMARY_BUTTON_COLOR);
                closeButton.setText("Zamknij");
                closeButton.setToolTipText("Rozpocznij odliczanie i zamknij powiadomienie.");
            }
        }

        @Override
        protected void paintComponent(Graphics g) {
            super.paintComponent(g);
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();
            LinearGradientPaint paint = new LinearGradientPaint(
                    0f,
                    0f,
                    0f,
                    height,
                    new float[]{0f, 1f},
                    new Color[]{new Color(14, 72, 129), new Color(32, 130, 201)}
            );
            g2.setPaint(paint);
            g2.fillRect(0, 0, width, height);
            g2.dispose();
        }
    }

    private static final class WarningBadge extends JComponent {
        private float glowPhase = 0.6f;

        WarningBadge() {
            setOpaque(false);
            setPreferredSize(new Dimension(150, 150));
            setMinimumSize(new Dimension(120, 120));
            setMaximumSize(new Dimension(180, 180));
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
            float glowRadius = size * 0.48f;
            Color glowColor = new Color(249, 115, 22, Math.min(255, Math.round(80 + (glowPhase * 120))));
            RadialGradientPaint glowPaint = new RadialGradientPaint(
                    new Point2D.Float(centerX, centerY),
                    glowRadius,
                    new float[]{0f, 1f},
                    new Color[]{glowColor, new Color(glowColor.getRed(), glowColor.getGreen(), glowColor.getBlue(), 0)}
            );
            g2.setPaint(glowPaint);
            g2.fillOval(Math.round(centerX - glowRadius), Math.round(centerY - glowRadius),
                    Math.round(glowRadius * 2), Math.round(glowRadius * 2));

            int circleSize = Math.round(size * 0.72f);
            int circleX = centerX - circleSize / 2;
            int circleY = centerY - circleSize / 2;
            g2.setColor(new Color(253, 186, 116));
            g2.fillOval(circleX, circleY, circleSize, circleSize);
            g2.setStroke(new BasicStroke(4f));
            g2.setColor(new Color(124, 45, 18));
            g2.drawOval(circleX, circleY, circleSize, circleSize);

            int markWidth = Math.round(circleSize * 0.18f);
            int markHeight = Math.round(circleSize * 0.48f);
            int markX = centerX - markWidth / 2;
            int markY = circleY + Math.round(circleSize * 0.18f);
            g2.setColor(new Color(102, 44, 18));
            g2.fillRoundRect(markX, markY, markWidth, markHeight, markWidth, markWidth);

            int dotDiameter = Math.round(circleSize * 0.16f);
            int dotX = centerX - dotDiameter / 2;
            int dotY = markY + markHeight + Math.round(circleSize * 0.1f);
            g2.fillOval(dotX, dotY, dotDiameter, dotDiameter);

            g2.dispose();
        }
    }
}

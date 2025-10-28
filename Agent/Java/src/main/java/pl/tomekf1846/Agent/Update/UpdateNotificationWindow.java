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
    private static final Color NOTE_WARNING_COLOR = new Color(252, 211, 77);
    private static final Color ACCENT_COLOR = new Color(96, 165, 250);
    private static final BufferedImage LOGO_IMAGE = loadLogoImage();
    private static final double BASE_WIDTH = 1920.0;
    private static final double BASE_HEIGHT = 1080.0;
    private static final double MIN_SCALE = 0.35;
    private static final double MAX_SCALE = 1.75;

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
                overlays.forEach(OverlayWindow::applyMetrics);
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

    private static double clampScale(double value) {
        if (Double.isNaN(value) || Double.isInfinite(value) || value <= 0) {
            return 1.0;
        }
        return Math.max(MIN_SCALE, Math.min(value, MAX_SCALE));
    }

    private static double calculateScale(GraphicsConfiguration configuration, Rectangle bounds) {
        if (bounds == null) {
            return 1.0;
        }
        double widthScale = bounds.getWidth() / BASE_WIDTH;
        double heightScale = bounds.getHeight() / BASE_HEIGHT;
        double scale = Math.min(widthScale, heightScale);
        if (scale < 1.0) {
            scale *= 0.96;
        }
        if (configuration != null) {
            AffineTransform transform = configuration.getDefaultTransform();
            double transformScale = Math.max(transform.getScaleX(), transform.getScaleY());
            if (transformScale > 1.0) {
                scale *= transformScale;
            }
        }
        return clampScale(scale);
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
        private final Rectangle deviceBounds;
        private final double scale;

        OverlayWindow(GraphicsConfiguration configuration) {
            super(configuration);
            setAlwaysOnTop(true);
            setFocusableWindowState(false);
            setAutoRequestFocus(false);
            setBackground(new Color(0, 0, 0, 0));
            panel = new OverlayPanel();
            setContentPane(panel);
            Rectangle bounds = configuration != null
                    ? configuration.getBounds()
                    : new Rectangle(Toolkit.getDefaultToolkit().getScreenSize());
            deviceBounds = new Rectangle(bounds);
            scale = calculateScale(configuration, deviceBounds);
            setBounds(deviceBounds);
            panel.applyDisplayMetrics(deviceBounds, scale);
        }

        void applyMetrics() {
            panel.applyDisplayMetrics(deviceBounds, scale);
        }

        void updateInfo(AgentUpdateInfo info, ZoneId zone) {
            panel.updateInfo(info, zone);
        }

        void showOverlay() {
            panel.applyDisplayMetrics(deviceBounds, scale);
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
        private final List<FontTarget> fontTargets = new ArrayList<>();
        private final List<FontTarget> dynamicFontTargets = new ArrayList<>();
        private final List<SpacerTarget> verticalSpacers = new ArrayList<>();
        private String lastHeadlineHtml = "";
        private String lastReleaseHtml = "";
        private String lastLatestHtml = "";
        private String lastNoteHtml = "";
        private Color lastNoteColor = TEXT_MUTED;
        private List<String> lastChangelogLines = List.of();
        private double scale = 1.0;
        private final int baseBorderTop = 60;
        private final int baseBorderBottom = 80;
        private final int baseBorderSide = 80;
        private final int baseContentMaxWidth = 1024;
        private final int baseChangelogMaxWidth = 860;
        private final int closeButtonPaddingVertical = 18;
        private final int closeButtonPaddingHorizontal = 48;
        private final int closeButtonMinHeight = 68;
        private final int closeButtonMinWidth = 340;
        private float backgroundPhase = 0.6f;

        OverlayPanel() {
            setOpaque(false);
            setLayout(new GridBagLayout());

            content = new JPanel();
            content.setOpaque(false);
            content.setLayout(new BoxLayout(content, BoxLayout.Y_AXIS));
            content.setBorder(javax.swing.BorderFactory.createEmptyBorder(baseBorderTop, baseBorderSide, baseBorderBottom, baseBorderSide));
            content.setAlignmentX(Component.CENTER_ALIGNMENT);
            content.setMaximumSize(new Dimension(baseContentMaxWidth, Integer.MAX_VALUE));

            logoPanel = LOGO_IMAGE != null ? new LogoPanel(LOGO_IMAGE) : null;
            if (logoPanel != null) {
                logoPanel.setAlignmentX(Component.CENTER_ALIGNMENT);
                content.add(logoPanel);
                addVerticalSpacing(20);
            }

            JLabel brandLabel = createLabel(Font.BOLD, 58);
            setCenteredHtml(brandLabel, "RemoteAccesor");
            content.add(brandLabel);
            addVerticalSpacing(28);

            warningBadge = new WarningBadge();
            warningBadge.setAlignmentX(Component.CENTER_ALIGNMENT);
            content.add(warningBadge);
            addVerticalSpacing(32);

            headlineLabel = createLabel(Font.BOLD, 44);
            content.add(headlineLabel);
            addVerticalSpacing(20);

            releaseLabel = createLabel(Font.PLAIN, 24);
            content.add(releaseLabel);
            addVerticalSpacing(8);

            latestLabel = createLabel(Font.PLAIN, 24);
            content.add(latestLabel);
            addVerticalSpacing(18);

            noteLabel = createLabel(Font.PLAIN, 22);
            noteLabel.setForeground(TEXT_MUTED);
            content.add(noteLabel);
            addVerticalSpacing(32);

            JLabel changelogHeader = createLabel(Font.BOLD, 28);
            setCenteredHtml(changelogHeader, "Lista zmian");
            content.add(changelogHeader);
            addVerticalSpacing(16);

            changelogPanel = new JPanel();
            changelogPanel.setOpaque(false);
            changelogPanel.setLayout(new BoxLayout(changelogPanel, BoxLayout.Y_AXIS));
            changelogPanel.setAlignmentX(Component.CENTER_ALIGNMENT);
            changelogPanel.setMaximumSize(new Dimension(baseChangelogMaxWidth, Integer.MAX_VALUE));
            content.add(changelogPanel);
            addVerticalSpacing(32);

            countdownLabel = createLabel(Font.PLAIN, 22);
            countdownLabel.setForeground(TEXT_MUTED);
            content.add(countdownLabel);
            addVerticalSpacing(24);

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
                    int height = Math.max(Math.max(44, Math.round(closeButtonMinHeight * (float) scale)), preferred.height);
                    int width = Math.max(Math.max(220, Math.round(closeButtonMinWidth * (float) scale)), preferred.width);
                    return new Dimension(width, height);
                }
            };
            registerFont(closeButton, Font.BOLD, 24);
            closeButton.setForeground(Color.WHITE);
            closeButton.setContentAreaFilled(false);
            closeButton.setFocusPainted(false);
            closeButton.setBorder(javax.swing.BorderFactory.createEmptyBorder(
                    closeButtonPaddingVertical,
                    closeButtonPaddingHorizontal,
                    closeButtonPaddingVertical,
                    closeButtonPaddingHorizontal
            ));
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
            String nextHeadline = "Wymagana aktualizacja agenta do wersji <span style='color:#60a5fa;'>"
                    + escapeHtml(version) + "</span>";
            if (!Objects.equals(nextHeadline, lastHeadlineHtml)) {
                setCenteredHtml(headlineLabel, nextHeadline);
                lastHeadlineHtml = nextHeadline;
            }

            String targetRelease = info != null ? info.formatReleaseLabel(info.targetReleasedAt(), zone) : null;
            String nextRelease;
            if (targetRelease != null && !targetRelease.isBlank()) {
                nextRelease = "Data premiery wymaganej wersji: <span style='color:#bae6fd;'>"
                        + escapeHtml(targetRelease) + "</span>";
            } else {
                nextRelease = "Data premiery wymaganej wersji: <span style='color:#bae6fd;'>brak danych</span>";
            }
            if (!Objects.equals(nextRelease, lastReleaseHtml)) {
                setCenteredHtml(releaseLabel, nextRelease);
                lastReleaseHtml = nextRelease;
            }

            String latestVersion = info != null ? info.latestVersion() : null;
            String latestRelease = info != null ? info.formatReleaseLabel(info.latestReleasedAt(), zone) : null;
            String nextLatest;
            if (latestVersion != null && !latestVersion.isBlank()) {
                boolean sameVersion = version != null && version.equals(latestVersion);
                boolean sameRelease = targetRelease != null && targetRelease.equals(latestRelease);
                StringBuilder latestBuilder;
                if (sameVersion) {
                    latestBuilder = new StringBuilder("Najnowsza dostępna wersja to również <span style='color:#bae6fd;'>")
                            .append(escapeHtml(latestVersion)).append("</span>.");
                } else {
                    latestBuilder = new StringBuilder("Najnowsza dostępna wersja: <span style='color:#bae6fd;'>")
                            .append(escapeHtml(latestVersion)).append("</span>");
                    if (latestRelease != null && !latestRelease.isBlank() && !sameRelease) {
                        latestBuilder.append(" (premiera ").append(escapeHtml(latestRelease)).append(")");
                    }
                }
                nextLatest = latestBuilder.toString();
            } else {
                nextLatest = "Najnowsza dostępna wersja: <span style='color:#bae6fd;'>brak danych</span>";
            }
            if (!Objects.equals(nextLatest, lastLatestHtml)) {
                setCenteredHtml(latestLabel, nextLatest);
                lastLatestHtml = nextLatest;
            }

            boolean forceNotification = info != null && info.forceNotification();
            Color nextNoteColor = forceNotification ? NOTE_WARNING_COLOR : TEXT_MUTED;
            if (!Objects.equals(nextNoteColor, lastNoteColor)) {
                noteLabel.setForeground(nextNoteColor);
                lastNoteColor = nextNoteColor;
            }
            String nextNote = forceNotification
                    ? "Aktualizacja została oznaczona jako <strong>wymagana</strong> przez administratora."
                    : "Zainstaluj aktualizację, aby korzystać z najnowszych funkcji i poprawek.";
            if (!Objects.equals(nextNote, lastNoteHtml)) {
                setCenteredHtml(noteLabel, nextNote);
                lastNoteHtml = nextNote;
            }

            List<String> lines = info != null ? info.targetChangelog() : List.of();
            List<String> normalizedLines;
            if (lines == null || lines.isEmpty()) {
                normalizedLines = List.of();
            } else {
                List<String> temp = new ArrayList<>(lines.size());
                for (String line : lines) {
                    temp.add(line != null ? line : "");
                }
                normalizedLines = List.copyOf(temp);
            }
            if (!Objects.equals(normalizedLines, lastChangelogLines)) {
                lastChangelogLines = normalizedLines;
                dynamicFontTargets.clear();
                changelogPanel.removeAll();
                if (normalizedLines.isEmpty()) {
                    JLabel empty = new JLabel();
                    empty.setAlignmentX(Component.CENTER_ALIGNMENT);
                    empty.setHorizontalAlignment(SwingConstants.CENTER);
                    registerDynamicFont(empty, Font.ITALIC, 22);
                    empty.setForeground(TEXT_MUTED);
                    setCenteredHtml(empty, "Brak informacji o zmianach.");
                    changelogPanel.add(empty);
                } else {
                    for (int i = 0; i < normalizedLines.size(); i++) {
                        String line = normalizedLines.get(i);
                        changelogPanel.add(createChangelogItem(line));
                        if (i < normalizedLines.size() - 1) {
                            changelogPanel.add(Box.createVerticalStrut(Math.max(6, Math.round(12 * (float) scale))));
                        }
                    }
                }
                changelogPanel.revalidate();
                changelogPanel.repaint();
            }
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
                        "Kliknij przycisk, aby rozpocząć 15-sekundowe odliczanie do zamknięcia powiadomienia.");
                closeButton.setToolTipText("Rozpocznij odliczanie prowadzące do zamknięcia powiadomienia.");
            }
            closeButton.repaint();
        }

        void applyDisplayMetrics(Rectangle bounds, double newScale) {
            double appliedScale = clampScale(newScale);
            int maxWidthLimit = -1;
            int maxHeightLimit = -1;
            if (bounds != null) {
                if (bounds.width > 0) {
                    maxWidthLimit = Math.round(bounds.width * 0.94f);
                }
                if (bounds.height > 0) {
                    maxHeightLimit = Math.round(bounds.height * 0.94f);
                }
            }

            for (int attempt = 0; attempt < 3; attempt++) {
                applyScaleInternal(bounds, appliedScale);
                if (bounds == null) {
                    break;
                }
                content.revalidate();
                Dimension preferred = content.getPreferredSize();
                double nextScale = appliedScale;
                boolean adjust = false;
                if (maxWidthLimit > 0 && preferred.width > maxWidthLimit && preferred.width > 0) {
                    double ratio = (double) maxWidthLimit / (double) preferred.width;
                    if (ratio < 1.0) {
                        nextScale = Math.min(nextScale, appliedScale * ratio);
                        adjust = true;
                    }
                }
                if (maxHeightLimit > 0 && preferred.height > maxHeightLimit && preferred.height > 0) {
                    double ratio = (double) maxHeightLimit / (double) preferred.height;
                    if (ratio < 1.0) {
                        nextScale = Math.min(nextScale, appliedScale * ratio);
                        adjust = true;
                    }
                }

                nextScale = clampScale(nextScale);
                if (!adjust || nextScale >= appliedScale - 0.001) {
                    break;
                }
                appliedScale = nextScale;
            }
        }

        private void applyScaleInternal(Rectangle bounds, double effectiveScale) {
            scale = effectiveScale;
            for (FontTarget target : fontTargets) {
                target.apply(scale);
            }
            for (FontTarget target : dynamicFontTargets) {
                target.apply(scale);
            }
            for (SpacerTarget spacer : verticalSpacers) {
                spacer.apply(scale);
            }

            int top = Math.max(32, Math.round(baseBorderTop * (float) scale));
            int side = Math.max(36, Math.round(baseBorderSide * (float) scale));
            int bottom = Math.max(40, Math.round(baseBorderBottom * (float) scale));
            content.setBorder(javax.swing.BorderFactory.createEmptyBorder(top, side, bottom, side));

            int maxWidth = Math.round(baseContentMaxWidth * (float) scale);
            if (bounds != null && bounds.width > 0) {
                int limit = Math.round(bounds.width * 0.9f);
                maxWidth = Math.min(maxWidth, limit);
            }
            int minimumWidth = Math.round(620f * (float) scale);
            if (maxWidth < minimumWidth) {
                maxWidth = minimumWidth;
            }
            content.setMaximumSize(new Dimension(maxWidth, Integer.MAX_VALUE));

            int changelogWidth = Math.min(Math.round(baseChangelogMaxWidth * (float) scale), maxWidth);
            changelogPanel.setMaximumSize(new Dimension(changelogWidth, Integer.MAX_VALUE));

            if (logoPanel != null) {
                logoPanel.applyScale(scale);
            }
            warningBadge.applyScale(scale);

            int paddingVertical = Math.max(12, Math.round(closeButtonPaddingVertical * (float) scale));
            int paddingHorizontal = Math.max(28, Math.round(closeButtonPaddingHorizontal * (float) scale));
            closeButton.setBorder(javax.swing.BorderFactory.createEmptyBorder(
                    paddingVertical,
                    paddingHorizontal,
                    paddingVertical,
                    paddingHorizontal
            ));
            closeButton.revalidate();
            revalidate();
            repaint();
        }

        private void addVerticalSpacing(int baseHeight) {
            Box.Filler filler = (Box.Filler) Box.createVerticalStrut(baseHeight);
            verticalSpacers.add(new SpacerTarget(filler, baseHeight));
            content.add(filler);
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
            registerFont(label, style, size);
            label.setForeground(TEXT_PRIMARY);
            label.setAlignmentX(Component.CENTER_ALIGNMENT);
            label.setHorizontalAlignment(SwingConstants.CENTER);
            label.setMaximumSize(new Dimension(860, Integer.MAX_VALUE));
            return label;
        }

        private void registerFont(JComponent component, int style, int size) {
            fontTargets.add(new FontTarget(component, style, size));
            component.setFont(new Font("Segoe UI", style, size));
        }

        private void registerDynamicFont(JComponent component, int style, int size) {
            FontTarget target = new FontTarget(component, style, size);
            dynamicFontTargets.add(target);
            target.apply(scale);
        }

        private JComponent createChangelogItem(String text) {
            JPanel item = new JPanel() {
                @Override
                protected void paintComponent(Graphics g) {
                    Graphics2D g2 = (Graphics2D) g.create();
                    g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
                    int arc = Math.max(18, Math.round(26 * (float) scale));
                    g2.setColor(new Color(15, 23, 42, 180));
                    g2.fillRoundRect(0, 0, getWidth(), getHeight(), arc, arc);
                    g2.setColor(new Color(59, 130, 246, 130));
                    float strokeWidth = Math.max(1.1f, 1.4f * (float) scale);
                    g2.setStroke(new BasicStroke(strokeWidth));
                    int outlineArc = Math.max(14, Math.round(24 * (float) scale));
                    g2.drawRoundRect(1, 1, getWidth() - 3, getHeight() - 3, outlineArc, outlineArc);
                    g2.dispose();
                    super.paintComponent(g);
                }
            };
            item.setOpaque(false);
            item.setLayout(new BoxLayout(item, BoxLayout.X_AXIS));
            item.setAlignmentX(Component.CENTER_ALIGNMENT);
            int paddingVertical = Math.max(8, Math.round(12 * (float) scale));
            int paddingHorizontal = Math.max(12, Math.round(18 * (float) scale));
            item.setBorder(javax.swing.BorderFactory.createEmptyBorder(paddingVertical, paddingHorizontal, paddingVertical, paddingHorizontal));

            JLabel bullet = new JLabel("•");
            registerDynamicFont(bullet, Font.BOLD, 30);
            bullet.setForeground(ACCENT_COLOR);
            bullet.setAlignmentY(Component.TOP_ALIGNMENT);

            JLabel contentLabel = new JLabel();
            registerDynamicFont(contentLabel, Font.PLAIN, 20);
            int fontSize = Math.max(14, Math.round(18 * (float) scale));
            contentLabel.setText("<html><div style='font-size:" + fontSize + "px; line-height:1.45;'>"
                    + escapeHtml(text) + "</div></html>");
            contentLabel.setForeground(TEXT_PRIMARY);
            contentLabel.setAlignmentY(Component.TOP_ALIGNMENT);
            int maxWidth = Math.max(360, Math.round(760 * (float) scale));
            contentLabel.setMaximumSize(new Dimension(maxWidth, Integer.MAX_VALUE));

            item.add(bullet);
            item.add(Box.createHorizontalStrut(Math.max(6, Math.round(14 * (float) scale))));
            item.add(contentLabel);
            return item;
        }

        private static final class FontTarget {
            private final JComponent component;
            private final int style;
            private final int size;

            FontTarget(JComponent component, int style, int size) {
                this.component = component;
                this.style = style;
                this.size = size;
            }

            void apply(double scale) {
                int scaledSize = Math.max(12, Math.round((float) size * (float) scale));
                component.setFont(new Font("Segoe UI", style, scaledSize));
            }
        }

        private static final class SpacerTarget {
            private final Box.Filler filler;
            private final int baseLength;

            SpacerTarget(Box.Filler filler, int baseLength) {
                this.filler = filler;
                this.baseLength = baseLength;
            }

            void apply(double scale) {
                int length = Math.max(0, Math.round(baseLength * (float) scale));
                Dimension dimension = new Dimension(0, length);
                filler.changeShape(dimension, dimension, dimension);
            }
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
        private final int basePreferred = 240;
        private final int baseMinimum = 200;
        private final int baseMaximum = 280;

        WarningBadge() {
            setOpaque(false);
            applyScale(1.0);
        }

        void setGlowPhase(float phase) {
            glowPhase = Math.max(0f, Math.min(phase, 1f));
            repaint();
        }

        void applyScale(double scale) {
            int preferred = Math.max(160, Math.round(basePreferred * (float) scale));
            int minimum = Math.max(120, Math.round(baseMinimum * (float) scale));
            int maximum = Math.max(preferred, Math.round(baseMaximum * (float) scale));
            Dimension preferredSize = new Dimension(preferred, preferred);
            Dimension minimumSize = new Dimension(minimum, minimum);
            Dimension maximumSize = new Dimension(maximum, maximum);
            setPreferredSize(preferredSize);
            setMinimumSize(minimumSize);
            setMaximumSize(maximumSize);
            revalidate();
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
        private final int basePreferred;
        private final int baseMinimum;
        private final int baseMaximum;

        LogoPanel(BufferedImage image) {
            this.image = image;
            setOpaque(false);
            int baseSize = image != null ? Math.max(image.getWidth(), image.getHeight()) : 0;
            int dimension = Math.max(260, Math.min(420, baseSize));
            basePreferred = dimension;
            baseMinimum = Math.min(220, dimension);
            baseMaximum = Math.max(320, dimension);
            applyScale(1.0);
        }

        void setPulse(float value) {
            pulse = Math.max(0f, Math.min(value, 1f));
            repaint();
        }

        void applyScale(double scale) {
            int preferred = Math.max(180, Math.round(basePreferred * (float) scale));
            int minimum = Math.max(140, Math.round(baseMinimum * (float) scale));
            int maximum = Math.max(preferred, Math.round(baseMaximum * (float) scale));
            Dimension preferredSize = new Dimension(preferred, preferred);
            Dimension minimumSize = new Dimension(minimum, minimum);
            Dimension maximumSize = new Dimension(maximum, maximum);
            setPreferredSize(preferredSize);
            setMinimumSize(minimumSize);
            setMaximumSize(maximumSize);
            revalidate();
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

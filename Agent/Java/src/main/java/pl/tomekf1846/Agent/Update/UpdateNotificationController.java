package pl.tomekf1846.Agent.Update;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.System.InputLockManager;

import javax.imageio.ImageIO;
import javax.swing.Box;
import javax.swing.BoxLayout;
import javax.swing.JButton;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.JScrollPane;
import javax.swing.SwingConstants;
import javax.swing.SwingUtilities;
import javax.swing.Timer;
import javax.swing.JWindow;
import java.awt.BasicStroke;
import java.awt.BorderLayout;
import java.awt.Color;
import java.awt.Dimension;
import java.awt.Font;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.GraphicsConfiguration;
import java.awt.GradientPaint;
import java.awt.Point;
import java.awt.Rectangle;
import java.awt.RenderingHints;
import java.awt.event.ActionEvent;
import java.awt.event.ActionListener;
import java.awt.image.BufferedImage;
import java.io.IOException;
import java.io.InputStream;
import java.util.ArrayList;
import java.util.List;
import java.util.Objects;

public final class UpdateNotificationController {
    private final Object lock = new Object();
    private final List<NotificationWindow> windows = new ArrayList<>();
    private final InputLockManager inputLockManager = InputLockManager.getInstance();
    private final BufferedImage logoImage = loadLogoImage();

    private UpdateNotificationModel model;
    private Timer countdownTimer;
    private int countdownSeconds;
    private boolean countdownActive;

    public void show(UpdateNotificationModel model) {
        Objects.requireNonNull(model, "model");
        if (GraphicsEnvironment.isHeadless()) {
            AgentLogger.log(LogCategory.WARNING, "Środowisko nie obsługuje GUI – pomijam okno UNG.");
            return;
        }
        synchronized (lock) {
            this.model = model;
        }
        runOnEdt(() -> {
            synchronized (lock) {
                if (windows.isEmpty()) {
                    createWindows();
                }
                for (NotificationWindow window : windows) {
                    window.setModel(model);
                    window.updateCountdown(countdownActive, countdownSeconds);
                    window.showWindow();
                }
            }
        });
        inputLockManager.lockKeyboard();
    }

    public void hide() {
        runOnEdt(() -> {
            synchronized (lock) {
                stopCountdown(false);
                for (NotificationWindow window : windows) {
                    window.closeWindow();
                }
                windows.clear();
            }
            inputLockManager.unlockKeyboard();
        });
    }

    public boolean isShowing() {
        synchronized (lock) {
            return !windows.isEmpty();
        }
    }

    public void toggleCountdown() {
        runOnEdt(() -> {
            synchronized (lock) {
                if (countdownActive) {
                    stopCountdown(true);
                } else {
                    startCountdown();
                }
                updateButtonStates();
            }
        });
    }

    private void startCountdown() {
        countdownSeconds = 15;
        countdownActive = true;
        if (countdownTimer != null) {
            countdownTimer.stop();
        }
        countdownTimer = new Timer(1000, new ActionListener() {
            @Override
            public void actionPerformed(ActionEvent e) {
                runOnEdt(() -> {
                    synchronized (lock) {
                        countdownSeconds--;
                        if (countdownSeconds <= 0) {
                            stopCountdown(false);
                            updateButtonStates();
                            hide();
                        } else {
                            updateButtonStates();
                        }
                    }
                });
            }
        });
        countdownTimer.setRepeats(true);
        countdownTimer.start();
    }

    private void stopCountdown(boolean resetLabel) {
        countdownActive = false;
        countdownSeconds = 0;
        if (countdownTimer != null) {
            countdownTimer.stop();
            countdownTimer = null;
        }
        if (resetLabel) {
            updateButtonStates();
        }
    }

    private void updateButtonStates() {
        for (NotificationWindow window : windows) {
            window.updateCountdown(countdownActive, countdownSeconds);
        }
    }

    private void createWindows() {
        windows.clear();
        GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
        GraphicsDevice[] devices = environment.getScreenDevices();
        if (devices == null || devices.length == 0) {
            AgentLogger.log(LogCategory.WARNING, "Nie znaleziono monitorów do wyświetlenia UNG.");
            return;
        }
        for (GraphicsDevice device : devices) {
            GraphicsConfiguration configuration = device.getDefaultConfiguration();
            NotificationWindow window = new NotificationWindow(configuration);
            if (model != null) {
                window.setModel(model);
            }
            windows.add(window);
        }
    }

    private void runOnEdt(Runnable task) {
        if (SwingUtilities.isEventDispatchThread()) {
            task.run();
        } else {
            SwingUtilities.invokeLater(task);
        }
    }

    private BufferedImage loadLogoImage() {
        try (InputStream stream = UpdateNotificationController.class.getResourceAsStream("/logo.png")) {
            if (stream != null) {
                return ImageIO.read(stream);
            }
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się wczytać logo dla okna UNG: " + e.getMessage(), e);
        }
        return null;
    }

    private final class NotificationWindow extends JWindow {
        private final WarningIconPanel warningIcon;
        private final JLabel messageLabel;
        private final JLabel releaseLabel;
        private final JLabel latestLabel;
        private final JPanel changelogPanel;
        private final JButton closeButton;

        NotificationWindow(GraphicsConfiguration configuration) {
            super(configuration);
            setAlwaysOnTop(true);
            setFocusableWindowState(false);
            setAutoRequestFocus(false);

            GradientPanel root = new GradientPanel();
            root.setLayout(new BorderLayout(0, 24));
            root.setBorder(javax.swing.BorderFactory.createEmptyBorder(24, 32, 24, 32));
            setContentPane(root);

            JPanel header = new JPanel();
            header.setOpaque(false);
            header.setLayout(new BoxLayout(header, BoxLayout.X_AXIS));
            if (logoImage != null) {
                JLabel logoLabel = new JLabel(new javax.swing.ImageIcon(logoImage));
                logoLabel.setAlignmentY(0.5f);
                header.add(logoLabel);
                header.add(Box.createHorizontalStrut(16));
            }
            JLabel brandLabel = new JLabel("RemoteAccesor");
            brandLabel.setFont(new Font("Segoe UI", Font.BOLD, 32));
            brandLabel.setForeground(Color.WHITE);
            header.add(brandLabel);
            header.add(Box.createHorizontalGlue());
            root.add(header, BorderLayout.NORTH);

            JPanel content = new JPanel();
            content.setOpaque(false);
            content.setLayout(new BoxLayout(content, BoxLayout.Y_AXIS));

            warningIcon = new WarningIconPanel();
            warningIcon.setAlignmentX(0.5f);
            warningIcon.setPreferredSize(new Dimension(160, 160));
            content.add(Box.createVerticalGlue());
            content.add(warningIcon);
            content.add(Box.createVerticalStrut(20));

            messageLabel = new JLabel("Wymagana aktualizacja agenta", SwingConstants.CENTER);
            messageLabel.setFont(new Font("Segoe UI", Font.BOLD, 24));
            messageLabel.setForeground(Color.WHITE);
            messageLabel.setAlignmentX(0.5f);
            content.add(messageLabel);

            releaseLabel = new JLabel("", SwingConstants.CENTER);
            releaseLabel.setFont(new Font("Segoe UI", Font.PLAIN, 16));
            releaseLabel.setForeground(new Color(210, 225, 255));
            releaseLabel.setAlignmentX(0.5f);
            content.add(Box.createVerticalStrut(6));
            content.add(releaseLabel);

            latestLabel = new JLabel("", SwingConstants.CENTER);
            latestLabel.setFont(new Font("Segoe UI", Font.PLAIN, 15));
            latestLabel.setForeground(new Color(148, 163, 184));
            latestLabel.setAlignmentX(0.5f);
            content.add(Box.createVerticalStrut(6));
            content.add(latestLabel);

            content.add(Box.createVerticalStrut(20));

            changelogPanel = new JPanel();
            changelogPanel.setOpaque(false);
            changelogPanel.setLayout(new BoxLayout(changelogPanel, BoxLayout.Y_AXIS));

            JScrollPane changelogScroll = new JScrollPane(changelogPanel);
            changelogScroll.setOpaque(false);
            changelogScroll.getViewport().setOpaque(false);
            changelogScroll.setBorder(javax.swing.BorderFactory.createEmptyBorder());
            changelogScroll.setPreferredSize(new Dimension(480, 220));
            changelogScroll.setMaximumSize(new Dimension(Integer.MAX_VALUE, 280));

            content.add(changelogScroll);
            content.add(Box.createVerticalGlue());

            root.add(content, BorderLayout.CENTER);

            closeButton = new JButton("Zamknij");
            closeButton.setFont(new Font("Segoe UI", Font.BOLD, 16));
            closeButton.setFocusPainted(false);
            closeButton.addActionListener(e -> toggleCountdown());

            JPanel footer = new JPanel();
            footer.setOpaque(false);
            footer.setLayout(new BoxLayout(footer, BoxLayout.X_AXIS));
            footer.add(Box.createHorizontalGlue());
            footer.add(closeButton);
            footer.add(Box.createHorizontalGlue());
            root.add(footer, BorderLayout.SOUTH);

            Rectangle bounds = configuration != null ? configuration.getBounds() : GraphicsEnvironment.getLocalGraphicsEnvironment().getMaximumWindowBounds();
            setBounds(bounds);
        }

        void setModel(UpdateNotificationModel model) {
            messageLabel.setText("Wymagana aktualizacja agenta do wersji " + model.getTargetVersion());
            String releaseText = model.getReleaseLabel().isEmpty()
                    ? ""
                    : "Data premiery: " + model.getReleaseLabel();
            releaseLabel.setText(releaseText);
            String latestText = "Najnowsza wersja: " + model.getLatestVersion();
            if (!Objects.equals(model.getLatestReleaseLabel(), model.getReleaseLabel()) && !model.getLatestReleaseLabel().isEmpty()) {
                latestText += " (" + model.getLatestReleaseLabel() + ")";
            }
            latestLabel.setText(latestText);

            changelogPanel.removeAll();
            List<String> lines = model.getChangelog();
            if (lines.isEmpty()) {
                JLabel empty = new JLabel("Brak dodatkowych informacji o zmianach.");
                empty.setForeground(new Color(203, 213, 225));
                empty.setFont(new Font("Segoe UI", Font.ITALIC, 14));
                empty.setAlignmentX(0f);
                changelogPanel.add(empty);
            } else {
                for (String line : lines) {
                    JLabel bullet = new JLabel("• " + line);
                    bullet.setForeground(Color.WHITE);
                    bullet.setFont(new Font("Segoe UI", Font.PLAIN, 15));
                    bullet.setAlignmentX(0f);
                    changelogPanel.add(bullet);
                    changelogPanel.add(Box.createVerticalStrut(4));
                }
            }
            changelogPanel.revalidate();
            changelogPanel.repaint();
            warningIcon.setRecommended(model.isRecommended());
        }

        void updateCountdown(boolean active, int seconds) {
            if (!active) {
                closeButton.setText("Zamknij");
                closeButton.setEnabled(true);
            } else {
                closeButton.setText("Zamknij " + seconds + "s");
                closeButton.setEnabled(true);
            }
        }

        void showWindow() {
            setVisible(true);
            toFront();
        }

        void closeWindow() {
            setVisible(false);
            dispose();
        }
    }

    private static final class GradientPanel extends JPanel {
        GradientPanel() {
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            super.paintComponent(g);
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_RENDERING, RenderingHints.VALUE_RENDER_QUALITY);
            float width = getWidth();
            float height = getHeight();
            Color start = new Color(29, 78, 216, 220);
            Color end = new Color(17, 24, 39, 240);
            g2.setPaint(new GradientPaint(0, 0, start, width, height, end));
            g2.fillRect(0, 0, getWidth(), getHeight());
            g2.dispose();
        }
    }

    private static final class WarningIconPanel extends JPanel {
        private static final Color GLOW_COLOR = new Color(250, 204, 21, 120);
        private static final Color ICON_COLOR = new Color(254, 215, 170);
        private final Timer glowTimer;
        private float phase;
        private boolean recommended;

        WarningIconPanel() {
            setOpaque(false);
            glowTimer = new Timer(60, e -> {
                phase += 0.05f;
                if (phase > Math.PI * 2) {
                    phase -= (float) (Math.PI * 2);
                }
                repaint();
            });
            glowTimer.start();
        }

        void setRecommended(boolean recommended) {
            this.recommended = recommended;
        }

        @Override
        protected void paintComponent(Graphics g) {
            super.paintComponent(g);
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int size = Math.min(getWidth(), getHeight());
            int centerX = getWidth() / 2;
            int centerY = getHeight() / 2;
            float normalized = 0.5f + 0.5f * (float) Math.sin(phase);
            int glowRadius = (int) (size * (0.55f + normalized * 0.15f));
            Color glow = new Color(GLOW_COLOR.getRed(), GLOW_COLOR.getGreen(), GLOW_COLOR.getBlue(), (int) (80 + normalized * 100));
            g2.setPaint(new java.awt.RadialGradientPaint(new Point(centerX, centerY), glowRadius,
                    new float[] {0f, 1f}, new Color[] {glow, new Color(0, 0, 0, 0)}));
            g2.fillRect(0, 0, getWidth(), getHeight());

            int iconSize = (int) (size * 0.55f);
            int iconX = centerX - iconSize / 2;
            int iconY = centerY - iconSize / 2;
            g2.setColor(ICON_COLOR);
            java.awt.geom.Path2D triangle = new java.awt.geom.Path2D.Float();
            triangle.moveTo(centerX, iconY);
            triangle.lineTo(iconX + iconSize, iconY + iconSize);
            triangle.lineTo(iconX, iconY + iconSize);
            triangle.closePath();
            g2.fill(triangle);

            g2.setColor(new Color(17, 24, 39));
            int exWidth = (int) (iconSize * 0.18f);
            int exHeight = (int) (iconSize * 0.45f);
            int exX = centerX - exWidth / 2;
            int exY = iconY + (int) (iconSize * 0.32f);
            g2.fillRoundRect(exX, exY, exWidth, exHeight, exWidth, exWidth);
            int dotSize = exWidth;
            g2.fillOval(centerX - dotSize / 2, iconY + iconSize - dotSize - 10, dotSize, dotSize);

            if (recommended) {
                g2.setColor(new Color(248, 113, 113, 180));
                g2.setStroke(new BasicStroke(4f));
                g2.draw(triangle);
            }

            g2.dispose();
        }
    }
}

package pl.tomekf1846.Agent.Panel;

import javax.swing.JComponent;
import javax.swing.JWindow;
import javax.swing.Timer;
import javax.swing.SwingUtilities;
import java.awt.AlphaComposite;
import java.awt.BasicStroke;
import java.awt.Color;
import java.awt.Dimension;
import java.awt.GradientPaint;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.RenderingHints;
import java.awt.geom.RoundRectangle2D;
import java.awt.image.BufferedImage;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Simple splash screen displayed while the main window prepares. The splash is
 * intentionally lightweight and implemented purely with Swing to avoid
 * initialising JavaFX early.
 */
final class PanelSplashScreen {
    private static final int SPLASH_WIDTH = 420;
    private static final int SPLASH_HEIGHT = 320;
    private static final int CORNER_RADIUS = 36;

    private final JWindow window;
    private final SplashComponent splashComponent;
    private final AtomicBoolean closed = new AtomicBoolean(false);
    private Timer showTimer;

    PanelSplashScreen(BufferedImage logo) {
        Objects.requireNonNull(logo, "logo");
        this.window = new JWindow();
        this.window.setBackground(new Color(0, 0, 0, 0));
        this.window.setAlwaysOnTop(true);
        this.splashComponent = new SplashComponent(logo);
        this.window.getContentPane().add(splashComponent);
        this.window.pack();
        this.window.setLocationRelativeTo(null);
    }

    void show(long durationMillis, Runnable onDurationElapsed) {
        if (closed.get()) {
            if (onDurationElapsed != null) {
                onDurationElapsed.run();
            }
            return;
        }
        long duration = Math.max(600, durationMillis);
        long start = System.nanoTime();
        window.setOpacity(0f);
        window.setVisible(true);
        showTimer = new Timer(16, event -> {
            double elapsed = (System.nanoTime() - start) / 1_000_000.0;
            double progress = Math.min(1.0, elapsed / duration);
            float eased = (float) easeInOut(progress);
            float opacity = Math.min(1f, eased);
            window.setOpacity(opacity);
            splashComponent.setScale(0.9 + 0.1 * eased);
            splashComponent.setGlowStrength((float) Math.min(1.0, progress * 1.2));
            if (progress >= 1.0) {
                ((Timer) event.getSource()).stop();
                if (onDurationElapsed != null) {
                    onDurationElapsed.run();
                }
            }
        });
        showTimer.start();
    }

    void fadeOut(long durationMillis, Runnable afterFade) {
        if (closed.getAndSet(true)) {
            if (afterFade != null) {
                afterFade.run();
            }
            return;
        }
        if (showTimer != null && showTimer.isRunning()) {
            showTimer.stop();
        }
        long duration = Math.max(200, durationMillis);
        long start = System.nanoTime();
        Timer fade = new Timer(16, event -> {
            double elapsed = (System.nanoTime() - start) / 1_000_000.0;
            double progress = Math.min(1.0, elapsed / duration);
            float opacity = (float) Math.max(0.0, 1.0 - easeInOut(progress));
            window.setOpacity(opacity);
            splashComponent.setScale(1.0 + 0.02 * progress);
            if (progress >= 1.0) {
                ((Timer) event.getSource()).stop();
                window.setVisible(false);
                window.dispose();
                if (afterFade != null) {
                    afterFade.run();
                }
            }
        });
        fade.start();
    }

    void updateStatus(String status, double progress) {
        if (closed.get()) {
            return;
        }
        SwingUtilities.invokeLater(() -> splashComponent.setStatus(status, progress));
    }

    void showOfflineMessage(String title, String details) {
        if (closed.get()) {
            return;
        }
        SwingUtilities.invokeLater(() -> splashComponent.setErrorStatus(title, details));
    }

    private double easeInOut(double t) {
        return t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
    }

    private static final class SplashComponent extends JComponent {
        private final BufferedImage logo;
        private final double baseLogoScale;
        private final double baseLogoHeight;
        private double scale = 0.9;
        private float glowStrength = 0f;
        private String statusText = "Uruchamianie aplikacji";
        private String secondaryStatusText;
        private double progressValue = -1.0;
        private boolean errorStatus;

        SplashComponent(BufferedImage logo) {
            this.logo = logo;
            double referenceSize = 148.0;
            this.baseLogoScale = referenceSize > 0
                    ? referenceSize / Math.max(logo.getWidth(), logo.getHeight())
                    : 1.0;
            this.baseLogoHeight = logo.getHeight() * baseLogoScale;
            setPreferredSize(new Dimension(SPLASH_WIDTH, SPLASH_HEIGHT));
            setOpaque(false);
        }

        void setScale(double scale) {
            this.scale = scale;
            repaint();
        }

        void setGlowStrength(float glowStrength) {
            this.glowStrength = glowStrength;
            repaint();
        }

        void setStatus(String status, double progress) {
            if (status != null && !status.isBlank()) {
                this.statusText = status;
            }
            if (!Double.isNaN(progress)) {
                if (progress < 0) {
                    this.progressValue = -1.0;
                } else {
                    this.progressValue = Math.max(0.0, Math.min(1.0, progress));
                }
            }
            this.secondaryStatusText = null;
            this.errorStatus = false;
            repaint();
        }

        void setErrorStatus(String primary, String secondary) {
            if (primary != null && !primary.isBlank()) {
                this.statusText = primary;
            } else {
                this.statusText = "Brak połączenia z internetem";
            }
            if (secondary != null && !secondary.isBlank()) {
                this.secondaryStatusText = secondary;
            } else {
                this.secondaryStatusText = null;
            }
            this.progressValue = -1.0;
            this.errorStatus = true;
            repaint();
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            g2.setRenderingHint(RenderingHints.KEY_RENDERING, RenderingHints.VALUE_RENDER_QUALITY);
            g2.setRenderingHint(RenderingHints.KEY_INTERPOLATION, RenderingHints.VALUE_INTERPOLATION_BICUBIC);

            int shadowSize = 18;
            for (int i = shadowSize; i > 0; i--) {
                float opacity = (float) i / (shadowSize * 55f);
                g2.setColor(new Color(8, 12, 24, Math.round(opacity * 255)));
                g2.fill(new RoundRectangle2D.Double(
                        i - 1,
                        i - 1,
                        getWidth() - (i - 1) * 2,
                        getHeight() - (i - 1) * 2,
                        CORNER_RADIUS + i,
                        CORNER_RADIUS + i
                ));
            }

            GradientPaint background = new GradientPaint(
                    0, 0, new Color(15, 24, 41, 250),
                    getWidth(), getHeight(), new Color(26, 45, 79, 235)
            );
            g2.setPaint(background);
            g2.fillRoundRect(0, 0, getWidth(), getHeight(), CORNER_RADIUS, CORNER_RADIUS);

            g2.setComposite(AlphaComposite.SrcOver.derive(Math.min(1f, glowStrength)));
            g2.setPaint(new GradientPaint(0, 0, new Color(66, 112, 255, 90), 0, getHeight(), new Color(112, 72, 255, 40)));
            g2.fillRoundRect(6, 6, getWidth() - 12, getHeight() - 12, CORNER_RADIUS - 8, CORNER_RADIUS - 8);
            g2.setComposite(AlphaComposite.SrcOver);

            g2.setColor(new Color(90, 110, 162, 180));
            g2.setStroke(new BasicStroke(1.4f));
            g2.drawRoundRect(1, 1, getWidth() - 3, getHeight() - 3, CORNER_RADIUS, CORNER_RADIUS);

            g2.setColor(new Color(198, 210, 238));
            g2.setFont(getFont().deriveFont(28f));
            String title = "RemoteAccesor";
            int titleWidth = g2.getFontMetrics().stringWidth(title);
            int titleX = (getWidth() - titleWidth) / 2;
            int titleY = getHeight() - 72;
            g2.drawString(title, titleX, titleY);

            g2.setFont(getFont().deriveFont(errorStatus ? 17f : 16f));
            Color primaryStatusColor = errorStatus ? new Color(252, 208, 162) : new Color(138, 156, 200);
            g2.setColor(primaryStatusColor);
            int primaryWidth = g2.getFontMetrics().stringWidth(statusText);
            int primaryX = (getWidth() - primaryWidth) / 2;
            int primaryY = titleY + 26;
            g2.drawString(statusText, primaryX, primaryY);

            int contentBottom = primaryY;
            if (secondaryStatusText != null) {
                g2.setFont(getFont().deriveFont(14f));
                g2.setColor(errorStatus ? new Color(242, 186, 150) : new Color(120, 140, 196));
                int secondaryWidth = g2.getFontMetrics().stringWidth(secondaryStatusText);
                int secondaryX = (getWidth() - secondaryWidth) / 2;
                int secondaryY = primaryY + 22;
                g2.drawString(secondaryStatusText, secondaryX, secondaryY);
                contentBottom = secondaryY;
            }

            if (!errorStatus && progressValue >= 0) {
                int barWidth = Math.min(getWidth() - 120, 260);
                int barHeight = 8;
                int barX = (getWidth() - barWidth) / 2;
                int barY = contentBottom + 12;
                g2.setColor(new Color(34, 46, 74, 220));
                g2.fillRoundRect(barX, barY, barWidth, barHeight, barHeight, barHeight);
                int fillWidth = (int) Math.round(barWidth * progressValue);
                if (fillWidth > 0) {
                    g2.setPaint(new GradientPaint(barX, barY, new Color(92, 132, 252), barX + barWidth, barY, new Color(124, 92, 252)));
                    g2.fillRoundRect(barX, barY, fillWidth, barHeight, barHeight, barHeight);
                }
                g2.setColor(new Color(120, 140, 196, 200));
                g2.drawRoundRect(barX, barY, barWidth, barHeight, barHeight, barHeight);
            }

            double maxLogoSize = 148;
            double appliedScale = baseLogoScale * scale;
            double scaledWidth = logo.getWidth() * appliedScale;
            double scaledHeight = logo.getHeight() * appliedScale;
            double baseHeight = baseLogoHeight;
            double x = (getWidth() - scaledWidth) / 2.0;
            double y = 72 - (scaledHeight - baseHeight) / 2.0;

            g2.translate(x + scaledWidth / 2.0, y + scaledHeight / 2.0);
            g2.scale(appliedScale, appliedScale);
            g2.translate(-logo.getWidth() / 2.0, -logo.getHeight() / 2.0);
            g2.drawImage(logo, 0, 0, null);

            g2.dispose();
        }
    }
}

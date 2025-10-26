package pl.tomekf1846.Agent.System;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import javax.imageio.ImageIO;
import javax.swing.Box;
import javax.swing.BoxLayout;
import javax.swing.ImageIcon;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.JWindow;
import javax.swing.SwingConstants;
import javax.swing.SwingUtilities;
import java.awt.BorderLayout;
import java.awt.Color;
import java.awt.Component;
import java.awt.Dimension;
import java.awt.Font;
import java.awt.Graphics2D;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.GraphicsConfiguration;
import java.awt.LinearGradientPaint;
import java.awt.MultipleGradientPaint;
import java.awt.Point;
import java.awt.RadialGradientPaint;
import java.awt.Rectangle;
import java.awt.RenderingHints;
import java.awt.image.BufferedImage;
import java.io.ByteArrayInputStream;
import java.net.URL;
import java.util.ArrayList;
import java.util.Base64;
import java.util.Collections;
import java.util.List;

public final class LockScreenController {
    private final Object overlayLock = new Object();
    private final List<OverlayWindow> overlays = new ArrayList<>();

    public void show(LockScreenConfiguration config) {
        if (config == null) {
            config = LockScreenConfiguration.defaultConfiguration();
        }
        if (GraphicsEnvironment.isHeadless()) {
            AgentLogger.log(LogCategory.WARNING, "Środowisko jest uruchomione w trybie bezgłowym – blokada ekranu nie będzie" +
                    " wyświetlana.");
            return;
        }
        LockScreenConfiguration finalConfig = config;
        Runnable task = () -> {
            synchronized (overlayLock) {
                if (overlays.isEmpty()) {
                    createOverlays(finalConfig);
                } else {
                    overlays.forEach(overlay -> overlay.updateConfiguration(finalConfig));
                }
                overlays.forEach(OverlayWindow::showOverlay);
            }
        };
        runOnEdt(task);
    }

    public void hide() {
        if (GraphicsEnvironment.isHeadless()) {
            return;
        }
        runOnEdt(() -> {
            synchronized (overlayLock) {
                for (OverlayWindow overlay : overlays) {
                    overlay.closeOverlay();
                }
                overlays.clear();
            }
        });
    }

    private void createOverlays(LockScreenConfiguration config) {
        GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
        GraphicsDevice[] devices = environment.getScreenDevices();
        if (devices == null || devices.length == 0) {
            AgentLogger.log(LogCategory.WARNING, "Nie znaleziono monitorów do wyświetlenia blokady ekranu.");
            return;
        }
        for (GraphicsDevice device : devices) {
            GraphicsConfiguration gc = device.getDefaultConfiguration();
            OverlayWindow window = new OverlayWindow(gc);
            window.updateConfiguration(config);
            overlays.add(window);
        }
    }

    private void runOnEdt(Runnable task) {
        if (SwingUtilities.isEventDispatchThread()) {
            task.run();
        } else {
            SwingUtilities.invokeLater(task);
        }
    }

    private static final class OverlayWindow extends JWindow {
        private final LockScreenPanel panel;

        OverlayWindow(GraphicsConfiguration configuration) {
            super(configuration);
            setAlwaysOnTop(true);
            setFocusableWindowState(false);
            setAutoRequestFocus(false);
            panel = new LockScreenPanel();
            setContentPane(panel);
            Rectangle bounds = configuration.getBounds();
            setBounds(bounds);
        }

        void updateConfiguration(LockScreenConfiguration configuration) {
            Rectangle bounds = getGraphicsConfiguration() != null
                    ? getGraphicsConfiguration().getBounds()
                    : getBounds();
            panel.setConfiguration(configuration, bounds);
        }

        void showOverlay() {
            setVisible(true);
            toFront();
        }

        void closeOverlay() {
            setVisible(false);
            dispose();
        }
    }

    private static final class LockScreenPanel extends JPanel {
        private static final Color DEFAULT_TEXT_COLOR = new Color(0x11, 0x18, 0x27);
        private static final Font MESSAGE_FONT = new Font("Segoe UI", Font.BOLD, 42);
        private static final Font LINE_FONT = new Font("Segoe UI", Font.PLAIN, 24);

        private final JLabel messageLabel = new JLabel();
        private final JPanel linesPanel = new JPanel();
        private final JLabel imageLabel = new JLabel();

        private LockScreenConfiguration configuration = LockScreenConfiguration.defaultConfiguration();
        private BufferedImage image;
        private Rectangle availableBounds;

        LockScreenPanel() {
            setLayout(new BorderLayout());
            setOpaque(false);

            JPanel content = new JPanel();
            content.setOpaque(false);
            content.setLayout(new BoxLayout(content, BoxLayout.Y_AXIS));

            messageLabel.setFont(MESSAGE_FONT);
            messageLabel.setHorizontalAlignment(SwingConstants.CENTER);
            messageLabel.setAlignmentX(Component.CENTER_ALIGNMENT);

            linesPanel.setOpaque(false);
            linesPanel.setLayout(new BoxLayout(linesPanel, BoxLayout.Y_AXIS));

            imageLabel.setHorizontalAlignment(SwingConstants.CENTER);
            imageLabel.setAlignmentX(Component.CENTER_ALIGNMENT);

            content.add(Box.createVerticalGlue());
            content.add(imageLabel);
            content.add(Box.createVerticalStrut(32));
            content.add(messageLabel);
            content.add(Box.createVerticalStrut(16));
            content.add(linesPanel);
            content.add(Box.createVerticalGlue());

            add(content, BorderLayout.CENTER);
        }

        void setConfiguration(LockScreenConfiguration config, Rectangle bounds) {
            if (config == null) {
                config = LockScreenConfiguration.defaultConfiguration();
            }
            this.configuration = config;
            this.availableBounds = bounds != null ? new Rectangle(bounds) : null;
            this.image = loadImage(config.getImage());
            updateContent();
            repaint();
        }

        private void updateContent() {
            Color textColor = parseColor(configuration.getTextColor(), DEFAULT_TEXT_COLOR);
            messageLabel.setForeground(textColor);
            messageLabel.setFont(MESSAGE_FONT);
            messageLabel.setText(wrapCentered(configuration.getMessage()));

            linesPanel.removeAll();
            List<String> lines = configuration.getLines();
            if (lines != null && !lines.isEmpty()) {
                for (String line : lines) {
                    JLabel label = new JLabel(wrapCentered(line));
                    label.setAlignmentX(Component.CENTER_ALIGNMENT);
                    label.setHorizontalAlignment(SwingConstants.CENTER);
                    label.setForeground(textColor);
                    label.setFont(LINE_FONT);
                    linesPanel.add(label);
                    linesPanel.add(Box.createVerticalStrut(8));
                }
                if (linesPanel.getComponentCount() > 0) {
                    linesPanel.remove(linesPanel.getComponentCount() - 1);
                }
            }
            linesPanel.revalidate();
            linesPanel.repaint();

            updateImageLabel();
        }

        private void updateImageLabel() {
            if (image == null) {
                imageLabel.setVisible(false);
                imageLabel.setIcon(null);
                return;
            }
            Rectangle bounds = availableBounds != null ? availableBounds : getBounds();
            if (bounds == null) {
                bounds = new Rectangle(new Dimension(1280, 720));
            }
            int maxWidth = (int) Math.round(bounds.getWidth() * 0.6);
            int maxHeight = (int) Math.round(bounds.getHeight() * 0.45);
            if (maxWidth <= 0 || maxHeight <= 0) {
                maxWidth = image.getWidth();
                maxHeight = image.getHeight();
            }
            double scale = Math.min(1.0,
                    Math.min((double) maxWidth / image.getWidth(), (double) maxHeight / image.getHeight()));
            int targetWidth = Math.max(1, (int) Math.round(image.getWidth() * scale));
            int targetHeight = Math.max(1, (int) Math.round(image.getHeight() * scale));

            BufferedImage scaled = new BufferedImage(targetWidth, targetHeight, BufferedImage.TYPE_INT_ARGB);
            Graphics2D g2 = scaled.createGraphics();
            g2.setRenderingHint(RenderingHints.KEY_INTERPOLATION, RenderingHints.VALUE_INTERPOLATION_BICUBIC);
            g2.drawImage(image, 0, 0, targetWidth, targetHeight, null);
            g2.dispose();

            imageLabel.setIcon(new ImageIcon(scaled));
            imageLabel.setVisible(true);
        }

        @Override
        protected void paintComponent(java.awt.Graphics g) {
            super.paintComponent(g);
            Graphics2D g2d = (Graphics2D) g.create();
            g2d.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            paintBackground(g2d);
            g2d.dispose();
        }

        private void paintBackground(Graphics2D g2d) {
            int width = getWidth();
            int height = getHeight();
            if (width <= 0 || height <= 0) {
                return;
            }
            LockScreenConfiguration.Background background = configuration.getBackground();
            if (background == null) {
                background = LockScreenConfiguration.fromPayload(Collections.emptyMap()).getBackground();
            }
            double opacity = clampOpacity(background.getOpacity());
            Color base = parseColor(background.getColor(), Color.WHITE);
            Color baseWithAlpha = applyOpacity(base, opacity);
            if ("gradient".equalsIgnoreCase(background.getMode()) && background.getGradient() != null) {
                LockScreenConfiguration.Gradient gradient = background.getGradient();
                Color startBase = parseColor(gradient.getStart(), base);
                Color endBase = parseColor(gradient.getEnd(), startBase);
                Color start = applyOpacity(startBase, opacity);
                Color end = applyOpacity(endBase, opacity);
                if ("radial".equalsIgnoreCase(gradient.getType())) {
                    float radius = Math.max(width, height);
                    Point center = new Point(width / 2, height / 2);
                    RadialGradientPaint paint = new RadialGradientPaint(center, radius,
                            new float[]{0f, 1f}, new Color[]{start, end}, MultipleGradientPaint.CycleMethod.NO_CYCLE);
                    g2d.setPaint(paint);
                    g2d.fillRect(0, 0, width, height);
                } else {
                    double angle = Math.toRadians(gradient.getAngle());
                    float half = (float) Math.sqrt(width * width + height * height) / 2f;
                    float centerX = width / 2f;
                    float centerY = height / 2f;
                    float x1 = centerX + (float) (Math.cos(angle) * half);
                    float y1 = centerY - (float) (Math.sin(angle) * half);
                    float x0 = centerX - (float) (Math.cos(angle) * half);
                    float y0 = centerY + (float) (Math.sin(angle) * half);
                    LinearGradientPaint paint = new LinearGradientPaint(x0, y0, x1, y1,
                            new float[]{0f, 1f}, new Color[]{start, end});
                    g2d.setPaint(paint);
                    g2d.fillRect(0, 0, width, height);
                }
            } else {
                g2d.setColor(baseWithAlpha);
                g2d.fillRect(0, 0, width, height);
            }
        }

        private static String wrapCentered(String text) {
            if (text == null || text.isBlank()) {
                return "";
            }
            return "<html><div style='text-align:center;'>" + escapeHtml(text) + "</div></html>";
        }

        private static Color parseColor(String value, Color fallback) {
            if (value == null || value.isBlank()) {
                return fallback;
            }
            String text = value.trim();
            if (!text.startsWith("#")) {
                text = "#" + text;
            }
            if (text.length() == 4) {
                text = "#" + text.substring(1, 2).repeat(2)
                        + text.substring(2, 3).repeat(2)
                        + text.substring(3, 4).repeat(2);
            }
            try {
                return Color.decode(text);
            } catch (NumberFormatException e) {
                return fallback;
            }
        }

        private static String escapeHtml(String value) {
            return value.replace("&", "&amp;")
                    .replace("<", "&lt;")
                    .replace(">", "&gt;")
                    .replace("\"", "&quot;")
                    .replace("'", "&#39;");
        }

        private static double clampOpacity(double value) {
            if (!Double.isFinite(value)) {
                return 1.0;
            }
            return Math.max(0.0, Math.min(1.0, value));
        }

        private static Color applyOpacity(Color color, double opacity) {
            Color base = color != null ? color : Color.WHITE;
            int alpha = (int) Math.round(clampOpacity(opacity) * 255.0);
            return new Color(base.getRed(), base.getGreen(), base.getBlue(), alpha);
        }

        private BufferedImage loadImage(LockScreenConfiguration.ImageDefinition imageDefinition) {
            if (imageDefinition == null) {
                return null;
            }
            try {
                if ("upload".equalsIgnoreCase(imageDefinition.getMode()) && imageDefinition.getDataUri() != null) {
                    String dataUri = imageDefinition.getDataUri();
                    int commaIndex = dataUri.indexOf(',');
                    String base64 = commaIndex >= 0 ? dataUri.substring(commaIndex + 1) : dataUri;
                    byte[] bytes = Base64.getDecoder().decode(base64);
                    try (ByteArrayInputStream stream = new ByteArrayInputStream(bytes)) {
                        return ImageIO.read(stream);
                    }
                }
                if ("url".equalsIgnoreCase(imageDefinition.getMode()) && imageDefinition.getUrl() != null) {
                    URL url = new URL(imageDefinition.getUrl());
                    return ImageIO.read(url);
                }
            } catch (Exception e) {
                AgentLogger.log(LogCategory.WARNING, "Nie udało się wczytać obrazu blokady ekranu: " + e.getMessage(), e);
            }
            return null;
        }
    }
}

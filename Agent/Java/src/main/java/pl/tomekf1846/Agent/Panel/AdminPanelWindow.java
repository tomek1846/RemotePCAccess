package pl.tomekf1846.Agent.Panel;

import javafx.scene.Scene;
import javafx.scene.paint.Color;
import javafx.scene.web.WebEngine;
import javafx.scene.web.WebView;

import javax.swing.BorderFactory;
import javax.swing.JButton;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.SwingConstants;
import javax.swing.SwingUtilities;
import javax.swing.WindowConstants;
import java.awt.BorderLayout;
import java.awt.Cursor;
import java.awt.Desktop;
import java.awt.Dimension;
import java.awt.FlowLayout;
import java.awt.Font;
import java.awt.GradientPaint;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.Point;
import java.awt.Toolkit;
import java.awt.event.MouseAdapter;
import java.awt.event.MouseEvent;
import java.net.URI;
import java.util.Objects;
import java.util.concurrent.CountDownLatch;

import static javax.swing.BorderFactory.createEmptyBorder;

/**
 * Lightweight Swing window embedding a JavaFX WebView for the admin panel.
 */
public final class AdminPanelWindow {
    private final String panelUrl;
    private final CountDownLatch closedLatch = new CountDownLatch(1);
    private JFrame frame;
    private javafx.embed.swing.JFXPanel fxPanel;
    private WebEngine engine;
    private Point dragOffset;

    public AdminPanelWindow(String panelUrl) {
        this.panelUrl = Objects.requireNonNull(panelUrl, "panelUrl");
        JavaFxRuntime.ensureInitialized();
    }

    public void showAndWait() {
        SwingUtilities.invokeLater(this::createAndShow);
        await(closedLatch);
        JavaFxRuntime.shutdown();
    }

    private void createAndShow() {
        try {
            frame = new JFrame();
            frame.setUndecorated(true);
            frame.setDefaultCloseOperation(WindowConstants.DISPOSE_ON_CLOSE);
            frame.setMinimumSize(new Dimension(960, 620));
            frame.setLayout(new BorderLayout());
            frame.getRootPane().setBorder(BorderFactory.createLineBorder(new java.awt.Color(42, 46, 60), 1));

            fxPanel = new javafx.embed.swing.JFXPanel();
            fxPanel.setBackground(new java.awt.Color(18, 22, 33));

            JPanel chrome = buildChrome();
            frame.setContentPane(chrome);

            frame.setSize(1100, 680);
            frame.setLocationRelativeTo(null);
            frame.addWindowListener(new java.awt.event.WindowAdapter() {
                @Override
                public void windowClosed(java.awt.event.WindowEvent e) {
                    closedLatch.countDown();
                }
            });
            frame.setVisible(true);

            JavaFxRuntime.runLater(this::initializeWebView);
        } catch (Throwable e) {
            closedLatch.countDown();
            if (e instanceof RuntimeException runtimeException) {
                throw runtimeException;
            }
            if (e instanceof Error error) {
                throw error;
            }
            throw new RuntimeException(e);
        }
    }

    private JPanel buildChrome() {
        JPanel panel = new JPanel(new BorderLayout());
        panel.setBackground(new java.awt.Color(24, 29, 43));

        JPanel header = buildHeader();
        panel.add(header, BorderLayout.NORTH);

        JPanel contentWrapper = new JPanel(new BorderLayout());
        contentWrapper.setBorder(createEmptyBorder(16, 16, 16, 16));
        contentWrapper.setBackground(new java.awt.Color(30, 36, 52));

        JPanel rounded = new RoundedPanel();
        rounded.setLayout(new BorderLayout());
        rounded.add(fxPanel, BorderLayout.CENTER);
        rounded.setBorder(createEmptyBorder(12, 12, 12, 12));

        contentWrapper.add(rounded, BorderLayout.CENTER);
        panel.add(contentWrapper, BorderLayout.CENTER);

        return panel;
    }

    private JPanel buildHeader() {
        GradientHeader header = new GradientHeader();
        header.setLayout(new BorderLayout());
        header.setBorder(createEmptyBorder(14, 18, 14, 18));

        JLabel title = new JLabel("Panel administracyjny");
        title.setFont(title.getFont().deriveFont(Font.BOLD, 18f));
        title.setForeground(java.awt.Color.WHITE);
        title.setHorizontalAlignment(SwingConstants.LEFT);
        header.add(title, BorderLayout.WEST);

        JPanel actions = new JPanel(new FlowLayout(FlowLayout.RIGHT, 12, 0));
        actions.setOpaque(false);

        JButton refresh = buildActionButton("Odśwież");
        refresh.addActionListener(e -> refresh());
        actions.add(refresh);

        JButton openExternal = buildActionButton("Otwórz w przeglądarce");
        openExternal.addActionListener(e -> openInBrowser());
        actions.add(openExternal);

        JButton close = buildCloseButton();
        actions.add(close);

        header.add(actions, BorderLayout.EAST);

        MouseAdapter dragHandler = new MouseAdapter() {
            @Override
            public void mousePressed(MouseEvent e) {
                dragOffset = e.getPoint();
            }

            @Override
            public void mouseDragged(MouseEvent e) {
                if (dragOffset != null) {
                    Point screen = e.getLocationOnScreen();
                    frame.setLocation(screen.x - dragOffset.x, screen.y - dragOffset.y);
                }
            }

            @Override
            public void mouseReleased(MouseEvent e) {
                dragOffset = null;
            }
        };

        header.addMouseListener(dragHandler);
        header.addMouseMotionListener(dragHandler);

        return header;
    }

    private JButton buildActionButton(String text) {
        JButton button = new JButton(text);
        button.setFocusPainted(false);
        button.setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
        button.setFont(button.getFont().deriveFont(Font.BOLD, 13f));
        button.setForeground(java.awt.Color.WHITE);
        button.setBackground(new java.awt.Color(84, 105, 212));
        button.setBorder(BorderFactory.createEmptyBorder(6, 12, 6, 12));
        return button;
    }

    private JButton buildCloseButton() {
        JButton close = new JButton("✕");
        close.setFocusPainted(false);
        close.setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
        close.setFont(close.getFont().deriveFont(Font.BOLD, 14f));
        close.setForeground(new java.awt.Color(255, 255, 255));
        close.setBackground(new java.awt.Color(220, 68, 88));
        close.setBorder(BorderFactory.createEmptyBorder(6, 12, 6, 12));
        close.addActionListener(e -> frame.dispose());
        return close;
    }

    private void initializeWebView() {
        WebView webView = new WebView();
        webView.setContextMenuEnabled(false);
        webView.setZoom(Toolkit.getDefaultToolkit().getScreenResolution() > 100 ? 0.95 : 1.0);
        engine = webView.getEngine();
        engine.setJavaScriptEnabled(true);
        engine.setUserAgent(engine.getUserAgent() + " SystemInfoPanel/" + Toolkit.getDefaultToolkit().getScreenResolution());
        engine.load(panelUrl);

        Scene scene = new Scene(webView);
        scene.setFill(Color.rgb(18, 22, 33));
        fxPanel.setScene(scene);
    }

    private void refresh() {
        JavaFxRuntime.runLater(() -> {
            if (engine != null) {
                engine.reload();
            }
        });
    }

    private void openInBrowser() {
        if (Desktop.isDesktopSupported()) {
            try {
                Desktop.getDesktop().browse(URI.create(panelUrl));
            } catch (Exception ignored) {
                // Opening externally is an optional convenience. No-op on failure.
            }
        }
    }

    private static void await(CountDownLatch latch) {
        try {
            latch.await();
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }

    private final class GradientHeader extends JPanel {
        GradientHeader() {
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            int width = getWidth();
            int height = getHeight();
            GradientPaint paint = new GradientPaint(0, 0, new java.awt.Color(72, 84, 197), width, height, new java.awt.Color(95, 129, 255));
            g2.setPaint(paint);
            g2.fillRoundRect(0, 0, width, height, 20, 20);
            g2.dispose();
            super.paintComponent(g);
        }
    }

    private final class RoundedPanel extends JPanel {
        RoundedPanel() {
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(java.awt.RenderingHints.KEY_ANTIALIASING, java.awt.RenderingHints.VALUE_ANTIALIAS_ON);
            g2.setColor(new java.awt.Color(15, 19, 29));
            g2.fillRoundRect(0, 0, getWidth(), getHeight(), 24, 24);
            g2.dispose();
            super.paintComponent(g);
        }

        @Override
        protected void paintBorder(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(java.awt.RenderingHints.KEY_ANTIALIASING, java.awt.RenderingHints.VALUE_ANTIALIAS_ON);
            g2.setColor(new java.awt.Color(52, 60, 84));
            g2.drawRoundRect(0, 0, getWidth() - 1, getHeight() - 1, 24, 24);
            g2.dispose();
        }
    }
}

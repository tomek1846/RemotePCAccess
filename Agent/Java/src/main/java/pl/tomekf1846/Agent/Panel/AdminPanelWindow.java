package pl.tomekf1846.Agent.Panel;

import javafx.concurrent.Worker;
import javafx.scene.Scene;
import javafx.scene.paint.Color;
import javafx.scene.text.FontSmoothingType;
import javafx.scene.web.PopupFeatures;
import javafx.scene.web.WebEngine;
import javafx.scene.web.WebView;
import javafx.util.Callback;

import javax.swing.AbstractButton;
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
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.MouseInfo;
import java.awt.Point;
import java.awt.Rectangle;
import java.awt.IllegalComponentStateException;
import java.awt.Toolkit;
import java.awt.Window;
import java.awt.event.ComponentAdapter;
import java.awt.event.MouseAdapter;
import java.awt.event.MouseEvent;
import java.io.IOException;
import java.net.URI;
import java.net.URISyntaxException;
import java.util.Locale;
import java.util.Objects;
import java.util.Set;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.atomic.AtomicReference;

import static javax.swing.BorderFactory.createEmptyBorder;

/**
 * Lightweight Swing window embedding a JavaFX WebView for the admin panel.
 */
public final class AdminPanelWindow {
    private static final Set<String> ALLOWED_HOSTS = Set.of(
            "api.tomekf1846.com.pl",
            "api.tomekf1846.pl",
            "tomekf1846.com.pl",
            "tomekf1846.pl"
    );
    private final String panelUrl;
    private final CountDownLatch closedLatch = new CountDownLatch(1);
    private JFrame frame;
    private javafx.embed.swing.JFXPanel fxPanel;
    private WebEngine engine;
    private Point dragOffset;
    private final AtomicReference<Rectangle> restoreBounds = new AtomicReference<>();
    private boolean maximized;
    private JPanel headerPanel;
    private JPanel chromePanel;
    private JPanel contentWrapperPanel;
    private WindowResizer windowResizer;
    private String lastSuccessfulUrl;
    private boolean suppressNavigation;
    private final MouseAdapter windowDragHandler = new WindowDragHandler();

    public AdminPanelWindow(String panelUrl) {
        this.panelUrl = Objects.requireNonNull(panelUrl, "panelUrl");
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
            frame.setBackground(new java.awt.Color(0, 0, 0, 0));
            frame.setDefaultCloseOperation(WindowConstants.DISPOSE_ON_CLOSE);
            frame.setMinimumSize(new Dimension(960, 620));
            frame.setLayout(new BorderLayout());
            frame.getRootPane().setBorder(BorderFactory.createLineBorder(new java.awt.Color(52, 58, 78), 1));

            fxPanel = new javafx.embed.swing.JFXPanel();
            fxPanel.setBackground(new java.awt.Color(24, 26, 35));

            windowResizer = new WindowResizer(frame);
            windowResizer.setResizeEnabledSupplier(() -> !maximized);
            windowResizer.setMinimumSize(frame.getMinimumSize());
            windowResizer.setMaximumSize(frame.getMaximumSize());

            JPanel chrome = buildChrome();
            frame.setContentPane(chrome);

            windowResizer.install(frame);
            windowResizer.install(chrome);
            windowResizer.install(headerPanel);
            windowResizer.install(contentWrapperPanel);
            windowResizer.install(fxPanel);
            windowResizer.install(frame.getRootPane());

            frame.setSize(1100, 680);
            frame.setLocationRelativeTo(null);
            frame.addWindowListener(new java.awt.event.WindowAdapter() {
                @Override
                public void windowClosed(java.awt.event.WindowEvent e) {
                    closedLatch.countDown();
                }
            });

            frame.addComponentListener(new ComponentAdapter() {
                @Override
                public void componentResized(java.awt.event.ComponentEvent e) {
                    applyRoundedCorners();
                    if (!maximized) {
                        restoreBounds.set(frame.getBounds());
                    }
                }

                @Override
                public void componentMoved(java.awt.event.ComponentEvent e) {
                    if (!maximized) {
                        restoreBounds.set(frame.getBounds());
                    }
                }
            });

            frame.setVisible(true);

            PanelWebCache.installPersistentCache();
            JavaFxRuntime.ensureInitialized();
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
        chromePanel = new JPanel(new BorderLayout()) {
            @Override
            protected void paintComponent(Graphics g) {
                Graphics2D g2 = (Graphics2D) g.create();
                g2.setRenderingHint(java.awt.RenderingHints.KEY_ANTIALIASING, java.awt.RenderingHints.VALUE_ANTIALIAS_ON);
                g2.setColor(new java.awt.Color(15, 18, 28, 245));
                g2.fillRoundRect(0, 0, getWidth(), getHeight(), 28, 28);
                g2.dispose();
                super.paintComponent(g);
            }
        };
        chromePanel.setOpaque(false);

        headerPanel = buildHeader();
        chromePanel.add(headerPanel, BorderLayout.NORTH);

        contentWrapperPanel = new JPanel(new BorderLayout()) {
            @Override
            protected void paintComponent(Graphics g) {
                Graphics2D g2 = (Graphics2D) g.create();
                g2.setRenderingHint(java.awt.RenderingHints.KEY_ANTIALIASING, java.awt.RenderingHints.VALUE_ANTIALIAS_ON);
                g2.setColor(new java.awt.Color(20, 25, 36, 210));
                g2.fillRoundRect(0, 0, getWidth(), getHeight(), 22, 22);
                g2.dispose();
                super.paintComponent(g);
            }
        };
        contentWrapperPanel.setBorder(createEmptyBorder(12, 12, 12, 12));
        contentWrapperPanel.setOpaque(false);

        JPanel rounded = new RoundedPanel();
        rounded.setLayout(new BorderLayout());
        rounded.add(fxPanel, BorderLayout.CENTER);
        rounded.setBorder(createEmptyBorder(16, 16, 16, 16));

        contentWrapperPanel.add(rounded, BorderLayout.CENTER);
        chromePanel.add(contentWrapperPanel, BorderLayout.CENTER);

        installWindowDragSupport(chromePanel);

        return chromePanel;
    }

    private JPanel buildHeader() {
        TitleBar header = new TitleBar();
        header.setLayout(new BorderLayout());
        header.setBorder(createEmptyBorder(6, 12, 6, 12));

        JLabel title = new JLabel("Panel administracyjny");
        title.setFont(new Font("Segoe UI", Font.BOLD, 16));
        title.setForeground(new java.awt.Color(228, 232, 242));
        title.setHorizontalAlignment(SwingConstants.LEFT);
        header.add(title, BorderLayout.WEST);

        JPanel actions = new JPanel(new FlowLayout(FlowLayout.RIGHT, 6, 0));
        actions.setOpaque(false);

        JButton refresh = buildActionButton("Odśwież");
        refresh.addActionListener(e -> refresh());
        actions.add(refresh);

        JPanel windowControls = buildWindowControls();
        actions.add(windowControls);

        header.add(actions, BorderLayout.EAST);

        return header;
    }

    private JButton buildActionButton(String text) {
        JButton button = new JButton(text);
        button.setFocusPainted(false);
        button.setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
        button.setFont(new Font("Segoe UI Semibold", Font.PLAIN, 13));
        button.setForeground(new java.awt.Color(234, 237, 245));
        button.setBackground(new java.awt.Color(67, 104, 220));
        button.setBorder(BorderFactory.createEmptyBorder(6, 14, 6, 14));
        button.setOpaque(true);
        button.addMouseListener(new MouseAdapter() {
            @Override
            public void mouseEntered(MouseEvent e) {
                button.setBackground(new java.awt.Color(88, 122, 230));
            }

            @Override
            public void mouseExited(MouseEvent e) {
                button.setBackground(new java.awt.Color(67, 104, 220));
            }
        });
        return button;
    }

    private JPanel buildWindowControls() {
        JPanel controls = new JPanel(new FlowLayout(FlowLayout.RIGHT, 0, 0));
        controls.setOpaque(false);

        WindowButton minimize = new WindowButton(WindowButtonType.MINIMIZE);
        minimize.addActionListener(e -> frame.setState(JFrame.ICONIFIED));

        WindowButton maximize = new WindowButton(WindowButtonType.MAXIMIZE);
        maximize.addActionListener(e -> toggleMaximizeRestore(null));

        WindowButton close = new WindowButton(WindowButtonType.CLOSE);
        close.addActionListener(e -> frame.dispose());

        controls.add(minimize);
        controls.add(maximize);
        controls.add(close);

        return controls;
    }

    private void initializeWebView() {
        WebView webView = new WebView();
        webView.setContextMenuEnabled(false);
        webView.setZoom(1.0);
        webView.setFontSmoothingType(FontSmoothingType.LCD);
        engine = webView.getEngine();
        engine.setJavaScriptEnabled(true);
        PanelWebCache.prepareWebEngine(engine);
        engine.setUserAgent("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 " +
                "(KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36 SystemInfoPanel/" +
                Toolkit.getDefaultToolkit().getScreenResolution());
        applyWebViewStyling(engine);
        monitorNavigation(engine);
        lastSuccessfulUrl = panelUrl;
        engine.load(panelUrl);

        Scene scene = new Scene(webView);
        scene.setFill(Color.rgb(18, 22, 33));
        fxPanel.setScene(scene);
    }

    private void applyWebViewStyling(WebEngine webEngine) {
        if (webEngine == null) {
            return;
        }
        webEngine.setUserStyleSheetLocation(null);
    }

    private void monitorNavigation(WebEngine webEngine) {
        webEngine.locationProperty().addListener((observable, oldLocation, newLocation) -> {
            if (suppressNavigation || newLocation == null) {
                return;
            }
            if (!shouldStayInPanel(newLocation)) {
                openInExternalBrowser(newLocation);
                restoreLastAllowedLocation();
            }
        });

        webEngine.getLoadWorker().stateProperty().addListener((observable, oldState, newState) -> {
            if (newState == Worker.State.SUCCEEDED) {
                lastSuccessfulUrl = webEngine.getLocation();
            }
        });

        WebEngine mainEngine = webEngine;
        webEngine.setCreatePopupHandler(new Callback<>() {
            @Override
            public WebEngine call(PopupFeatures config) {
                WebEngine popupEngine = new WebEngine();
                popupEngine.locationProperty().addListener((obs, oldValue, newValue) -> {
                    if (newValue == null || newValue.isBlank()) {
                        return;
                    }
                    if (shouldStayInPanel(newValue)) {
                        JavaFxRuntime.runLater(() -> mainEngine.load(newValue));
                    } else {
                        openInExternalBrowser(newValue);
                    }
                });
                return popupEngine;
            }
        });
    }

    private boolean shouldStayInPanel(String location) {
        if (location == null || location.isBlank()) {
            return true;
        }
        String normalized = location.trim();
        if (!normalized.regionMatches(true, 0, "http", 0, 4)) {
            return true;
        }
        try {
            URI uri = new URI(normalized);
            String host = uri.getHost();
            if (host == null) {
                return true;
            }
            return ALLOWED_HOSTS.contains(host.toLowerCase(Locale.ROOT));
        } catch (URISyntaxException ignored) {
            return true;
        }
    }

    private void restoreLastAllowedLocation() {
        WebEngine currentEngine = engine;
        if (currentEngine == null) {
            return;
        }
        String target = lastSuccessfulUrl != null ? lastSuccessfulUrl : panelUrl;
        if (target == null || target.isBlank()) {
            return;
        }
        suppressNavigation = true;
        try {
            currentEngine.getLoadWorker().cancel();
            currentEngine.load(target);
        } finally {
            suppressNavigation = false;
        }
    }

    private void openInExternalBrowser(String location) {
        if (location == null || location.isBlank()) {
            return;
        }
        if (!Desktop.isDesktopSupported()) {
            return;
        }
        Desktop desktop = Desktop.getDesktop();
        if (!desktop.isSupported(Desktop.Action.BROWSE)) {
            return;
        }
        try {
            desktop.browse(new URI(location));
        } catch (IOException | URISyntaxException ignored) {
            // Ignore and keep the navigation within the application
        }
    }

    private void refresh() {
        JavaFxRuntime.runLater(() -> {
            if (engine != null) {
                engine.reload();
            }
        });
    }

    private static void await(CountDownLatch latch) {
        try {
            latch.await();
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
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
            g2.setColor(new java.awt.Color(22, 28, 40, 235));
            g2.fillRoundRect(0, 0, getWidth(), getHeight(), 26, 26);
            g2.dispose();
            super.paintComponent(g);
        }

        @Override
        protected void paintBorder(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(java.awt.RenderingHints.KEY_ANTIALIASING, java.awt.RenderingHints.VALUE_ANTIALIAS_ON);
            g2.setColor(new java.awt.Color(64, 76, 104, 180));
            g2.drawRoundRect(0, 0, getWidth() - 1, getHeight() - 1, 26, 26);
            g2.dispose();
        }
    }

    private void applyRoundedCorners() {
        if (frame == null) {
            return;
        }
        if (maximized) {
            frame.setShape(null);
            frame.getRootPane().setBorder(BorderFactory.createLineBorder(new java.awt.Color(45, 50, 65), 0));
        } else {
            frame.setShape(new java.awt.geom.RoundRectangle2D.Double(0, 0, frame.getWidth(), frame.getHeight(), 28, 28));
            frame.getRootPane().setBorder(BorderFactory.createLineBorder(new java.awt.Color(52, 58, 78), 1));
        }
    }

    private void toggleMaximizeRestore(Point mouseLocation) {
        if (frame == null) {
            return;
        }

        if (maximized) {
            Rectangle bounds = restoreBounds.get();
            maximized = false;
            frame.setExtendedState(JFrame.NORMAL);
            if (bounds != null) {
                frame.setBounds(bounds);
            }
        } else {
            restoreBounds.set(frame.getBounds());
            Rectangle maxBounds = getMaximizedBounds(frame);
            maximized = true;
            frame.setBounds(maxBounds);
            frame.setExtendedState(JFrame.MAXIMIZED_BOTH);
        }

        applyRoundedCorners();

        if (mouseLocation != null && !maximized) {
            frame.setLocation(mouseLocation.x - frame.getWidth() / 2, mouseLocation.y - 20);
        }

        frame.revalidate();
        frame.repaint();
    }

    private Rectangle getMaximizedBounds(Window window) {
        java.awt.GraphicsConfiguration config = window.getGraphicsConfiguration();
        if (config != null) {
            java.awt.Rectangle bounds = config.getBounds();
            java.awt.Insets insets = java.awt.Toolkit.getDefaultToolkit().getScreenInsets(config);
            return new java.awt.Rectangle(
                    bounds.x + insets.left,
                    bounds.y + insets.top,
                    bounds.width - insets.left - insets.right,
                    bounds.height - insets.top - insets.bottom
            );
        }
        return java.awt.GraphicsEnvironment.getLocalGraphicsEnvironment().getMaximumWindowBounds();
    }

    private final class TitleBar extends JPanel {
        TitleBar() {
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(java.awt.RenderingHints.KEY_ANTIALIASING, java.awt.RenderingHints.VALUE_ANTIALIAS_ON);
            java.awt.Paint paint = new java.awt.GradientPaint(0, 0, new java.awt.Color(36, 43, 63, 245),
                    0, getHeight(), new java.awt.Color(28, 33, 48, 235));
            g2.setPaint(paint);
            g2.fillRoundRect(0, 0, getWidth(), getHeight() + 24, 24, 24);
            g2.dispose();
            super.paintComponent(g);
        }
    }

    private enum WindowButtonType {
        MINIMIZE, MAXIMIZE, CLOSE
    }

    private final class WindowButton extends JButton {
        private final WindowButtonType type;

        WindowButton(WindowButtonType type) {
            this.type = type;
            setOpaque(false);
            setBorder(createEmptyBorder());
            setContentAreaFilled(false);
            setFocusPainted(false);
            setPreferredSize(new Dimension(46, 32));
            setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
            setFocusable(false);
            setToolTipText(switch (type) {
                case MINIMIZE -> "Zminimalizuj";
                case MAXIMIZE -> "Maksymalizuj";
                case CLOSE -> "Zamknij";
            });
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(java.awt.RenderingHints.KEY_ANTIALIASING, java.awt.RenderingHints.VALUE_ANTIALIAS_ON);
            java.awt.Color base = switch (type) {
                case CLOSE -> new java.awt.Color(232, 72, 88);
                default -> new java.awt.Color(0, 0, 0, 0);
            };
            java.awt.Color hover = switch (type) {
                case CLOSE -> new java.awt.Color(196, 57, 70);
                default -> new java.awt.Color(64, 72, 96, 120);
            };
            java.awt.Color press = switch (type) {
                case CLOSE -> new java.awt.Color(175, 48, 60);
                default -> new java.awt.Color(88, 94, 116, 140);
            };

            if (getModel().isArmed() && getModel().isPressed()) {
                g2.setColor(press);
            } else if (getModel().isRollover()) {
                g2.setColor(hover);
            } else {
                g2.setColor(base);
            }

            if (g2.getColor().getAlpha() > 0) {
                g2.fillRoundRect(2, 4, getWidth() - 4, getHeight() - 8, 10, 10);
            }

            g2.setColor(new java.awt.Color(228, 232, 242));
            int midY = getHeight() / 2;
            switch (type) {
                case MINIMIZE -> g2.fillRect(15, midY + 5, getWidth() - 30, 2);
                case MAXIMIZE -> {
                    int w = getWidth();
                    int h = getHeight();
                    if (maximized) {
                        g2.drawRect(w / 2 - 6, h / 2 - 4, 14, 14);
                        g2.drawRect(w / 2 - 10, h / 2 - 8, 14, 14);
                    } else {
                        g2.drawRect(w / 2 - 8, h / 2 - 8, 16, 16);
                    }
                }
                case CLOSE -> {
                    g2.setStroke(new java.awt.BasicStroke(1.6f, java.awt.BasicStroke.CAP_ROUND, java.awt.BasicStroke.JOIN_ROUND));
                    g2.drawLine(18, midY - 6, getWidth() - 18, midY + 6);
                    g2.drawLine(getWidth() - 18, midY - 6, 18, midY + 6);
                }
            }
            g2.dispose();
        }
    }

    private void installWindowDragSupport(java.awt.Component component) {
        if (component == null) {
            return;
        }
        if (component instanceof AbstractButton || component instanceof javafx.embed.swing.JFXPanel) {
            if (component instanceof java.awt.Container container) {
                for (java.awt.Component child : container.getComponents()) {
                    installWindowDragSupport(child);
                }
            }
            return;
        }
        component.addMouseListener(windowDragHandler);
        component.addMouseMotionListener(windowDragHandler);
        if (component instanceof java.awt.Container container) {
            for (java.awt.Component child : container.getComponents()) {
                installWindowDragSupport(child);
            }
        }
    }

    private final class WindowDragHandler extends MouseAdapter {
        @Override
        public void mousePressed(MouseEvent e) {
            if (frame == null || !SwingUtilities.isLeftMouseButton(e)) {
                return;
            }
            Point relative = SwingUtilities.convertPoint(e.getComponent(), e.getPoint(), frame);
            dragOffset = relative;
        }

        @Override
        public void mouseDragged(MouseEvent e) {
            if (frame == null || dragOffset == null || !SwingUtilities.isLeftMouseButton(e)) {
                return;
            }
            try {
                Point screen = resolveScreenLocation(e);
                if (screen == null) {
                    return;
                }
                if (maximized) {
                    toggleMaximizeRestore(screen);
                    dragOffset = new Point(screen.x - frame.getX(), screen.y - frame.getY());
                }
                frame.setLocation(screen.x - dragOffset.x, screen.y - dragOffset.y);
            } catch (IllegalComponentStateException ignored) {
                // Window is no longer showing; ignore the drag event
            }
        }

        private Point resolveScreenLocation(MouseEvent event) {
            try {
                return event.getLocationOnScreen();
            } catch (IllegalComponentStateException ex) {
                try {
                    java.awt.PointerInfo pointerInfo = MouseInfo.getPointerInfo();
                    return pointerInfo != null ? pointerInfo.getLocation() : null;
                } catch (SecurityException securityException) {
                    return null;
                }
            }
        }

        @Override
        public void mouseReleased(MouseEvent e) {
            dragOffset = null;
        }

        @Override
        public void mouseClicked(MouseEvent e) {
            if (frame == null || !SwingUtilities.isLeftMouseButton(e) || e.getClickCount() != 2) {
                return;
            }
            try {
                toggleMaximizeRestore(e.getLocationOnScreen());
            } catch (IllegalComponentStateException ignored) {
                // Ignore if the component is not showing on screen anymore
            }
        }
    }
}

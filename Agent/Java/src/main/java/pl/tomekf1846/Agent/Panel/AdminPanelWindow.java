package pl.tomekf1846.Agent.Panel;

import javafx.animation.ScaleTransition;
import javafx.concurrent.Worker;
import javafx.embed.swing.SwingFXUtils;
import javafx.geometry.Pos;
import javafx.scene.Scene;
import javafx.scene.control.Button;
import javafx.scene.control.Label;
import javafx.scene.image.Image;
import javafx.scene.image.ImageView;
import javafx.scene.layout.Background;
import javafx.scene.layout.BackgroundFill;
import javafx.scene.layout.Border;
import javafx.scene.layout.BorderStroke;
import javafx.scene.layout.BorderStrokeStyle;
import javafx.scene.layout.BorderWidths;
import javafx.scene.layout.CornerRadii;
import javafx.scene.layout.Region;
import javafx.scene.layout.StackPane;
import javafx.scene.layout.VBox;
import javafx.scene.paint.Color;
import javafx.scene.paint.CycleMethod;
import javafx.scene.paint.LinearGradient;
import javafx.scene.paint.Stop;
import javafx.scene.text.FontSmoothingType;
import javafx.scene.web.PopupFeatures;
import javafx.scene.web.WebEngine;
import javafx.scene.web.WebView;
import javafx.util.Callback;
import javafx.util.Duration;

import javax.swing.AbstractButton;
import javax.swing.BorderFactory;
import javax.swing.JButton;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.SwingConstants;
import javax.swing.SwingUtilities;
import javax.swing.Timer;
import javax.swing.WindowConstants;
import java.awt.AWTException;
import java.awt.AlphaComposite;
import java.awt.BasicStroke;
import java.awt.BorderLayout;
import java.awt.Cursor;
import java.awt.Desktop;
import java.awt.Dimension;
import java.awt.FlowLayout;
import java.awt.Font;
import java.awt.FontMetrics;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.GraphicsEnvironment;
import java.awt.IllegalComponentStateException;
import java.awt.Insets;
import java.awt.MenuItem;
import java.awt.MouseInfo;
import java.awt.Point;
import java.awt.PopupMenu;
import java.awt.Rectangle;
import java.awt.RenderingHints;
import java.awt.SystemTray;
import java.awt.Toolkit;
import java.awt.TrayIcon;
import java.awt.Window;
import java.awt.event.ComponentAdapter;
import java.awt.event.MouseAdapter;
import java.awt.event.MouseEvent;
import java.awt.event.WindowAdapter;
import java.awt.event.WindowEvent;
import java.awt.geom.RoundRectangle2D;
import java.awt.image.BufferedImage;
import java.io.IOException;
import java.net.HttpURLConnection;
import java.net.URI;
import java.net.URISyntaxException;
import java.net.URL;
import java.util.List;
import java.util.Locale;
import java.util.Objects;
import java.util.Set;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.Executors;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicReference;
import java.util.prefs.Preferences;

import static javax.swing.BorderFactory.createEmptyBorder;
/**
 * Lightweight Swing window embedding a JavaFX WebView for the admin panel.
 */
public final class AdminPanelWindow {
    private static final Set<String> ALLOWED_HOSTS = Set.of(
            "api.tomekf1846.com.pl",
            "api.tomekf1846.pl",
            "tomekf1846.com.pl",
            "tomekf1846.pl",
            "remoteaccesor.tomekf1846.pl"
    );
    private static final int WINDOW_CORNER_RADIUS = 30;
    private static final String PREF_WIDTH = "window.width";
    private static final String PREF_HEIGHT = "window.height";
    private static final String PREF_X = "window.x";
    private static final String PREF_Y = "window.y";

    private final String panelUrl;
    private final CountDownLatch closedLatch = new CountDownLatch(1);
    private final MouseAdapter windowDragHandler = new WindowDragHandler();
    private final AtomicReference<Rectangle> restoreBounds = new AtomicReference<>();

    private JFrame frame;
    private javafx.embed.swing.JFXPanel fxPanel;
    private StackPane fxRoot;
    private WebView webView;
    private WebEngine engine;
    private boolean suppressNavigation;
    private String lastSuccessfulUrl;
    private Point dragOffset;
    private boolean maximized;

    private JPanel chromePanel;
    private JPanel headerPanel;
    private JPanel contentWrapperPanel;
    private JButton refreshButton;
    private JLabel titleLabel;
    private JLabel brandingLabel;
    private WindowButton minimizeButton;
    private WindowButton maximizeButton;
    private WindowButton closeButton;

    private WindowResizer windowResizer;
    private Preferences preferences;

    private ThemePalette themePalette;
    private SystemTheme currentTheme;

    private ScheduledExecutorService themeWatcher;
    private ScheduledExecutorService connectivityWatcher;
    private volatile boolean offlineMode;

    private Region offlineOverlay;
    private Label offlineTitle;
    private Label offlineSubtitle;
    private Button offlineRetryButton;
    private ScaleTransition offlinePulse;
    private StackPane offlineIconWrapper;

    private TrayIcon trayIcon;
    private boolean trayAdded;
    private boolean exitRequested;
    private final AtomicBoolean trayMessageShown = new AtomicBoolean(false);

    private BufferedImage appIconLarge;
    private BufferedImage appIconSmall;
    private BufferedImage appIconTray;

    public AdminPanelWindow(String panelUrl) {
        this.panelUrl = Objects.requireNonNull(panelUrl, "panelUrl");
    }
    public void showAndWait() {
        PanelSplashScreen splash = new PanelSplashScreen(createAppIcon(180, false));
        CountDownLatch splashLatch = new CountDownLatch(1);
        SwingUtilities.invokeLater(() -> splash.show(1800, splashLatch::countDown));
        SwingUtilities.invokeLater(() -> createAndShow(splash, splashLatch));
        await(closedLatch);
        JavaFxRuntime.shutdown();
    }

    private void createAndShow(PanelSplashScreen splash, CountDownLatch splashLatch) {
        try {
            preferences = Preferences.userNodeForPackage(AdminPanelWindow.class);
            currentTheme = SystemThemeDetector.detectTheme();
            themePalette = ThemePalette.forTheme(currentTheme);

            frame = new JFrame();
            frame.setTitle("RemoteAccesor");
            frame.setUndecorated(true);
            frame.setBackground(new java.awt.Color(0, 0, 0, 0));
            frame.setDefaultCloseOperation(WindowConstants.DO_NOTHING_ON_CLOSE);
            frame.setMinimumSize(new Dimension(960, 620));
            frame.setLayout(new BorderLayout());
            frame.getRootPane().setBorder(BorderFactory.createEmptyBorder());

            createIcons();
            frame.setIconImages(List.of(appIconLarge, appIconSmall));

            fxPanel = new javafx.embed.swing.JFXPanel();
            fxPanel.setBackground(new java.awt.Color(0, 0, 0, 0));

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

            frame.addWindowListener(new WindowAdapter() {
                @Override
                public void windowClosing(WindowEvent e) {
                    if (exitRequested) {
                        frame.dispose();
                    } else {
                        handleCloseRequest();
                    }
                }

                @Override
                public void windowClosed(WindowEvent e) {
                    stopConnectivityWatcher();
                    stopThemeWatcher();
                    removeTrayIcon();
                    closedLatch.countDown();
                }
            });

            frame.addComponentListener(new ComponentAdapter() {
                @Override
                public void componentResized(java.awt.event.ComponentEvent e) {
                    applyRoundedCorners();
                    if (!maximized) {
                        restoreBounds.set(frame.getBounds());
                        saveWindowBounds();
                    }
                }

                @Override
                public void componentMoved(java.awt.event.ComponentEvent e) {
                    if (!maximized) {
                        restoreBounds.set(frame.getBounds());
                        saveWindowBounds();
                    }
                }
            });

            loadWindowBounds();
            applyRoundedCorners();
            applyTheme(currentTheme);
            startThemeWatcher();

            new Thread(() -> {
                await(splashLatch);
                SwingUtilities.invokeLater(() -> {
                    if (splash != null) {
                        splash.fadeOut(320, this::revealMainWindow);
                    } else {
                        revealMainWindow();
                    }
                });
            }, "PanelSplashWaiter").start();

            PanelWebCache.installPersistentCache();
            JavaFxRuntime.ensureInitialized();
            JavaFxRuntime.runLater(this::initializeWebView);
        } catch (Throwable e) {
            if (frame != null) {
                frame.dispose();
            }
            if (splash != null) {
                splash.fadeOut(200, null);
            }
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
    private void revealMainWindow() {
        if (frame == null) {
            return;
        }
        frame.setOpacity(0f);
        frame.setVisible(true);
        Timer timer = new Timer(16, null);
        timer.addActionListener(event -> {
            float opacity = frame.getOpacity();
            float next = Math.min(1f, opacity + 0.08f);
            frame.setOpacity(next);
            if (next >= 1f) {
                frame.setOpacity(1f);
                timer.stop();
            }
        });
        timer.start();
    }

    private void createIcons() {
        appIconLarge = createAppIcon(256, false);
        appIconSmall = createAppIcon(128, false);
        appIconTray = createAppIcon(32, false);
    }
    private JPanel buildChrome() {
        chromePanel = new JPanel(new BorderLayout()) {
            @Override
            protected void paintComponent(Graphics g) {
                Graphics2D g2 = (Graphics2D) g.create();
                g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
                int shadowSize = 18;
                java.awt.Color shadow = themePalette.shadowColor;
                for (int i = shadowSize; i > 0; i--) {
                    float alpha = (float) i / (shadowSize * 24f);
                    java.awt.Color fade = new java.awt.Color(
                            shadow.getRed(), shadow.getGreen(), shadow.getBlue(),
                            Math.min(255, Math.round(alpha * shadow.getAlpha()))
                    );
                    g2.setColor(fade);
                    g2.fill(new RoundRectangle2D.Double(
                            i - 1,
                            i - 1,
                            getWidth() - (i - 1) * 2,
                            getHeight() - (i - 1) * 2,
                            WINDOW_CORNER_RADIUS + i,
                            WINDOW_CORNER_RADIUS + i
                    ));
                }
                java.awt.GradientPaint paint = new java.awt.GradientPaint(
                        0, 0, themePalette.windowBackgroundTop,
                        0, getHeight(), themePalette.windowBackgroundBottom
                );
                g2.setPaint(paint);
                g2.fillRoundRect(0, 0, getWidth(), getHeight(), WINDOW_CORNER_RADIUS, WINDOW_CORNER_RADIUS);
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
                g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
                java.awt.GradientPaint background = new java.awt.GradientPaint(
                        0, 0, themePalette.contentBackgroundStart,
                        getWidth(), getHeight(), themePalette.contentBackgroundEnd
                );
                g2.setPaint(background);
                int radius = Math.max(12, WINDOW_CORNER_RADIUS - 2);
                g2.fillRoundRect(0, 0, getWidth(), getHeight(), radius, radius);
                g2.setColor(themePalette.contentBorder);
                g2.drawRoundRect(0, 0, getWidth() - 1, getHeight() - 1, radius, radius);
                g2.dispose();
                super.paintComponent(g);
            }
        };
        contentWrapperPanel.setOpaque(false);
        contentWrapperPanel.setBorder(createEmptyBorder(12, 12, 12, 12));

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
        header.setBorder(createEmptyBorder(8, 16, 12, 16));

        JPanel branding = new JPanel(new FlowLayout(FlowLayout.LEFT, 10, 0));
        branding.setOpaque(false);
        brandingLabel = new JLabel("RemoteAccesor", SwingConstants.LEFT);
        brandingLabel.setFont(new Font("Segoe UI Semibold", Font.BOLD, 17));
        brandingLabel.setForeground(themePalette.headerPrimaryText);
        branding.add(new JLabel(new javax.swing.ImageIcon(appIconSmall.getScaledInstance(32, 32, java.awt.Image.SCALE_SMOOTH))));
        branding.add(brandingLabel);
        header.add(branding, BorderLayout.WEST);

        titleLabel = new JLabel("Panel administracyjny", SwingConstants.LEFT);
        titleLabel.setFont(new Font("Segoe UI", Font.PLAIN, 13));
        titleLabel.setForeground(themePalette.headerSecondaryText);
        header.add(titleLabel, BorderLayout.CENTER);

        JPanel actions = new JPanel(new FlowLayout(FlowLayout.RIGHT, 8, 0));
        actions.setOpaque(false);

        refreshButton = buildActionButton("Odśwież");
        refreshButton.addActionListener(e -> refresh());
        actions.add(refreshButton);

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
        button.setOpaque(true);
        button.setBorder(createEmptyBorder(6, 18, 6, 18));
        applyActionButtonTheme(button);
        button.addMouseListener(new MouseAdapter() {
            @Override
            public void mouseEntered(MouseEvent e) {
                button.setBackground(themePalette.actionButtonHover);
            }

            @Override
            public void mouseExited(MouseEvent e) {
                button.setBackground(themePalette.actionButtonBackground);
            }

            @Override
            public void mousePressed(MouseEvent e) {
                button.setBackground(themePalette.actionButtonActive);
            }

            @Override
            public void mouseReleased(MouseEvent e) {
                if (button.getBounds().contains(e.getPoint())) {
                    button.setBackground(themePalette.actionButtonHover);
                } else {
                    button.setBackground(themePalette.actionButtonBackground);
                }
            }
        });
        return button;
    }

    private void applyActionButtonTheme(JButton button) {
        button.setBackground(themePalette.actionButtonBackground);
        button.setForeground(themePalette.actionButtonText);
        button.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createLineBorder(themePalette.actionButtonBorder, 1),
                createEmptyBorder(6, 18, 6, 18)
        ));
    }

    private JPanel buildWindowControls() {
        JPanel controls = new JPanel(new FlowLayout(FlowLayout.RIGHT, 0, 0));
        controls.setOpaque(false);

        minimizeButton = new WindowButton(WindowButtonType.MINIMIZE);
        minimizeButton.addActionListener(e -> frame.setState(JFrame.ICONIFIED));

        maximizeButton = new WindowButton(WindowButtonType.MAXIMIZE);
        maximizeButton.addActionListener(e -> toggleMaximizeRestore(null));

        closeButton = new WindowButton(WindowButtonType.CLOSE);
        closeButton.addActionListener(e -> handleCloseRequest());

        controls.add(minimizeButton);
        controls.add(maximizeButton);
        controls.add(closeButton);
        return controls;
    }
    private void initializeWebView() {
        webView = new WebView();
        webView.setContextMenuEnabled(false);
        webView.setZoom(1.0);
        webView.setFontSmoothingType(FontSmoothingType.LCD);
        webView.setStyle("-fx-background-color: transparent;");

        engine = webView.getEngine();
        engine.setJavaScriptEnabled(true);
        PanelWebCache.prepareWebEngine(engine);
        engine.setUserAgent("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 " +
                "(KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36 RemoteAccesor/" +
                Toolkit.getDefaultToolkit().getScreenResolution());

        applyWebViewStyling(engine);
        monitorNavigation(engine);

        fxRoot = new StackPane();
        fxRoot.setPadding(javafx.geometry.Insets.EMPTY);
        fxRoot.setStyle("-fx-background-color: transparent;");
        fxRoot.getChildren().add(webView);

        offlineOverlay = buildOfflineOverlay();
        offlineOverlay.setVisible(false);
        offlineOverlay.setManaged(false);
        fxRoot.getChildren().add(offlineOverlay);

        Scene scene = new Scene(fxRoot);
        scene.setFill(Color.TRANSPARENT);
        fxPanel.setScene(scene);

        JavaFxRuntime.runLater(() -> {
            if (engine != null) {
                lastSuccessfulUrl = panelUrl;
                engine.load(panelUrl);
            }
        });
    }

    private Region buildOfflineOverlay() {
        StackPane overlay = new StackPane();
        overlay.setPickOnBounds(true);

        VBox container = new VBox(18);
        container.setAlignment(Pos.CENTER);
        container.setPadding(new javafx.geometry.Insets(48));
        container.setMaxWidth(420);
        container.setOpacity(0.97);

        offlineIconWrapper = new StackPane();
        offlineIconWrapper.setAlignment(Pos.CENTER);
        ImageView iconView = new ImageView(createFxImage(createAppIcon(160, true)));
        iconView.setFitWidth(120);
        iconView.setFitHeight(120);
        offlineIconWrapper.getChildren().add(iconView);

        offlinePulse = new ScaleTransition(Duration.seconds(2.2), offlineIconWrapper);
        offlinePulse.setFromX(1.0);
        offlinePulse.setFromY(1.0);
        offlinePulse.setToX(1.05);
        offlinePulse.setToY(1.05);
        offlinePulse.setCycleCount(ScaleTransition.INDEFINITE);
        offlinePulse.setAutoReverse(true);

        offlineTitle = new Label("Brak połączenia z internetem");
        offlineTitle.setFont(javafx.scene.text.Font.font("Segoe UI Semibold", 20));
        offlineTitle.setAlignment(Pos.CENTER);
        offlineTitle.setWrapText(true);

        offlineSubtitle = new Label("Sprawdź połączenie i spróbuj ponownie.");
        offlineSubtitle.setFont(javafx.scene.text.Font.font("Segoe UI", 15));
        offlineSubtitle.setAlignment(Pos.CENTER);
        offlineSubtitle.setWrapText(true);

        offlineRetryButton = new Button("Odśwież");
        offlineRetryButton.setFont(javafx.scene.text.Font.font("Segoe UI Semibold", 15));
        offlineRetryButton.setPadding(new javafx.geometry.Insets(10, 32, 10, 32));
        offlineRetryButton.setOnAction(event -> attemptReload());
        offlineRetryButton.setCursor(javafx.scene.Cursor.HAND);

        container.getChildren().addAll(offlineIconWrapper, offlineTitle, offlineSubtitle, offlineRetryButton);
        container.setSpacing(18);

        overlay.getChildren().add(container);
        StackPane.setAlignment(container, Pos.CENTER);

        applyOfflineOverlayTheme();
        return overlay;
    }

    private void attemptReload() {
        startConnectivityWatcher();
        JavaFxRuntime.runLater(() -> {
            if (engine != null) {
                engine.reload();
            }
        });
    }

    private void applyOfflineOverlayTheme() {
        if (offlineOverlay == null) {
            return;
        }
        VBox container = (VBox) ((StackPane) offlineOverlay).getChildren().get(0);
        LinearGradient gradient = new LinearGradient(
                0, 0, 0, 1, true, CycleMethod.NO_CYCLE,
                new Stop(0, toFx(themePalette.offlineBackgroundTop)),
                new Stop(1, toFx(themePalette.offlineBackgroundBottom))
        );
        CornerRadii radii = new CornerRadii(30);
        container.setBackground(new Background(new BackgroundFill(gradient, radii, javafx.geometry.Insets.EMPTY)));
        container.setBorder(new Border(new BorderStroke(
                toFx(themePalette.offlineButtonBackground),
                BorderStrokeStyle.SOLID,
                radii,
                new BorderWidths(1.2)
        )));
        offlineTitle.setTextFill(toFx(themePalette.offlineTitleColor));
        offlineSubtitle.setTextFill(toFx(themePalette.offlineSubtitleColor));
        offlineRetryButton.setTextFill(toFx(themePalette.offlineButtonText));
        offlineRetryButton.setBackground(new Background(new BackgroundFill(
                toFx(themePalette.offlineButtonBackground), new CornerRadii(24), javafx.geometry.Insets.EMPTY
        )));
        offlineRetryButton.setOnMouseEntered(e -> offlineRetryButton.setBackground(new Background(new BackgroundFill(
                toFx(themePalette.offlineButtonHover), new CornerRadii(24), javafx.geometry.Insets.EMPTY
        ))));
        offlineRetryButton.setOnMouseExited(e -> offlineRetryButton.setBackground(new Background(new BackgroundFill(
                toFx(themePalette.offlineButtonBackground), new CornerRadii(24), javafx.geometry.Insets.EMPTY
        ))));
        offlineRetryButton.setOnMousePressed(e -> offlineRetryButton.setBackground(new Background(new BackgroundFill(
                toFx(themePalette.offlineButtonActive), new CornerRadii(24), javafx.geometry.Insets.EMPTY
        ))));
        offlineRetryButton.setOnMouseReleased(e -> offlineRetryButton.setBackground(new Background(new BackgroundFill(
                toFx(themePalette.offlineButtonBackground), new CornerRadii(24), javafx.geometry.Insets.EMPTY
        ))));
    }

    private void showOfflineOverlay() {
        offlineMode = true;
        startConnectivityWatcher();
        JavaFxRuntime.runLater(() -> {
            if (offlineOverlay != null) {
                offlineOverlay.setVisible(true);
                offlineOverlay.setManaged(true);
                offlinePulse.playFromStart();
            }
        });
    }

    private void hideOfflineOverlay() {
        offlineMode = false;
        JavaFxRuntime.runLater(() -> {
            if (offlineOverlay != null) {
                offlineOverlay.setVisible(false);
                offlineOverlay.setManaged(false);
                offlinePulse.stop();
                offlineIconWrapper.setScaleX(1.0);
                offlineIconWrapper.setScaleY(1.0);
            }
        });
        stopConnectivityWatcher();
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
                hideOfflineOverlay();
            }
            if (newState == Worker.State.FAILED || newState == Worker.State.CANCELLED) {
                showOfflineOverlay();
            }
        });

        webEngine.getLoadWorker().exceptionProperty().addListener((observable, oldValue, newValue) -> {
            if (newValue != null) {
                showOfflineOverlay();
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
        }
    }

    private void refresh() {
        JavaFxRuntime.runLater(() -> {
            if (engine != null) {
                engine.reload();
            }
        });
    }
    private void handleCloseRequest() {
        if (SystemTray.isSupported()) {
            minimizeToTray();
        } else {
            exitApplication();
        }
    }

    private void minimizeToTray() {
        setupTrayIcon();
        if (trayIcon == null) {
            exitApplication();
            return;
        }
        if (frame != null) {
            frame.setVisible(false);
        }
        if (trayMessageShown.compareAndSet(false, true)) {
            trayIcon.displayMessage("RemoteAccesor", "Aplikacja działa w tle", TrayIcon.MessageType.INFO);
        }
    }

    private void restoreFromTray() {
        if (frame == null) {
            return;
        }
        frame.setVisible(true);
        frame.setExtendedState(JFrame.NORMAL);
        frame.toFront();
        frame.requestFocus();
        applyRoundedCorners();
    }

    private void exitApplication() {
        exitRequested = true;
        removeTrayIcon();
        if (frame != null) {
            frame.dispose();
        }
    }

    private void setupTrayIcon() {
        if (trayAdded || !SystemTray.isSupported()) {
            return;
        }
        SystemTray tray = SystemTray.getSystemTray();
        PopupMenu menu = new PopupMenu();
        MenuItem openItem = new MenuItem("Otwórz ponownie");
        openItem.addActionListener(e -> SwingUtilities.invokeLater(this::restoreFromTray));
        MenuItem exitItem = new MenuItem("Zamknij");
        exitItem.addActionListener(e -> SwingUtilities.invokeLater(this::exitApplication));
        menu.add(openItem);
        menu.add(exitItem);

        TrayIcon icon = new TrayIcon(appIconTray, "RemoteAccesor", menu);
        icon.setImageAutoSize(true);
        icon.addActionListener(e -> SwingUtilities.invokeLater(this::restoreFromTray));
        try {
            tray.add(icon);
            trayIcon = icon;
            trayAdded = true;
        } catch (AWTException e) {
            trayIcon = null;
            trayAdded = false;
        }
    }

    private void removeTrayIcon() {
        if (trayIcon != null && trayAdded) {
            SystemTray.getSystemTray().remove(trayIcon);
        }
        trayIcon = null;
        trayAdded = false;
    }
    private void startThemeWatcher() {
        if (!SystemThemeDetector.supportsAutomaticSwitching()) {
            return;
        }
        if (themeWatcher != null) {
            return;
        }
        themeWatcher = Executors.newSingleThreadScheduledExecutor(r -> {
            Thread thread = new Thread(r, "PanelThemeWatcher");
            thread.setDaemon(true);
            return thread;
        });
        themeWatcher.scheduleWithFixedDelay(() -> {
            SystemTheme detected = SystemThemeDetector.detectTheme();
            if (detected != currentTheme) {
                currentTheme = detected;
                SwingUtilities.invokeLater(() -> applyTheme(detected));
            }
        }, 5, 5, TimeUnit.SECONDS);
    }

    private void stopThemeWatcher() {
        if (themeWatcher != null) {
            themeWatcher.shutdownNow();
            themeWatcher = null;
        }
    }

    private void startConnectivityWatcher() {
        if (connectivityWatcher != null && !connectivityWatcher.isShutdown()) {
            return;
        }
        connectivityWatcher = Executors.newSingleThreadScheduledExecutor(r -> {
            Thread thread = new Thread(r, "PanelConnectivityWatcher");
            thread.setDaemon(true);
            return thread;
        });
        connectivityWatcher.scheduleWithFixedDelay(() -> {
            if (checkConnectivity()) {
                hideOfflineOverlay();
                JavaFxRuntime.runLater(() -> {
                    if (engine != null) {
                        if (lastSuccessfulUrl != null && !lastSuccessfulUrl.isBlank()) {
                            engine.load(lastSuccessfulUrl);
                        } else {
                            engine.load(panelUrl);
                        }
                    }
                });
            }
        }, 0, 12, TimeUnit.SECONDS);
    }

    private boolean checkConnectivity() {
        try {
            URL current = new URL(panelUrl);
            for (int attempt = 0; attempt < 4; attempt++) {
                HttpURLConnection connection = openConnection(current, "HEAD");
                int status;
                String location;
                try {
                    status = connection.getResponseCode();
                    location = connection.getHeaderField("Location");
                } finally {
                    connection.disconnect();
                }

                if (status == HttpURLConnection.HTTP_BAD_METHOD) {
                    connection = openConnection(current, "GET");
                    try {
                        status = connection.getResponseCode();
                        location = connection.getHeaderField("Location");
                    } finally {
                        connection.disconnect();
                    }
                }

                if (status >= 200 && status < 400) {
                    return true;
                }
                if (status >= 300 && status < 400) {
                    if (location == null || location.isBlank()) {
                        return true;
                    }
                    current = new URL(current, location);
                    continue;
                }
                if (status > 0 && status < 600) {
                    return true;
                }
            }
        } catch (IOException ignored) {
            return false;
        }
        return false;
    }

    private HttpURLConnection openConnection(URL url, String method) throws IOException {
        HttpURLConnection connection = (HttpURLConnection) url.openConnection();
        connection.setInstanceFollowRedirects(false);
        connection.setConnectTimeout(4500);
        connection.setReadTimeout(4500);
        connection.setUseCaches(false);
        connection.setRequestMethod(method);
        connection.setRequestProperty("User-Agent", "RemoteAccesor-Agent/1.0");
        return connection;
    }

    private void stopConnectivityWatcher() {
        if (connectivityWatcher != null) {
            connectivityWatcher.shutdownNow();
            connectivityWatcher = null;
        }
    }

    private void applyTheme(SystemTheme theme) {
        themePalette = ThemePalette.forTheme(theme);
        if (chromePanel != null) {
            chromePanel.repaint();
        }
        if (contentWrapperPanel != null) {
            contentWrapperPanel.repaint();
        }
        if (headerPanel != null) {
            headerPanel.repaint();
        }
        if (refreshButton != null) {
            applyActionButtonTheme(refreshButton);
        }
        if (brandingLabel != null) {
            brandingLabel.setForeground(themePalette.headerPrimaryText);
        }
        if (titleLabel != null) {
            titleLabel.setForeground(themePalette.headerSecondaryText);
        }
        if (minimizeButton != null) {
            minimizeButton.repaint();
        }
        if (maximizeButton != null) {
            maximizeButton.repaint();
        }
        if (closeButton != null) {
            closeButton.repaint();
        }
        applyRoundedCorners();
        applyOfflineOverlayTheme();
    }

    private void applyRoundedCorners() {
        if (frame == null) {
            return;
        }
        if (maximized) {
            frame.setShape(null);
            frame.getRootPane().setBorder(BorderFactory.createLineBorder(themePalette.windowBorder.darker(), 0));
        } else {
            frame.setShape(new RoundRectangle2D.Double(0, 0, frame.getWidth(), frame.getHeight(), WINDOW_CORNER_RADIUS, WINDOW_CORNER_RADIUS));
            frame.getRootPane().setBorder(BorderFactory.createLineBorder(themePalette.windowBorder, 1));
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
            Rectangle bounds = config.getBounds();
            Insets insets = Toolkit.getDefaultToolkit().getScreenInsets(config);
            return new Rectangle(
                    bounds.x + insets.left,
                    bounds.y + insets.top,
                    bounds.width - insets.left - insets.right,
                    bounds.height - insets.top - insets.bottom
            );
        }
        return GraphicsEnvironment.getLocalGraphicsEnvironment().getMaximumWindowBounds();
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

    private void loadWindowBounds() {
        if (preferences == null || frame == null) {
            return;
        }
        int width = preferences.getInt(PREF_WIDTH, 1100);
        int height = preferences.getInt(PREF_HEIGHT, 680);
        int x = preferences.getInt(PREF_X, Integer.MIN_VALUE);
        int y = preferences.getInt(PREF_Y, Integer.MIN_VALUE);
        if (x != Integer.MIN_VALUE && y != Integer.MIN_VALUE) {
            Rectangle bounds = new Rectangle(x, y, width, height);
            if (isOnScreen(bounds)) {
                frame.setBounds(bounds);
                return;
            }
        }
        frame.setSize(width, height);
        frame.setLocationRelativeTo(null);
    }

    private void saveWindowBounds() {
        if (preferences == null || frame == null || maximized) {
            return;
        }
        Rectangle bounds = frame.getBounds();
        preferences.putInt(PREF_WIDTH, bounds.width);
        preferences.putInt(PREF_HEIGHT, bounds.height);
        preferences.putInt(PREF_X, bounds.x);
        preferences.putInt(PREF_Y, bounds.y);
    }

    private boolean isOnScreen(Rectangle bounds) {
        GraphicsEnvironment ge = GraphicsEnvironment.getLocalGraphicsEnvironment();
        for (java.awt.GraphicsDevice device : ge.getScreenDevices()) {
            java.awt.GraphicsConfiguration config = device.getDefaultConfiguration();
            Rectangle screenBounds = config.getBounds();
            if (screenBounds.intersects(bounds)) {
                return true;
            }
        }
        return false;
    }

    private static void await(CountDownLatch latch) {
        try {
            latch.await();
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }
    private BufferedImage createAppIcon(int size, boolean dimmed) {
        BufferedImage image = new BufferedImage(size, size, BufferedImage.TYPE_INT_ARGB);
        Graphics2D g2 = image.createGraphics();
        g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
        java.awt.Color start = dimmed ? new java.awt.Color(36, 47, 74) : new java.awt.Color(74, 106, 221);
        java.awt.Color end = dimmed ? new java.awt.Color(24, 32, 52) : new java.awt.Color(120, 86, 255);
        java.awt.GradientPaint paint = new java.awt.GradientPaint(0, 0, start, size, size, end);
        g2.setPaint(paint);
        int arc = size / 3;
        g2.fillRoundRect(0, 0, size, size, arc, arc);

        g2.setComposite(AlphaComposite.SrcOver.derive(dimmed ? 0.4f : 0.9f));
        g2.setColor(dimmed ? new java.awt.Color(180, 190, 210) : java.awt.Color.WHITE);
        Font font = new Font("Segoe UI Semibold", Font.BOLD, Math.max(24, (int) (size * 0.44)));
        g2.setFont(font);
        FontMetrics metrics = g2.getFontMetrics(font);
        String text = "RA";
        int textWidth = metrics.stringWidth(text);
        int textX = (size - textWidth) / 2;
        int textY = (size + metrics.getAscent() - metrics.getDescent()) / 2;
        g2.drawString(text, textX, textY);

        g2.setComposite(AlphaComposite.SrcOver);
        g2.setColor(new java.awt.Color(255, 255, 255, dimmed ? 40 : 90));
        g2.setStroke(new BasicStroke(Math.max(1f, size * 0.02f)));
        g2.drawRoundRect(1, 1, size - 2, size - 2, arc, arc);
        g2.dispose();
        return image;
    }

    private Image createFxImage(BufferedImage bufferedImage) {
        return SwingFXUtils.toFXImage(bufferedImage, null);
    }

    private Color toFx(java.awt.Color awtColor) {
        return Color.rgb(awtColor.getRed(), awtColor.getGreen(), awtColor.getBlue(), awtColor.getAlpha() / 255.0);
    }
    private final class RoundedPanel extends JPanel {
        RoundedPanel() {
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int radius = Math.max(10, WINDOW_CORNER_RADIUS - 4);
            g2.setColor(themePalette.webViewBackground);
            g2.fillRoundRect(0, 0, getWidth(), getHeight(), radius, radius);
            g2.dispose();
            super.paintComponent(g);
        }

        @Override
        protected void paintBorder(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int radius = Math.max(10, WINDOW_CORNER_RADIUS - 4);
            g2.setColor(themePalette.webViewBorder);
            g2.drawRoundRect(0, 0, getWidth() - 1, getHeight() - 1, radius, radius);
            g2.dispose();
        }
    }

    private final class TitleBar extends JPanel {
        TitleBar() {
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            java.awt.GradientPaint paint = new java.awt.GradientPaint(
                    0, 0, themePalette.titleGradientStart,
                    0, getHeight() + 24, themePalette.titleGradientEnd
            );
            g2.setPaint(paint);
            g2.fillRoundRect(0, 0, getWidth(), getHeight() + 24, WINDOW_CORNER_RADIUS, WINDOW_CORNER_RADIUS);
            g2.setColor(themePalette.titleBorder);
            g2.drawRoundRect(0, 0, getWidth() - 1, getHeight() + 16, WINDOW_CORNER_RADIUS, WINDOW_CORNER_RADIUS);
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
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            java.awt.Color base = switch (type) {
                case CLOSE -> themePalette.windowButtonClose;
                default -> new java.awt.Color(0, 0, 0, 0);
            };
            java.awt.Color hover = switch (type) {
                case CLOSE -> themePalette.windowButtonCloseHover;
                default -> themePalette.windowButtonHover;
            };
            java.awt.Color press = switch (type) {
                case CLOSE -> themePalette.windowButtonClosePressed;
                default -> themePalette.windowButtonPressed;
            };

            if (getModel().isArmed() && getModel().isPressed()) {
                g2.setColor(press);
            } else if (getModel().isRollover()) {
                g2.setColor(hover);
            } else {
                g2.setColor(base);
            }

            if (g2.getColor().getAlpha() > 0) {
                g2.fillRoundRect(2, 6, getWidth() - 4, getHeight() - 12, 12, 12);
            }

            g2.setColor(themePalette.windowButtonGlyph);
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
                    g2.setStroke(new BasicStroke(1.6f, BasicStroke.CAP_ROUND, BasicStroke.JOIN_ROUND));
                    g2.drawLine(18, midY - 6, getWidth() - 18, midY + 6);
                    g2.drawLine(getWidth() - 18, midY - 6, 18, midY + 6);
                }
            }
            g2.dispose();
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
            }
        }
    }
    private static final class ThemePalette {
        java.awt.Color windowBackgroundTop;
        java.awt.Color windowBackgroundBottom;
        java.awt.Color windowBorder;
        java.awt.Color shadowColor;
        java.awt.Color titleGradientStart;
        java.awt.Color titleGradientEnd;
        java.awt.Color titleBorder;
        java.awt.Color headerPrimaryText;
        java.awt.Color headerSecondaryText;
        java.awt.Color actionButtonBackground;
        java.awt.Color actionButtonHover;
        java.awt.Color actionButtonActive;
        java.awt.Color actionButtonText;
        java.awt.Color actionButtonBorder;
        java.awt.Color contentBackgroundStart;
        java.awt.Color contentBackgroundEnd;
        java.awt.Color contentBorder;
        java.awt.Color webViewBackground;
        java.awt.Color webViewBorder;
        java.awt.Color windowButtonGlyph;
        java.awt.Color windowButtonHover;
        java.awt.Color windowButtonPressed;
        java.awt.Color windowButtonClose;
        java.awt.Color windowButtonCloseHover;
        java.awt.Color windowButtonClosePressed;
        java.awt.Color offlineBackgroundTop;
        java.awt.Color offlineBackgroundBottom;
        java.awt.Color offlineTitleColor;
        java.awt.Color offlineSubtitleColor;
        java.awt.Color offlineButtonBackground;
        java.awt.Color offlineButtonHover;
        java.awt.Color offlineButtonActive;
        java.awt.Color offlineButtonText;

        static ThemePalette forTheme(SystemTheme theme) {
            ThemePalette palette = new ThemePalette();
            if (theme == SystemTheme.LIGHT) {
                palette.windowBackgroundTop = new java.awt.Color(238, 242, 255, 240);
                palette.windowBackgroundBottom = new java.awt.Color(214, 226, 255, 235);
                palette.windowBorder = new java.awt.Color(184, 198, 238, 200);
                palette.shadowColor = new java.awt.Color(120, 140, 188, 120);
                palette.titleGradientStart = new java.awt.Color(255, 255, 255, 120);
                palette.titleGradientEnd = new java.awt.Color(240, 245, 255, 180);
                palette.titleBorder = new java.awt.Color(196, 206, 236, 180);
                palette.headerPrimaryText = new java.awt.Color(42, 57, 102);
                palette.headerSecondaryText = new java.awt.Color(76, 91, 130);
                palette.actionButtonBackground = new java.awt.Color(102, 137, 255);
                palette.actionButtonHover = new java.awt.Color(88, 124, 248);
                palette.actionButtonActive = new java.awt.Color(72, 108, 230);
                palette.actionButtonText = java.awt.Color.WHITE;
                palette.actionButtonBorder = new java.awt.Color(102, 137, 255, 160);
                palette.contentBackgroundStart = new java.awt.Color(228, 236, 255, 245);
                palette.contentBackgroundEnd = new java.awt.Color(205, 216, 246, 245);
                palette.contentBorder = new java.awt.Color(196, 206, 236, 220);
                palette.webViewBackground = new java.awt.Color(245, 248, 255, 255);
                palette.webViewBorder = new java.awt.Color(210, 220, 248, 200);
                palette.windowButtonGlyph = new java.awt.Color(58, 74, 118);
                palette.windowButtonHover = new java.awt.Color(198, 210, 245, 180);
                palette.windowButtonPressed = new java.awt.Color(176, 188, 226, 220);
                palette.windowButtonClose = new java.awt.Color(230, 96, 112);
                palette.windowButtonCloseHover = new java.awt.Color(208, 72, 88);
                palette.windowButtonClosePressed = new java.awt.Color(186, 54, 70);
                palette.offlineBackgroundTop = new java.awt.Color(16, 20, 32, 242);
                palette.offlineBackgroundBottom = new java.awt.Color(6, 8, 16, 234);
                palette.offlineTitleColor = new java.awt.Color(234, 238, 252);
                palette.offlineSubtitleColor = new java.awt.Color(176, 186, 214);
                palette.offlineButtonBackground = new java.awt.Color(70, 104, 232);
                palette.offlineButtonHover = new java.awt.Color(88, 126, 244);
                palette.offlineButtonActive = new java.awt.Color(60, 96, 220);
                palette.offlineButtonText = new java.awt.Color(244, 247, 255);
                return palette;
            }
            palette.windowBackgroundTop = new java.awt.Color(15, 24, 41, 245);
            palette.windowBackgroundBottom = new java.awt.Color(26, 45, 79, 235);
            palette.windowBorder = new java.awt.Color(52, 58, 78, 200);
            palette.shadowColor = new java.awt.Color(8, 12, 24, 160);
            palette.titleGradientStart = new java.awt.Color(255, 255, 255, 40);
            palette.titleGradientEnd = new java.awt.Color(255, 255, 255, 26);
            palette.titleBorder = new java.awt.Color(72, 86, 118, 120);
            palette.headerPrimaryText = new java.awt.Color(228, 232, 242);
            palette.headerSecondaryText = new java.awt.Color(158, 168, 190);
            palette.actionButtonBackground = new java.awt.Color(82, 124, 246);
            palette.actionButtonHover = new java.awt.Color(96, 136, 250);
            palette.actionButtonActive = new java.awt.Color(72, 110, 232);
            palette.actionButtonText = java.awt.Color.WHITE;
            palette.actionButtonBorder = new java.awt.Color(64, 96, 210, 180);
            palette.contentBackgroundStart = new java.awt.Color(15, 24, 41, 230);
            palette.contentBackgroundEnd = new java.awt.Color(26, 45, 79, 230);
            palette.contentBorder = new java.awt.Color(42, 56, 86, 200);
            palette.webViewBackground = new java.awt.Color(26, 34, 52, 235);
            palette.webViewBorder = new java.awt.Color(52, 64, 90, 220);
            palette.windowButtonGlyph = new java.awt.Color(228, 232, 242);
            palette.windowButtonHover = new java.awt.Color(74, 88, 118, 160);
            palette.windowButtonPressed = new java.awt.Color(62, 76, 102, 200);
            palette.windowButtonClose = new java.awt.Color(220, 78, 94);
            palette.windowButtonCloseHover = new java.awt.Color(196, 64, 78);
            palette.windowButtonClosePressed = new java.awt.Color(168, 46, 60);
            palette.offlineBackgroundTop = new java.awt.Color(12, 16, 28, 240);
            palette.offlineBackgroundBottom = new java.awt.Color(4, 6, 14, 232);
            palette.offlineTitleColor = new java.awt.Color(238, 242, 255);
            palette.offlineSubtitleColor = new java.awt.Color(182, 190, 214);
            palette.offlineButtonBackground = new java.awt.Color(68, 108, 236);
            palette.offlineButtonHover = new java.awt.Color(86, 128, 244);
            palette.offlineButtonActive = new java.awt.Color(56, 92, 210);
            palette.offlineButtonText = new java.awt.Color(244, 247, 255);
            return palette;
        }
    }
}

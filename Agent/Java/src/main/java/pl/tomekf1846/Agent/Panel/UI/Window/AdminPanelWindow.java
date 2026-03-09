package pl.tomekf1846.Agent.Panel.UI.Window;

import me.friwi.jcefmaven.CefAppBuilder;
import me.friwi.jcefmaven.CefInitializationException;
import me.friwi.jcefmaven.EnumProgress;
import me.friwi.jcefmaven.IProgressHandler;
import me.friwi.jcefmaven.UnsupportedPlatformException;
import org.cef.CefApp;
import org.cef.CefClient;
import org.cef.CefSettings;
import org.cef.browser.CefBrowser;
import org.cef.browser.CefFrame;
import org.cef.callback.CefJSDialogCallback;
import org.cef.handler.CefJSDialogHandler;
import org.cef.handler.CefJSDialogHandlerAdapter;
import org.cef.handler.CefLifeSpanHandlerAdapter;
import org.cef.handler.CefLoadHandlerAdapter;
import org.cef.handler.CefRequestHandlerAdapter;
import org.cef.handler.CefResourceRequestHandler;
import org.cef.handler.CefResourceRequestHandlerAdapter;
import org.cef.network.CefRequest;
import org.cef.network.CefResponse;
import org.cef.misc.BoolRef;
import org.jetbrains.annotations.NotNull;
import pl.tomekf1846.Agent.Main;
import pl.tomekf1846.Agent.Panel.Auth.PanelEnvironmentSnapshot;
import pl.tomekf1846.Agent.Panel.Auth.PanelRequestSigner;
import pl.tomekf1846.Agent.Panel.Config.PanelDirectories;
import pl.tomekf1846.Agent.Panel.System.PanelRegistryStore;
import pl.tomekf1846.Agent.Panel.System.PanelRegistryStore.PanelToken;
import pl.tomekf1846.Agent.Panel.System.PanelFeatureToggles;
import pl.tomekf1846.Agent.Panel.Theme.SystemTheme;
import pl.tomekf1846.Agent.Panel.Theme.SystemThemeDetector;
import pl.tomekf1846.Agent.Panel.UI.Splash.PanelSplashScreen;
import pl.tomekf1846.Agent.Panel.WEB.Cache.PanelWebCache;

import javax.swing.AbstractButton;
import javax.swing.BorderFactory;
import javax.swing.Box;
import javax.swing.BoxLayout;
import javax.imageio.ImageIO;
import javax.swing.JButton;
import javax.swing.AbstractAction;
import javax.swing.JComponent;
import javax.swing.JDialog;
import javax.swing.JFrame;
import javax.swing.JLabel;
import javax.swing.JOptionPane;
import javax.swing.JPanel;
import javax.swing.OverlayLayout;
import javax.swing.SwingConstants;
import javax.swing.SwingUtilities;
import javax.swing.Timer;
import javax.swing.UIManager;
import javax.swing.WindowConstants;
import javax.swing.JTextArea;
import javax.swing.JTextField;
import javax.swing.KeyStroke;
import javax.swing.border.EmptyBorder;
import java.awt.AlphaComposite;
import java.awt.BasicStroke;
import java.awt.BorderLayout;
import java.awt.Color;
import java.awt.Cursor;
import java.awt.Desktop;
import java.awt.Dimension;
import java.awt.FlowLayout;
import java.awt.Font;
import java.awt.FontMetrics;
import java.awt.GradientPaint;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.GraphicsEnvironment;
import java.awt.IllegalComponentStateException;
import java.awt.Insets;
import java.awt.Point;
import java.awt.Rectangle;
import java.awt.RenderingHints;
import java.awt.SystemTray;
import java.awt.Toolkit;
import java.awt.TrayIcon;
import java.awt.Window;
import java.awt.event.ComponentAdapter;
import java.awt.event.KeyEvent;
import java.awt.event.ActionEvent;
import java.awt.event.MouseAdapter;
import java.awt.event.MouseEvent;
import java.awt.event.WindowAdapter;
import java.awt.event.WindowEvent;
import java.awt.geom.RoundRectangle2D;
import java.awt.image.BufferedImage;
import java.io.IOException;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URI;
import java.net.URISyntaxException;
import java.net.URLEncoder;
import java.net.URL;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.charset.StandardCharsets;
import java.util.HashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Set;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.ScheduledExecutorService;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicReference;
import java.util.prefs.Preferences;

import static javax.swing.BorderFactory.createEmptyBorder;

/**
 * Lightweight Swing window embedding a Chromium browser for the admin panel.
 */
public final class AdminPanelWindow {
    private static final Set<String> ALLOWED_HOSTS = Set.of(
            "api.tomekf1846.com.pl",
            "api.tomekf1846.pl",
            "tomekf1846.com.pl",
            "tomekf1846.pl",
            "remoteaccessor.tomekf1846.pl"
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
    private final boolean systemDecorationsEnabled = true;

    private JFrame frame;
    private JPanel chromePanel;
    private JPanel headerPanel;
    private JPanel contentWrapperPanel;
    private JPanel browserContainer;
    private JPanel browserHolder;
    private JPanel offlineOverlay;
    private OfflineOverlayPanel offlineCard;
    private JLabel offlineTitle;
    private JLabel offlineSubtitle;
    private JButton offlineRetryButton;

    private JLabel brandingLabel;
    private WindowButton minimizeButton;
    private WindowButton maximizeButton;
    private WindowButton closeButton;

    private Preferences preferences;

    private ThemePalette themePalette;
    private SystemTheme currentTheme;

    private ScheduledExecutorService themeWatcher;
    private ScheduledExecutorService connectivityWatcher;
    private ExecutorService chromiumInitExecutor;

    private TrayIcon trayIcon;
    private boolean trayAdded;
    private volatile boolean exitRequested;

    private boolean maximized;
    private Point dragOffset;

    private BufferedImage appIconLarge;
    private BufferedImage appIconSmall;
    private BufferedImage baseLogoImage;
    private final Map<String, BufferedImage> iconCache = new ConcurrentHashMap<>();

    private CefApp cefApp;
    private CefClient cefClient;
    private CefBrowser cefBrowser;
    private java.awt.Component browserComponent;
    private volatile boolean showingOfflineFallback;

    private String lastSuccessfulUrl;

    private String panelToken;
    private volatile PanelRequestSigner requestSigner;
    private String panelHost;
    private PanelEnvironmentSnapshot environmentSnapshot;

    public AdminPanelWindow(String panelUrl) {
        this.panelUrl = Objects.requireNonNull(panelUrl, "panelUrl");
        this.panelHost = resolvePanelHost(panelUrl);
    }
    public void showAndWait() {
        PanelSplashScreen splash = new PanelSplashScreen(createAppIcon(180, false));
        CountDownLatch splashLatch = new CountDownLatch(2);
        SwingUtilities.invokeLater(() -> splash.show(splashLatch::countDown));
        if (!prepareAuthentication()) {
            splashLatch.countDown();
            closedLatch.countDown();
            return;
        }
        if (!checkConnectivity(1)) {
            SwingUtilities.invokeLater(splash::showOfflineMessage);
            new Thread(() -> {
                try {
                    Thread.sleep(4200);
                } catch (InterruptedException e) {
                    Thread.currentThread().interrupt();
                }
                SwingUtilities.invokeLater(() -> splash.fadeOut(260, closedLatch::countDown));
            }, "PanelStartupConnectivityGuard").start();
            await(closedLatch);
            return;
        }
        SwingUtilities.invokeLater(() -> createAndShow(splash, splashLatch));
        await(closedLatch);
    }

    private boolean prepareAuthentication() {
        PanelToken stored = PanelRegistryStore.loadPanelToken();
        if (stored != null && stored.isPresent()) {
            panelToken = stored.token().trim();
        } else {
            panelToken = null;
        }

        if (PanelFeatureToggles.isEnabled(PanelFeatureToggles.Flag.ENVIRONMENT_SNAPSHOT)) {
            try {
                environmentSnapshot = PanelEnvironmentSnapshot.collect();
            } catch (RuntimeException e) {
                environmentSnapshot = null;
            }
        } else {
            environmentSnapshot = null;
        }

        refreshRequestSigner();
        return true;
    }

    private void refreshRequestSigner() {
        requestSigner = new PanelRequestSigner(panelToken, Main.PANEL_VERSION, environmentSnapshot);
    }

    private void handlePanelTokenDiscovered(String token) {
        if (token == null) {
            return;
        }
        String normalized = token.trim();
        if (normalized.isEmpty()) {
            return;
        }
        boolean updated = false;
        synchronized (this) {
            if (!normalized.equals(panelToken)) {
                panelToken = normalized;
                refreshRequestSigner();
                updated = true;
            }
        }
        if (updated && PanelFeatureToggles.isEnabled(PanelFeatureToggles.Flag.PERSIST_PANEL_TOKEN)) {
            PanelRegistryStore.savePanelToken(normalized);
        }
    }

    private void createAndShow(PanelSplashScreen splash, CountDownLatch splashLatch) {
        try {
            preferences = Preferences.userNodeForPackage(AdminPanelWindow.class);
            currentTheme = SystemThemeDetector.detectTheme();
            themePalette = ThemePalette.forTheme(currentTheme);

            try {
                UIManager.setLookAndFeel(UIManager.getSystemLookAndFeelClassName());
            } catch (Exception ignored) {
            }
            JFrame.setDefaultLookAndFeelDecorated(true);

            frame = new JFrame();
            frame.setTitle("RemoteAccessor");
            if (systemDecorationsEnabled) {
                frame.setUndecorated(false);
            } else {
                frame.setUndecorated(true);
                frame.setBackground(new Color(0, 0, 0, 0));
            }
            frame.setDefaultCloseOperation(WindowConstants.DO_NOTHING_ON_CLOSE);
            frame.setMinimumSize(new Dimension(960, 620));
            frame.setLayout(new BorderLayout());
            if (!systemDecorationsEnabled) {
                frame.getRootPane().setBorder(BorderFactory.createEmptyBorder());
            }

            createIcons();
            frame.setIconImages(List.of(appIconLarge, appIconSmall));

            WindowResizer windowResizer;
            if (!systemDecorationsEnabled) {
                windowResizer = new WindowResizer(frame);
                windowResizer.setResizeEnabledSupplier(() -> !maximized);
                windowResizer.setMinimumSize(frame.getMinimumSize());
                windowResizer.setMaximumSize(frame.getMaximumSize());
            } else {
                windowResizer = null;
            }

            JPanel chrome = buildChrome();
            frame.setContentPane(chrome);

            if (windowResizer != null) {
                windowResizer.install(frame);
                windowResizer.install(chrome);
                windowResizer.install(headerPanel);
                windowResizer.install(contentWrapperPanel);
                windowResizer.install(browserContainer);
                windowResizer.install(frame.getRootPane());
            }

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
                    disposeChromium();
                    if (chromiumInitExecutor != null) {
                        chromiumInitExecutor.shutdownNow();
                        chromiumInitExecutor = null;
                    }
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

            initializeChromiumAsync(splash, splashLatch);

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
        } catch (Throwable e) {
            if (frame != null) {
                frame.dispose();
            }
            if (splash != null) {
                splash.fadeOut(200, null);
            }
            disposeChromium();
            closedLatch.countDown();
            if (e instanceof RuntimeException runtimeException) {
                throw runtimeException;
            }
            throw (Error) e;
        }
    }

    private void initializeChromiumAsync(PanelSplashScreen splash, CountDownLatch splashLatch) {
        chromiumInitExecutor = Executors.newSingleThreadExecutor(r -> {
            Thread thread = new Thread(r, "PanelChromiumInitializer");
            thread.setDaemon(true);
            return thread;
        });

        chromiumInitExecutor.submit(() -> {
            try {
                PanelWebCache.installPersistentCache();
                splash.updateStatus("Przygotowywanie silnika Chromium", 0.0);

                Path installDir = PanelDirectories.resolveLibraryCacheDir().resolve("chromium");
                Files.createDirectories(installDir);

                CefAppBuilder builder = new CefAppBuilder();
                builder.setInstallDir(installDir.toFile());
                builder.setProgressHandler(new SplashProgressHandler(splash));

                CefSettings settings = builder.getCefSettings();
                settings.windowless_rendering_enabled = false;
                settings.cache_path = PanelWebCache.resolveBrowserCacheDir().toString();
                settings.persist_session_cookies = true;
                settings.log_severity = CefSettings.LogSeverity.LOGSEVERITY_DISABLE;
                settings.locale = Locale.getDefault().toLanguageTag();

                builder.addJcefArgs("--disable-features=Translate");
                builder.addJcefArgs("--autoplay-policy=no-user-gesture-required");
                builder.addJcefArgs("--enable-media-stream");

                cefApp = builder.build();
                cefClient = cefApp.createClient();
                cefClient.addRequestHandler(new PanelRequestHandler());
                cefClient.addLifeSpanHandler(new PanelLifeSpanHandler());
                cefClient.addLoadHandler(new PanelLoadHandler());
                cefClient.addJSDialogHandler(new PanelJSDialogHandler());

                cefBrowser = cefClient.createBrowser(panelUrl, false, false);
                browserComponent = cefBrowser.getUIComponent();

                SwingUtilities.invokeLater(() -> {
                    attachBrowserComponent();
                    if (cefBrowser != null) {
                        showingOfflineFallback = false;
                        cefBrowser.loadURL(panelUrl);
                    }
                });
                splash.updateStatus("Uruchamianie panelu administracyjnego", 1.0);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                handleInitializationFailure(e);
            } catch (UnsupportedPlatformException | IOException | CefInitializationException e) {
                handleInitializationFailure(e);
            } finally {
                splashLatch.countDown();
            }
        });
    }

    private void handleInitializationFailure(Exception e) {
        System.err.println("[Panel] Nie udało się zainicjalizować Chromium: " + e.getMessage());
        SwingUtilities.invokeLater(() -> {
            if (frame != null) {
                JOptionPane.showMessageDialog(frame,
                        "Nie udało się uruchomić panelu administracyjnego:\n" + e.getMessage(),
                        "RemoteAccessor",
                        JOptionPane.ERROR_MESSAGE);
                frame.dispose();
            }
        });
    }

    private void attachBrowserComponent() {
        if (browserHolder == null) {
            return;
        }
        browserHolder.removeAll();
        if (browserComponent != null) {
            browserHolder.add(browserComponent, BorderLayout.CENTER);
        }
        browserHolder.revalidate();
        browserHolder.repaint();
    }

    private void revealMainWindow() {
        if (frame == null) {
            return;
        }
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
        createAppIcon(32, false);
    }

    private JPanel buildChrome() {
        chromePanel = new JPanel(new BorderLayout());
        chromePanel.setOpaque(true);
        chromePanel.setBackground(themePalette.windowBackgroundBottom);

        if (!systemDecorationsEnabled) {
            headerPanel = buildHeader();
            chromePanel.add(headerPanel, BorderLayout.NORTH);
        } else {
            headerPanel = null;
        }

        contentWrapperPanel = new JPanel(new BorderLayout());
        contentWrapperPanel.setOpaque(true);
        contentWrapperPanel.setBackground(themePalette.windowBackgroundBottom);

        browserContainer = new JPanel();
        browserContainer.setOpaque(true);
        browserContainer.setBackground(themePalette.windowBackgroundBottom);
        browserContainer.setLayout(new OverlayLayout(browserContainer));

        browserHolder = new JPanel(new BorderLayout());
        browserHolder.setOpaque(true);
        browserHolder.setBackground(themePalette.windowBackgroundBottom);
        browserContainer.add(browserHolder);

        offlineOverlay = buildOfflineOverlay();
        browserContainer.add(offlineOverlay);

        contentWrapperPanel.add(browserContainer, BorderLayout.CENTER);
        chromePanel.add(contentWrapperPanel, BorderLayout.CENTER);

        if (!systemDecorationsEnabled) {
            installWindowDragSupport(headerPanel);
        }
        return chromePanel;
    }

    private JPanel buildHeader() {
        TitleBar header = new TitleBar();
        header.setLayout(new BorderLayout());
        header.setOpaque(true);
        header.setBackground(themePalette.titleBarBackground);
        header.setBorder(BorderFactory.createCompoundBorder(
                BorderFactory.createMatteBorder(0, 0, 1, 0, themePalette.titleBarBorder),
                BorderFactory.createEmptyBorder(6, 10, 6, 6)
        ));

        JPanel branding = new JPanel(new FlowLayout(FlowLayout.LEFT, 6, 0));
        branding.setOpaque(false);

        JLabel headerLogoLabel = new JLabel(new javax.swing.ImageIcon(createAppIcon(24, false)));
        headerLogoLabel.setBorder(createEmptyBorder(0, 4, 0, 4));
        branding.add(headerLogoLabel);

        brandingLabel = new JLabel("RemoteAccessor");
        brandingLabel.setFont(new Font("Segoe UI", Font.PLAIN, 13));
        brandingLabel.setForeground(themePalette.titleBarText);
        brandingLabel.setBorder(createEmptyBorder(0, 2, 0, 0));
        branding.add(brandingLabel);

        header.add(branding, BorderLayout.WEST);

        JPanel windowControls = buildWindowControls();
        windowControls.setOpaque(false);
        header.add(windowControls, BorderLayout.EAST);
        return header;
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

    private JPanel buildOfflineOverlay() {
        JPanel overlay = new JPanel(new java.awt.GridBagLayout());
        overlay.setOpaque(false);
        overlay.setVisible(false);
        overlay.setFocusable(false);

        offlineCard = new OfflineOverlayPanel();
        offlineCard.setLayout(new BoxLayout(offlineCard, BoxLayout.Y_AXIS));
        offlineCard.setBorder(createEmptyBorder(32, 48, 32, 48));

        JLabel iconLabel = new JLabel(new javax.swing.ImageIcon(createAppIcon(160, true)));
        iconLabel.setAlignmentX(java.awt.Component.CENTER_ALIGNMENT);

        offlineTitle = new JLabel("Utracono połączenie z siecią", SwingConstants.CENTER);
        offlineTitle.setFont(new Font("Segoe UI Semibold", Font.PLAIN, 20));
        offlineTitle.setAlignmentX(java.awt.Component.CENTER_ALIGNMENT);

        offlineSubtitle = new JLabel("RemoteAccessor spróbuje automatycznie wznowić połączenie.", SwingConstants.CENTER);
        offlineSubtitle.setFont(new Font("Segoe UI", Font.PLAIN, 15));
        offlineSubtitle.setAlignmentX(java.awt.Component.CENTER_ALIGNMENT);

        offlineRetryButton = new JButton("Odśwież panel");
        offlineRetryButton.setFont(new Font("Segoe UI Semibold", Font.PLAIN, 15));
        offlineRetryButton.setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
        offlineRetryButton.setAlignmentX(java.awt.Component.CENTER_ALIGNMENT);
        offlineRetryButton.setFocusPainted(false);
        offlineRetryButton.setBorder(createEmptyBorder(10, 32, 10, 32));
        offlineRetryButton.addActionListener(e -> attemptReload());

        offlineCard.add(iconLabel);
        offlineCard.add(Box.createVerticalStrut(18));
        offlineCard.add(offlineTitle);
        offlineCard.add(Box.createVerticalStrut(12));
        offlineCard.add(offlineSubtitle);
        offlineCard.add(Box.createVerticalStrut(24));
        offlineCard.add(offlineRetryButton);

        java.awt.GridBagConstraints gbc = new java.awt.GridBagConstraints();
        gbc.gridx = 0;
        gbc.gridy = 0;
        gbc.weightx = 1.0;
        gbc.weighty = 1.0;
        gbc.anchor = java.awt.GridBagConstraints.CENTER;
        overlay.add(offlineCard, gbc);

        applyOfflineOverlayTheme();
        return overlay;
    }
    private void attemptReload() {
        startConnectivityWatcher();
        SwingUtilities.invokeLater(() -> {
            if (cefBrowser != null) {
                showingOfflineFallback = false;
                cefBrowser.reload();
            }
        });
    }

    private void applyOfflineOverlayTheme() {
        if (offlineOverlay == null) {
            return;
        }
        if (offlineCard != null) {
            offlineCard.repaint();
        }
        if (offlineTitle != null) {
            offlineTitle.setForeground(themePalette.offlineTitleColor);
        }
        if (offlineSubtitle != null) {
            offlineSubtitle.setForeground(themePalette.offlineSubtitleColor);
        }
        if (offlineRetryButton != null) {
            offlineRetryButton.setBackground(themePalette.offlineButtonBackground);
            offlineRetryButton.setForeground(themePalette.offlineButtonText);
            offlineRetryButton.setBorder(BorderFactory.createCompoundBorder(
                    BorderFactory.createLineBorder(themePalette.offlineButtonHover, 1),
                    createEmptyBorder(10, 32, 10, 32)
            ));
            for (var listener : offlineRetryButton.getMouseListeners()) {
                if (listener instanceof OfflineButtonHoverListener) {
                    offlineRetryButton.removeMouseListener(listener);
                }
            }
            offlineRetryButton.addMouseListener(new OfflineButtonHoverListener(offlineRetryButton));
        }
    }

    private String buildOfflineFallbackPage() {
        return String.join("\n",
                "<html>",
                "  <head>",
                "    <meta charset=\"utf-8\"/>",
                "    <title>RemoteAccessor</title>",
                "    <style>",
                "      body {",
                "        background: linear-gradient(180deg, #0f1526, #070a12);",
                "        margin: 0;",
                "        font-family: 'Segoe UI', sans-serif;",
                "        color: #e6ecff;",
                "        display: flex;",
                "        align-items: center;",
                "        justify-content: center;",
                "        height: 100vh;",
                "      }",
                "      .card {",
                "        background: rgba(18, 26, 44, 0.9);",
                "        border-radius: 20px;",
                "        box-shadow: 0 28px 72px rgba(4, 8, 20, 0.6);",
                "        padding: 48px 56px;",
                "        text-align: center;",
                "        max-width: 520px;",
                "      }",
                "      h1 {",
                "        font-weight: 600;",
                "        font-size: 26px;",
                "        margin-bottom: 16px;",
                "      }",
                "      p {",
                "        font-size: 16px;",
                "        line-height: 1.5;",
                "        color: #b7c3e8;",
                "        margin-bottom: 0;",
                "      }",
                "      .card-actions {",
                "        margin-top: 32px;",
                "        display: flex;",
                "        justify-content: center;",
                "      }",
                "      button {",
                "        font-family: 'Segoe UI Semibold', sans-serif;",
                "        font-size: 15px;",
                "        padding: 12px 32px;",
                "        border-radius: 999px;",
                "        border: 1px solid rgba(96, 165, 250, 0.45);",
                "        background: linear-gradient(135deg, #4b7cf0, #5a8af6);",
                "        color: #f4f7ff;",
                "        cursor: pointer;",
                "        box-shadow: 0 12px 30px rgba(40, 70, 160, 0.45);",
                "        transition: transform 0.15s ease, box-shadow 0.15s ease, background 0.15s ease;",
                "      }",
                "      button:hover {",
                "        transform: translateY(-1px);",
                "        box-shadow: 0 16px 36px rgba(40, 70, 160, 0.55);",
                "      }",
                "      button:active {",
                "        transform: translateY(0);",
                "        box-shadow: 0 8px 20px rgba(40, 70, 160, 0.45);",
                "        background: linear-gradient(135deg, #426ee0, #4f7ce8);",
                "      }",
                "    </style>",
                "  </head>",
                "  <body>",
                "    <div class=\"card\">",
                "      <h1>Brak dostępu do internetu</h1>",
                "      <p>Wygląda na to, że połączenie zostało przerwane. " +
                        "RemoteAccessor spróbuje wznowić sesję automatycznie, gdy tylko sieć będzie dostępna." +
                        "</p>",
                "      <div class=\"card-actions\">",
                "        <button type=\"button\" id=\"retry\">Spróbuj ponownie</button>",
                "      </div>",
                "    </div>",
                "    <script>",
                "      const reload = () => window.location.reload();",
                "      document.getElementById('retry')?.addEventListener('click', reload);",
                "      window.addEventListener('keydown', (event) => {",
                "        if (event.key === 'Enter') {",
                "          event.preventDefault();",
                "          reload();",
                "        }",
                "      });",
                "    </script>",
                "  </body>",
                "</html>");
    }

    private void showOfflineOverlay() {
        if (!PanelFeatureToggles.isEnabled(PanelFeatureToggles.Flag.OFFLINE_OVERLAY)) {
            showingOfflineFallback = false;
            return;
        }
        startConnectivityWatcher();
        SwingUtilities.invokeLater(() -> {
            if (offlineOverlay != null) {
                offlineOverlay.setVisible(true);
                offlineOverlay.revalidate();
                offlineOverlay.repaint();
            }
            if (cefBrowser != null) {
                showingOfflineFallback = true;
                cefBrowser.stopLoad();
                String encoded = URLEncoder.encode(buildOfflineFallbackPage(), StandardCharsets.UTF_8).replace("+", "%20");
                cefBrowser.loadURL("data:text/html;charset=utf-8," + encoded);
            }
        });
    }

    private void hideOfflineOverlay() {
        showingOfflineFallback = false;
        SwingUtilities.invokeLater(() -> {
            if (offlineOverlay != null) {
                offlineOverlay.setVisible(false);
                offlineOverlay.revalidate();
                offlineOverlay.repaint();
            }
        });
        stopConnectivityWatcher();
    }

    private void handleCloseRequest() {
        exitApplication();
    }

    private void exitApplication() {
        exitRequested = true;
        removeTrayIcon();
        if (frame != null) {
            lastSuccessfulUrl = null;
            frame.dispose();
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
        if (!PanelFeatureToggles.isEnabled(PanelFeatureToggles.Flag.THEME_WATCHER)) {
            return;
        }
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
        if (!PanelFeatureToggles.isEnabled(PanelFeatureToggles.Flag.CONNECTIVITY_WATCHER)) {
            return;
        }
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
                SwingUtilities.invokeLater(() -> {
                    showingOfflineFallback = false;
                    if (cefBrowser != null) {
                        if (lastSuccessfulUrl != null && !lastSuccessfulUrl.isBlank()) {
                            cefBrowser.loadURL(lastSuccessfulUrl);
                        } else {
                            cefBrowser.loadURL(panelUrl);
                        }
                    }
                });
            }
        }, 0, 12, TimeUnit.SECONDS);
    }

    private void stopConnectivityWatcher() {
        if (connectivityWatcher != null) {
            connectivityWatcher.shutdownNow();
            connectivityWatcher = null;
        }
    }

    private String resolvePanelHost(String url) {
        if (url == null || url.isBlank()) {
            return null;
        }
        try {
            URL parsed = new URL(url);
            return parsed.getHost();
        } catch (Exception ignored) {
            return null;
        }
    }

    private boolean checkConnectivity() {
        return checkConnectivity(4);
    }

    private boolean checkConnectivity(int maxAttempts) {
        try {
            URL current = new URL(panelUrl);
            int attempts = Math.max(1, maxAttempts);
            for (int attempt = 0; attempt < attempts; attempt++) {
                HttpURLConnection connection = openConnection(current, "HEAD");
                int status;
                try {
                    status = connection.getResponseCode();
                    connection.getHeaderField("Location");
                } finally {
                    connection.disconnect();
                }

                if (status == HttpURLConnection.HTTP_BAD_METHOD) {
                    connection = openConnection(current, "GET");
                    try {
                        status = connection.getResponseCode();
                        connection.getHeaderField("Location");
                    } finally {
                        connection.disconnect();
                    }
                }

                if (status >= 200 && status < 400) {
                    return true;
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
        connection.setRequestProperty("User-Agent", "RemoteAccessor-Agent/1.0");
        applyPanelHeaders(connection, method);
        return connection;
    }

    private void applyPanelHeaders(HttpURLConnection connection, String method) {
        if (!PanelFeatureToggles.isEnabled(PanelFeatureToggles.Flag.IDENTITY_HEADERS)) {
            return;
        }
        PanelRequestSigner signer = requestSigner;
        if (signer == null) {
            return;
        }
        Map<String, String> headers = signer.buildHeaders(method, connection.getURL().toString());
        for (Map.Entry<String, String> entry : headers.entrySet()) {
            connection.setRequestProperty(entry.getKey(), entry.getValue());
        }
    }

    private boolean shouldAttachPanelHeaders(String url) {
        if (!PanelFeatureToggles.isEnabled(PanelFeatureToggles.Flag.IDENTITY_HEADERS)) {
            return false;
        }
        if (url == null || url.isBlank()) {
            return false;
        }
        if (panelHost == null || panelHost.isBlank()) {
            return true;
        }
        try {
            URL parsed = new URL(url);
            String host = parsed.getHost();
            return host != null && host.equalsIgnoreCase(panelHost);
        } catch (Exception e) {
            return false;
        }
    }
    private void applyTheme(SystemTheme theme) {
        themePalette = ThemePalette.forTheme(theme);
        if (chromePanel != null) {
            chromePanel.setBackground(themePalette.windowBackgroundBottom);
            chromePanel.repaint();
        }
        if (contentWrapperPanel != null) {
            contentWrapperPanel.setBackground(themePalette.windowBackgroundBottom);
            contentWrapperPanel.repaint();
        }
        if (browserContainer != null) {
            browserContainer.setBackground(themePalette.windowBackgroundBottom);
            browserContainer.repaint();
        }
        if (browserHolder != null) {
            browserHolder.setBackground(themePalette.windowBackgroundBottom);
            browserHolder.repaint();
        }
        if (headerPanel != null) {
            headerPanel.setBackground(themePalette.titleBarBackground);
            headerPanel.setBorder(BorderFactory.createCompoundBorder(
                    BorderFactory.createMatteBorder(0, 0, 1, 0, themePalette.titleBarBorder),
                    BorderFactory.createEmptyBorder(6, 10, 6, 6)
            ));
            headerPanel.repaint();
        }
        if (brandingLabel != null) {
            brandingLabel.setForeground(themePalette.titleBarText);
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
        if (systemDecorationsEnabled) {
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
        if (component instanceof AbstractButton || isBrowserComponent(component)) {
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

    private boolean isBrowserComponent(java.awt.Component component) {
        if (component == null) {
            return false;
        }
        String name = component.getClass().getName();
        return name.startsWith("org.cef");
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

    private boolean shouldStayInPanel(String location) {
        if (location == null || location.isBlank()) {
            return false;
        }
        String normalized = location.trim();
        if (normalized.regionMatches(true, 0, "remoteaccessor:", 0, "remoteaccessor:".length())) {
            handleInternalCommand(normalized);
            return true;
        }
        if (!normalized.regionMatches(true, 0, "http", 0, 4)) {
            return false;
        }
        try {
            URI uri = new URI(normalized);
            String host = uri.getHost();
            if (host == null) {
                return false;
            }
            String normalizedHost = host.toLowerCase(Locale.ROOT);
            if (ALLOWED_HOSTS.contains(normalizedHost)) {
                return false;
            }
            return !isEmbeddedGoogleMaps(uri, normalizedHost);
        } catch (URISyntaxException ignored) {
            return false;
        }
    }

    private void handleInternalCommand(String command) {
        if (command == null) {
            return;
        }
        String lowered = command.toLowerCase(Locale.ROOT);
        if (lowered.startsWith("remoteaccessor://logout")) {
            PanelRegistryStore.clearPanelToken();
            synchronized (this) {
                panelToken = null;
                refreshRequestSigner();
            }
            SwingUtilities.invokeLater(() -> JOptionPane.showMessageDialog(frame,
                    "Token panelu został usunięty. Zaloguj się ponownie, aby kontynuować.",
                    "RemoteAccessor",
                    JOptionPane.INFORMATION_MESSAGE));
            SwingUtilities.invokeLater(() -> {
                if (cefBrowser != null) {
                    cefBrowser.loadURL(panelUrl);
                }
            });
        }
    }

    private boolean isEmbeddedGoogleMaps(URI uri, String normalizedHost) {
        if (normalizedHost == null) {
            return false;
        }
        if (!normalizedHost.endsWith("google.com")) {
            return false;
        }
        String path = uri.getPath() != null ? uri.getPath().toLowerCase(Locale.ROOT) : "";
        String query = uri.getQuery() != null ? uri.getQuery().toLowerCase(Locale.ROOT) : "";
        if (path.contains("/maps/embed")) {
            return true;
        }
        return query.contains("output=embed");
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

    private void disposeChromium() {
        if (cefBrowser != null) {
            cefBrowser.close(true);
            cefBrowser = null;
        }
        if (cefClient != null) {
            cefClient.dispose();
            cefClient = null;
        }
        if (cefApp != null) {
            cefApp.dispose();
            cefApp = null;
        }
        browserComponent = null;
        lastSuccessfulUrl = null;
    }

    private static void await(CountDownLatch latch) {
        try {
            latch.await();
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
        }
    }

    private BufferedImage createAppIcon(int size, boolean dimmed) {
        String cacheKey = size + ":" + dimmed;
        BufferedImage cached = iconCache.get(cacheKey);
        if (cached != null) {
            return cached;
        }
        BufferedImage source = loadBaseLogoImage();
        BufferedImage image;
        if (source == null) {
            image = createFallbackIcon(size, dimmed);
        } else {
            image = new BufferedImage(size, size, BufferedImage.TYPE_INT_ARGB);
            Graphics2D g2 = image.createGraphics();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            g2.setRenderingHint(RenderingHints.KEY_RENDERING, RenderingHints.VALUE_RENDER_QUALITY);
            g2.setRenderingHint(RenderingHints.KEY_INTERPOLATION, RenderingHints.VALUE_INTERPOLATION_BICUBIC);
            double scale = Math.min((double) size / source.getWidth(), (double) size / source.getHeight());
            int scaledWidth = (int) Math.round(source.getWidth() * scale);
            int scaledHeight = (int) Math.round(source.getHeight() * scale);
            int x = (size - scaledWidth) / 2;
            int y = (size - scaledHeight) / 2;
            g2.drawImage(source, x, y, scaledWidth, scaledHeight, null);
            if (dimmed) {
                g2.setComposite(AlphaComposite.SrcOver.derive(0.35f));
                g2.setColor(Color.BLACK);
                g2.fillRect(0, 0, size, size);
            }
            g2.dispose();
        }
        iconCache.put(cacheKey, image);
        return image;
    }

    private BufferedImage loadBaseLogoImage() {
        if (baseLogoImage != null) {
            return baseLogoImage;
        }
        try (InputStream stream = AdminPanelWindow.class.getResourceAsStream("/logo.png")) {
            if (stream != null) {
                baseLogoImage = ImageIO.read(stream);
            }
        } catch (IOException ignored) {
            baseLogoImage = null;
        }
        return baseLogoImage;
    }

    private BufferedImage createFallbackIcon(int size, boolean dimmed) {
        BufferedImage image = new BufferedImage(size, size, BufferedImage.TYPE_INT_ARGB);
        Graphics2D g2 = image.createGraphics();
        g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
        Color start = dimmed ? new Color(36, 47, 74) : new Color(74, 106, 221);
        Color end = dimmed ? new Color(24, 32, 52) : new Color(120, 86, 255);
        GradientPaint paint = new GradientPaint(0, 0, start, size, size, end);
        g2.setPaint(paint);
        int arc = size / 3;
        g2.fillRoundRect(0, 0, size, size, arc, arc);

        g2.setComposite(AlphaComposite.SrcOver.derive(dimmed ? 0.4f : 0.9f));
        g2.setColor(dimmed ? new Color(180, 190, 210) : Color.WHITE);
        Font font = new Font("Segoe UI Semibold", Font.BOLD, Math.max(24, (int) (size * 0.44)));
        g2.setFont(font);
        FontMetrics metrics = g2.getFontMetrics(font);
        String text = "RA";
        int textWidth = metrics.stringWidth(text);
        int textX = (size - textWidth) / 2;
        int textY = (size + metrics.getAscent() - metrics.getDescent()) / 2;
        g2.drawString(text, textX, textY);

        g2.setComposite(AlphaComposite.SrcOver);
        g2.setColor(new Color(255, 255, 255, dimmed ? 40 : 90));
        g2.setStroke(new BasicStroke(Math.max(1f, size * 0.02f)));
        g2.drawRoundRect(1, 1, size - 2, size - 2, arc, arc);
        g2.dispose();
        return image;
    }

    private final class TitleBar extends JPanel {
        TitleBar() {
            setOpaque(false);
            addMouseListener(windowDragHandler);
            addMouseMotionListener(windowDragHandler);
        }
    }

    private final class WindowButton extends JButton {
        private final WindowButtonType type;

        WindowButton(WindowButtonType type) {
            this.type = type;
            setFocusPainted(false);
            setBorder(createEmptyBorder(6, 12, 6, 12));
            setOpaque(false);
            setContentAreaFilled(false);
            setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
            setFont(new Font("Segoe UI", Font.BOLD, 14));
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            Color background = null;
            if (getModel().isPressed()) {
                background = type == WindowButtonType.CLOSE ? themePalette.windowButtonClosePressed : themePalette.windowButtonPressed;
            } else if (getModel().isRollover()) {
                background = type == WindowButtonType.CLOSE ? themePalette.windowButtonCloseHover : themePalette.windowButtonHover;
            }
            if (background != null) {
                g2.setColor(background);
                g2.fillRoundRect(0, 0, getWidth(), getHeight(), 10, 10);
            }
            g2.setColor(type == WindowButtonType.CLOSE ? themePalette.windowButtonClose : themePalette.windowButtonGlyph);
            int w = getWidth();
            int h = getHeight();
            switch (type) {
                case MINIMIZE -> {
                    g2.setStroke(new BasicStroke(2f));
                    g2.drawLine(w / 2 - 6, h / 2 + 4, w / 2 + 6, h / 2 + 4);
                }
                case MAXIMIZE -> {
                    g2.setStroke(new BasicStroke(2f));
                    g2.drawRect(w / 2 - 6, h / 2 - 6, 12, 12);
                }
                case CLOSE -> {
                    g2.setStroke(new BasicStroke(2f));
                    g2.drawLine(w / 2 - 6, h / 2 - 6, w / 2 + 6, h / 2 + 6);
                    g2.drawLine(w / 2 + 6, h / 2 - 6, w / 2 - 6, h / 2 + 6);
                }
            }
            g2.dispose();
        }
    }

    private enum WindowButtonType {
        MINIMIZE,
        MAXIMIZE,
        CLOSE
    }

    private final class WindowDragHandler extends MouseAdapter {
        @Override
        public void mousePressed(MouseEvent e) {
            if (frame == null || !SwingUtilities.isLeftMouseButton(e)) {
                return;
            }
            if (maximized) {
                dragOffset = null;
                return;
            }
            try {
                Point frameLocation = frame.getLocationOnScreen();
                Point mouseLocation = e.getLocationOnScreen();
                dragOffset = new Point(mouseLocation.x - frameLocation.x, mouseLocation.y - frameLocation.y);
            } catch (IllegalComponentStateException ex) {
                Point converted = SwingUtilities.convertPoint(e.getComponent(), e.getPoint(), frame);
                dragOffset = new Point(converted.x, converted.y);
            }
        }

        @Override
        public void mouseDragged(MouseEvent e) {
            if (frame == null || dragOffset == null || maximized) {
                return;
            }
            try {
                Point location = e.getLocationOnScreen();
                frame.setLocation(location.x - dragOffset.x, location.y - dragOffset.y);
            } catch (IllegalComponentStateException ignored) {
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

    private final class OfflineButtonHoverListener extends MouseAdapter {
        private final JButton button;

        OfflineButtonHoverListener(JButton button) {
            this.button = button;
        }

        @Override
        public void mouseEntered(MouseEvent e) {
            button.setBackground(themePalette.offlineButtonHover);
        }

        @Override
        public void mouseExited(MouseEvent e) {
            button.setBackground(themePalette.offlineButtonBackground);
        }

        @Override
        public void mousePressed(MouseEvent e) {
            button.setBackground(themePalette.offlineButtonActive);
        }

        @Override
        public void mouseReleased(MouseEvent e) {
            if (button.getBounds().contains(e.getPoint())) {
                button.setBackground(themePalette.offlineButtonHover);
            } else {
                button.setBackground(themePalette.offlineButtonBackground);
            }
        }
    }

    private final class OfflineOverlayPanel extends JPanel {
        OfflineOverlayPanel() {
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();
            GradientPaint gradient = new GradientPaint(
                    0, 0, themePalette.offlineBackgroundTop,
                    0, height, themePalette.offlineBackgroundBottom
            );
            g2.setPaint(gradient);
            g2.fillRoundRect(0, 0, width, height, 30, 30);
            g2.dispose();
            super.paintComponent(g);
        }

        @Override
        protected void paintBorder(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            g2.setColor(themePalette.offlineButtonBackground);
            g2.drawRoundRect(0, 0, getWidth() - 1, getHeight() - 1, 30, 30);
            g2.dispose();
        }
    }

    private final class PanelJSDialogHandler extends CefJSDialogHandlerAdapter {
        @Override
        public boolean onJSDialog(CefBrowser browser, String originUrl, CefJSDialogHandler.JSDialogType dialogType,
                                  String messageText, String defaultPromptText, CefJSDialogCallback callback,
                                  BoolRef suppressMessage) {
            if (suppressMessage != null) {
                suppressMessage.set(false);
            }
            DialogResult result = showDialog(dialogType, messageText, defaultPromptText, originUrl);
            switch (dialogType) {
                case JSDIALOGTYPE_PROMPT -> {
                    if (result.confirmed) {
                        callback.Continue(true, result.userInput);
                    } else {
                        callback.Continue(false, "");
                    }
                }
                case JSDIALOGTYPE_CONFIRM -> callback.Continue(result.confirmed, "");
                case JSDIALOGTYPE_ALERT -> {
                    if (result.confirmed) {
                        callback.Continue(true, "");
                    } else {
                        callback.Continue(false, "");
                    }
                }
                default -> callback.Continue(false, "");
            }
            return true;
        }

        @Override
        public boolean onBeforeUnloadDialog(CefBrowser browser, String messageText, boolean isReload,
                                            CefJSDialogCallback callback) {
            String message = messageText;
            if (message == null || message.isBlank()) {
                message = isReload
                        ? "Czy na pewno chcesz odświeżyć tę stronę? Niezapisane zmiany mogą zostać utracone."
                        : "Czy na pewno chcesz opuścić tę stronę?";
            }
            DialogResult result = showDialog(CefJSDialogHandler.JSDialogType.JSDIALOGTYPE_CONFIRM, message, "", null);
            if (result.confirmed) {
                callback.Continue(true, "");
            } else {
                callback.Continue(false, "");
            }
            return true;
        }

        private DialogResult showDialog(CefJSDialogHandler.JSDialogType type, String messageText,
                                         String defaultPromptText, String originUrl) {
            if (frame == null) {
                return DialogResult.cancel();
            }
            CountDownLatch latch = new CountDownLatch(1);
            AtomicReference<DialogResult> resultRef = new AtomicReference<>(DialogResult.cancel());
            Runnable task = () -> {
                try {
                    ThemePalette palette = themePalette != null
                            ? themePalette
                            : ThemePalette.forTheme(currentTheme != null ? currentTheme : SystemTheme.DARK);
                    JSDialogWindow dialog = new JSDialogWindow(frame, palette, type,
                            messageText, defaultPromptText, originUrl);
                    dialog.setVisible(true);
                    resultRef.set(dialog.getResult());
                } finally {
                    latch.countDown();
                }
            };
            if (SwingUtilities.isEventDispatchThread()) {
                task.run();
            } else {
                SwingUtilities.invokeLater(task);
            }
            try {
                latch.await();
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
            }
            return resultRef.get();
        }
    }

    private final class JSDialogWindow extends JDialog {
        private DialogResult result = DialogResult.cancel();
        private final JTextField promptField;

        JSDialogWindow(JFrame owner, ThemePalette palette, CefJSDialogHandler.JSDialogType dialogType,
                       String messageText, String defaultPrompt, String originUrl) {
            super(owner, true);
            setUndecorated(true);
            setBackground(new Color(0, 0, 0, 0));
            setDefaultCloseOperation(WindowConstants.DISPOSE_ON_CLOSE);

            DialogBackdrop backdrop = new DialogBackdrop();
            setContentPane(backdrop);

            DialogCardPanel card = new DialogCardPanel(palette);
            card.setLayout(new BoxLayout(card, BoxLayout.Y_AXIS));
            card.setBorder(new EmptyBorder(32, 40, 32, 40));

            String titleText = switch (dialogType) {
                case JSDIALOGTYPE_CONFIRM -> "Potwierdź działanie";
                case JSDIALOGTYPE_PROMPT -> "Wymagane dane";
                default -> "Komunikat";
            };

            JLabel title = new JLabel(titleText, SwingConstants.CENTER);
            title.setFont(new Font("Segoe UI Semibold", Font.PLAIN, 20));
            title.setForeground(palette.dialogTitleColor);
            title.setAlignmentX(java.awt.Component.CENTER_ALIGNMENT);
            card.add(title);

            String formattedOrigin = formatOrigin(originUrl);
            if (formattedOrigin != null) {
                JLabel origin = new JLabel(formattedOrigin, SwingConstants.CENTER);
                origin.setFont(new Font("Segoe UI", Font.PLAIN, 12));
                origin.setForeground(palette.dialogOriginColor);
                origin.setAlignmentX(java.awt.Component.CENTER_ALIGNMENT);
                origin.setBorder(new EmptyBorder(8, 0, 0, 0));
                card.add(origin);
            }

            String safeMessage = (messageText != null && !messageText.isBlank())
                    ? messageText.trim()
                    : "Brak dodatkowego komunikatu.";
            JTextArea message = new JTextArea(safeMessage);
            message.setLineWrap(true);
            message.setWrapStyleWord(true);
            message.setEditable(false);
            message.setFocusable(false);
            message.setOpaque(false);
            message.setFont(new Font("Segoe UI", Font.PLAIN, 14));
            message.setForeground(palette.dialogMessageColor);
            message.setAlignmentX(java.awt.Component.CENTER_ALIGNMENT);
            message.setBorder(new EmptyBorder(18, 0, 0, 0));
            message.setMaximumSize(new Dimension(460, Short.MAX_VALUE));
            card.add(message);

            if (dialogType == CefJSDialogHandler.JSDialogType.JSDIALOGTYPE_PROMPT) {
                promptField = new JTextField(defaultPrompt != null ? defaultPrompt : "");
                promptField.setFont(new Font("Segoe UI", Font.PLAIN, 14));
                promptField.setForeground(palette.dialogInputText);
                promptField.setCaretColor(palette.dialogInputText);
                promptField.setSelectionColor(new Color(
                        palette.dialogButtonPrimary.getRed(),
                        palette.dialogButtonPrimary.getGreen(),
                        palette.dialogButtonPrimary.getBlue(),
                        140
                ));
                promptField.setBackground(palette.dialogInputBackground);
                promptField.setBorder(BorderFactory.createCompoundBorder(
                        BorderFactory.createLineBorder(palette.dialogInputBorder, 1, true),
                        new EmptyBorder(10, 14, 10, 14)
                ));
                promptField.setMaximumSize(new Dimension(420, 48));
                promptField.setAlignmentX(java.awt.Component.CENTER_ALIGNMENT);
                card.add(Box.createVerticalStrut(20));
                card.add(promptField);
            } else {
                promptField = null;
            }

            card.add(Box.createVerticalStrut(24));

            JPanel actions = new JPanel(new FlowLayout(FlowLayout.RIGHT, 12, 0));
            actions.setOpaque(false);

            if (dialogType != CefJSDialogHandler.JSDialogType.JSDIALOGTYPE_ALERT) {
                DialogButton cancelButton = new DialogButton("Anuluj", false, palette);
                cancelButton.addActionListener(e -> {
                    result = DialogResult.cancel();
                    dispose();
                });
                actions.add(cancelButton);
            }

            String confirmLabel = switch (dialogType) {
                case JSDIALOGTYPE_PROMPT -> "Zapisz";
                case JSDIALOGTYPE_CONFIRM -> "Potwierdź";
                default -> "OK";
            };

            DialogButton confirmButton = new DialogButton(confirmLabel, true, palette);
            confirmButton.addActionListener(e -> {
                String value = promptField != null ? promptField.getText() : "";
                result = DialogResult.confirm(value);
                dispose();
            });
            actions.add(confirmButton);

            actions.setAlignmentX(java.awt.Component.CENTER_ALIGNMENT);
            card.add(actions);

            java.awt.GridBagConstraints gbc = new java.awt.GridBagConstraints();
            gbc.gridx = 0;
            gbc.gridy = 0;
            gbc.weightx = 1.0;
            gbc.weighty = 1.0;
            gbc.anchor = java.awt.GridBagConstraints.CENTER;
            backdrop.add(card, gbc);

            getRootPane().setDefaultButton(confirmButton);
            getRootPane().registerKeyboardAction(new AbstractAction() {
                        @Override
                        public void actionPerformed(ActionEvent e) {
                            result = DialogResult.cancel();
                            dispose();
                        }
                    },
                    KeyStroke.getKeyStroke(KeyEvent.VK_ESCAPE, 0),
                    JComponent.WHEN_IN_FOCUSED_WINDOW);

            addWindowListener(new WindowAdapter() {
                @Override
                public void windowClosing(WindowEvent e) {
                    result = DialogResult.cancel();
                }
            });

            pack();
            setLocationRelativeTo(owner);

            if (promptField != null) {
                SwingUtilities.invokeLater(() -> {
                    promptField.requestFocusInWindow();
                    promptField.selectAll();
                });
            } else {
                SwingUtilities.invokeLater(confirmButton::requestFocusInWindow);
            }
        }

        DialogResult getResult() {
            return result != null ? result : DialogResult.cancel();
        }

        private String formatOrigin(String originUrl) {
            if (originUrl == null || originUrl.isBlank()) {
                return null;
            }
            try {
                URI uri = new URI(originUrl);
                String host = uri.getHost();
                if (host != null && !host.isBlank()) {
                    return host;
                }
            } catch (URISyntaxException ignored) {
            }
            return originUrl.trim();
        }
    }

    private final class DialogBackdrop extends JPanel {
        DialogBackdrop() {
            super(new java.awt.GridBagLayout());
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            g2.setComposite(AlphaComposite.SrcOver.derive(0.75f));
            g2.setColor(new Color(8, 12, 24, 180));
            int width = Math.max(0, getWidth() - 16);
            int height = Math.max(0, getHeight() - 16);
            if (width > 0 && height > 0) {
                g2.fillRoundRect(8, 8, width, height, 28, 28);
            }
            g2.dispose();
            super.paintComponent(g);
        }
    }

    private final class DialogCardPanel extends JPanel {
        private final ThemePalette palette;

        DialogCardPanel(ThemePalette palette) {
            this.palette = palette;
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();
            GradientPaint paint = new GradientPaint(
                    0, 0, palette.dialogBackgroundTop,
                    0, height, palette.dialogBackgroundBottom
            );
            g2.setPaint(paint);
            g2.fillRoundRect(0, 0, width, height, 26, 26);
            g2.dispose();
            super.paintComponent(g);
        }

        @Override
        protected void paintBorder(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            g2.setColor(palette.dialogBorder);
            g2.drawRoundRect(0, 0, getWidth() - 1, getHeight() - 1, 26, 26);
            g2.dispose();
        }
    }

    private final class DialogButton extends JButton {
        private final boolean primary;
        private final ThemePalette palette;

        DialogButton(String text, boolean primary, ThemePalette palette) {
            super(text);
            this.primary = primary;
            this.palette = palette;
            setFocusPainted(false);
            setBorderPainted(false);
            setContentAreaFilled(false);
            setOpaque(false);
            setRolloverEnabled(true);
            setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
            setBorder(new EmptyBorder(10, 28, 10, 28));
            setFont(new Font("Segoe UI Semibold", Font.PLAIN, 14));
            setForeground(primary ? palette.dialogButtonPrimaryText : palette.dialogButtonSecondaryText);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int arc = 24;
            int width = getWidth();
            int height = getHeight();
            if (primary) {
                Color fill = palette.dialogButtonPrimary;
                if (!isEnabled()) {
                    fill = new Color(fill.getRed(), fill.getGreen(), fill.getBlue(), 160);
                } else if (getModel().isPressed()) {
                    fill = palette.dialogButtonPrimaryActive;
                } else if (getModel().isRollover()) {
                    fill = palette.dialogButtonPrimaryHover;
                }
                g2.setColor(fill);
                g2.fillRoundRect(0, 0, width, height, arc, arc);
            } else {
                Color fill = palette.dialogButtonSecondary;
                if (getModel().isPressed()) {
                    fill = palette.dialogButtonSecondaryActive;
                } else if (getModel().isRollover()) {
                    fill = palette.dialogButtonSecondaryHover;
                }
                g2.setColor(fill);
                g2.fillRoundRect(0, 0, width, height, arc, arc);
                g2.setColor(palette.dialogButtonSecondaryBorder);
                g2.drawRoundRect(0, 0, width - 1, height - 1, arc, arc);
            }
            g2.dispose();
            super.paintComponent(g);
        }
    }

    private static final class DialogResult {
        final boolean confirmed;
        final String userInput;

        private DialogResult(boolean confirmed, String userInput) {
            this.confirmed = confirmed;
            this.userInput = userInput != null ? userInput : "";
        }

        static DialogResult confirm(String value) {
            return new DialogResult(true, value);
        }

        static DialogResult cancel() {
            return new DialogResult(false, "");
        }
    }

    private final class PanelRequestHandler extends CefRequestHandlerAdapter {
        private final CefResourceRequestHandler resourceRequestHandler = new CefResourceRequestHandlerAdapter() {
            @Override
            public boolean onBeforeResourceLoad(CefBrowser browser, CefFrame frame, CefRequest request) {
                if (requestSigner == null || request == null) {
                    return false;
                }
                String targetUrl = request.getURL();
                if (!shouldAttachPanelHeaders(targetUrl)) {
                    return false;
                }
                Map<String, String> headers = requestSigner.buildHeaders(request.getMethod(), targetUrl);
                if (!headers.isEmpty()) {
                    Map<String, String> map = new HashMap<>();
                    request.getHeaderMap(map);
                    map.putAll(headers);
                    request.setHeaderMap(map);
                }
                return false;
            }

            @Override
            public boolean onResourceResponse(CefBrowser browser, CefFrame frame, CefRequest request, CefResponse response) {
                if (response != null) {
                    Map<String, String> headers = new HashMap<>();
                    response.getHeaderMap(headers);
                    if (!headers.isEmpty()) {
                        for (Map.Entry<String, String> entry : headers.entrySet()) {
                            String key = entry.getKey();
                            if (key != null && key.equalsIgnoreCase("X-RemoteAccessor-Panel-Token")) {
                                AdminPanelWindow.this.handlePanelTokenDiscovered(entry.getValue());
                            }
                        }
                    }
                }
                return false;
            }
        };

        @Override
        public boolean onBeforeBrowse(CefBrowser browser, CefFrame frame, CefRequest request, boolean userGesture, boolean isRedirect) {
            String url = request != null ? request.getURL() : null;
            if (shouldStayInPanel(url)) {
                if (frame != null && !frame.isMain()) {
                    return false;
                }
                openInExternalBrowser(url);
                return true;
            }
            return false;
        }

        @Override
        public CefResourceRequestHandler getResourceRequestHandler(CefBrowser browser, CefFrame frame, CefRequest request,
                                                                   boolean isNavigation, boolean isDownload,
                                                                   String requestInitiator, BoolRef disableDefaultHandling) {
            return resourceRequestHandler;
        }
    }

    private final class PanelLifeSpanHandler extends CefLifeSpanHandlerAdapter {
        @Override
        public boolean onBeforePopup(CefBrowser browser, CefFrame frame, String targetUrl, String targetFrameName) {
            if (shouldStayInPanel(targetUrl)) {
                openInExternalBrowser(targetUrl);
                return true;
            }
            SwingUtilities.invokeLater(() -> {
                if (cefBrowser != null) {
                    cefBrowser.loadURL(targetUrl);
                }
            });
            return true;
        }
    }

    private final class PanelLoadHandler extends CefLoadHandlerAdapter {
        @Override
        public void onLoadingStateChange(CefBrowser browser, boolean isLoading, boolean canGoBack, boolean canGoForward) {
            if (!isLoading && browser == cefBrowser && !showingOfflineFallback) {
                hideOfflineOverlay();
            }
        }

        @Override
        public void onLoadEnd(CefBrowser browser, CefFrame frame, int httpStatusCode) {
            if (browser == cefBrowser && frame.isMain()) {
                if (!showingOfflineFallback) {
                    lastSuccessfulUrl = browser.getURL();
                    hideOfflineOverlay();
                }
            }
        }

        @Override
        public void onLoadError(CefBrowser browser, CefFrame frame, ErrorCode errorCode, String errorText, String failedUrl) {
            if (browser == cefBrowser && frame.isMain()) {
                showOfflineOverlay();
            }
        }
    }

    private record SplashProgressHandler(PanelSplashScreen splash) implements IProgressHandler {

        @Override
            public void handleProgress(EnumProgress state, float percent) {
                double normalized = percent;
                if (normalized > 1.5f) {
                    normalized = normalized / 100.0;
                }
                if (normalized < 0) {
                    normalized = -1;
                } else {
                    normalized = Math.max(0.0, Math.min(1.0, normalized));
                }
                int percentage = normalized >= 0 ? (int) Math.round(normalized * 100) : -1;
                String message = getString(state, percentage);
                splash.updateStatus(message, normalized);
            }

            private static @NotNull String getString(EnumProgress state, int percentage) {
                String message = switch (state) {
                    case LOCATING -> "Wyszukiwanie bibliotek Chromium";
                    case DOWNLOADING -> "Pobieranie bibliotek Chromium";
                    case EXTRACTING -> "Rozpakowywanie bibliotek Chromium";
                    case INSTALL -> "Instalowanie Chromium";
                    case INITIALIZING -> "Inicjalizacja silnika Chromium";
                    case INITIALIZED -> "Finalizowanie uruchamiania";
                };
                if (percentage >= 0) {
                    message = message + " " + percentage + "%";
                }
                return message;
            }
        }

    private static final class ThemePalette {
        Color windowBackgroundBottom;
        Color windowBorder;
        Color titleBarBackground;
        Color titleBarBorder;
        Color titleBarText;
        Color windowButtonGlyph;
        Color windowButtonHover;
        Color windowButtonPressed;
        Color windowButtonClose;
        Color windowButtonCloseHover;
        Color windowButtonClosePressed;
        Color offlineBackgroundTop;
        Color offlineBackgroundBottom;
        Color offlineTitleColor;
        Color offlineSubtitleColor;
        Color offlineButtonBackground;
        Color offlineButtonHover;
        Color offlineButtonActive;
        Color offlineButtonText;
        Color dialogBackgroundTop;
        Color dialogBackgroundBottom;
        Color dialogBorder;
        Color dialogTitleColor;
        Color dialogMessageColor;
        Color dialogOriginColor;
        Color dialogButtonPrimary;
        Color dialogButtonPrimaryHover;
        Color dialogButtonPrimaryActive;
        Color dialogButtonPrimaryText;
        Color dialogButtonSecondary;
        Color dialogButtonSecondaryHover;
        Color dialogButtonSecondaryActive;
        Color dialogButtonSecondaryText;
        Color dialogButtonSecondaryBorder;
        Color dialogInputBackground;
        Color dialogInputBorder;
        Color dialogInputText;

        static ThemePalette forTheme(SystemTheme theme) {
            ThemePalette palette = new ThemePalette();
            if (theme == SystemTheme.LIGHT) {
                palette.windowBackgroundBottom = new Color(244, 248, 255);
                palette.windowBorder = new Color(184, 198, 238);
                palette.titleBarBackground = new Color(184, 198, 238);
                palette.titleBarBorder = new Color(156, 172, 214);
                palette.titleBarText = new Color(42, 57, 102);
                palette.windowButtonGlyph = new Color(58, 74, 118);
                palette.windowButtonHover = new Color(218, 226, 246);
                palette.windowButtonPressed = new Color(202, 212, 236);
                palette.windowButtonClose = new Color(230, 96, 112);
                palette.windowButtonCloseHover = new Color(208, 72, 88);
                palette.windowButtonClosePressed = new Color(186, 54, 70);
                palette.offlineBackgroundTop = new Color(16, 20, 32, 242);
                palette.offlineBackgroundBottom = new Color(6, 8, 16, 234);
                palette.offlineTitleColor = new Color(234, 238, 252);
                palette.offlineSubtitleColor = new Color(176, 186, 214);
                palette.offlineButtonBackground = new Color(70, 104, 232);
                palette.offlineButtonHover = new Color(88, 126, 244);
                palette.offlineButtonActive = new Color(60, 96, 220);
                palette.offlineButtonText = new Color(244, 247, 255);
                palette.dialogBackgroundTop = new Color(244, 248, 255);
                palette.dialogBackgroundBottom = new Color(228, 236, 255);
                palette.dialogBorder = new Color(176, 192, 230);
                palette.dialogTitleColor = new Color(40, 58, 108);
                palette.dialogMessageColor = new Color(68, 86, 126);
                palette.dialogOriginColor = new Color(112, 132, 170);
                palette.dialogButtonPrimary = new Color(70, 104, 232);
                palette.dialogButtonPrimaryHover = new Color(86, 124, 244);
                palette.dialogButtonPrimaryActive = new Color(58, 92, 210);
                palette.dialogButtonPrimaryText = new Color(244, 247, 255);
                palette.dialogButtonSecondary = new Color(238, 242, 255);
                palette.dialogButtonSecondaryHover = new Color(224, 232, 250);
                palette.dialogButtonSecondaryActive = new Color(210, 222, 246);
                palette.dialogButtonSecondaryText = new Color(46, 60, 104);
                palette.dialogButtonSecondaryBorder = new Color(182, 198, 234);
                palette.dialogInputBackground = new Color(248, 251, 255);
                palette.dialogInputBorder = new Color(188, 206, 242);
                palette.dialogInputText = new Color(32, 46, 92);
                return palette;
            }
            palette.windowBackgroundBottom = new Color(18, 26, 44);
            palette.windowBorder = new Color(52, 58, 78);
            palette.titleBarBackground = new Color(52, 58, 78);
            palette.titleBarBorder = new Color(68, 76, 100);
            palette.titleBarText = new Color(228, 232, 242);
            palette.windowButtonGlyph = new Color(228, 232, 242);
            palette.windowButtonHover = new Color(74, 88, 118, 160);
            palette.windowButtonPressed = new Color(62, 76, 102, 200);
            palette.windowButtonClose = new Color(220, 78, 94);
            palette.windowButtonCloseHover = new Color(196, 64, 78);
            palette.windowButtonClosePressed = new Color(168, 46, 60);
            palette.offlineBackgroundTop = new Color(12, 16, 28, 240);
            palette.offlineBackgroundBottom = new Color(4, 6, 14, 232);
            palette.offlineTitleColor = new Color(238, 242, 255);
            palette.offlineSubtitleColor = new Color(182, 190, 214);
            palette.offlineButtonBackground = new Color(68, 108, 236);
            palette.offlineButtonHover = new Color(86, 128, 244);
            palette.offlineButtonActive = new Color(56, 92, 210);
            palette.offlineButtonText = new Color(244, 247, 255);
            palette.dialogBackgroundTop = new Color(28, 36, 58);
            palette.dialogBackgroundBottom = new Color(18, 24, 40);
            palette.dialogBorder = new Color(70, 88, 128);
            palette.dialogTitleColor = new Color(234, 240, 255);
            palette.dialogMessageColor = new Color(188, 198, 228);
            palette.dialogOriginColor = new Color(136, 152, 196);
            palette.dialogButtonPrimary = new Color(68, 108, 236);
            palette.dialogButtonPrimaryHover = new Color(86, 128, 244);
            palette.dialogButtonPrimaryActive = new Color(58, 92, 210);
            palette.dialogButtonPrimaryText = new Color(244, 247, 255);
            palette.dialogButtonSecondary = new Color(32, 40, 62);
            palette.dialogButtonSecondaryHover = new Color(40, 50, 74);
            palette.dialogButtonSecondaryActive = new Color(34, 46, 70);
            palette.dialogButtonSecondaryText = new Color(216, 224, 248);
            palette.dialogButtonSecondaryBorder = new Color(76, 96, 140);
            palette.dialogInputBackground = new Color(26, 34, 54);
            palette.dialogInputBorder = new Color(76, 100, 150);
            palette.dialogInputText = new Color(228, 236, 255);
            return palette;
        }
    }
}

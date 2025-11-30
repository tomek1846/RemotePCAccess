package pl.tomekf1846.Agent.Agent.Notifications;

import javax.imageio.ImageIO;
import javax.swing.BorderFactory;
import javax.swing.Box;
import javax.swing.BoxLayout;
import javax.swing.JButton;
import javax.swing.JComponent;
import javax.swing.JDialog;
import javax.swing.JLabel;
import javax.swing.JPanel;
import javax.swing.JTextArea;
import javax.swing.SwingConstants;
import javax.swing.SwingUtilities;
import javax.swing.WindowConstants;
import java.awt.BasicStroke;
import java.awt.BorderLayout;
import java.awt.Color;
import java.awt.Component;
import java.awt.Cursor;
import java.awt.Dimension;
import java.awt.Font;
import java.awt.Graphics;
import java.awt.Graphics2D;
import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
import java.awt.LinearGradientPaint;
import java.awt.Paint;
import java.awt.Point;
import java.awt.RadialGradientPaint;
import java.awt.Rectangle;
import java.awt.RenderingHints;
import java.awt.Shape;
import java.awt.Stroke;
import java.awt.Toolkit;
import java.awt.Window;
import java.awt.event.ActionEvent;
import java.awt.event.KeyEvent;
import java.awt.event.WindowAdapter;
import java.awt.event.WindowEvent;
import java.awt.geom.Ellipse2D;
import java.awt.geom.Point2D;
import java.awt.geom.RoundRectangle2D;
import java.awt.image.BufferedImage;
import java.io.ByteArrayInputStream;
import java.io.InputStream;
import java.net.URI;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.Locale;
import java.util.Base64;
import java.util.concurrent.atomic.AtomicBoolean;

import org.jetbrains.annotations.NotNull;
import pl.tomekf1846.Agent.Agent.API.HttpUtil;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.Agent.Shell.CmdRunner;
import pl.tomekf1846.Agent.Agent.Shell.PowershellRunner;
import pl.tomekf1846.Agent.Agent.System.SystemController;

public final class NotificationWindow {
    private final NotificationPayload payload;
    private final NotificationPayload.Placement placement;
    private JDialog dialog;
    private Runnable onClosed;
    private final AtomicBoolean closed = new AtomicBoolean(false);

    public NotificationWindow(NotificationPayload payload, NotificationPayload.Placement placement) {
        this.payload = payload;
        this.placement = placement != null ? placement : new NotificationPayload.Placement(payload.screenTarget(), 1, 0, 0);
    }

    public void setOnClosed(Runnable onClosed) {
        this.onClosed = onClosed;
    }

    public void show() {
        SwingUtilities.invokeLater(() -> {
            if (dialog != null) {
                return;
            }
            dialog = new JDialog((Window) null);
            dialog.setUndecorated(true);
            dialog.setModalityType(JDialog.ModalityType.MODELESS);
            dialog.setAlwaysOnTop(payload.alwaysOnTop());
            dialog.setDefaultCloseOperation(WindowConstants.DO_NOTHING_ON_CLOSE);
            dialog.setResizable(false);
            dialog.setBackground(new Color(0, 0, 0, 0));
            dialog.addWindowListener(new WindowAdapter() {
                @Override
                public void windowClosed(WindowEvent e) {
                    notifyClosed();
                }
            });

            JComponent content = buildContent();
            dialog.setContentPane(content);
            dialog.pack();
            Dimension size = computeDialogSize(dialog.getSize());
            dialog.setMinimumSize(size);
            dialog.setSize(size);

            if (payload.closable()) {
                dialog.getRootPane().registerKeyboardAction(
                        (ActionEvent e) -> close(),
                        javax.swing.KeyStroke.getKeyStroke(KeyEvent.VK_ESCAPE, 0),
                        JComponent.WHEN_IN_FOCUSED_WINDOW
                );
            }

            placeWindow(dialog, size);

            dialog.setVisible(true);
        });
    }

    public void close() {
        SwingUtilities.invokeLater(() -> {
            if (dialog != null) {
                dialog.dispose();
                dialog = null;
            }
            notifyClosed();
        });
    }

    private void notifyClosed() {
        if (closed.compareAndSet(false, true) && onClosed != null) {
            onClosed.run();
        }
    }

    private JComponent buildContent() {
        NotificationTheme theme = NotificationTheme.resolve(payload);
        RoundedPanel wrapper = new RoundedPanel(theme);
        wrapper.setOpaque(false);
        wrapper.setLayout(new BorderLayout());
        wrapper.setBorder(BorderFactory.createEmptyBorder(18, 22, 22, 22));

        JPanel content = new JPanel();
        content.setOpaque(false);
        content.setLayout(new BoxLayout(content, BoxLayout.Y_AXIS));

        JPanel header = buildHeader(theme);
        content.add(header);

        boolean hasImage = (payload.imageUrl() != null && !payload.imageUrl().isBlank())
                || (payload.imageData() != null && !payload.imageData().isBlank());
        if (hasImage) {
            content.add(Box.createVerticalStrut(14));
            content.add(buildImage(theme));
        }

        JTextArea messageArea = buildMessageArea(theme);
        content.add(Box.createVerticalStrut(12));
        content.add(messageArea);

        if (!payload.buttons().isEmpty()) {
            content.add(Box.createVerticalStrut(16));
            content.add(buildButtons(theme));
        }

        wrapper.add(content, BorderLayout.CENTER);
        return wrapper;
    }

    private JPanel buildHeader(NotificationTheme theme) {
        JPanel header = new JPanel(new BorderLayout(12, 0));
        header.setOpaque(false);
        header.setAlignmentX(Component.LEFT_ALIGNMENT);

        if (!"custom".equalsIgnoreCase(payload.mode())) {
            BadgeLabel badge = new BadgeLabel(payload.type(), theme.badgeBackground(), theme.badgeBorder(), theme.textPrimary(), true);
            header.add(badge, BorderLayout.WEST);
        }

        JLabel titleLabel = new JLabel(payload.title());
        titleLabel.setOpaque(false);
        titleLabel.setForeground(theme.textPrimary());
        titleLabel.setFont(titleLabel.getFont().deriveFont(Font.BOLD, 18f));
        header.add(titleLabel, BorderLayout.CENTER);

        if (payload.closable()) {
            JButton closeButton = buildCloseButton(theme);
            header.add(closeButton, BorderLayout.EAST);
        }

        return header;
    }

    private JButton buildCloseButton(NotificationTheme theme) {
        NotificationTheme.ButtonPalette palette = theme.paletteFor("danger");
        StyledButton button = new StyledButton("✕", palette, ThemeShape.CIRCLE);
        button.setPreferredSize(new Dimension(36, 32));
        button.setFont(button.getFont().deriveFont(Font.BOLD, 14f));
        button.addActionListener(e -> close());
        button.setToolTipText("Zamknij powiadomienie");
        return button;
    }

    private JTextArea buildMessageArea(NotificationTheme theme) {
        JTextArea area = new JTextArea(payload.message());
        area.setLineWrap(true);
        area.setWrapStyleWord(true);
        area.setEditable(false);
        area.setFocusable(false);
        area.setHighlighter(null);
        area.setCursor(Cursor.getPredefinedCursor(Cursor.DEFAULT_CURSOR));
        area.setCaretColor(new Color(0, 0, 0, 0));
        javax.swing.text.Caret caret = area.getCaret();
        if (caret instanceof javax.swing.text.DefaultCaret defaultCaret) {
            defaultCaret.setUpdatePolicy(javax.swing.text.DefaultCaret.NEVER_UPDATE);
            defaultCaret.setVisible(false);
            defaultCaret.setSelectionVisible(false);
        }
        area.setOpaque(false);
        area.setForeground(theme.textSecondary());
        area.setFont(area.getFont().deriveFont(Font.PLAIN, 14f));
        area.setAlignmentX(Component.LEFT_ALIGNMENT);
        area.setBorder(BorderFactory.createEmptyBorder());
        return area;
    }

    private JPanel buildButtons(NotificationTheme theme) {
        JPanel buttonsPanel = new JPanel();
        buttonsPanel.setOpaque(false);
        buttonsPanel.setLayout(new BoxLayout(buttonsPanel, BoxLayout.X_AXIS));
        buttonsPanel.setAlignmentX(Component.LEFT_ALIGNMENT);

        List<NotificationButton> buttons = payload.buttons();
        for (int i = 0; i < buttons.size(); i++) {
            NotificationButton button = buttons.get(i);
            NotificationTheme.ButtonPalette palette = theme.paletteFor(button.normalizedStyle());
            StyledButton swingButton = new StyledButton(button.label(), palette, theme.shape());
            swingButton.setAlignmentX(Component.LEFT_ALIGNMENT);
            swingButton.addActionListener(e -> handleButtonClick(button));
            buttonsPanel.add(swingButton);
            if (i < buttons.size() - 1) {
                buttonsPanel.add(Box.createHorizontalStrut(8));
            }
        }
        return buttonsPanel;
    }

    private void handleButtonClick(NotificationButton button) {
        NotificationButton.Action action = button.actionType();
        switch (action) {
            case LINK -> openLink(button.href());
            case DISMISS -> close();
            case CMD -> runCommand(button.command());
            case SHUTDOWN -> {
                close();
                requestShutdown();
            }
            case NOOP -> {
                /* intentionally left blank */
            }
        }
    }

    private void openLink(String href) {
        if (href == null || href.isBlank()) {
            return;
        }
        try {
            if (java.awt.Desktop.isDesktopSupported()) {
                java.awt.Desktop.getDesktop().browse(URI.create(href));
            }
        } catch (Exception ignored) {
        }
    }

    private void runCommand(String command) {
        if (command == null || command.isBlank()) {
            return;
        }
        Thread executor = new Thread(() -> {
            try {
                AgentLogger.log(LogCategory.TASK, "Executing notification command (#" + payload.id() + "): " + command);
                PowershellRunner.Result result = CmdRunner.runCommand(command);
                String output = result.output();
                if (!output.isBlank()) {
                    AgentLogger.log(LogCategory.INFO, "Command output:" + System.lineSeparator() + output);
                }
                AgentLogger.log(LogCategory.INFO, "Command finished with exit code " + result.exitCode());
            } catch (Exception ex) {
                AgentLogger.log(LogCategory.ERROR, "Failed to execute notification command: " + ex.getMessage(), ex);
            }
        }, "NotificationCmd-" + payload.id());
        executor.setDaemon(true);
        executor.start();
    }

    private void requestShutdown() {
        Thread shutdownThread = new Thread(() -> {
            try {
                AgentLogger.log(LogCategory.TASK, "Triggering shutdown from notification #" + payload.id());
                SystemController.shutdownComputer();
            } catch (Exception ex) {
                AgentLogger.log(LogCategory.ERROR, "Failed to trigger shutdown from notification: " + ex.getMessage(), ex);
            }
        }, "NotificationShutdown-" + payload.id());
        shutdownThread.setDaemon(true);
        shutdownThread.start();
    }

    private Component buildImage(NotificationTheme theme) {
        JLabel imageLabel = new JLabel("Wczytywanie obrazu...", SwingConstants.CENTER);
        imageLabel.setOpaque(false);
        imageLabel.setForeground(theme.textSecondary());
        imageLabel.setAlignmentX(Component.LEFT_ALIGNMENT);
        imageLabel.setBorder(BorderFactory.createLineBorder(theme.imageBorder(), 1, true));
        int baseWidth = payload.width() != null ? Math.max(payload.width() - 80, 220) : 320;
        int targetWidth = Math.min(Math.max(baseWidth, 240), 640);
        int baseHeight = payload.height() != null ? Math.max(payload.height() - 160, 160) : 200;
        int targetHeight = Math.min(baseHeight, 360);
        imageLabel.setPreferredSize(new Dimension(targetWidth, targetHeight));

        String url = payload.imageUrl();
        String inlineData = payload.imageData();
        if ((url == null || url.isBlank()) && (inlineData == null || inlineData.isBlank())) {
            imageLabel.setText("Brak obrazu");
            return imageLabel;
        }

        Thread loader = getThread(url, inlineData, imageLabel);
        loader.start();

        return imageLabel;
    }

    @NotNull
    private Thread getThread(String url, String inlineData, JLabel imageLabel) {
        Thread loader = new Thread(() -> {
            try {
                BufferedImage image = fetchImage(url, inlineData);
                if (image != null) {
                    int scaledWidth = imageLabel.getPreferredSize().width;
                    int scaledHeight = imageLabel.getPreferredSize().height;
                    if (image.getWidth() > 0 && image.getHeight() > 0) {
                        double ratio = Math.min(
                                scaledWidth / (double) image.getWidth(),
                                scaledHeight / (double) image.getHeight()
                        );
                        if (ratio <= 0d || Double.isNaN(ratio)) {
                            ratio = 1d;
                        }
                        scaledWidth = Math.max(1, (int) Math.round(image.getWidth() * ratio));
                        scaledHeight = Math.max(1, (int) Math.round(image.getHeight() * ratio));
                    }
                    java.awt.Image scaled = image.getScaledInstance(scaledWidth, scaledHeight, java.awt.Image.SCALE_SMOOTH);
                    int finalScaledHeight = scaledHeight;
                    int finalScaledWidth = scaledWidth;
                    SwingUtilities.invokeLater(() -> {
                        imageLabel.setText(null);
                        imageLabel.setIcon(new javax.swing.ImageIcon(scaled));
                        imageLabel.setPreferredSize(new Dimension(finalScaledWidth, finalScaledHeight));
                        refreshLayout();
                    });
                } else {
                    SwingUtilities.invokeLater(() -> imageLabel.setText("Nie udało się wczytać obrazu"));
                }
            } catch (Exception ex) {
                AgentLogger.log(LogCategory.ERROR,
                        "Failed to load notification image: " + ex.getMessage(), ex);
                SwingUtilities.invokeLater(() -> imageLabel.setText("Nie udało się wczytać obrazu"));
            }
        }, "NotificationImageLoader-" + payload.id());
        loader.setDaemon(true);
        return loader;
    }

    private BufferedImage fetchImage(String url, String inlineData) throws Exception {
        byte[] data = null;
        if (inlineData != null && !inlineData.isBlank()) {
            data = readImageBytes(inlineData);
        }
        if ((data == null || data.length == 0) && url != null && !url.isBlank()) {
            data = readImageBytes(url);
        }
        if (data == null || data.length == 0) {
            return null;
        }
        try (ByteArrayInputStream stream = new ByteArrayInputStream(data)) {
            BufferedImage image = ImageIO.read(stream);
            if (image != null) {
                return image;
            }
        }

        javax.swing.ImageIcon icon = new javax.swing.ImageIcon(data);
        if (icon.getIconWidth() > 0 && icon.getIconHeight() > 0) {
            BufferedImage converted = new BufferedImage(icon.getIconWidth(), icon.getIconHeight(), BufferedImage.TYPE_INT_ARGB);
            Graphics2D graphics = converted.createGraphics();
            graphics.drawImage(icon.getImage(), 0, 0, null);
            graphics.dispose();
            return converted;
        }
        return null;
    }

    private byte[] readImageBytes(String rawUrl) throws Exception {
        if (rawUrl == null) {
            return null;
        }
        String trimmed = rawUrl.trim();
        if (trimmed.isEmpty()) {
            return null;
        }
        if (trimmed.startsWith("data:")) {
            int commaIndex = trimmed.indexOf(',');
            if (commaIndex > 0 && commaIndex < trimmed.length() - 1) {
                String meta = trimmed.substring(5, commaIndex);
                String payloadData = trimmed.substring(commaIndex + 1);
                if (meta.toLowerCase(Locale.ROOT).contains("base64")) {
                    return Base64.getDecoder().decode(payloadData);
                }
                return payloadData.getBytes(StandardCharsets.UTF_8);
            }
            return null;
        }
        Path path1 = Path.of(trimmed);
        try {
            URI uri = URI.create(trimmed);
            String scheme = uri.getScheme();
            if (scheme == null || scheme.isBlank()) {
                if (Files.exists(path1)) {
                    return Files.readAllBytes(path1);
                }
                return null;
            }
            switch (scheme.toLowerCase(Locale.ROOT)) {
                case "file" -> {
                    Path path = Path.of(uri);
                    if (Files.exists(path)) {
                        return Files.readAllBytes(path);
                    }
                    return null;
                }
                case "http", "https" -> {
                    return HttpUtil.getBytes(trimmed);
                }
                default -> {
                    try (InputStream stream = uri.toURL().openStream()) {
                        return stream.readAllBytes();
                    }
                }
            }
        } catch (Exception primary) {
            try {
                if (Files.exists(path1)) {
                    return Files.readAllBytes(path1);
                }
            } catch (Exception ignored) {}
            throw primary;
        }
    }

    private void placeWindow(Window window, Dimension size) {
        ScreenGeometry geometry = resolveScreenGeometry();
        Rectangle bounds = geometry.bounds();
        Point location = calculateWindowLocation(bounds, geometry.device(), size);
        window.setLocation(location);
    }

    private Dimension computeDialogSize(Dimension packedSize) {
        int baseWidth = packedSize != null ? packedSize.width : 0;
        int baseHeight = packedSize != null ? packedSize.height : 0;
        int naturalWidth = Math.max(baseWidth, 320);
        int naturalHeight = Math.max(baseHeight, 180);
        int width = payload.width() != null && payload.width() > 0
                ? Math.max(payload.width(), 240)
                : naturalWidth;
        int height = payload.height() != null && payload.height() > 0
                ? Math.max(payload.height(), naturalHeight)
                : naturalHeight;
        return new Dimension(width, height);
    }

    private void refreshLayout() {
        SwingUtilities.invokeLater(() -> {
            if (dialog == null) {
                return;
            }
            dialog.pack();
            Dimension adjusted = computeDialogSize(dialog.getSize());
            dialog.setMinimumSize(adjusted);
            dialog.setSize(adjusted);
            placeWindow(dialog, adjusted);
        });
    }

    private Point calculateWindowLocation(Rectangle bounds, GraphicsDevice device, Dimension size) {
        int x = bounds.x + (bounds.width - size.width) / 2;
        int y = bounds.y + (bounds.height - size.height) / 2;

        if (placement.row() > 0 && placement.col() > 0) {
            GridDimensions grid = estimateGrid(device, bounds);
            double cellWidth = bounds.getWidth() / grid.cols();
            double cellHeight = bounds.getHeight() / grid.rows();
            int centerX = (int) Math.round(bounds.x + (placement.col() - 0.5) * cellWidth);
            int centerY = (int) Math.round(bounds.y + (placement.row() - 0.5) * cellHeight);
            x = centerX - size.width / 2;
            y = centerY - size.height / 2;
        } else {
            int margin = 32;
            switch (payload.position()) {
                case "top-right" -> {
                    x = bounds.x + bounds.width - size.width - margin;
                    y = bounds.y + margin;
                }
                case "top-left" -> {
                    x = bounds.x + margin;
                    y = bounds.y + margin;
                }
                case "bottom-right" -> {
                    x = bounds.x + bounds.width - size.width - margin;
                    y = bounds.y + bounds.height - size.height - margin;
                }
                case "bottom-left" -> {
                    x = bounds.x + margin;
                    y = bounds.y + bounds.height - size.height - margin;
                }
                default -> {
                    /* keep centered */
                }
            }
        }

        int maxX = bounds.x + bounds.width - size.width;
        int maxY = bounds.y + bounds.height - size.height;
        x = Math.max(bounds.x, Math.min(maxX, x));
        y = Math.max(bounds.y, Math.min(maxY, y));
        return new Point(x, y);
    }

    private GridDimensions estimateGrid(GraphicsDevice device, Rectangle bounds) {
        int width = 0;
        int height = 0;
        if (device != null) {
            java.awt.DisplayMode mode = device.getDisplayMode();
            if (mode != null) {
                width = mode.getWidth();
                height = mode.getHeight();
            }
        }
        if (width <= 0 || height <= 0) {
            width = bounds.width;
            height = bounds.height;
        }
        int cols = ensureOdd(Math.round(width / 320.0f));
        int rows = ensureOdd(Math.round(height / 320.0f));
        cols = Math.max(7, Math.min(15, cols));
        rows = Math.max(5, Math.min(11, rows));
        return new GridDimensions(cols, rows);
    }

    private int ensureOdd(int value) {
        if (value < 1) {
            value = 1;
        }
        if (value % 2 == 0) {
            value++;
        }
        return value;
    }

    private ScreenGeometry resolveScreenGeometry() {
        String target = placement.monitorId();
        if (target == null || target.isBlank() || "auto".equalsIgnoreCase(target)) {
            target = payload.screenTarget();
        }

        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            GraphicsDevice[] devices = environment.getScreenDevices();
            if (devices.length == 0) {
                Dimension size = Toolkit.getDefaultToolkit().getScreenSize();
                return new ScreenGeometry(null, new Rectangle(0, 0, size.width, size.height));
            }

            if (target != null) {
                String normalized = target.toLowerCase();
                if (normalized.startsWith("display-")) {
                    try {
                        int index = Integer.parseInt(normalized.substring("display-".length())) - 1;
                        if (index >= 0 && index < devices.length) {
                            GraphicsDevice device = devices[index];
                            return new ScreenGeometry(device, device.getDefaultConfiguration().getBounds());
                        }
                    } catch (NumberFormatException ignored) {
                        /* ignore and fall back */
                    }
                } else if (normalized.equals("primary")) {
                    GraphicsDevice device = environment.getDefaultScreenDevice();
                    return new ScreenGeometry(device, device.getDefaultConfiguration().getBounds());
                }
            }

            GraphicsDevice device = devices[0];
            return new ScreenGeometry(device, device.getDefaultConfiguration().getBounds());
        } catch (HeadlessException ex) {
            Dimension size = Toolkit.getDefaultToolkit().getScreenSize();
            return new ScreenGeometry(null, new Rectangle(0, 0, size.width, size.height));
        }
    }

    private record GridDimensions(int cols, int rows) {
    }

    private record ScreenGeometry(GraphicsDevice device, Rectangle bounds) {
    }

    private record NotificationTheme(Color gradientStart, Color gradientEnd, GradientType gradientType,
                                     int gradientAngle, Color solidBackground, Color border, BorderStyle borderStyle,
                                     int borderWidth, ThemeShape shape, Color shadow, Color textPrimary,
                                     Color textSecondary, Color badgeBackground, Color badgeBorder, Color imageBorder,
                                     ButtonPalette primaryPalette, ButtonPalette ghostPalette,
                                     ButtonPalette dangerPalette, ButtonPalette infoPalette) {

        static NotificationTheme resolve(NotificationPayload payload) {
                String themeName = payload.theme() != null ? payload.theme().toLowerCase(Locale.ROOT) : "aurora";
                if ("windows-classic".equals(themeName)) {
                    themeName = switch (payload.type().toUpperCase(Locale.ROOT)) {
                        case "ERROR" -> "win-error";
                        case "WARNING" -> "win-warning";
                        default -> "win-info";
                    };
                }
                if ("custom".equals(themeName) && payload.customTheme() != null) {
                    return fromCustom(payload);
                }
                return fromPreset(themeName);
            }

            private static NotificationTheme fromPreset(String theme) {
                return switch (theme) {
                    case "win-warning" -> new NotificationTheme(
                            new Color(254, 243, 199, 230),
                            new Color(253, 230, 138, 230),
                            GradientType.LINEAR,
                            135,
                            new Color(253, 230, 138, 230),
                            new Color(251, 191, 36, 220),
                            BorderStyle.SOLID,
                            2,
                            ThemeShape.ROUNDED,
                            new Color(120, 53, 15, 140),
                            new Color(67, 20, 7),
                            new Color(146, 64, 14),
                            new Color(253, 224, 171, 200),
                            new Color(251, 191, 36, 200),
                            new Color(251, 191, 36, 200),
                            new ButtonPalette(new Color(217, 119, 6), new Color(234, 179, 8), new Color(202, 138, 4), Color.WHITE),
                            new ButtonPalette(new Color(253, 224, 171, 200), new Color(253, 224, 171, 160), new Color(250, 204, 21, 160), new Color(67, 20, 7)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(253, 224, 171, 200), new Color(251, 191, 36, 200), new Color(217, 119, 6), new Color(67, 20, 7))
                    );
                    case "win-error" -> new NotificationTheme(
                            new Color(254, 226, 226, 230),
                            new Color(254, 202, 202, 230),
                            GradientType.LINEAR,
                            135,
                            new Color(254, 202, 202, 230),
                            new Color(248, 113, 113, 220),
                            BorderStyle.SOLID,
                            2,
                            ThemeShape.ROUNDED,
                            new Color(127, 29, 29, 160),
                            new Color(69, 10, 10),
                            new Color(153, 27, 27),
                            new Color(254, 202, 202, 200),
                            new Color(248, 113, 113, 210),
                            new Color(248, 113, 113, 200),
                            new ButtonPalette(new Color(220, 38, 38), new Color(239, 68, 68), new Color(185, 28, 28), Color.WHITE),
                            new ButtonPalette(new Color(254, 202, 202, 200), new Color(254, 202, 202, 160), new Color(148, 163, 184, 160), new Color(69, 10, 10)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(254, 202, 202, 200), new Color(254, 202, 202, 160), new Color(248, 113, 113, 200), new Color(69, 10, 10))
                    );
                    case "win-info" -> new NotificationTheme(
                            new Color(219, 234, 254, 230),
                            new Color(239, 246, 255, 230),
                            GradientType.LINEAR,
                            135,
                            new Color(239, 246, 255, 230),
                            new Color(147, 197, 253, 220),
                            BorderStyle.SOLID,
                            2,
                            ThemeShape.ROUNDED,
                            new Color(15, 23, 42, 170),
                            new Color(15, 23, 42),
                            new Color(71, 85, 105),
                            new Color(191, 219, 254, 200),
                            new Color(147, 197, 253, 200),
                            new Color(147, 197, 253, 200),
                            new ButtonPalette(new Color(37, 99, 235), new Color(37, 99, 235, 210), new Color(29, 78, 216), Color.WHITE),
                            new ButtonPalette(new Color(226, 232, 240, 200), new Color(226, 232, 240, 160), new Color(148, 163, 184, 160), new Color(15, 23, 42)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(191, 219, 254, 220), new Color(147, 197, 253, 200), new Color(96, 165, 250, 200), new Color(15, 23, 42))
                    );
                    case "glass" -> new NotificationTheme(
                            new Color(255, 255, 255, 200),
                            new Color(186, 230, 253, 200),
                            GradientType.LINEAR,
                            135,
                            new Color(255, 255, 255, 200),
                            new Color(148, 163, 184, 160),
                            BorderStyle.SOLID,
                            1,
                            ThemeShape.ROUNDED,
                            new Color(15, 23, 42, 120),
                            new Color(15, 23, 42),
                            new Color(51, 65, 85),
                            new Color(241, 245, 249, 200),
                            new Color(148, 163, 184, 160),
                            new Color(148, 163, 184, 150),
                            new ButtonPalette(new Color(59, 130, 246), new Color(59, 130, 246, 180), new Color(37, 99, 235), Color.WHITE),
                            new ButtonPalette(new Color(255, 255, 255, 160), new Color(226, 232, 240, 180), new Color(148, 163, 184, 160), new Color(15, 23, 42)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(186, 230, 253, 220), new Color(147, 197, 253, 200), new Color(96, 165, 250, 200), new Color(15, 23, 42))
                    );
                    case "terminal" -> new NotificationTheme(
                            new Color(15, 23, 42),
                            new Color(2, 6, 23),
                            GradientType.LINEAR,
                            135,
                            new Color(2, 6, 23),
                            new Color(34, 197, 94, 160),
                            BorderStyle.SOLID,
                            2,
                            ThemeShape.SQUARE,
                            new Color(15, 23, 42, 200),
                            new Color(190, 242, 100),
                            new Color(134, 239, 172),
                            new Color(34, 197, 94, 120),
                            new Color(22, 163, 74, 140),
                            new Color(34, 197, 94, 140),
                            new ButtonPalette(new Color(34, 197, 94), new Color(21, 128, 61), new Color(22, 101, 52), Color.BLACK),
                            new ButtonPalette(new Color(30, 41, 59, 180), new Color(30, 41, 59, 160), new Color(22, 101, 52, 160), new Color(190, 242, 100)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(134, 239, 172, 200), new Color(74, 222, 128, 200), new Color(34, 197, 94, 200), Color.BLACK)
                    );
                    case "sunset" -> new NotificationTheme(
                            new Color(251, 146, 60, 200),
                            new Color(244, 114, 182, 220),
                            GradientType.LINEAR,
                            135,
                            new Color(244, 114, 182, 220),
                            new Color(236, 72, 153, 180),
                            BorderStyle.SOLID,
                            2,
                            ThemeShape.ROUNDED,
                            new Color(76, 29, 149, 160),
                            new Color(255, 247, 237),
                            new Color(254, 215, 170),
                            new Color(236, 72, 153, 140),
                            new Color(219, 39, 119, 160),
                            new Color(244, 114, 182, 160),
                            new ButtonPalette(new Color(249, 115, 22), new Color(244, 114, 182), new Color(217, 70, 239), Color.WHITE),
                            new ButtonPalette(new Color(249, 250, 251, 160), new Color(252, 231, 243, 180), new Color(244, 114, 182, 180), new Color(76, 29, 149)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(251, 146, 60, 200), new Color(244, 114, 182, 200), new Color(236, 72, 153, 180), Color.WHITE)
                    );
                    case "mint" -> new NotificationTheme(
                            new Color(209, 250, 229, 230),
                            new Color(167, 243, 208, 230),
                            GradientType.LINEAR,
                            135,
                            new Color(167, 243, 208, 230),
                            new Color(16, 185, 129, 200),
                            BorderStyle.SOLID,
                            2,
                            ThemeShape.ROUNDED,
                            new Color(6, 95, 70, 140),
                            new Color(6, 78, 59),
                            new Color(45, 109, 91),
                            new Color(187, 247, 208, 200),
                            new Color(16, 185, 129, 200),
                            new Color(16, 185, 129, 200),
                            new ButtonPalette(new Color(16, 185, 129), new Color(5, 150, 105), new Color(2, 132, 96), Color.WHITE),
                            new ButtonPalette(new Color(229, 248, 240, 220), new Color(209, 250, 229, 200), new Color(110, 231, 183, 160), new Color(6, 78, 59)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(110, 231, 183, 220), new Color(52, 211, 153, 200), new Color(16, 185, 129, 200), new Color(6, 78, 59))
                    );
                    case "midnight" -> new NotificationTheme(
                            new Color(30, 41, 59, 240),
                            new Color(17, 24, 39, 240),
                            GradientType.LINEAR,
                            135,
                            new Color(17, 24, 39, 240),
                            new Color(96, 165, 250, 200),
                            BorderStyle.SOLID,
                            2,
                            ThemeShape.ROUNDED,
                            new Color(15, 23, 42, 220),
                            new Color(226, 232, 240),
                            new Color(148, 163, 184),
                            new Color(51, 65, 85, 200),
                            new Color(96, 165, 250, 200),
                            new Color(96, 165, 250, 200),
                            new ButtonPalette(new Color(59, 130, 246), new Color(37, 99, 235), new Color(29, 78, 216), Color.WHITE),
                            new ButtonPalette(new Color(30, 41, 59, 200), new Color(30, 41, 59, 160), new Color(148, 163, 184, 160), new Color(226, 232, 240)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(125, 211, 252, 220), new Color(56, 189, 248, 200), new Color(14, 165, 233, 200), Color.BLACK)
                    );
                    case "circuit" -> new NotificationTheme(
                            new Color(15, 23, 42, 240),
                            new Color(8, 47, 73, 240),
                            GradientType.LINEAR,
                            135,
                            new Color(8, 47, 73, 240),
                            new Color(34, 211, 238, 200),
                            BorderStyle.SOLID,
                            2,
                            ThemeShape.ROUNDED,
                            new Color(8, 47, 73, 200),
                            new Color(226, 232, 240),
                            new Color(148, 163, 184),
                            new Color(45, 212, 191, 200),
                            new Color(34, 211, 238, 200),
                            new Color(34, 211, 238, 200),
                            new ButtonPalette(new Color(45, 212, 191), new Color(20, 184, 166), new Color(15, 118, 110), Color.BLACK),
                            new ButtonPalette(new Color(30, 41, 59, 200), new Color(15, 23, 42, 180), new Color(34, 211, 238, 160), new Color(226, 232, 240)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(165, 243, 252, 220), new Color(103, 232, 249, 200), new Color(14, 165, 233, 200), Color.BLACK)
                    );
                    default -> new NotificationTheme(
                            new Color(37, 99, 235, 220),
                            new Color(14, 165, 233, 220),
                            GradientType.LINEAR,
                            135,
                            new Color(14, 165, 233, 220),
                            new Color(96, 165, 250, 200),
                            BorderStyle.SOLID,
                            2,
                            ThemeShape.ROUNDED,
                            new Color(15, 23, 42, 200),
                            new Color(226, 232, 240),
                            new Color(203, 213, 225),
                            new Color(96, 165, 250, 160),
                            new Color(59, 130, 246, 160),
                            new Color(96, 165, 250, 160),
                            new ButtonPalette(new Color(14, 165, 233), new Color(56, 189, 248), new Color(2, 132, 199), Color.WHITE),
                            new ButtonPalette(new Color(30, 64, 175, 180), new Color(30, 64, 175, 160), new Color(59, 130, 246, 180), new Color(226, 232, 240)),
                            standardDangerPalette(),
                            new ButtonPalette(new Color(125, 211, 252, 220), new Color(56, 189, 248, 200), new Color(14, 165, 233, 200), Color.WHITE)
                    );
                };
            }

            private static NotificationTheme fromCustom(NotificationPayload payload) {
                NotificationPayload.CustomTheme custom = payload.customTheme();
                NotificationPayload.CustomTheme.Gradient gradient = custom.gradient();
                Color background = parseColor(custom.background(), new Color(16, 27, 51));
                Color text = parseColor(custom.text(), Color.WHITE);
                Color accent = parseColor(custom.accent(), new Color(96, 165, 250));
                GradientType gradientType = GradientType.fromKey(gradient.type());
                Color gradientStart = parseColor(gradient.start(), background);
                Color gradientEnd = parseColor(gradient.end(), accent);
                int angle = Math.max(0, Math.min(360, gradient.angle()));
                Color solid = gradientType == GradientType.NONE ? background : gradientStart;
                BorderStyle borderStyle = BorderStyle.fromKey(custom.borderStyle());
                int borderWidth = Math.max(0, custom.borderWidth());
                Color border = borderWidth > 0 && borderStyle != BorderStyle.NONE ? withAlpha(accent, 220) : new Color(0, 0, 0, 0);
                ThemeShape shape = ThemeShape.fromKey(custom.shape());
                Color shadow = shadowFromKey(custom.shadow());
                Color textSecondary = mix(text, solid, 0.6);
                Color badgeBackground = mix(accent, solid, 0.7);
                Color badgeBorder = withAlpha(accent, 220);
                Color imageBorder = withAlpha(accent, 200);
                ButtonPalette primary = new ButtonPalette(accent, darken(accent, 0.25), darken(accent, 0.4), highContrast(accent));
                Color ghostBase = mix(solid, Color.WHITE, 0.85);
                ButtonPalette ghost = new ButtonPalette(withAlpha(ghostBase, 220), withAlpha(mix(solid, ghostBase, 0.5), 200), withAlpha(accent, 150), text);
                ButtonPalette danger = standardDangerPalette();
                ButtonPalette info = new ButtonPalette(lighten(accent, 0.3), lighten(accent, 0.1), withAlpha(accent, 220), highContrast(accent));
                return new NotificationTheme(gradientStart, gradientEnd, gradientType, angle, solid, border, borderStyle, borderWidth, shape, shadow, text, textSecondary, badgeBackground, badgeBorder, imageBorder, primary, ghost, danger, info);
            }

            public ButtonPalette paletteFor(String style) {
                String normalized = style != null ? style.toLowerCase(Locale.ROOT) : "primary";
                return switch (normalized) {
                    case "danger" -> dangerPalette;
                    case "ghost" -> ghostPalette;
                    case "info" -> infoPalette;
                    default -> primaryPalette;
                };
            }

            public Paint backgroundPaint(int width, int height) {
                return gradientType.createPaint(this, width, height);
            }

            private static ButtonPalette standardDangerPalette() {
                return new ButtonPalette(new Color(220, 38, 38), new Color(248, 113, 113), new Color(185, 28, 28), Color.WHITE);
            }

            private static Color parseColor(String hex, Color fallback) {
                if (hex == null || hex.isBlank()) {
                    return fallback;
                }
                String normalized = hex.trim();
                if (normalized.startsWith("#")) {
                    normalized = normalized.substring(1);
                }
                if (normalized.length() != 6) {
                    return fallback;
                }
                try {
                    int value = Integer.parseInt(normalized, 16);
                    int r = (value >> 16) & 0xFF;
                    int g = (value >> 8) & 0xFF;
                    int b = value & 0xFF;
                    return new Color(r, g, b);
                } catch (NumberFormatException ex) {
                    return fallback;
                }
            }

            private static Color lighten(Color color, double factor) {
                double f = Math.max(0d, Math.min(1d, factor));
                int r = clamp((int) Math.round(color.getRed() + (255 - color.getRed()) * f));
                int g = clamp((int) Math.round(color.getGreen() + (255 - color.getGreen()) * f));
                int b = clamp((int) Math.round(color.getBlue() + (255 - color.getBlue()) * f));
                return new Color(r, g, b, color.getAlpha());
            }

            private static Color darken(Color color, double factor) {
                double f = Math.max(0d, Math.min(1d, factor));
                int r = clamp((int) Math.round(color.getRed() * (1 - f)));
                int g = clamp((int) Math.round(color.getGreen() * (1 - f)));
                int b = clamp((int) Math.round(color.getBlue() * (1 - f)));
                return new Color(r, g, b, color.getAlpha());
            }

            private static Color mix(Color a, Color b, double ratio) {
                double r = Math.max(0d, Math.min(1d, ratio));
                int red = clamp((int) Math.round(a.getRed() * (1 - r) + b.getRed() * r));
                int green = clamp((int) Math.round(a.getGreen() * (1 - r) + b.getGreen() * r));
                int blue = clamp((int) Math.round(a.getBlue() * (1 - r) + b.getBlue() * r));
                int alpha = clamp((int) Math.round(a.getAlpha() * (1 - r) + b.getAlpha() * r));
                return new Color(red, green, blue, alpha);
            }

            private static Color withAlpha(Color color, int alpha) {
                return new Color(color.getRed(), color.getGreen(), color.getBlue(), clamp(alpha));
            }

            private static int clamp(int value) {
                if (value < 0) {
                    return 0;
                }
                return Math.min(value, 255);
            }

            private static Color highContrast(Color base) {
                double luminance = 0.299 * base.getRed() + 0.587 * base.getGreen() + 0.114 * base.getBlue();
                return luminance > 140 ? Color.BLACK : Color.WHITE;
            }

            private static Color shadowFromKey(String key) {
                if (key == null) {
                    return new Color(15, 23, 42, 160);
                }
                return switch (key.toLowerCase(Locale.ROOT)) {
                    case "none" -> new Color(0, 0, 0, 0);
                    case "soft" -> new Color(15, 23, 42, 90);
                    case "strong" -> new Color(15, 23, 42, 210);
                    default -> new Color(15, 23, 42, 160);
                };
            }

            private record ButtonPalette(Color start, Color end, Color border, Color foreground) {
            }
        }

    private enum GradientType {
        NONE {
            @Override
            Paint createPaint(NotificationTheme theme, int width, int height) {
                return theme.solidBackground();
            }
        },
        LINEAR {
            @Override
            Paint createPaint(NotificationTheme theme, int width, int height) {
                float centerX = width / 2f;
                float centerY = height / 2f;
                float radiusX = width / 2f;
                float radiusY = height / 2f;
                double radians = Math.toRadians(theme.gradientAngle());
                float dx = (float) (Math.cos(radians) * radiusX);
                float dy = (float) (Math.sin(radians) * radiusY);
                Point2D.Float start = new Point2D.Float(centerX - dx, centerY - dy);
                Point2D.Float end = new Point2D.Float(centerX + dx, centerY + dy);
                return new LinearGradientPaint(start, end, new float[]{0f, 1f}, new Color[]{theme.gradientStart(), theme.gradientEnd()});
            }
        },
        RADIAL {
            @Override
            Paint createPaint(NotificationTheme theme, int width, int height) {
                float radius = Math.max(width, height);
                return new RadialGradientPaint(new Point2D.Float(width / 2f, height / 2f), radius, new float[]{0f, 1f}, new Color[]{theme.gradientStart(), theme.gradientEnd()});
            }
        };

        abstract Paint createPaint(NotificationTheme theme, int width, int height);

        static GradientType fromKey(String key) {
            if (key == null) {
                return NONE;
            }
            return switch (key.toLowerCase(Locale.ROOT)) {
                case "linear" -> LINEAR;
                case "radial" -> RADIAL;
                default -> NONE;
            };
        }
    }

    private enum BorderStyle {
        NONE {
            @Override
            Stroke toStroke(int width) {
                return new BasicStroke(Math.max(1f, width));
            }
        },
        SOLID {
            @Override
            Stroke toStroke(int width) {
                float w = Math.max(1f, width);
                return new BasicStroke(w, BasicStroke.CAP_ROUND, BasicStroke.JOIN_ROUND);
            }
        },
        DASHED {
            @Override
            Stroke toStroke(int width) {
                float w = Math.max(1f, width);
                return new BasicStroke(w, BasicStroke.CAP_ROUND, BasicStroke.JOIN_ROUND, 10f, new float[]{w * 2f, w * 2f}, 0f);
            }
        };

        abstract Stroke toStroke(int width);

        static BorderStyle fromKey(String key) {
            if (key == null) {
                return SOLID;
            }
            return switch (key.toLowerCase(Locale.ROOT)) {
                case "none" -> NONE;
                case "dashed" -> DASHED;
                default -> SOLID;
            };
        }
    }

    private enum ThemeShape {
        ROUNDED(24),
        SQUARE(8),
        PILL(-1),
        CIRCLE(-2);

        private final int radius;

        ThemeShape(int radius) {
            this.radius = radius;
        }

        Shape createShape(int x, int y, int width, int height) {
            width = Math.max(width, 1);
            height = Math.max(height, 1);
            return switch (this) {
                case CIRCLE -> {
                    int diameter = Math.min(width, height);
                    int offsetX = x + (width - diameter) / 2;
                    int offsetY = y + (height - diameter) / 2;
                    yield new Ellipse2D.Float(offsetX, offsetY, diameter, diameter);
                }
                case PILL -> new RoundRectangle2D.Float(x, y, width, height, height, height);
                case SQUARE -> new RoundRectangle2D.Float(x, y, width, height, radius, radius);
                default -> new RoundRectangle2D.Float(x, y, width, height, radius < 0 ? 24 : radius, radius < 0 ? 24 : radius);
            };
        }

        static ThemeShape fromKey(String key) {
            if (key == null) {
                return ROUNDED;
            }
            return switch (key.toLowerCase(Locale.ROOT)) {
                case "square" -> SQUARE;
                case "pill" -> PILL;
                case "circle" -> CIRCLE;
                default -> ROUNDED;
            };
        }
    }

    private static final class RoundedPanel extends JPanel {
        private final NotificationTheme theme;

        private RoundedPanel(NotificationTheme theme) {
            this.theme = theme;
            setOpaque(false);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();

            Shape shadowShape = theme.shape().createShape(6, 10, width - 12, height - 12);
            g2.setColor(theme.shadow());
            g2.fill(shadowShape);

            Shape mainShape = theme.shape().createShape(0, 0, width - 1, height - 1);
            g2.setPaint(theme.backgroundPaint(width, height));
            g2.fill(mainShape);

            if (theme.borderWidth() > 0 && theme.borderStyle() != BorderStyle.NONE && theme.border().getAlpha() > 0) {
                g2.setColor(theme.border());
                g2.setStroke(theme.borderStyle().toStroke(theme.borderWidth()));
                g2.draw(mainShape);
            }

            g2.dispose();
            super.paintComponent(g);
        }

        @Override
        protected void paintChildren(Graphics g) {
            Shape clip = theme.shape().createShape(0, 0, getWidth() - 1, getHeight() - 1);
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setClip(clip);
            super.paintChildren(g2);
            g2.dispose();
        }
    }

    private static final class StyledButton extends JButton {
        private final NotificationTheme.ButtonPalette palette;
        private final ThemeShape shape;

        private StyledButton(String text, NotificationTheme.ButtonPalette palette, ThemeShape shape) {
            super(text);
            this.palette = palette;
            this.shape = shape == ThemeShape.CIRCLE ? ThemeShape.PILL : shape;
            setFocusPainted(false);
            setContentAreaFilled(false);
            setOpaque(false);
            setForeground(palette.foreground());
            setCursor(Cursor.getPredefinedCursor(Cursor.HAND_CURSOR));
            setBorder(BorderFactory.createEmptyBorder(8, 18, 8, 18));
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();

            Shape buttonShape = shape.createShape(0, 0, width - 1, height - 1);
            LinearGradientPaint paint = new LinearGradientPaint(new Point2D.Float(0, 0), new Point2D.Float(0, height), new float[]{0f, 1f}, new Color[]{palette.start(), palette.end()});
            g2.setPaint(paint);
            g2.fill(buttonShape);

            if (palette.border() != null && palette.border().getAlpha() > 0) {
                g2.setColor(palette.border());
                g2.setStroke(new BasicStroke(1.4f));
                g2.draw(buttonShape);
            }

            g2.dispose();
            super.paintComponent(g);
        }
    }
    private static final class BadgeLabel extends JLabel {
        private final Color background;
        private final Color border;

        private BadgeLabel(String text, Color background, Color border, Color foreground, boolean uppercase) {
            super(uppercase ? text.toUpperCase() : text);
            this.background = background;
            this.border = border;
            setForeground(foreground);
            setOpaque(false);
            setFont(getFont().deriveFont(Font.BOLD, 11f));
            setBorder(BorderFactory.createEmptyBorder(4, 10, 4, 10));
            setAlignmentX(Component.LEFT_ALIGNMENT);
        }

        @Override
        protected void paintComponent(Graphics g) {
            Graphics2D g2 = (Graphics2D) g.create();
            g2.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int width = getWidth();
            int height = getHeight();
            g2.setColor(background);
            g2.fillRoundRect(0, 0, width - 1, height - 1, height, height);
            g2.setColor(border);
            g2.drawRoundRect(0, 0, width - 1, height - 1, height, height);
            g2.dispose();
            super.paintComponent(g);
        }
    }
}

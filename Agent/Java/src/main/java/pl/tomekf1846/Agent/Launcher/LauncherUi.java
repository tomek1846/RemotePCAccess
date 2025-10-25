package pl.tomekf1846.Agent.Launcher;

import javax.swing.ImageIcon;
import javax.swing.UIManager;
import java.awt.Image;
import java.net.URL;

/**
 * Shared UI helpers for the desktop launchers bundled with the agent.
 */
public final class LauncherUi {
    private LauncherUi() {
    }

    public static void installSystemLookAndFeel() {
        try {
            UIManager.setLookAndFeel(UIManager.getSystemLookAndFeelClassName());
        } catch (Exception ignored) {
            // Fall back to default look and feel when the system one is unavailable.
        }
    }

    public static Image loadLogoImage() {
        URL url = LauncherUi.class.getResource("/logo.png");
        if (url == null) {
            return null;
        }
        return new ImageIcon(url).getImage();
    }
}

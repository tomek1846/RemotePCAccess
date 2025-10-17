package pl.tomekf1846.Agent.Media.Stream;

import dev.onvoid.webrtc.media.video.desktop.DesktopSource;
import dev.onvoid.webrtc.media.video.desktop.ScreenCapturer;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
import java.awt.Rectangle;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;

final class MonitorDiscovery {

    Result discover(ScreenCapturer capturer) {
        List<DesktopSource> sources = safeDesktopSources(capturer);
        Map<String, MonitorInfo> monitors = new LinkedHashMap<>();
        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            GraphicsDevice[] devices = environment.getScreenDevices();
            for (int index = 0; index < devices.length; index++) {
                GraphicsDevice device = devices[index];
                if (device == null) {
                    continue;
                }
                Rectangle bounds = device.getDefaultConfiguration().getBounds();
                if (bounds == null || bounds.width <= 0 || bounds.height <= 0) {
                    continue;
                }
                String id = Integer.toString(index);
                MonitorInfo info = new MonitorInfo(
                        id,
                        "Monitor " + (index + 1),
                        device.getIDstring(),
                        device,
                        new Rectangle(bounds),
                        bounds.width,
                        bounds.height,
                        safeRefreshRate(device),
                        index == 0
                );
                monitors.put(id, info);
            }
        } catch (HeadlessException e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Screen streaming stopped: headless graphics environment.");
            monitors.clear();
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    String.format(Locale.ROOT, "Failed to discover monitors: %s", e.getMessage()), e);
        }
        return new Result(monitors, sources);
    }

    private List<DesktopSource> safeDesktopSources(ScreenCapturer capturer) {
        if (capturer == null) {
            return List.of();
        }
        try {
            return capturer.getDesktopSources();
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Failed to enumerate desktop sources for streaming: " + e.getMessage(), e);
            return List.of();
        }
    }

    private int safeRefreshRate(GraphicsDevice device) {
        try {
            if (device.getDisplayMode() != null && device.getDisplayMode().getRefreshRate() > 0) {
                return device.getDisplayMode().getRefreshRate();
            }
        } catch (Exception ignored) {
        }
        return 0;
    }

    record Result(Map<String, MonitorInfo> monitors, List<DesktopSource> desktopSources) {
    }
}

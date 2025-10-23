package pl.tomekf1846.Agent.Media.Stream;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.HeadlessException;
import java.awt.Rectangle;
import java.util.LinkedHashMap;
import java.util.Locale;
import java.util.Map;

final class MonitorDiscovery {

    Map<String, MonitorInfo> discover() {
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
        return monitors;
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
}

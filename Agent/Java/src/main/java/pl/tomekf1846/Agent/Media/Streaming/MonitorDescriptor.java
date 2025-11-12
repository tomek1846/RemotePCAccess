package pl.tomekf1846.Agent.Media.Streaming;

import java.awt.GraphicsDevice;
import java.awt.GraphicsEnvironment;
import java.awt.Rectangle;
import java.util.Locale;

final class MonitorDescriptor {
    private final int id;
    private final Rectangle bounds;

    MonitorDescriptor(int id, Rectangle bounds, String label) {
        this.id = id;
        this.bounds = new Rectangle(bounds);
    }

    int id() {
        return id;
    }

    int offsetX() {
        return bounds.x;
    }

    int offsetY() {
        return bounds.y;
    }

    int width() {
        return Math.max(1, bounds.width);
    }

    int height() {
        return Math.max(1, bounds.height);
    }

    static String buildLabel(GraphicsDevice device, int index) {
        String id = device != null ? device.getIDstring() : null;
        if (id == null || id.isBlank()) {
            return "Monitor " + (index + 1);
        }
        return String.format(Locale.ROOT, "%s (%d)", id.trim(), index + 1);
    }

    static MonitorDescriptor[] discover() {
        try {
            GraphicsEnvironment environment = GraphicsEnvironment.getLocalGraphicsEnvironment();
            GraphicsDevice[] devices = environment.getScreenDevices();
            if (devices == null || devices.length == 0) {
                return new MonitorDescriptor[0];
            }
            MonitorDescriptor[] descriptors = new MonitorDescriptor[devices.length];
            environment.getDefaultScreenDevice();
            for (int i = 0; i < devices.length; i++) {
                GraphicsDevice device = devices[i];
                Rectangle bounds = device.getDefaultConfiguration().getBounds();
                descriptors[i] = new MonitorDescriptor(i, bounds, buildLabel(device, i));
            }
            return descriptors;
        } catch (Throwable error) {
            return new MonitorDescriptor[0];
        }
    }
}

package pl.tomekf1846.Agent.Media.Stream;

import java.awt.GraphicsDevice;
import java.awt.Rectangle;

public record MonitorInfo(
        String id,
        String label,
        String deviceId,
        GraphicsDevice device,
        Rectangle bounds,
        int width,
        int height,
        int refreshRate,
        boolean primary
) {
}

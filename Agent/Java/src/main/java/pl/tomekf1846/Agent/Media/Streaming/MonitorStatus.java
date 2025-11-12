package pl.tomekf1846.Agent.Media.Streaming;

final class MonitorStatus {
    private final int monitorId;
    private final boolean online;
    private final int fps;
    private final int width;
    private final int height;
    private final long timestamp;

    MonitorStatus(int monitorId, boolean online, int fps, int width, int height, long timestamp) {
        this.monitorId = monitorId;
        this.online = online;
        this.fps = fps;
        this.width = width;
        this.height = height;
        this.timestamp = timestamp;
    }

    int monitorId() {
        return monitorId;
    }

    boolean online() {
        return online;
    }

    int fps() {
        return fps;
    }

    int width() {
        return width;
    }

    int height() {
        return height;
    }

    long timestamp() {
        return timestamp;
    }

    MonitorStatus withOnline(boolean online) {
        return new MonitorStatus(monitorId, online, fps, width, height, System.currentTimeMillis());
    }
}

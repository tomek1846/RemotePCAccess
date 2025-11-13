package pl.tomekf1846.Agent.Agent.Streaming;

record MonitorStatus(int monitorId, boolean online, int fps, int width, int height, long timestamp) {

    MonitorStatus withOnline() {
        return new MonitorStatus(monitorId, false, fps, width, height, System.currentTimeMillis());
    }
}

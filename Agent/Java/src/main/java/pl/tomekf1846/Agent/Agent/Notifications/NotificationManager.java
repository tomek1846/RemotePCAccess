package pl.tomekf1846.Agent.Agent.Notifications;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;

import pl.tomekf1846.Agent.Agent.System.WinAPI;

public final class NotificationManager {
    private static final Map<Integer, NotificationGroup> GROUPS_BY_ID = new ConcurrentHashMap<>();
    private static final Map<String, Integer> IDS_BY_KEY = new ConcurrentHashMap<>();

    private NotificationManager() {
    }

    public static void show(NotificationPayload payload) {
        if ("windows".equalsIgnoreCase(payload.mode())) {
            showWindowsPayload(payload);
        } else {
            showCustomPayload(payload);
        }
    }

    private static void showCustomPayload(NotificationPayload payload) {
        closeById(payload.id());
        NotificationGroup group = new NotificationGroup(payload.controlKey());
        GROUPS_BY_ID.put(payload.id(), group);
        if (payload.controlKey() != null && !payload.controlKey().isBlank()) {
            IDS_BY_KEY.put(payload.controlKey(), payload.id());
        }
        List<NotificationPayload.Placement> placements = payload.placements();
        if (placements.isEmpty()) {
            NotificationWindow window = new NotificationWindow(payload, null);
            window.setOnClosed(() -> handleWindowClosed(payload.id(), window));
            group.addWindow(window);
            window.show();
            return;
        }
        for (NotificationPayload.Placement placement : placements) {
            NotificationWindow window = new NotificationWindow(payload, placement);
            window.setOnClosed(() -> handleWindowClosed(payload.id(), window));
            group.addWindow(window);
            window.show();
        }
    }

    private static void showWindowsPayload(NotificationPayload payload) {
        closeById(payload.id());
        NotificationGroup group = new NotificationGroup(payload.controlKey());
        group.setWindowsTitle(payload.title());
        if (payload.controlKey() != null && !payload.controlKey().isBlank()) {
            IDS_BY_KEY.put(payload.controlKey(), payload.id());
        }
        GROUPS_BY_ID.put(payload.id(), group);
        Thread thread = new Thread(() -> {
            try {
                String title = payload.title();
                String message = payload.message();
                String type = payload.type() != null ? payload.type().toUpperCase(Locale.ROOT) : "INFO";
                switch (type) {
                    case "ERROR" -> WinAPI.showError(title, message, payload.closable());
                    case "WARNING" -> WinAPI.showWarning(title, message, payload.closable());
                    default -> WinAPI.showInfo(title, message, payload.closable());
                }
            } finally {
                group.setWindowsThread(null);
                cleanupGroup(payload.id(), group);
            }
        }, "NotificationWin-" + payload.id());
        group.setWindowsThread(thread);
        thread.setDaemon(true);
        thread.start();
    }

    public static boolean closeByControlKey(String controlKey) {
        if (controlKey == null || controlKey.isBlank()) {
            return false;
        }
        Integer id = IDS_BY_KEY.get(controlKey);
        return id != null && closeById(id);
    }

    public static boolean closeById(int id) {
        NotificationGroup group = GROUPS_BY_ID.remove(id);
        if (group == null) {
            return false;
        }
        if (group.controlKey() != null) {
            IDS_BY_KEY.remove(group.controlKey());
        }
        synchronized (group.windows()) {
            for (NotificationWindow window : new ArrayList<>(group.windows())) {
                window.close();
            }
            group.windows().clear();
        }
        Thread thread = group.windowsThread();
        if (thread != null) {
            thread.interrupt();
            if (group.windowsTitle() != null && !group.windowsTitle().isBlank()) {
                WinAPI.forceCloseWindow(group.windowsTitle());
            }
        }
        return true;
    }

    private static void handleWindowClosed(int id, NotificationWindow window) {
        NotificationGroup group = GROUPS_BY_ID.get(id);
        if (group == null) {
            return;
        }
        group.removeWindow(window);
        if (group.windows().isEmpty() && group.windowsThread() == null) {
            if (GROUPS_BY_ID.remove(id, group) && group.controlKey() != null) {
                IDS_BY_KEY.remove(group.controlKey());
            }
        }
    }

    private static void cleanupGroup(int id, NotificationGroup group) {
        NotificationGroup current = GROUPS_BY_ID.get(id);
        if (current != group) {
            return;
        }
        if (group.windows().isEmpty() && group.windowsThread() == null) {
            if (GROUPS_BY_ID.remove(id, group) && group.controlKey() != null) {
                IDS_BY_KEY.remove(group.controlKey());
            }
        }
    }

    private static final class NotificationGroup {
        private final List<NotificationWindow> windows = Collections.synchronizedList(new ArrayList<>());
        private final String controlKey;
        private volatile Thread windowsThread;
        private volatile String windowsTitle;

        NotificationGroup(String controlKey) {
            this.controlKey = controlKey;
        }

        void addWindow(NotificationWindow window) {
            windows.add(window);
        }

        void removeWindow(NotificationWindow window) {
            windows.remove(window);
        }

        List<NotificationWindow> windows() {
            return windows;
        }

        String controlKey() {
            return controlKey;
        }

        void setWindowsThread(Thread thread) {
            this.windowsThread = thread;
        }

        Thread windowsThread() {
            return windowsThread;
        }

        void setWindowsTitle(String title) {
            this.windowsTitle = title;
        }

        String windowsTitle() {
            return windowsTitle;
        }
    }
}

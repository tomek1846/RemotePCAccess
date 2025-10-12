package pl.tomekf1846.Agent.Notifications;

import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;

public final class NotificationManager {
    private static final Map<Integer, NotificationWindow> WINDOWS_BY_ID = new ConcurrentHashMap<>();
    private static final Map<String, Integer> WINDOWS_BY_KEY = new ConcurrentHashMap<>();

    private NotificationManager() {
    }

    public static void show(NotificationPayload payload) {
        NotificationWindow window = new NotificationWindow(payload);
        if (payload.controlKey() != null) {
            WINDOWS_BY_KEY.put(payload.controlKey(), payload.id());
        }
        WINDOWS_BY_ID.put(payload.id(), window);
        window.setOnClosed(() -> {
            WINDOWS_BY_ID.remove(payload.id());
            if (payload.controlKey() != null) {
                WINDOWS_BY_KEY.remove(payload.controlKey());
            }
        });
        window.show();
    }

    public static boolean closeByControlKey(String controlKey) {
        if (controlKey == null || controlKey.isBlank()) {
            return false;
        }
        Integer id = WINDOWS_BY_KEY.get(controlKey);
        if (id != null) {
            return closeById(id);
        }
        return false;
    }

    public static boolean closeById(int id) {
        NotificationWindow window = WINDOWS_BY_ID.remove(id);
        if (window != null) {
            window.close();
            return true;
        }
        return false;
    }
}
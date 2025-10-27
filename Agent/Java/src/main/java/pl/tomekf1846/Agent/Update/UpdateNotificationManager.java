package pl.tomekf1846.Agent.Update;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;
import pl.tomekf1846.Agent.System.InputLockManager;

import java.time.Instant;
import java.time.ZoneId;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;

public final class UpdateNotificationManager implements AutoCloseable {
    private final UpdateNotificationWindow window = new UpdateNotificationWindow();
    private final Object lock = new Object();
    private final ZoneId zoneId = ZoneId.systemDefault();
    private String lastLoggedVersion;
    private String dismissedVersion;
    private boolean keyboardLocked;

    public void handlePayload(Map<String, Object> payload) {
        AgentUpdateInfo info = AgentUpdateInfo.fromMap(payload);
        synchronized (lock) {
            if (info == null || !info.requiresAttention()) {
                lastLoggedVersion = null;
                dismissedVersion = null;
                hideOverlayLocked();
                return;
            }
            String versionKey = info.resolveVersionKey();
            logIfNeeded(info, versionKey);
            if (info.forceNotification()) {
                if (versionKey != null && dismissedVersion != null
                        && versionKey.equalsIgnoreCase(dismissedVersion)
                        && !window.isVisible()) {
                    return;
                }
                showOverlayLocked(info);
            } else {
                hideOverlayLocked();
            }
        }
    }

    private void showOverlayLocked(AgentUpdateInfo info) {
        if (!window.isDisplaySupported()) {
            return;
        }
        boolean shouldLockKeyboard = !window.isVisible();
        if (!shouldLockKeyboard) {
            String currentVersion = window.getDisplayedVersion();
            String nextVersion = info.resolveVersionKey();
            shouldLockKeyboard = !Objects.equals(currentVersion, nextVersion);
        }
        if (shouldLockKeyboard) {
            lockKeyboardIfNeeded();
        }
        if (info.resolveVersionKey() != null && (dismissedVersion == null
                || !info.resolveVersionKey().equalsIgnoreCase(dismissedVersion))) {
            dismissedVersion = null;
        }
        window.show(info, zoneId, this::handleOverlayDismissed);
    }

    private void hideOverlayLocked() {
        window.hide();
        releaseKeyboardIfNeeded();
    }

    private void lockKeyboardIfNeeded() {
        if (keyboardLocked) {
            return;
        }
        try {
            InputLockManager.ActionOutcome outcome = InputLockManager.getInstance().lockKeyboard();
            if (outcome.success()) {
                String message = outcome.message();
                if (message != null && message.toLowerCase(Locale.ROOT).contains("już zablokowana")) {
                    keyboardLocked = false;
                } else {
                    keyboardLocked = true;
                }
            } else {
                keyboardLocked = false;
                AgentLogger.log(LogCategory.WARNING,
                        "Nie udało się zablokować klawiatury dla wymuszonego powiadomienia o aktualizacji: "
                                + (outcome.message() != null ? outcome.message() : ""));
            }
        } catch (Exception e) {
            keyboardLocked = false;
            AgentLogger.log(LogCategory.ERROR,
                    "Błąd podczas blokowania klawiatury dla powiadomienia aktualizacji: " + e.getMessage(), e);
        }
    }

    private void releaseKeyboardIfNeeded() {
        if (!keyboardLocked) {
            return;
        }
        try {
            InputLockManager.ActionOutcome outcome = InputLockManager.getInstance().unlockKeyboard();
            if (!outcome.success()) {
                AgentLogger.log(LogCategory.WARNING,
                        "Nie udało się odblokować klawiatury po zamknięciu powiadomienia: "
                                + (outcome.message() != null ? outcome.message() : ""));
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Błąd podczas odblokowywania klawiatury po powiadomieniu aktualizacji: " + e.getMessage(), e);
        } finally {
            keyboardLocked = false;
        }
    }

    private void handleOverlayDismissed() {
        synchronized (lock) {
            dismissedVersion = window.getDisplayedVersion();
            releaseKeyboardIfNeeded();
        }
    }

    private void logIfNeeded(AgentUpdateInfo info, String versionKey) {
        String key = versionKey != null ? versionKey : info.latestVersion();
        if (key == null) {
            return;
        }
        if (lastLoggedVersion != null && lastLoggedVersion.equalsIgnoreCase(key)) {
            return;
        }
        StringBuilder builder = new StringBuilder("Dostępna aktualizacja agenta do wersji ")
                .append(key);
        Instant releaseInstant = info.targetReleasedAt() != null
                ? info.targetReleasedAt()
                : info.latestReleasedAt();
        String releaseLabel = info.formatReleaseLabel(releaseInstant, zoneId);
        if (releaseLabel != null) {
            builder.append(" (wydana ").append(releaseLabel).append(')');
        }
        builder.append('.');
        if (info.forceNotification()) {
            builder.append(" Aktualizacja została oznaczona jako wymagana.");
        }
        AgentLogger.log(LogCategory.WARNING, builder.toString());
        if (info.downloadUrl() != null && !info.downloadUrl().isBlank()) {
            AgentLogger.log(LogCategory.INFO, "Archiwum aktualizacji: " + info.downloadUrl());
        }
        lastLoggedVersion = key;
    }

    @Override
    public void close() {
        synchronized (lock) {
            dismissedVersion = null;
            hideOverlayLocked();
            window.dispose();
        }
    }
}

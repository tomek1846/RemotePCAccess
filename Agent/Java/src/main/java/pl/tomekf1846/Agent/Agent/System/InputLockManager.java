package pl.tomekf1846.Agent.Agent.System;

import com.sun.jna.Native;
import com.sun.jna.Pointer;
import com.sun.jna.platform.win32.Kernel32;
import com.sun.jna.platform.win32.User32;
import com.sun.jna.platform.win32.WinDef;
import com.sun.jna.platform.win32.WinUser;
import com.sun.jna.win32.W32APIOptions;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.util.Collections;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;

public final class InputLockManager {
    private static final InputLockManager INSTANCE = new InputLockManager();
    private static final boolean WINDOWS = System.getProperty("os.name", "")
            .toLowerCase(Locale.ROOT)
            .contains("windows");

    private interface ExtendedUser32 extends User32 {
        ExtendedUser32 INSTANCE = Native.load("user32", ExtendedUser32.class, W32APIOptions.DEFAULT_OPTIONS);

        boolean ClipCursor(WinDef.RECT rect);

        int ShowCursor(boolean show);
    }

    private static final ExtendedUser32 USER32 = ExtendedUser32.INSTANCE;

    private final Object stateLock = new Object();
    private final Object hookLock = new Object();

    private volatile boolean mouseLocked;
    private volatile boolean keyboardLocked;
    private volatile boolean computerLocked;
    private volatile LockScreenConfiguration activeConfiguration;
    private volatile WinDef.POINT lockedCursorPosition;
    private volatile boolean cursorClipped;
    private volatile boolean cursorHidden;
    private volatile int cursorVisibilityAdjustments;
    private volatile boolean restoreMouseAfterComputerUnlock;
    private volatile boolean restoreKeyboardAfterComputerUnlock;

    private HookThread hookThread;
    private volatile boolean hookInitializationFailed;

    private final LockScreenController lockScreenController = new LockScreenController();

    private InputLockManager() {
    }

    public static InputLockManager getInstance() {
        return INSTANCE;
    }

    public ActionOutcome lockMouse() {
        if (!WINDOWS) {
            return ActionOutcome.failure("Blokada myszy jest obsługiwana wyłącznie w systemie Windows.");
        }
        if (ensureHooksInitialized()) {
            return ActionOutcome.failure("Nie udało się zainicjować blokady urządzeń wejściowych.");
        }
        synchronized (stateLock) {
            if (mouseLocked) {
                refreshMouseConstraints();
                return ActionOutcome.success("Myszka była już zablokowana.");
            }
            mouseLocked = true;
            refreshMouseConstraints();
            return ActionOutcome.success("Blokada myszy została włączona.");
        }
    }

    public ActionOutcome unlockMouse() {
        if (!WINDOWS) {
            return ActionOutcome.failure("Blokada myszy jest obsługiwana wyłącznie w systemie Windows.");
        }
        synchronized (stateLock) {
            if (!mouseLocked) {
                refreshMouseConstraints();
                return ActionOutcome.success("Myszka była już odblokowana.");
            }
            mouseLocked = false;
            refreshMouseConstraints();
            return ActionOutcome.success("Blokada myszy została wyłączona.");
        }
    }

    public ActionOutcome lockKeyboard() {
        if (!WINDOWS) {
            return ActionOutcome.failure("Blokada klawiatury jest obsługiwana wyłącznie w systemie Windows.");
        }
        if (ensureHooksInitialized()) {
            return ActionOutcome.failure("Nie udało się zainicjować blokady urządzeń wejściowych.");
        }
        synchronized (stateLock) {
            if (keyboardLocked) {
                return ActionOutcome.success("Klawiatura była już zablokowana.");
            }
            keyboardLocked = true;
            return ActionOutcome.success("Blokada klawiatury została włączona.");
        }
    }

    public ActionOutcome unlockKeyboard() {
        if (!WINDOWS) {
            return ActionOutcome.failure("Blokada klawiatury jest obsługiwana wyłącznie w systemie Windows.");
        }
        synchronized (stateLock) {
            if (!keyboardLocked) {
                return ActionOutcome.success("Klawiatura była już odblokowana.");
            }
            keyboardLocked = false;
            return ActionOutcome.success("Blokada klawiatury została wyłączona.");
        }
    }

    public ActionOutcome lockComputer(LockScreenConfiguration configuration) {
        if (!WINDOWS) {
            return ActionOutcome.failure("Blokada komputera jest obsługiwana wyłącznie w systemie Windows.");
        }
        if (ensureHooksInitialized()) {
            return ActionOutcome.failure("Nie udało się zainicjować blokady urządzeń wejściowych.");
        }

        LockScreenConfiguration applied = configuration != null
                ? configuration
                : LockScreenConfiguration.defaultConfiguration();

        boolean shouldLockMouse = false;
        synchronized (stateLock) {
            activeConfiguration = applied;
            if (computerLocked) {
                lockScreenController.show(applied);
                return ActionOutcome.success("Zmieniono konfigurację blokady komputera.");
            }
            computerLocked = true;
            restoreMouseAfterComputerUnlock = !mouseLocked;
            if (!mouseLocked) {
                mouseLocked = true;
                shouldLockMouse = true;
            }
            restoreKeyboardAfterComputerUnlock = !keyboardLocked;
            if (!keyboardLocked) {
                keyboardLocked = true;
            }
        }

        if (shouldLockMouse) {
            refreshMouseConstraints();
        }

        lockScreenController.show(applied);
        return ActionOutcome.success("Komputer został zablokowany.");
    }

    public ActionOutcome unlockComputer() {
        if (!WINDOWS) {
            return ActionOutcome.failure("Blokada komputera jest obsługiwana wyłącznie w systemie Windows.");
        }
        boolean wasLocked;
        boolean shouldUnlockMouse = false;
        boolean shouldUnlockKeyboard = false;
        synchronized (stateLock) {
            wasLocked = computerLocked;
            if (!computerLocked) {
                activeConfiguration = null;
                restoreMouseAfterComputerUnlock = false;
                restoreKeyboardAfterComputerUnlock = false;
                return ActionOutcome.success("Komputer był już odblokowany.");
            }
            computerLocked = false;
            activeConfiguration = null;
            shouldUnlockMouse = restoreMouseAfterComputerUnlock && mouseLocked;
            shouldUnlockKeyboard = restoreKeyboardAfterComputerUnlock && keyboardLocked;
            restoreMouseAfterComputerUnlock = false;
            restoreKeyboardAfterComputerUnlock = false;
        }

        if (shouldUnlockMouse) {
            unlockMouse();
        }
        if (shouldUnlockKeyboard) {
            unlockKeyboard();
        }

        if (wasLocked) {
            lockScreenController.hide();
        }
        return ActionOutcome.success("Komputer został odblokowany.");
    }

    public Map<String, Object> toPayload() {
        Map<String, Object> payload = new HashMap<>();
        Map<String, Object> mouse = new HashMap<>();
        Map<String, Object> keyboard = new HashMap<>();
        Map<String, Object> computer = new HashMap<>();

        boolean effectiveMouse = mouseLocked;
        boolean effectiveKeyboard = keyboardLocked;

        mouse.put("locked", effectiveMouse);
        keyboard.put("locked", effectiveKeyboard);
        computer.put("locked", computerLocked);
        LockScreenConfiguration configuration = activeConfiguration;
        if (computerLocked && configuration != null) {
            computer.put("overlay", configuration.toMap());
        }

        payload.put("mouse", mouse);
        payload.put("keyboard", keyboard);
        payload.put("computer", computer);
        return Collections.unmodifiableMap(payload);
    }

    private boolean ensureHooksInitialized() {
        if (!WINDOWS) {
            return true;
        }
        HookThread thread = hookThread;
        if (thread != null && thread.isAlive()) {
            thread.awaitReady();
            return hookInitializationFailed;
        }
        synchronized (hookLock) {
            thread = hookThread;
            if (thread == null || !thread.isAlive()) {
                hookInitializationFailed = false;
                hookThread = new HookThread();
                hookThread.setName("InputHookThread");
                hookThread.setDaemon(true);
                hookThread.start();
                thread = hookThread;
            }
        }
        if (thread != null) {
            thread.awaitReady();
        }
        return hookInitializationFailed;
    }

    private void refreshMouseConstraints() {
        boolean shouldLock = mouseLocked;
        if (!WINDOWS) {
            return;
        }
        if (!shouldLock) {
            releaseCursorClip();
            showCursorIfNeeded();
            lockedCursorPosition = null;
            return;
        }
        WinDef.POINT point = new WinDef.POINT();
        if (!USER32.GetCursorPos(point)) {
            point.x = 0;
            point.y = 0;
        }
        lockedCursorPosition = point;
        applyCursorClip(point);
        hideCursorIfNeeded();
    }

    private void applyCursorClip(WinDef.POINT point) {
        if (cursorClipped || point == null) {
            return;
        }
        WinDef.RECT rect = new WinDef.RECT();
        rect.left = point.x;
        rect.top = point.y;
        rect.right = point.x + 1;
        rect.bottom = point.y + 1;
        if (USER32.ClipCursor(rect)) {
            cursorClipped = true;
        } else {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się ograniczyć kursora.");
        }
    }

    private void releaseCursorClip() {
        if (!cursorClipped) {
            return;
        }
        if (!USER32.ClipCursor(null)) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się przywrócić zakresu kursora.");
        }
        cursorClipped = false;
    }

    private void hideCursorIfNeeded() {
        if (cursorHidden) {
            return;
        }

        int attempts = 0;
        while (attempts < 10) {
            int result = USER32.ShowCursor(false);
            attempts++;
            if (result < 0) {
                cursorHidden = true;
                cursorVisibilityAdjustments = attempts;
                return;
            }
        }

        while (attempts-- > 0) {
            USER32.ShowCursor(true);
        }
        AgentLogger.log(LogCategory.WARNING, "Nie udało się ukryć kursora.");
    }

    private void showCursorIfNeeded() {
        if (!cursorHidden && cursorVisibilityAdjustments <= 0) {
            return;
        }

        int requiredCalls = Math.max(1, cursorVisibilityAdjustments);
        for (int i = 0; i < requiredCalls; i++) {
            USER32.ShowCursor(true);
        }
        cursorHidden = false;
        cursorVisibilityAdjustments = 0;
    }

    private boolean shouldBlockKeyboard() {
        return WINDOWS && keyboardLocked;
    }

    private boolean shouldBlockMouse() {
        return WINDOWS && mouseLocked;
    }

    private final WinUser.LowLevelKeyboardProc keyboardProc = (nCode, wParam, info) -> {
        if (nCode >= 0 && shouldBlockKeyboard()) {
            return new WinDef.LRESULT(1);
        }
        Pointer pointer = info != null ? info.getPointer() : null;
        long value = pointer != null ? Pointer.nativeValue(pointer) : 0L;
        return USER32.CallNextHookEx(null, nCode, wParam, new WinDef.LPARAM(value));
    };

    private final WinUser.LowLevelMouseProc mouseProc = (nCode, wParam, info) -> {
        if (nCode >= 0 && shouldBlockMouse()) {
            WinDef.POINT point = lockedCursorPosition;
            if (point != null) {
                USER32.SetCursorPos(point.x, point.y);
            }
            return new WinDef.LRESULT(1);
        }
        Pointer pointer = info != null ? info.getPointer() : null;
        long value = pointer != null ? Pointer.nativeValue(pointer) : 0L;
        return USER32.CallNextHookEx(null, nCode, wParam, new WinDef.LPARAM(value));
    };

    private final class HookThread extends Thread {
        private final CountDownLatch ready = new CountDownLatch(1);
        private volatile boolean running = true;
        private WinUser.HHOOK keyboardHook;
        private WinUser.HHOOK mouseHook;
        private int threadId;

        @Override
        public void run() {
            try {
                threadId = Kernel32.INSTANCE.GetCurrentThreadId();
                WinDef.HMODULE module = Kernel32.INSTANCE.GetModuleHandle(null);
                keyboardHook = USER32.SetWindowsHookEx(WinUser.WH_KEYBOARD_LL, keyboardProc, module, 0);
                mouseHook = USER32.SetWindowsHookEx(WinUser.WH_MOUSE_LL, mouseProc, module, 0);
                if (keyboardHook == null || mouseHook == null) {
                    hookInitializationFailed = true;
                    AgentLogger.log(LogCategory.ERROR, "Nie udało się zainstalować haków klawiatury/myszy.");
                    cleanupHooks();
                    return;
                }
            } finally {
                ready.countDown();
            }

            WinUser.MSG msg = new WinUser.MSG();
            while (running) {
                int result = USER32.GetMessage(msg, null, 0, 0);
                if (result == 0 || result == -1) {
                    break;
                }
                USER32.TranslateMessage(msg);
                USER32.DispatchMessage(msg);
            }
            cleanupHooks();
        }

        private void cleanupHooks() {
            if (keyboardHook != null) {
                USER32.UnhookWindowsHookEx(keyboardHook);
                keyboardHook = null;
            }
            if (mouseHook != null) {
                USER32.UnhookWindowsHookEx(mouseHook);
                mouseHook = null;
            }
        }

        void awaitReady() {
            try {
                ready.await(2, TimeUnit.SECONDS);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
            }
        }

        @SuppressWarnings("unused")
        void shutdown() {
            running = false;
            if (threadId != 0) {
                USER32.PostThreadMessage(threadId, WinUser.WM_QUIT, null, null);
            }
        }
    }

    public record ActionOutcome(boolean success, String message) {
        public static ActionOutcome success(String message) {
            return new ActionOutcome(true, normalize(message));
        }

        public static ActionOutcome failure(String message) {
            return new ActionOutcome(false, normalize(message));
        }

        private static String normalize(String text) {
            if (text == null || text.isBlank()) {
                return null;
            }
            return text.trim();
        }
    }

}

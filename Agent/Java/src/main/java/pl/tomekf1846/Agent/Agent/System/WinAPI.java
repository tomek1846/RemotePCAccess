package pl.tomekf1846.Agent.Agent.System;

import com.sun.jna.Native;
import com.sun.jna.platform.win32.WinDef;
import com.sun.jna.win32.W32APIOptions;

public class WinAPI {
    public interface User32 extends com.sun.jna.Library {
        User32 INSTANCE = Native.load("user32", User32.class, W32APIOptions.DEFAULT_OPTIONS);

        int MB_OK = 0x00000000;
        int MB_ICONERROR = 0x00000010;
        int MB_ICONWARNING = 0x00000030;
        int MB_ICONINFORMATION = 0x00000040;
        int WM_CLOSE = 0x0010;

        void MessageBoxW(int hWnd, String text, String caption, int type);
        WinDef.HWND FindWindowW(String lpClassName, String lpWindowName);
        void PostMessageW(WinDef.HWND hWnd, int msg, WinDef.WPARAM wParam, WinDef.LPARAM lParam);
    }

    public static void showError(String title, String msg, boolean closable) {
        showMessageBox(title, msg, User32.MB_OK | User32.MB_ICONERROR, closable);
    }

    public static void showWarning(String title, String msg, boolean closable) {
        showMessageBox(title, msg, User32.MB_OK | User32.MB_ICONWARNING, closable);
    }

    public static void showInfo(String title, String msg, boolean closable) {
        showMessageBox(title, msg, User32.MB_OK | User32.MB_ICONINFORMATION, closable);
    }

    private static void showMessageBox(String title, String msg, int flags, boolean closable) {
        if (closable) {
            User32.INSTANCE.MessageBoxW(0, msg, title, flags);
            return;
        }
        while (!Thread.currentThread().isInterrupted()) {
            User32.INSTANCE.MessageBoxW(0, msg, title, flags);
            if (Thread.currentThread().isInterrupted()) {
                break;
            }
            try {
                Thread.sleep(100);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                break;
            }
        }
    }

    public static void forceCloseWindow(String title) {
        if (title == null || title.isBlank()) {
            return;
        }
        WinDef.HWND handle = User32.INSTANCE.FindWindowW(null, title);
        if (handle != null) {
            User32.INSTANCE.PostMessageW(handle, User32.WM_CLOSE, new WinDef.WPARAM(0), new WinDef.LPARAM(0));
        }
    }

    public static void startError(String applicationId) {
        if (applicationId == null) return;
        String clean = applicationId.replaceAll("[\\\\/:*?\"<>|\\s]", "");
        if (clean.isEmpty()) clean = "missing_app";
        String fakeDll = clean + ".dll";

        String msg = "System Windows nie może uruchomić tego programu, ponieważ brakuje pliku "
                + fakeDll + " na tym komputerze.\n"
                + "Spróbuj ponownie zainstalować program, aby rozwiązać ten problem.";

        showError("Błąd systemu", msg, true);
    }
}

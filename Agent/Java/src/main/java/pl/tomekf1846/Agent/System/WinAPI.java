package pl.tomekf1846.Agent.System;

import com.sun.jna.Native;
import com.sun.jna.win32.W32APIOptions;

public class WinAPI {
    public interface User32 extends com.sun.jna.Library {
        User32 INSTANCE = Native.load("user32", User32.class, W32APIOptions.DEFAULT_OPTIONS);

        int MB_OK = 0x00000000;
        int MB_ICONERROR = 0x00000010;
        int MB_ICONWARNING = 0x00000030;
        int MB_ICONINFORMATION = 0x00000040;

        int MessageBoxW(int hWnd, String text, String caption, int type);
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
        } else {
            new Thread(() -> {
                while (true) {
                    User32.INSTANCE.MessageBoxW(0, msg, title, flags);
                    try {
                        Thread.sleep(100);
                    } catch (InterruptedException e) {
                        break;
                    }
                }
            }, "UnclosableMessageBox").start();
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

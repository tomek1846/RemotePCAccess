package pl.tomekf1846;

import java.nio.charset.StandardCharsets;
import java.util.Locale;
import java.util.concurrent.TimeUnit;

public final class SystemController {
    private SystemController() {}

    private static boolean isWindows() {
        String os = System.getProperty("os.name", "").toLowerCase(Locale.ROOT);
        return os.contains("windows");
    }

    public static void restartComputer() throws Exception {
        executeShutdownCommand("/r");
    }

    public static void shutdownComputer() throws Exception {
        executeShutdownCommand("/s");
    }

    private static void executeShutdownCommand(String flag) throws Exception {
        if (!isWindows()) {
            throw new UnsupportedOperationException("Zdalne sterowanie zasilaniem jest dostępne tylko w systemie Windows.");
        }

        Process process = new ProcessBuilder("shutdown", flag, "/t", "0").start();
        if (!process.waitFor(5, TimeUnit.SECONDS)) {
            process.destroyForcibly();
            throw new IllegalStateException("Polecenie shutdown nie zakończyło się w oczekiwanym czasie.");
        }

        int exitCode = process.exitValue();
        if (exitCode != 0) {
            String error = new String(process.getErrorStream().readAllBytes(), StandardCharsets.UTF_8);
            throw new IllegalStateException("Polecenie shutdown zakończyło się kodem " + exitCode + ": " + error);
        }
    }
}
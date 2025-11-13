package pl.tomekf1846.Agent.Agent.System;

import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.concurrent.TimeUnit;

public final class SystemController {
    private SystemController() {
    }

    private static boolean isWindows() {
        String os = System.getProperty("os.name", "").toLowerCase(Locale.ROOT);
        return !os.contains("windows");
    }

    public static void restartComputer() throws Exception {
        executeShutdownCommand("/r");
    }

    public static void shutdownComputer() throws Exception {
        executeShutdownCommand("/s");
    }

    private static void executeShutdownCommand(String flag) throws Exception {
        if (isWindows()) {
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

    public static void killProcess(ProcessKillCommand command) throws Exception {
        if (command == null) {
            throw new IllegalArgumentException("Brak szczegółów polecenia zakończenia procesu.");
        }

        if (isWindows()) {
            throw new UnsupportedOperationException(
                    "Zamykanie procesów jest obecnie obsługiwane tylko w systemie Windows.");
        }

        String processName = command.processName();
        if (processName == null || processName.isBlank()) {
            throw new IllegalArgumentException("Nie podano nazwy procesu do zakończenia.");
        }

        AgentLogger.log(LogCategory.TASK, "Próba zakończenia procesu " + processName
                + (command.privileged() ? " z podwyższonymi uprawnieniami" : ""));
        if (command.runAs() != null && !command.runAs().isBlank()) {
            AgentLogger.log(LogCategory.INFO, "Żądany użytkownik do wykonania polecenia: " + command.runAs());
        }

        List<String> arguments = new ArrayList<>();
        arguments.add("taskkill");
        if (command.shouldForce()) {
            arguments.add("/F");
        }
        arguments.add("/IM");
        arguments.add(processName);

        Process process = new ProcessBuilder(arguments).start();
        if (!process.waitFor(10, TimeUnit.SECONDS)) {
            process.destroyForcibly();
            throw new IllegalStateException("Polecenie taskkill nie zakończyło się w oczekiwanym czasie.");
        }

        int exitCode = process.exitValue();
        if (exitCode != 0) {
            String stdOut = new String(process.getInputStream().readAllBytes(), StandardCharsets.UTF_8).trim();
            String stdErr = new String(process.getErrorStream().readAllBytes(), StandardCharsets.UTF_8).trim();
            String details = !stdErr.isBlank() ? stdErr : stdOut;
            throw new IllegalStateException("taskkill zakończył się kodem " + exitCode
                    + (details.isBlank() ? "." : ": " + details));
        }
    }
}

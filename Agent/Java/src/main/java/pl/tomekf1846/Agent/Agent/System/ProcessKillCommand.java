package pl.tomekf1846.Agent.Agent.System;

import java.util.Locale;
import java.util.Map;

public record ProcessKillCommand(String processName, boolean force, boolean privileged, String runAs) {

    public boolean shouldForce() {
        return force;
    }

    public static ProcessKillCommand fromPayload(Map<String, Object> payload) {
        if (payload == null) {
            throw new IllegalArgumentException("Brak danych polecenia zakończenia procesu.");
        }

        String processName = normalizeString(coalesce(payload.get("process_name"), payload.get("name")));
        if (processName == null) {
            throw new IllegalArgumentException("Nie podano nazwy procesu do zakończenia.");
        }

        boolean force = parseBoolean(payload.get("force"), true);
        boolean privileged = parseBoolean(payload.get("privileged"), false);
        String runAs = normalizeString(coalesce(payload.get("run_as"), payload.get("user")));

        return new ProcessKillCommand(processName, force, privileged, runAs);
    }

    private static Object coalesce(Object primary, Object fallback) {
        return primary != null ? primary : fallback;
    }

    private static boolean parseBoolean(Object value, boolean defaultValue) {
        if (value == null) {
            return defaultValue;
        }

        if (value instanceof Boolean bool) {
            return bool;
        }

        if (value instanceof Number number) {
            return number.intValue() != 0;
        }

        if (value instanceof String string) {
            String normalized = string.trim().toLowerCase(Locale.ROOT);
            switch (normalized) {
                case "" -> {
                    return defaultValue;
                }
                case "true", "1", "yes", "tak" -> {
                    return true;
                }
                case "false", "0", "no", "nie" -> {
                    return false;
                }
            }
        }

        return defaultValue;
    }

    private static String normalizeString(Object value) {
        if (value == null) {
            return null;
        }

        String stringValue = value.toString().trim();
        return stringValue.isEmpty() ? null : stringValue;
    }
}

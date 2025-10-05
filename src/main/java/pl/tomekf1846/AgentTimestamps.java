package pl.tomekf1846;

import java.time.LocalDateTime;
import java.time.ZoneId;
import java.time.format.DateTimeFormatter;

public final class AgentTimestamps {
    private static final DateTimeFormatter MYSQL_DATETIME_FORMATTER =
            DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");

    public static String now() {
        return LocalDateTime.now(ZoneId.of("Europe/Warsaw")).format(MYSQL_DATETIME_FORMATTER);
    }
}
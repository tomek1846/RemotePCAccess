package pl.tomekf1846;

import java.time.LocalDateTime;
import java.time.ZoneOffset;
import java.time.format.DateTimeFormatter;

public final class AgentTimestamps {
    private static final DateTimeFormatter MYSQL_DATETIME_FORMATTER =
            DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");

    private AgentTimestamps() {
    }

    public static String now() {
        return LocalDateTime.now(ZoneOffset.UTC).format(MYSQL_DATETIME_FORMATTER);
    }
}
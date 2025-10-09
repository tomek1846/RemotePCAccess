package pl.tomekf1846.Agent.Runtime;

import java.time.Instant;
import java.time.ZoneOffset;
import java.time.ZoneId;
import java.time.format.DateTimeFormatter;

public final class AgentTimestamps {
    private static final DateTimeFormatter MYSQL_DATETIME_FORMATTER =
            DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")
                    .withZone(ZoneOffset.UTC);

    private static final ZoneId DEFAULT_ZONE = ZoneOffset.UTC;

    public static String now() {
        return MYSQL_DATETIME_FORMATTER.format(Instant.now());
    }

    public static String format(Instant instant) {
        if (instant == null) {
            return null;
        }
        return MYSQL_DATETIME_FORMATTER.format(instant);
    }

    public static ZoneId defaultZone() {
        return DEFAULT_ZONE;
    }
}
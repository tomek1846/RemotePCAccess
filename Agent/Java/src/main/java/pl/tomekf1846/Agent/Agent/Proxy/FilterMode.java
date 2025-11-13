package pl.tomekf1846.Agent.Agent.Proxy;

import java.util.Locale;
import java.util.Objects;

public enum FilterMode {
    DOSTEP_DO_INTERNETU("Dostęp do internetu"),
    TRYB_EDUKACYJNY("Tryb edukacyjny"),
    BEZPIECZNY_INTERNET("Bezpieczny internet"),
    BEZPIECZNY_INTERNET_PLUS("Bezpieczny internet+"),
    BEZPIECZNY_TRYB_EDUKACYJNY("Bezpieczny Tryb edukacyjny"),
    BEZPIECZNY_PLUS_TRYB_EDUKACYJNY("Bezpieczny+ Tryb edukacyjny"),
    BRAK_INTERNETU("Brak internetu");

    private final String displayName;

    FilterMode(String displayName) {
        this.displayName = displayName;
    }

    public String displayName() {
        return displayName;
    }

    public static FilterMode fromDisplayName(String name) {
        Objects.requireNonNull(name, "name");
        String normalized = name.trim().toLowerCase(Locale.ROOT);
        for (FilterMode mode : values()) {
            if (mode.displayName.toLowerCase(Locale.ROOT).equals(normalized)) {
                return mode;
            }
        }
        throw new IllegalArgumentException("Nieobsługiwany tryb: " + name);
    }

    @Override
    public String toString() {
        return displayName;
    }
}

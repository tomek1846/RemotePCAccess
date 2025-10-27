package pl.tomekf1846.Agent.Proxy;

import java.util.Locale;
import java.util.Objects;

public enum FilterMode {
    DOSTEP_DO_INTERNETU("Dostęp do internetu", false, false, false),
    TRYB_EDUKACYJNY("Tryb edukacyjny", true, false, false),
    BEZPIECZNY_INTERNET("Bezpieczny internet", false, true, false),
    BEZPIECZNY_INTERNET_PLUS("Bezpieczny internet+", false, true, true),
    BEZPIECZNY_TRYB_EDUKACYJNY("Bezpieczny Tryb edukacyjny", true, true, false),
    BEZPIECZNY_PLUS_TRYB_EDUKACYJNY("Bezpieczny+ Tryb edukacyjny", true, true, true),
    BRAK_INTERNETU("Brak internetu", false, true, true);

    private final String displayName;
    private final boolean educationRestrictions;
    private final boolean safetyRestrictions;
    private final boolean strictSafetyRestrictions;

    FilterMode(String displayName, boolean educationRestrictions, boolean safetyRestrictions,
            boolean strictSafetyRestrictions) {
        this.displayName = displayName;
        this.educationRestrictions = educationRestrictions;
        this.safetyRestrictions = safetyRestrictions;
        this.strictSafetyRestrictions = strictSafetyRestrictions;
    }

    public String displayName() {
        return displayName;
    }

    public boolean isEducationRestrictionsEnabled() {
        return educationRestrictions;
    }

    public boolean isSafetyRestrictionsEnabled() {
        return safetyRestrictions;
    }

    public boolean isStrictSafetyRestrictionsEnabled() {
        return strictSafetyRestrictions;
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

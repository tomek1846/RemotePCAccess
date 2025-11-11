package pl.tomekf1846.remote.common;

import java.util.Objects;

public record ModuleDescriptor(String name, String version, String description) {
    public ModuleDescriptor {
        Objects.requireNonNull(name, "name");
        Objects.requireNonNull(version, "version");
        Objects.requireNonNull(description, "description");
    }
}

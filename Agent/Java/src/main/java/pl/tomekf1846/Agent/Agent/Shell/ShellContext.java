package pl.tomekf1846.Agent.Agent.Shell;

import java.nio.file.Path;
import java.nio.file.Paths;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicReference;

final class ShellContext {
    private static final AtomicReference<Path> WORKING_DIRECTORY = new AtomicReference<>(
            Paths.get(System.getProperty("user.dir", ".")).toAbsolutePath().normalize());

    private ShellContext() {
    }

    static Path workingDirectory() {
        return WORKING_DIRECTORY.get();
    }

    static void workingDirectory(Path path) {
        if (path == null) {
            return;
        }
        WORKING_DIRECTORY.set(path.toAbsolutePath().normalize());
    }

    static Path resolve(String argument) {
        Objects.requireNonNull(argument, "argument");
        Path candidate = Paths.get(argument.trim());
        Path current = WORKING_DIRECTORY.get();
        if (!candidate.isAbsolute() && current != null) {
            candidate = current.resolve(candidate);
        }
        return candidate.toAbsolutePath().normalize();
    }
}

package pl.tomekf1846.remote.common;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.fasterxml.jackson.databind.SerializationFeature;
import com.fasterxml.jackson.databind.exc.MismatchedInputException;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.io.IOException;
import java.io.InputStream;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Objects;

/**
 * Simple loader for JSON configuration files.
 */
public final class ConfigurationLoader {
    private static final Logger LOGGER = LoggerFactory.getLogger(ConfigurationLoader.class);
    private final ObjectMapper mapper;

    public ConfigurationLoader() {
        mapper = new ObjectMapper().enable(SerializationFeature.INDENT_OUTPUT);
    }

    public <T> T load(Path path, Class<T> type) {
        Objects.requireNonNull(path, "path");
        try (InputStream inputStream = Files.newInputStream(path)) {
            return mapper.readValue(inputStream, type);
        } catch (MismatchedInputException mismatch) {
            throw new IllegalStateException("Configuration file " + path + " is invalid", mismatch);
        } catch (IOException ex) {
            throw new IllegalStateException("Unable to read configuration file " + path, ex);
        }
    }

    public <T> void store(Path path, T object) {
        Objects.requireNonNull(path, "path");
        Objects.requireNonNull(object, "object");
        try {
            Files.createDirectories(path.getParent());
            mapper.writeValue(path.toFile(), object);
        } catch (IOException ex) {
            LOGGER.error("Failed to store configuration file {}", path, ex);
            throw new IllegalStateException("Unable to store configuration", ex);
        }
    }
}

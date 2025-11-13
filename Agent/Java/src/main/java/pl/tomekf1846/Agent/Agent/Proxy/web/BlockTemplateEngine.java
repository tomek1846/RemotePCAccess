package pl.tomekf1846.Agent.Agent.Proxy.web;

import org.apache.commons.text.StringSubstitutor;

import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.Map;
import java.util.Objects;

/**
 * Renders block and offline templates using a simple placeholder engine backed by Apache Commons Text.
 * Replacing the previous hand-written renderer makes the output resilient for every placeholder occurrence
 * and mirrors how OpiekunWeb style block pages are generated.
 */
public final class BlockTemplateEngine {
    private final String blockTemplate;
    private final String offlineTemplate;

    public BlockTemplateEngine() {
        this.blockTemplate = loadTemplate("/proxy/block-page.html");
        this.offlineTemplate = loadTemplate("/proxy/offline-page.html");
    }

    public String renderBlockPage(Map<String, ?> values) {
        return render(blockTemplate, values);
    }

    public String renderOfflinePage(Map<String, ?> values) {
        return render(offlineTemplate, values);
    }

    private static String loadTemplate(String resource) {
        Objects.requireNonNull(resource, "resource");
        try (InputStream stream = BlockTemplateEngine.class.getResourceAsStream(resource)) {
            if (stream == null) {
                throw new IllegalStateException("Brak szablonu " + resource);
            }
            return new String(stream.readAllBytes(), StandardCharsets.UTF_8);
        } catch (IOException e) {
            throw new IllegalStateException("Nie udało się odczytać " + resource, e);
        }
    }

    private static String render(String template, Map<String, ?> values) {
        if (template == null) {
            return "";
        }
        StringSubstitutor substitutor = new StringSubstitutor(values);
        substitutor.setVariablePrefix("{{");
        substitutor.setVariableSuffix("}}");
        substitutor.setEnableUndefinedVariableException(false);
        substitutor.setValueDelimiterMatcher(null);
        return substitutor.replace(template);
    }
}

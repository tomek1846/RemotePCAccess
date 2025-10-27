package pl.tomekf1846.Agent.Proxy.web;

import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.Map;
import java.util.Objects;

public final class BlockPageRenderer {
    private final String blockTemplate;
    private final String offlineTemplate;

    public BlockPageRenderer() {
        this.blockTemplate = loadTemplate("/proxy/block-page.html");
        this.offlineTemplate = loadTemplate("/proxy/offline-page.html");
    }

    private static String loadTemplate(String resource) {
        Objects.requireNonNull(resource, "resource");
        try (InputStream stream = BlockPageRenderer.class.getResourceAsStream(resource)) {
            if (stream == null) {
                throw new IllegalStateException("Brak szablonu " + resource);
            }
            return new String(stream.readAllBytes(), StandardCharsets.UTF_8);
        } catch (IOException e) {
            throw new IllegalStateException("Nie udało się odczytać " + resource, e);
        }
    }

    public String renderBlockPage(Map<String, String> values) {
        return render(blockTemplate, values);
    }

    public String renderOfflinePage(Map<String, String> values) {
        return render(offlineTemplate, values);
    }

    @Deprecated
    public String render(Map<String, String> values) {
        return renderBlockPage(values);
    }

    private static String render(String template, Map<String, String> values) {
        String html = template;
        for (Map.Entry<String, String> entry : values.entrySet()) {
            html = html.replace("{{" + entry.getKey() + "}}", entry.getValue());
        }
        return html;
    }
}

package pl.tomekf1846.Agent.Proxy.web;

import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.Map;

public final class BlockPageRenderer {
    private final String template;

    public BlockPageRenderer() {
        this.template = loadTemplate();
    }

    private static String loadTemplate() {
        try (InputStream stream = BlockPageRenderer.class.getResourceAsStream("/proxy/block-page.html")) {
            if (stream == null) {
                throw new IllegalStateException("Brak szablonu block-page.html");
            }
            return new String(stream.readAllBytes(), StandardCharsets.UTF_8);
        } catch (IOException e) {
            throw new IllegalStateException("Nie udało się odczytać block-page.html", e);
        }
    }

    public String render(Map<String, String> values) {
        String html = template;
        for (Map.Entry<String, String> entry : values.entrySet()) {
            html = html.replace("{{" + entry.getKey() + "}}", entry.getValue());
        }
        return html;
    }
}

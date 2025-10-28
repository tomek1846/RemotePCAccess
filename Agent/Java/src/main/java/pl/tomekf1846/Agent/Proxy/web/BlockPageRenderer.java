package pl.tomekf1846.Agent.Proxy.web;

import okhttp3.HttpUrl;
import okhttp3.OkHttpClient;
import okhttp3.Request;
import okhttp3.Response;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.time.Duration;
import java.util.Map;
import java.util.Objects;

public final class BlockPageRenderer {
    private static final HttpUrl BLOCK_PAGE_URL = HttpUrl.parse("http://127.0.0.1:1234/blocked.html");
    private static final Duration CONNECT_TIMEOUT = Duration.ofSeconds(2);
    private static final Duration READ_TIMEOUT = Duration.ofSeconds(5);

    private final OkHttpClient httpClient;
    private final String offlineTemplate;
    private final String fallbackBlockTemplate;
    private volatile String cachedBlockTemplate;

    public BlockPageRenderer() {
        this(new OkHttpClient.Builder()
                .callTimeout(READ_TIMEOUT)
                .connectTimeout(CONNECT_TIMEOUT)
                .readTimeout(READ_TIMEOUT)
                .writeTimeout(CONNECT_TIMEOUT)
                .build());
    }

    BlockPageRenderer(OkHttpClient client) {
        if (BLOCK_PAGE_URL == null) {
            throw new IllegalStateException("Nieprawidłowy adres strony blokady");
        }
        this.httpClient = Objects.requireNonNull(client, "client");
        this.offlineTemplate = loadTemplate("/proxy/offline-page.html");
        this.fallbackBlockTemplate = loadTemplate("/proxy/block-page.html");
        this.cachedBlockTemplate = fallbackBlockTemplate;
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
        String template = loadBlockTemplate();
        return render(template, values);
    }

    public String renderOfflinePage(Map<String, String> values) {
        return render(offlineTemplate, values);
    }

    @Deprecated
    public String render(Map<String, String> values) {
        return renderBlockPage(values);
    }

    private String loadBlockTemplate() {
        try {
            return fetchBlockTemplate();
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się pobrać strony blokady z " + BLOCK_PAGE_URL + ". Używam kopii zapasowej.", e);
            String cached = cachedBlockTemplate;
            if (cached == null || cached.isBlank()) {
                cachedBlockTemplate = fallbackBlockTemplate;
                return fallbackBlockTemplate;
            }
            return cached;
        }
    }

    private String fetchBlockTemplate() throws IOException {
        Request request = new Request.Builder()
                .url(BLOCK_PAGE_URL)
                .get()
                .build();
        try (Response response = httpClient.newCall(request).execute()) {
            if (!response.isSuccessful() || response.body() == null) {
                throw new IOException("HTTP " + response.code());
            }
            String html = response.body().string();
            if (html == null || html.isBlank()) {
                throw new IOException("Pusta odpowiedź ze strony blokady");
            }
            cachedBlockTemplate = html;
            return html;
        }
    }

    private static String render(String template, Map<String, String> values) {
        String html = template;
        for (Map.Entry<String, String> entry : values.entrySet()) {
            html = html.replace("{{" + entry.getKey() + "}}", entry.getValue());
        }
        return html;
    }
}

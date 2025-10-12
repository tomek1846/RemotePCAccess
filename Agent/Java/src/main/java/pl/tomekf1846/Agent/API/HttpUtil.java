package pl.tomekf1846.Agent.API;

import java.io.IOException;
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;

public final class HttpUtil {
    private static final HttpClient CLIENT = HttpClient.newHttpClient();

    public static String get(String url) throws Exception {
        System.out.println("[HTTP] GET " + url);
        HttpRequest req = HttpRequest.newBuilder(URI.create(url))
                .header("User-Agent", "SysInfoJava/1.0")
                .GET()
                .build();
        try {
            HttpResponse<String> response = CLIENT.send(req, HttpResponse.BodyHandlers.ofString());
            return extractBody(url, response);
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            throw e;
        }
    }

    public static String postJson(String url, String json) throws Exception {
        System.out.println("[HTTP] POST " + url + " payload=" + json);
        HttpRequest req = HttpRequest.newBuilder(URI.create(url))
                .header("User-Agent", "SysInfoJava/1.0")
                .header("Content-Type", "application/json")
                .POST(HttpRequest.BodyPublishers.ofString(json))
                .build();
        try {
            HttpResponse<String> response = CLIENT.send(req, HttpResponse.BodyHandlers.ofString());
            return extractBody(url, response);
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            throw e;
        }
    }

    private static String extractBody(String url, HttpResponse<String> response) throws IOException {
        String body = response.body();
        int status = response.statusCode();
        int length = body != null ? body.length() : 0;
        System.out.println("[HTTP] <== " + url + " [" + status + "] (" + length + " bytes)");

        if (status >= 400) {
            String snippet = body == null ? "" : body.substring(0, Math.min(body.length(), 200));
            throw new IOException("HTTP " + status + " returned from " + url + (snippet.isEmpty() ? "" : ": " + snippet));
        }

        return body == null ? "" : body;
    }
}

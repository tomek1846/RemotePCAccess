package pl.tomekf1846;

import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;

public class HttpUtil {
    private static final HttpClient CLIENT = HttpClient.newHttpClient();

    public static String get(String url) throws Exception {
        System.out.println("[HTTP] GET " + url);
        var req = HttpRequest.newBuilder(URI.create(url))
                .header("User-Agent", "SysInfoJava/1.0")
                .GET()
                .build();
        try {
            var response = CLIENT.send(req, HttpResponse.BodyHandlers.ofString());
            String body = response.body();
            System.out.println("[HTTP] <== " + url + " (" + body.length() + " bytes)");
            return body;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            throw e;
        }
    }

    public static String postJson(String url, String json) throws Exception {
        System.out.println("[HTTP] POST " + url + " payload=" + json);
        var req = HttpRequest.newBuilder(URI.create(url))
                .header("User-Agent", "SysInfoJava/1.0")
                .header("Content-Type", "application/json")
                .POST(HttpRequest.BodyPublishers.ofString(json))
                .build();
        try {
            var response = CLIENT.send(req, HttpResponse.BodyHandlers.ofString());
            String body = response.body();
            System.out.println("[HTTP] <== " + url + " (" + body.length() + " bytes)");
            return body;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            throw e;
        }
    }
}

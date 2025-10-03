package pl.tomekf1846;

import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;

public class HttpUtil {
    private static final HttpClient CLIENT = HttpClient.newHttpClient();

    public static String get(String url) throws Exception {
        var req = HttpRequest.newBuilder(URI.create(url))
                .header("User-Agent", "SysInfoJava/1.0")
                .GET()
                .build();
        return CLIENT.send(req, HttpResponse.BodyHandlers.ofString()).body();
    }

    public static String postJson(String url, String json) throws Exception {
        var req = HttpRequest.newBuilder(URI.create(url))
                .header("User-Agent", "SysInfoJava/1.0")
                .header("Content-Type", "application/json")
                .POST(HttpRequest.BodyPublishers.ofString(json))
                .build();
        return CLIENT.send(req, HttpResponse.BodyHandlers.ofString()).body();
    }
}

package pl.tomekf1846.Agent.API;

import java.io.IOException;
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;

public final class HttpUtil {
    private static final Object CLIENT_LOCK = new Object();
    private static volatile HttpClient client = createClient();

    private static HttpClient createClient() {
        return HttpClient.newBuilder()
                .version(HttpClient.Version.HTTP_1_1)
                .followRedirects(HttpClient.Redirect.ALWAYS)
                .build();
    }

    private static HttpClient getClient() {
        HttpClient instance = client;
        if (instance == null) {
            synchronized (CLIENT_LOCK) {
                if (client == null) {
                    client = createClient();
                }
                instance = client;
            }
        }
        return instance;
    }

    private static void resetClient(IOException cause) {
        System.err.println("[HTTP] Resetting client after transport error: " + cause);
        synchronized (CLIENT_LOCK) {
            client = createClient();
        }
    }

    private static <T> HttpResponse<T> sendWithRetry(HttpRequest req, HttpResponse.BodyHandler<T> handler)
            throws Exception {
        IOException lastIoError = null;
        for (int attempt = 0; attempt < 2; attempt++) {
            try {
                return getClient().send(req, handler);
            } catch (IOException e) {
                lastIoError = e;
                resetClient(e);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                throw e;
            }
        }
        throw lastIoError != null ? lastIoError : new IOException("HTTP request failed");
    }

    public static String get(String url) throws Exception {
        System.out.println("[HTTP] GET " + url);
        HttpRequest req = HttpRequest.newBuilder(URI.create(url))
                .header("User-Agent", "RemoteAccesorJava/1.0")
                .GET()
                .build();
        HttpResponse<String> response = sendWithRetry(req, HttpResponse.BodyHandlers.ofString());
        int status = response.statusCode();
        String body = response.body();
        if (status < 200 || status >= 300) {
            throw new IOException("HTTP " + status + " while fetching " + url + ": " + body);
        }
        System.out.println("[HTTP] <== " + url + " (" + body.length() + " bytes)");
        return body;
    }

    public static byte[] getBytes(String url) throws Exception {
        System.out.println("[HTTP] GET (bytes) " + url);
        HttpRequest req = HttpRequest.newBuilder(URI.create(url))
                .header("User-Agent", "RemoteAccesorJava/1.0")
                .GET()
                .build();
        HttpResponse<byte[]> response = sendWithRetry(req, HttpResponse.BodyHandlers.ofByteArray());
        int status = response.statusCode();
        if (status < 200 || status >= 300) {
            throw new IOException("HTTP " + status + " while fetching " + url);
        }
        byte[] body = response.body();
        System.out.println("[HTTP] <== " + url + " (" + body.length + " bytes)");
        return body;
    }

    public static String postJson(String url, String json) throws Exception {
        System.out.println("[HTTP] POST " + url + " payload=" + json);
        HttpRequest req = HttpRequest.newBuilder(URI.create(url))
                .header("User-Agent", "RemoteAccesorJava/1.0")
                .header("Content-Type", "application/json")
                .POST(HttpRequest.BodyPublishers.ofString(json))
                .build();
        HttpResponse<String> response = sendWithRetry(req, HttpResponse.BodyHandlers.ofString());
        String body = response.body();
        System.out.println("[HTTP] <== " + url + " (" + body.length() + " bytes)");
        return body;
    }
}

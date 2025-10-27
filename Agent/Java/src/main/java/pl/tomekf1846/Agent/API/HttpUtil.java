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
        throw lastIoError;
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
        ensureSuccessfulStatus(url, status, body);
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
        ensureSuccessfulStatus(url, status, null);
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
        ensureSuccessfulStatus(url, response.statusCode(), body);
        System.out.println("[HTTP] <== " + url + " (" + body.length() + " bytes)");
        return body;
    }

    private static void ensureSuccessfulStatus(String url, int status, String body) throws HttpRequestException {
        if (status >= 200 && status < 300) {
            return;
        }
        StringBuilder message = new StringBuilder("HTTP ")
                .append(status)
                .append(" while fetching ")
                .append(url);
        if (body != null && !body.isBlank()) {
            message.append(": ").append(body);
        }
        throw new HttpRequestException(status, body, message.toString());
    }

    public static final class HttpRequestException extends IOException {
        private final int statusCode;
        private final String responseBody;

        public HttpRequestException(int statusCode, String responseBody, String message) {
            super(message);
            this.statusCode = statusCode;
            this.responseBody = responseBody;
        }

        public int statusCode() {
            return statusCode;
        }

        public String responseBody() {
            return responseBody;
        }
    }
}

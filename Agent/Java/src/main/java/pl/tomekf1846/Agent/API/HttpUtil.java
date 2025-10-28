package pl.tomekf1846.Agent.API;

import javax.net.ssl.SSLContext;
import javax.net.ssl.SSLEngine;
import javax.net.ssl.SSLParameters;
import javax.net.ssl.TrustManager;
import javax.net.ssl.X509ExtendedTrustManager;
import javax.net.ssl.X509TrustManager;
import java.io.IOException;
import java.net.Socket;
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.security.GeneralSecurityException;
import java.security.SecureRandom;
import java.security.cert.X509Certificate;

public final class HttpUtil {
    private static final Object CLIENT_LOCK = new Object();
    private static volatile HttpClient client = createClient();

    private static final X509TrustManager TRUST_ALL_MANAGER = new TrustAllManager();

    private static HttpClient createClient() {
        return configureInsecure(HttpClient.newBuilder())
                .version(HttpClient.Version.HTTP_1_1)
                .followRedirects(HttpClient.Redirect.ALWAYS)
                .build();
    }

    public static HttpClient.Builder newInsecureBuilder() {
        return configureInsecure(HttpClient.newBuilder());
    }

    private static HttpClient.Builder configureInsecure(HttpClient.Builder builder) {
        try {
            SSLContext context = SSLContext.getInstance("TLS");
            TrustManager[] trustManagers = new TrustManager[]{TRUST_ALL_MANAGER};
            context.init(null, trustManagers, new SecureRandom());
            SSLParameters parameters = new SSLParameters();
            parameters.setEndpointIdentificationAlgorithm(null);
            return builder.sslContext(context)
                    .sslParameters(parameters);
        } catch (GeneralSecurityException e) {
            throw new IllegalStateException("Nie udało się zainicjalizować kontekstu SSL", e);
        }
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

    private static final class TrustAllManager extends X509ExtendedTrustManager {
        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType) {
            // Zaufaj wszystkim klientom.
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType) {
            // Zaufaj wszystkim serwerom.
        }

        @Override
        public X509Certificate[] getAcceptedIssuers() {
            return new X509Certificate[0];
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType, Socket socket) {
            // Zaufaj wszystkim klientom.
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType, Socket socket) {
            // Zaufaj wszystkim serwerom.
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType, SSLEngine engine) {
            // Zaufaj wszystkim klientom.
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType, SSLEngine engine) {
            // Zaufaj wszystkim serwerom.
        }
    }
}

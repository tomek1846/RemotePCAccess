package pl.tomekf1846.Agent.Proxy.tls;

import io.netty.handler.codec.http.HttpHeaders;
import io.netty.handler.codec.http.HttpRequest;
import org.littleshoot.proxy.MitmManager;

import javax.net.ssl.KeyManagerFactory;
import javax.net.ssl.SSLContext;
import javax.net.ssl.SSLEngine;
import javax.net.ssl.SSLSession;
import javax.net.ssl.TrustManager;
import javax.net.ssl.TrustManagerFactory;
import javax.net.ssl.X509ExtendedTrustManager;
import javax.net.ssl.X509TrustManager;
import javax.net.ssl.ExtendedSSLSession;
import javax.net.ssl.SNIHostName;
import javax.net.ssl.SNIServerName;
import java.security.GeneralSecurityException;
import java.security.KeyStore;
import java.security.cert.CertificateException;
import java.security.cert.X509Certificate;
import java.net.Socket;
import java.util.List;
import java.util.Locale;
import java.util.Set;
import java.util.concurrent.ConcurrentHashMap;
import java.util.function.Predicate;
import java.util.Optional;

public final class RemoteAccesorMitmManager implements MitmManager {
    private final SSLContext serverContext;
    private final HostCertificateGenerator certificateGenerator;
    private final char[] password;
    private final Predicate<String> bypassDecider;
    private final Set<String> passthroughHosts = ConcurrentHashMap.newKeySet();
    private final X509ExtendedTrustManager[] trustManagers;
    private final CertificateFailureTracker failureTracker = new CertificateFailureTracker();

    public RemoteAccesorMitmManager(RootCertificateAuthority authority) throws Exception {
        this(authority, host -> false);
    }

    public RemoteAccesorMitmManager(RootCertificateAuthority authority, Predicate<String> bypassDecider) throws Exception {
        this.password = authority.password();
        KeyStore root = authority.loadKeyStore();
        this.certificateGenerator = new HostCertificateGenerator(root, password);
        this.trustManagers = loadDefaultTrustManagers();
        this.serverContext = SSLContext.getInstance("TLS");
        this.serverContext.init(null, trustManagers, null);
        this.bypassDecider = bypassDecider != null ? bypassDecider : host -> false;
    }

    @Override
    public SSLEngine serverSslEngine(String peerHost, int peerPort) {
        SSLEngine engine = serverContext.createSSLEngine(peerHost, peerPort);
        engine.setUseClientMode(true);
        return engine;
    }

    @Override
    public SSLEngine serverSslEngine() {
        SSLEngine engine = serverContext.createSSLEngine();
        engine.setUseClientMode(true);
        return engine;
    }

    @Override
    public SSLEngine clientSslEngineFor(HttpRequest httpRequest, SSLSession serverSslSession) {
        try {
            String host = normalizeHost(extractHost(httpRequest, serverSslSession));
            if (shouldBypassMitm(host)) {
                return null;
            }
            KeyStore hostStore = certificateGenerator.keystoreForHost(host);
            KeyManagerFactory kmf = KeyManagerFactory.getInstance(KeyManagerFactory.getDefaultAlgorithm());
            kmf.init(hostStore, password);
            SSLContext context = SSLContext.getInstance("TLS");
            context.init(kmf.getKeyManagers(), wrapTrustManagersForHost(host), null);
            SSLEngine engine = context.createSSLEngine(host, serverSslSession != null ? serverSslSession.getPeerPort() : 0);
            engine.setUseClientMode(false);
            engine.setNeedClientAuth(false);
            return engine;
        } catch (Exception e) {
            throw new IllegalStateException("Nie udało się wygenerować certyfikatu MITM", e);
        }
    }

    public Optional<CertificateException> consumeCertificateFailure(String host) {
        return Optional.ofNullable(failureTracker.remove(normalizeHost(host)));
    }

    private static String extractHost(HttpRequest request, SSLSession session) {
        if (request != null) {
            HttpHeaders headers = request.headers();
            if (headers != null) {
                String hostHeader = headers.get("Host");
                if (hostHeader != null) {
                    return hostHeader.split(":")[0].trim();
                }
            }
        }
        Optional<String> sniHost = extractSniFromSession(session);
        if (sniHost.isPresent()) {
            return sniHost.get();
        }
        if (session != null && session.getPeerHost() != null) {
            return session.getPeerHost();
        }
        return "unknown-host";
    }

    private static Optional<String> extractSniFromSession(SSLSession session) {
        if (!(session instanceof ExtendedSSLSession extended)) {
            return Optional.empty();
        }
        try {
            List<SNIServerName> names = extended.getRequestedServerNames();
            if (names == null) {
                return Optional.empty();
            }
            for (SNIServerName name : names) {
                if (name instanceof SNIHostName hostName) {
                    String asciiName = hostName.getAsciiName();
                    if (asciiName != null && !asciiName.isBlank()) {
                        return Optional.of(asciiName);
                    }
                }
            }
        } catch (Exception ignored) {
            // Niektóre implementacje JSSE mogą zgłosić wyjątek przy odczycie listy SNI.
        }
        return Optional.empty();
    }

    private static String normalizeHost(String host) {
        if (host == null) {
            return "unknown-host";
        }
        String trimmed = host.trim();
        if (trimmed.startsWith("[") && trimmed.endsWith("]")) {
            return trimmed.substring(1, trimmed.length() - 1);
        }
        return trimmed;
    }

    public void markHostAsPassthrough(String host) {
        if (host == null) {
            return;
        }
        String normalized = normalizeHost(host);
        passthroughHosts.add(normalized.toLowerCase(Locale.ROOT));
        failureTracker.remove(normalized);
    }

    private boolean shouldBypassMitm(String host) {
        if (host == null) {
            return false;
        }
        String normalized = normalizeHost(host).toLowerCase(Locale.ROOT);
        if (passthroughHosts.contains(normalized)) {
            return true;
        }
        if (bypassDecider.test(normalized)) {
            passthroughHosts.add(normalized);
            return true;
        }
        return false;
    }

    private static X509ExtendedTrustManager[] loadDefaultTrustManagers() throws GeneralSecurityException {
        GeneralSecurityException failure = null;
        String[] algorithms = new String[] {
                TrustManagerFactory.getDefaultAlgorithm(),
                "PKIX",
                "SunX509"
        };

        for (String algorithm : algorithms) {
            if (algorithm == null || algorithm.isBlank()) continue;
            try {
                TrustManagerFactory tmf = TrustManagerFactory.getInstance(algorithm);
                tmf.init((KeyStore) null);
                TrustManager[] managers = tmf.getTrustManagers();
                if (managers != null && managers.length > 0) {
                    X509ExtendedTrustManager[] converted = java.util.Arrays.stream(managers)
                            .map(RemoteAccesorMitmManager::toExtended)
                            .filter(java.util.Objects::nonNull)
                            .toArray(X509ExtendedTrustManager[]::new);
                    if (converted.length > 0) {
                        System.out.println("[MITM] using TrustManagers from algorithm: " + algorithm);
                        return converted;
                    }
                }
            } catch (GeneralSecurityException e) {
                failure = e;
            }
        }

        try {
            String javaHome = System.getProperty("java.home");
            if (javaHome != null && !javaHome.isBlank()) {
                java.nio.file.Path cacertsPath = java.nio.file.Path.of(javaHome, "lib", "security", "cacerts");
                if (java.nio.file.Files.exists(cacertsPath)) {
                    try (java.io.InputStream in = java.nio.file.Files.newInputStream(cacertsPath)) {
                        KeyStore ks = KeyStore.getInstance(KeyStore.getDefaultType());
                        try {
                            ks.load(in, "changeit".toCharArray());
                            TrustManagerFactory tmf = TrustManagerFactory.getInstance(TrustManagerFactory.getDefaultAlgorithm());
                            tmf.init(ks);
                            TrustManager[] managers = tmf.getTrustManagers();
                            X509ExtendedTrustManager[] converted = java.util.Arrays.stream(managers)
                                    .map(RemoteAccesorMitmManager::toExtended)
                                    .filter(java.util.Objects::nonNull)
                                    .toArray(X509ExtendedTrustManager[]::new);
                            if (converted.length > 0) {
                                System.out.println("[MITM] using cacerts from JAVA_HOME: " + cacertsPath);
                                return converted;
                            }
                        } catch (Exception ex) {
                            failure = new GeneralSecurityException("Failed to load cacerts: " + ex.getMessage(), ex);
                        }
                    }
                }
            }
        } catch (Exception e) {
            failure = new GeneralSecurityException("Error when attempting to load cacerts: " + e.getMessage(), e);
        }

        System.out.println("[MITM][WARN] Nie znaleziono X509TrustManagerów w systemowych TrustManagerFactory. "
                + "Używam fallbacku TrustAll (niezalecane w produkcji). Napraw truststore / zainstaluj root CA.");
        X509ExtendedTrustManager[] fallback = new X509ExtendedTrustManager[] { new TrustAllExtendedTrustManager() };
        return fallback;
    }

    private TrustManager[] wrapTrustManagersForHost(String host) {
        if (host == null || host.isBlank()) {
            return trustManagers.clone();
        }
        TrustManager[] wrapped = new TrustManager[trustManagers.length];
        for (int i = 0; i < trustManagers.length; i++) {
            wrapped[i] = new RecordingTrustManager(trustManagers[i], host, failureTracker);
        }
        return wrapped;
    }

    private static X509ExtendedTrustManager[] extractX509Managers(TrustManager[] managers) {
        return java.util.Arrays.stream(managers)
                .map(RemoteAccesorMitmManager::toExtended)
                .filter(java.util.Objects::nonNull)
                .toArray(X509ExtendedTrustManager[]::new);
    }

    private static X509ExtendedTrustManager toExtended(TrustManager trustManager) {
        if (trustManager instanceof X509ExtendedTrustManager extended) {
            return extended;
        }
        if (trustManager instanceof X509TrustManager simple) {
            return new DelegatingExtendedTrustManager(simple);
        }
        return null;
    }

    private static final class RecordingTrustManager extends X509ExtendedTrustManager {
        private final X509ExtendedTrustManager delegate;
        private final String host;
        private final CertificateFailureTracker tracker;

        RecordingTrustManager(X509ExtendedTrustManager delegate, String host, CertificateFailureTracker tracker) {
            this.delegate = delegate;
            this.host = host != null ? host.toLowerCase(Locale.ROOT) : null;
            this.tracker = tracker;
        }

        private void recordFailure(CertificateException exception) {
            if (host != null && exception != null) {
                tracker.record(host, exception);
            }
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType, Socket socket) throws CertificateException {
            delegate.checkClientTrusted(chain, authType, socket);
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType, SSLEngine engine)
                throws CertificateException {
            delegate.checkClientTrusted(chain, authType, engine);
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType) throws CertificateException {
            delegate.checkClientTrusted(chain, authType);
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType, Socket socket) throws CertificateException {
            try {
                delegate.checkServerTrusted(chain, authType, socket);
            } catch (CertificateException ex) {
                recordFailure(ex);
                throw ex;
            }
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType, SSLEngine engine)
                throws CertificateException {
            try {
                delegate.checkServerTrusted(chain, authType, engine);
            } catch (CertificateException ex) {
                recordFailure(ex);
                throw ex;
            }
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType) throws CertificateException {
            try {
                delegate.checkServerTrusted(chain, authType);
            } catch (CertificateException ex) {
                recordFailure(ex);
                throw ex;
            }
        }

        @Override
        public X509Certificate[] getAcceptedIssuers() {
            return delegate.getAcceptedIssuers();
        }
    }

    private static final class DelegatingExtendedTrustManager extends X509ExtendedTrustManager {
        private final X509TrustManager delegate;

        DelegatingExtendedTrustManager(X509TrustManager delegate) {
            this.delegate = delegate;
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType, Socket socket) throws CertificateException {
            delegate.checkClientTrusted(chain, authType);
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType, Socket socket) throws CertificateException {
            delegate.checkServerTrusted(chain, authType);
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType, SSLEngine engine)
                throws CertificateException {
            delegate.checkClientTrusted(chain, authType);
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType, SSLEngine engine)
                throws CertificateException {
            delegate.checkServerTrusted(chain, authType);
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType) throws CertificateException {
            delegate.checkClientTrusted(chain, authType);
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType) throws CertificateException {
            delegate.checkServerTrusted(chain, authType);
        }

        @Override
        public X509Certificate[] getAcceptedIssuers() {
            return delegate.getAcceptedIssuers();
        }
    }

    private static final class CertificateFailureTracker {
        private final java.util.concurrent.ConcurrentMap<String, CertificateException> failures = new java.util.concurrent.ConcurrentHashMap<>();

        void record(String host, CertificateException exception) {
            failures.put(host, exception);
        }

        CertificateException remove(String host) {
            if (host == null) {
                return null;
            }
            return failures.remove(host.toLowerCase(Locale.ROOT));
        }
    }

    private static final class TrustAllExtendedTrustManager extends X509ExtendedTrustManager {
        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType) throws CertificateException {
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType) throws CertificateException {
        }

        @Override
        public X509Certificate[] getAcceptedIssuers() {
            return new X509Certificate[0];
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType, Socket socket) throws CertificateException {
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType, Socket socket) throws CertificateException {
        }

        @Override
        public void checkClientTrusted(X509Certificate[] chain, String authType, SSLEngine engine) throws CertificateException {
        }

        @Override
        public void checkServerTrusted(X509Certificate[] chain, String authType, SSLEngine engine) throws CertificateException {
        }
    }
}

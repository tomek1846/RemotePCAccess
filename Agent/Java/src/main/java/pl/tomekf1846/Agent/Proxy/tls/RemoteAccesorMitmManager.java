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
import java.security.GeneralSecurityException;
import java.security.KeyStore;
import java.util.Locale;
import java.util.Set;
import java.util.concurrent.ConcurrentHashMap;
import java.util.function.Predicate;

public final class RemoteAccesorMitmManager implements MitmManager {
    private final SSLContext serverContext;
    private final HostCertificateGenerator certificateGenerator;
    private final char[] password;
    private final Predicate<String> bypassDecider;
    private final Set<String> passthroughHosts = ConcurrentHashMap.newKeySet();
    private final TrustManager[] trustManagers;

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
            String host = extractHost(httpRequest, serverSslSession);
            if (shouldBypassMitm(host)) {
                return null;
            }
            KeyStore hostStore = certificateGenerator.keystoreForHost(host);
            KeyManagerFactory kmf = KeyManagerFactory.getInstance(KeyManagerFactory.getDefaultAlgorithm());
            kmf.init(hostStore, password);
            SSLContext context = SSLContext.getInstance("TLS");
            context.init(kmf.getKeyManagers(), trustManagers, null);
            SSLEngine engine = context.createSSLEngine(host, serverSslSession != null ? serverSslSession.getPeerPort() : 0);
            engine.setUseClientMode(false);
            engine.setNeedClientAuth(false);
            return engine;
        } catch (Exception e) {
            throw new IllegalStateException("Nie udało się wygenerować certyfikatu MITM", e);
        }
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
        if (session != null && session.getPeerHost() != null) {
            return session.getPeerHost();
        }
        return "unknown-host";
    }

    public void markHostAsPassthrough(String host) {
        if (host == null) {
            return;
        }
        passthroughHosts.add(host.toLowerCase(Locale.ROOT));
    }

    private boolean shouldBypassMitm(String host) {
        if (host == null) {
            return false;
        }
        String normalized = host.toLowerCase(Locale.ROOT);
        if (passthroughHosts.contains(normalized)) {
            return true;
        }
        if (bypassDecider.test(normalized)) {
            passthroughHosts.add(normalized);
            return true;
        }
        return false;
    }

    private static TrustManager[] loadDefaultTrustManagers() throws GeneralSecurityException {
        GeneralSecurityException failure = null;
        String[] algorithms = new String[] {
                TrustManagerFactory.getDefaultAlgorithm(),
                "PKIX",
                "SunX509"
        };
        for (String algorithm : algorithms) {
            if (algorithm == null || algorithm.isBlank()) {
                continue;
            }
            try {
                TrustManagerFactory tmf = TrustManagerFactory.getInstance(algorithm);
                tmf.init((KeyStore) null);
                TrustManager[] managers = tmf.getTrustManagers();
                if (managers != null && managers.length > 0) {
                    return managers.clone();
                }
            } catch (GeneralSecurityException e) {
                failure = e;
            }
        }
        throw new GeneralSecurityException("Brak dostępnych TrustManagerów w systemowym magazynie certyfikatów", failure);
    }
}

package pl.tomekf1846.Agent.Proxy.tls;

import com.browserup.bup.mitm.CertificateAndKeySource;
import com.browserup.bup.mitm.TrustSource;
import com.browserup.bup.mitm.manager.ImpersonatingMitmManager;
import io.netty.handler.codec.http.HttpHeaders;
import io.netty.handler.codec.http.HttpRequest;
import org.littleshoot.proxy.MitmManager;
import pl.tomekf1846.Agent.Proxy.mitmca.MitmCertificateAuthority;

import javax.net.ssl.SSLSession;
import javax.net.ssl.SSLEngine;
import java.util.Locale;
import java.util.Set;
import java.util.concurrent.ConcurrentHashMap;
import java.util.function.Predicate;

public final class RemoteAccesorMitmManager implements MitmManager {
    private final MitmManager delegate;
    private final Predicate<String> bypassDecider;
    private final Set<String> passthroughHosts = ConcurrentHashMap.newKeySet();

    public RemoteAccesorMitmManager(MitmCertificateAuthority authority) throws Exception {
        this(authority, host -> false);
    }

    public RemoteAccesorMitmManager(MitmCertificateAuthority authority, Predicate<String> bypassDecider) throws Exception {
        CertificateAndKeySource certificateSource = authority.certificateSource();
        TrustSource trustSource = authority.trustSource();
        this.delegate = ImpersonatingMitmManager.builder()
                .rootCertificateSource(certificateSource)
                .trustSource(trustSource)
                .build();
        this.bypassDecider = bypassDecider != null ? bypassDecider : host -> false;
    }

    @Override
    public SSLEngine serverSslEngine(String peerHost, int peerPort) {
        return delegate.serverSslEngine(peerHost, peerPort);
    }

    @Override
    public SSLEngine serverSslEngine() {
        return delegate.serverSslEngine();
    }

    @Override
    public SSLEngine clientSslEngineFor(HttpRequest httpRequest, SSLSession serverSslSession) {
        String host = extractHost(httpRequest, serverSslSession);
        if (shouldBypassMitm(host)) {
            return null;
        }
        return delegate.clientSslEngineFor(httpRequest, serverSslSession);
    }

    public void markHostAsPassthrough(String host) {
        if (host == null || host.isBlank()) {
            return;
        }
        passthroughHosts.add(host.toLowerCase(Locale.ROOT));
    }

    private boolean shouldBypassMitm(String host) {
        if (host == null || host.isBlank()) {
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

    private static String extractHost(HttpRequest request, SSLSession session) {
        if (request != null) {
            HttpHeaders headers = request.headers();
            if (headers != null) {
                String hostHeader = headers.get("Host");
                if (hostHeader != null) {
                    return hostHeader.split(":")[0].trim();
                }
            }
            String uri = request.getUri();
            if (uri != null && uri.contains("//")) {
                int start = uri.indexOf("//") + 2;
                int end = uri.indexOf('/', start);
                if (end == -1) {
                    end = uri.length();
                }
                String host = uri.substring(start, end);
                if (!host.isBlank()) {
                    return host.split(":")[0];
                }
            }
        }
        if (session != null && session.getPeerHost() != null) {
            return session.getPeerHost();
        }
        return "";
    }
}

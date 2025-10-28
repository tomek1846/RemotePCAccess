package pl.tomekf1846.Agent.Proxy.tls;

import io.netty.handler.codec.http.DefaultFullHttpRequest;
import io.netty.handler.codec.http.HttpMethod;
import io.netty.handler.codec.http.HttpVersion;
import org.bouncycastle.asn1.x500.X500Name;
import org.bouncycastle.cert.X509CertificateHolder;
import org.bouncycastle.cert.jcajce.JcaX509CertificateConverter;
import org.bouncycastle.cert.jcajce.JcaX509v3CertificateBuilder;
import org.bouncycastle.jce.provider.BouncyCastleProvider;
import org.bouncycastle.operator.ContentSigner;
import org.bouncycastle.operator.jcajce.JcaContentSignerBuilder;
import org.junit.jupiter.api.BeforeAll;
import org.junit.jupiter.api.Test;

import javax.net.ssl.SNIHostName;
import javax.net.ssl.SNIServerName;
import javax.net.ssl.SSLParameters;
import javax.net.ssl.SSLSession;
import javax.net.ssl.SSLSessionContext;
import javax.net.ssl.SSLEngine;
import java.math.BigInteger;
import java.security.KeyPair;
import java.security.KeyPairGenerator;
import java.security.KeyStore;
import java.security.Principal;
import java.security.SecureRandom;
import java.security.Security;
import java.security.cert.Certificate;
import java.security.cert.X509Certificate;
import java.time.Instant;
import java.util.Collection;
import java.util.HashSet;
import java.util.List;
import java.util.Set;

import static org.junit.jupiter.api.Assertions.*;

class HostCertificateGeneratorTest {
    private static final char[] PASSWORD = "changeit".toCharArray();

    @BeforeAll
    static void ensureBcProvider() {
        if (Security.getProvider(BouncyCastleProvider.PROVIDER_NAME) == null) {
            Security.addProvider(new BouncyCastleProvider());
        }
    }

    @Test
    void shouldIncludeDnsAndWildcardSubjectAlternativeNames() throws Exception {
        HostCertificateGenerator generator = new HostCertificateGenerator(createRootStore(), PASSWORD);
        KeyStore hostStore = generator.keystoreForHost("login.example.com");
        X509Certificate certificate = certificateFrom(hostStore);

        Collection<List<?>> sanEntries = certificate.getSubjectAlternativeNames();
        assertNotNull(sanEntries, "Subject Alternative Names must be present");
        Set<String> dnsNames = collectValuesOfType(sanEntries, 2);
        assertTrue(dnsNames.contains("login.example.com"));
        assertTrue(dnsNames.contains("*.example.com"));
    }

    @Test
    void shouldIncludeLoopbackAddressesForLocalhostCertificates() throws Exception {
        HostCertificateGenerator generator = new HostCertificateGenerator(createRootStore(), PASSWORD);
        KeyStore hostStore = generator.keystoreForHost("localhost");
        X509Certificate certificate = certificateFrom(hostStore);

        Collection<List<?>> sanEntries = certificate.getSubjectAlternativeNames();
        assertNotNull(sanEntries);
        Set<String> dnsNames = collectValuesOfType(sanEntries, 2);
        Set<String> ipNames = collectValuesOfType(sanEntries, 7);
        assertTrue(dnsNames.contains("localhost"));
        assertTrue(ipNames.contains("127.0.0.1"));
        assertTrue(ipNames.stream().anyMatch(value -> value.equals("::1") || value.equals("0:0:0:0:0:0:0:1")));
    }

    @Test
    void mitmManagerShouldRespectBypassAndConfigureTlsEngines() throws Exception {
        CertificateAuthority authority = new InMemoryAuthority(createRootStore(), PASSWORD);
        RemoteAccesorMitmManager manager = new RemoteAccesorMitmManager(authority, host -> host.equals("bypass.example"));

        DefaultFullHttpRequest bypassRequest = new DefaultFullHttpRequest(HttpVersion.HTTP_1_1, HttpMethod.CONNECT,
                "bypass.example:443");
        SSLEngine bypassEngine = manager.clientSslEngineFor(bypassRequest, mockSession("bypass.example"));
        assertNull(bypassEngine, "Hosts marked as bypassed must not be intercepted");

        DefaultFullHttpRequest normalRequest = new DefaultFullHttpRequest(HttpVersion.HTTP_1_1, HttpMethod.CONNECT,
                "secure.example.com:443");
        SSLEngine engine = manager.clientSslEngineFor(normalRequest, mockSession("secure.example.com"));
        assertNotNull(engine);
        assertFalse(engine.getUseClientMode());
        Set<String> enabledProtocols = new HashSet<>(List.of(engine.getEnabledProtocols()));
        assertTrue(enabledProtocols.contains("TLSv1.2"));
        SSLParameters parameters = engine.getSSLParameters();
        List<SNIServerName> serverNames = parameters.getServerNames();
        assertNotNull(serverNames);
        assertTrue(serverNames.stream()
                .filter(SNIHostName.class::isInstance)
                .map(SNIHostName.class::cast)
                .anyMatch(name -> name.getAsciiName().equalsIgnoreCase("secure.example.com")));

        SSLEngine upstream = manager.serverSslEngine("secure.example.com", 443);
        assertTrue(upstream.getUseClientMode());
        Set<String> upstreamProtocols = new HashSet<>(List.of(upstream.getEnabledProtocols()));
        assertTrue(upstreamProtocols.contains("TLSv1.2"));
        List<SNIServerName> upstreamNames = upstream.getSSLParameters().getServerNames();
        assertNotNull(upstreamNames);
        assertTrue(upstreamNames.stream()
                .filter(SNIHostName.class::isInstance)
                .map(SNIHostName.class::cast)
                .anyMatch(name -> name.getAsciiName().equalsIgnoreCase("secure.example.com")));
    }

    private static X509Certificate certificateFrom(KeyStore store) throws Exception {
        String alias = store.aliases().nextElement();
        return (X509Certificate) store.getCertificate(alias);
    }

    private static Set<String> collectValuesOfType(Collection<List<?>> sanEntries, int type) {
        Set<String> values = new HashSet<>();
        for (List<?> entry : sanEntries) {
            if (entry != null && entry.size() >= 2) {
                Integer tag = (Integer) entry.get(0);
                if (tag != null && tag == type) {
                    Object value = entry.get(1);
                    if (value != null) {
                        values.add(value.toString());
                    }
                }
            }
        }
        return values;
    }

    private static SSLSession mockSession(String host) {
        return new SSLSession() {
            @Override
            public byte[] getId() {
                return new byte[0];
            }

            @Override
            public SSLSessionContext getSessionContext() {
                return null;
            }

            @Override
            public long getCreationTime() {
                return 0;
            }

            @Override
            public long getLastAccessedTime() {
                return 0;
            }

            @Override
            public void invalidate() {
            }

            @Override
            public boolean isValid() {
                return true;
            }

            @Override
            public void putValue(String name, Object value) {
            }

            @Override
            public Object getValue(String name) {
                return null;
            }

            @Override
            public void removeValue(String name) {
            }

            @Override
            public String[] getValueNames() {
                return new String[0];
            }

            @Override
            public Certificate[] getPeerCertificates() {
                return new Certificate[0];
            }

            @Override
            public Certificate[] getLocalCertificates() {
                return new Certificate[0];
            }

            @Override
            public X509Certificate[] getPeerCertificateChain() {
                return new X509Certificate[0];
            }

            @Override
            public Principal getPeerPrincipal() {
                return null;
            }

            @Override
            public Principal getLocalPrincipal() {
                return null;
            }

            @Override
            public String getCipherSuite() {
                return "TLS_AES_128_GCM_SHA256";
            }

            @Override
            public String getProtocol() {
                return "TLSv1.3";
            }

            @Override
            public String getPeerHost() {
                return host;
            }

            @Override
            public int getPeerPort() {
                return 443;
            }

            @Override
            public int getPacketBufferSize() {
                return 0;
            }

            @Override
            public int getApplicationBufferSize() {
                return 0;
            }
        };
    }

    private static KeyStore createRootStore() throws Exception {
        KeyPairGenerator generator = KeyPairGenerator.getInstance("RSA");
        generator.initialize(2048, SecureRandom.getInstanceStrong());
        KeyPair keyPair = generator.generateKeyPair();

        Instant now = Instant.now();
        X500Name subject = new X500Name("CN=RemoteAccesor Test Root, O=Tests");
        JcaX509v3CertificateBuilder builder = new JcaX509v3CertificateBuilder(
                subject,
                new BigInteger(64, new SecureRandom()),
                java.util.Date.from(now.minusSeconds(60)),
                java.util.Date.from(now.plusSeconds(3600)),
                subject,
                keyPair.getPublic());
        builder.addExtension(org.bouncycastle.asn1.x509.Extension.basicConstraints, true,
                new org.bouncycastle.asn1.x509.BasicConstraints(true));
        builder.addExtension(org.bouncycastle.asn1.x509.Extension.keyUsage, true,
                new org.bouncycastle.asn1.x509.KeyUsage(
                        org.bouncycastle.asn1.x509.KeyUsage.keyCertSign
                                | org.bouncycastle.asn1.x509.KeyUsage.cRLSign));

        ContentSigner signer = new JcaContentSignerBuilder("SHA256withRSA")
                .setProvider(BouncyCastleProvider.PROVIDER_NAME)
                .build(keyPair.getPrivate());
        X509CertificateHolder holder = builder.build(signer);
        X509Certificate certificate = new JcaX509CertificateConverter()
                .setProvider(BouncyCastleProvider.PROVIDER_NAME)
                .getCertificate(holder);

        KeyStore root = KeyStore.getInstance("PKCS12");
        root.load(null, null);
        root.setKeyEntry("alias", keyPair.getPrivate(), PASSWORD, new Certificate[] { certificate });
        return root;
    }

    private record InMemoryAuthority(KeyStore root, char[] password) implements CertificateAuthority {
        @Override
        public KeyStore loadKeyStore() {
            return root;
        }

        @Override
        public char[] password() {
            return password.clone();
        }
    }
}

package pl.tomekf1846.Agent.Proxy.tls;

import org.bouncycastle.asn1.x500.X500Name;
import org.bouncycastle.cert.X509CertificateHolder;
import org.bouncycastle.cert.jcajce.JcaX509CertificateConverter;
import org.bouncycastle.cert.jcajce.JcaX509v3CertificateBuilder;
import org.bouncycastle.jce.provider.BouncyCastleProvider;
import org.bouncycastle.operator.ContentSigner;
import org.bouncycastle.operator.jcajce.JcaContentSignerBuilder;
import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.io.IOException;
import java.io.OutputStreamWriter;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.security.KeyPair;
import java.security.KeyPairGenerator;
import java.security.KeyStore;
import java.security.PrivateKey;
import java.security.SecureRandom;
import java.security.Security;
import java.security.cert.X509Certificate;
import java.time.Instant;
import java.time.temporal.ChronoUnit;
import java.util.Date;

public final class RootCertificateAuthority {
    private static final char[] STORE_PASSWORD = "RemoteAccesorCA".toCharArray();
    private static final String KEY_ALIAS = "remoteaccesor-root";
    private final Path tlsDir;
    private final Path keyStorePath;
    private final Path certPath;
    private final Path installFlag;

    static {
        if (Security.getProvider(BouncyCastleProvider.PROVIDER_NAME) == null) {
            Security.addProvider(new BouncyCastleProvider());
        }
    }

    public RootCertificateAuthority() throws IOException {
        this.tlsDir = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveConfigDir(), "TLS");
        this.keyStorePath = tlsDir.resolve("remoteaccesor-root.p12");
        this.certPath = tlsDir.resolve("remoteaccesor-root.pem");
        this.installFlag = tlsDir.resolve("root-installed.flag");
        ensureGenerated();
        installToTrustedRootIfNeeded();
    }

    public KeyStore loadKeyStore() throws Exception {
        KeyStore ks = KeyStore.getInstance("PKCS12");
        try (var in = Files.newInputStream(keyStorePath)) {
            ks.load(in, STORE_PASSWORD);
        }
        return ks;
    }

    public char[] password() {
        return STORE_PASSWORD.clone();
    }

    private void ensureGenerated() throws IOException {
        if (Files.exists(keyStorePath) && Files.exists(certPath)) {
            return;
        }
        try {
            KeyPairGenerator generator = KeyPairGenerator.getInstance("RSA");
            generator.initialize(4096, SecureRandom.getInstanceStrong());
            KeyPair keyPair = generator.generateKeyPair();
            X500Name subject = new X500Name("CN=RemoteAccesor Root CA, O=RemoteAccesor, C=PL");

            var now = java.time.ZonedDateTime.now();
            Date notBefore = Date.from(now.minusDays(1).toInstant());
            Date notAfter = Date.from(now.plusYears(10).toInstant());

            JcaX509v3CertificateBuilder builder = new JcaX509v3CertificateBuilder(
                    subject,
                    new java.math.BigInteger(64, new SecureRandom()),
                    notBefore,
                    notAfter,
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

            storeKeyStore(keyPair.getPrivate(), certificate);
            storePem(certificate);
            AgentLogger.log(LogCategory.INFO, "Wygenerowano nowy root CA w " + tlsDir);
        } catch (Exception e) {
            throw new IOException("Nie udało się wygenerować Root CA", e);
        }
    }


    private void storeKeyStore(PrivateKey privateKey, X509Certificate certificate) throws Exception {
        KeyStore keyStore = KeyStore.getInstance("PKCS12");
        keyStore.load(null, null);
        keyStore.setKeyEntry(KEY_ALIAS, privateKey, STORE_PASSWORD, new java.security.cert.Certificate[] { certificate });
        try (var out = Files.newOutputStream(keyStorePath)) {
            keyStore.store(out, STORE_PASSWORD);
        }
    }

    private void storePem(X509Certificate certificate) throws Exception {
        try (var writer = new OutputStreamWriter(Files.newOutputStream(certPath), StandardCharsets.US_ASCII);
                var pem = new org.bouncycastle.openssl.jcajce.JcaPEMWriter(writer)) {
            pem.writeObject(certificate);
        }
    }

    private void installToTrustedRootIfNeeded() {
        if (!isWindows() || Files.exists(installFlag)) {
            return;
        }
        try {
            Process process = new ProcessBuilder("certutil", "-addstore", "-f", "ROOT", certPath.toString())
                    .redirectErrorStream(true)
                    .start();
            int exitCode = process.waitFor();
            if (exitCode == 0) {
                Files.writeString(installFlag, "installed" + System.lineSeparator());
                AgentLogger.log(LogCategory.INFO, "Zainstalowano certyfikat Root CA w magazynie systemowym");
            } else {
                AgentLogger.log(LogCategory.ERROR,
                        "certutil zwrócił kod " + exitCode + ". Użytkownik musi ręcznie zainstalować certyfikat: " + certPath);
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Nie udało się zainstalować Root CA automatycznie. Zainstaluj ręcznie: " + certPath + " błąd: "
                            + e.getMessage(),
                    e);
        }
    }

    private static boolean isWindows() {
        return System.getProperty("os.name", "").toLowerCase().contains("win");
    }
}

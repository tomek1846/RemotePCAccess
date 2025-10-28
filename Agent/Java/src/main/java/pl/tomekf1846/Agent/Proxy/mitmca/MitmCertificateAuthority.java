package pl.tomekf1846.Agent.Proxy.mitmca;

import com.browserup.bup.mitm.CertificateAndKeySource;
import com.browserup.bup.mitm.KeyStoreFileCertificateSource;
import com.browserup.bup.mitm.TrustSource;
import com.browserup.bup.mitm.tools.BouncyCastleSecurityProviderTool;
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
import java.security.KeyStoreException;
import java.security.PrivateKey;
import java.security.SecureRandom;
import java.security.Security;
import java.security.cert.Certificate;
import java.security.cert.X509Certificate;
import java.time.ZonedDateTime;
import java.util.Date;
import java.util.Enumeration;

public final class MitmCertificateAuthority {
    private static final char[] STORE_PASSWORD = "RemoteAccesorCA".toCharArray();
    private static final String KEY_ALIAS = "remoteaccesor-root";
    private static final String KEYSTORE_TYPE = "PKCS12";

    private final Path tlsDir;
    private final Path keyStorePath;
    private final Path certificatePath;
    private final Path installFlag;

    static {
        if (Security.getProvider(BouncyCastleProvider.PROVIDER_NAME) == null) {
            Security.addProvider(new BouncyCastleProvider());
        }
    }

    public MitmCertificateAuthority() throws IOException {
        this.tlsDir = AgentDirectories.ensureSubDirectory(AgentDirectories.resolveConfigDir(), "TLS");
        this.keyStorePath = tlsDir.resolve("remoteaccesor-root.p12");
        this.certificatePath = tlsDir.resolve("remoteaccesor-root.crt");
        this.installFlag = tlsDir.resolve("root-installed.flag");
        ensureGenerated();
        installToTrustedRootIfNeeded();
    }

    public Path keyStoreFile() {
        return keyStorePath;
    }

    public Path certificateFile() {
        return certificatePath;
    }

    public char[] password() {
        return STORE_PASSWORD.clone();
    }

    public String privateKeyAlias() {
        return KEY_ALIAS;
    }

    public CertificateAndKeySource certificateSource() {
        return new KeyStoreFileCertificateSource(KEYSTORE_TYPE, keyStorePath.toFile(), KEY_ALIAS,
                new String(STORE_PASSWORD))
                .certificateTool(new BouncyCastleSecurityProviderTool());
    }

    public TrustSource trustSource() {
        return TrustSource.defaultTrustSource();
    }

    public KeyStore loadKeyStore() throws Exception {
        KeyStore keyStore = KeyStore.getInstance(KEYSTORE_TYPE);
        try (var in = Files.newInputStream(keyStorePath)) {
            keyStore.load(in, STORE_PASSWORD);
        }
        return keyStore;
    }

    private void ensureGenerated() throws IOException {
        boolean regenerate = true;
        if (Files.exists(keyStorePath) && Files.exists(certificatePath)) {
            try {
                if (isExistingRootValid()) {
                    regenerate = false;
                } else {
                    AgentLogger.log(LogCategory.WARNING,
                            "Istniejący certyfikat Root CA jest nieprawidłowy. Generuję nowy.");
                }
            } catch (Exception e) {
                AgentLogger.log(LogCategory.WARNING,
                        "Nie udało się zweryfikować istniejącego Root CA. Generuję nowy.", e);
            }
        }

        if (!regenerate) {
            return;
        }

        try {
            Files.deleteIfExists(keyStorePath);
            Files.deleteIfExists(certificatePath);
            Files.deleteIfExists(installFlag);

            KeyPairGenerator generator = KeyPairGenerator.getInstance("RSA");
            generator.initialize(4096, SecureRandom.getInstanceStrong());
            KeyPair keyPair = generator.generateKeyPair();
            X500Name subject = new X500Name("CN=RemoteAccesor Root CA, O=RemoteAccesor, C=PL");

            ZonedDateTime now = ZonedDateTime.now();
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
            storeCertificate(certificate);
            AgentLogger.log(LogCategory.INFO, "Wygenerowano nowy root CA w " + tlsDir);
        } catch (Exception e) {
            throw new IOException("Nie udało się wygenerować Root CA", e);
        }
    }

    private boolean isExistingRootValid() throws Exception {
        KeyStore keyStore = KeyStore.getInstance(KEYSTORE_TYPE);
        try (var in = Files.newInputStream(keyStorePath)) {
            keyStore.load(in, STORE_PASSWORD);
        }

        String alias = null;
        Enumeration<String> aliases = keyStore.aliases();
        while (aliases.hasMoreElements()) {
            String candidate = aliases.nextElement();
            if (keyStore.isKeyEntry(candidate)) {
                alias = candidate;
                break;
            }
        }
        if (alias == null) {
            return false;
        }

        Certificate certificate = keyStore.getCertificate(alias);
        if (!(certificate instanceof X509Certificate x509Certificate)) {
            return false;
        }

        x509Certificate.checkValidity();
        if (!x509Certificate.getSubjectX500Principal().equals(x509Certificate.getIssuerX500Principal())) {
            return false;
        }
        if (x509Certificate.getBasicConstraints() < 0) {
            return false;
        }
        boolean[] keyUsage = x509Certificate.getKeyUsage();
        if (keyUsage != null) {
            boolean keyCertSign = keyUsage.length > 5 && keyUsage[5];
            boolean crlSign = keyUsage.length > 6 && keyUsage[6];
            if (!keyCertSign || !crlSign) {
                return false;
            }
        }

        Certificate[] chain = keyStore.getCertificateChain(alias);
        if (chain != null) {
            for (Certificate cert : chain) {
                if (!(cert instanceof X509Certificate)) {
                    throw new KeyStoreException("Łańcuch root CA zawiera nieobsługiwany certyfikat");
                }
            }
        }
        return true;
    }

    private void storeKeyStore(PrivateKey privateKey, X509Certificate certificate) throws Exception {
        KeyStore keyStore = KeyStore.getInstance(KEYSTORE_TYPE);
        keyStore.load(null, null);
        keyStore.setKeyEntry(KEY_ALIAS, privateKey, STORE_PASSWORD, new Certificate[] { certificate });
        try (var out = Files.newOutputStream(keyStorePath)) {
            keyStore.store(out, STORE_PASSWORD);
        }
    }

    private void storeCertificate(X509Certificate certificate) throws Exception {
        try (var writer = new OutputStreamWriter(Files.newOutputStream(certificatePath), StandardCharsets.US_ASCII);
                var pem = new org.bouncycastle.openssl.jcajce.JcaPEMWriter(writer)) {
            pem.writeObject(certificate);
        }
    }

    private void installToTrustedRootIfNeeded() {
        if (!isWindows() || Files.exists(installFlag)) {
            return;
        }
        try {
            Process process = new ProcessBuilder("certutil", "-addstore", "-f", "ROOT", certificatePath.toString())
                    .redirectErrorStream(true)
                    .start();
            int exitCode = process.waitFor();
            if (exitCode == 0) {
                Files.writeString(installFlag, "installed" + System.lineSeparator());
                AgentLogger.log(LogCategory.INFO, "Zainstalowano certyfikat Root CA w magazynie systemowym");
            } else {
                AgentLogger.log(LogCategory.ERROR,
                        "certutil zwrócił kod " + exitCode + ". Użytkownik musi ręcznie zainstalować certyfikat: "
                                + certificatePath);
            }
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Nie udało się zainstalować Root CA automatycznie. Zainstaluj ręcznie: " + certificatePath
                            + " błąd: " + e.getMessage(),
                    e);
        }
    }

    private static boolean isWindows() {
        return System.getProperty("os.name", "").toLowerCase().contains("win");
    }
}

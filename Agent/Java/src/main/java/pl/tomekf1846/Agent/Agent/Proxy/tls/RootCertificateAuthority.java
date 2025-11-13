package pl.tomekf1846.Agent.Agent.Proxy.tls;

import org.bouncycastle.asn1.x500.X500Name;
import org.bouncycastle.cert.X509CertificateHolder;
import org.bouncycastle.cert.jcajce.JcaX509CertificateConverter;
import org.bouncycastle.cert.jcajce.JcaX509ExtensionUtils;
import org.bouncycastle.cert.jcajce.JcaX509v3CertificateBuilder;
import org.bouncycastle.jce.provider.BouncyCastleProvider;
import org.bouncycastle.operator.ContentSigner;
import org.bouncycastle.operator.jcajce.JcaContentSignerBuilder;
import pl.tomekf1846.Agent.AgentDirectories;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.io.IOException;
import java.io.InputStream;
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
import java.security.cert.CertificateFactory;
import java.security.cert.X509Certificate;
import java.util.Date;
import java.util.Enumeration;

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
        boolean regenerate = true;
        if (Files.exists(keyStorePath) && Files.exists(certPath)) {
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
            Files.deleteIfExists(certPath);
            Files.deleteIfExists(installFlag);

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
            JcaX509ExtensionUtils extensionUtils = new JcaX509ExtensionUtils();
            builder.addExtension(org.bouncycastle.asn1.x509.Extension.subjectKeyIdentifier, false,
                    extensionUtils.createSubjectKeyIdentifier(keyPair.getPublic()));
            builder.addExtension(org.bouncycastle.asn1.x509.Extension.authorityKeyIdentifier, false,
                    extensionUtils.createAuthorityKeyIdentifier(keyPair.getPublic()));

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


    private boolean isExistingRootValid() throws Exception {
        KeyStore keyStore = KeyStore.getInstance("PKCS12");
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
        X509Certificate certificate;
        try {
            certificate = readCertificate();
        } catch (Exception e) {
            AgentLogger.log(LogCategory.ERROR,
                    "Nie udało się odczytać certyfikatu Root CA do instalacji: " + e.getMessage(), e);
            return;
        }
        if (certificate == null) {
            AgentLogger.log(LogCategory.ERROR,
                    "Certyfikat Root CA nie został wygenerowany. Nie można zainstalować w zaufanych głównych.");
            return;
        }

        if (installUsingWindowsKeystore(certificate)) {
            markInstalled();
            return;
        }

        try {
            if (installUsingCertutil()) {
                markInstalled();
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

    private boolean installUsingWindowsKeystore(X509Certificate certificate) {
        try {
            KeyStore windowsRoot = KeyStore.getInstance("Windows-ROOT");
            windowsRoot.load(null, null);

            if (windowsRoot.containsAlias(KEY_ALIAS)) {
                Certificate existing = windowsRoot.getCertificate(KEY_ALIAS);
                if (existing instanceof X509Certificate existingX509
                        && existingX509.getSerialNumber().equals(certificate.getSerialNumber())) {
                    AgentLogger.log(LogCategory.INFO, "Certyfikat Root CA jest już zainstalowany w Windows-ROOT");
                    return true;
                }
                windowsRoot.deleteEntry(KEY_ALIAS);
            }

            windowsRoot.setCertificateEntry(KEY_ALIAS, certificate);
            AgentLogger.log(LogCategory.INFO,
                    "Zainstalowano certyfikat Root CA korzystając z magazynu Windows-ROOT");
            return true;
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się zainstalować Root CA przez Windows-ROOT: " + e.getMessage(), e);
            return false;
        }
    }

    private boolean installUsingCertutil() throws IOException, InterruptedException {
        Process process = new ProcessBuilder("certutil", "-addstore", "-f", "ROOT", certPath.toString())
                .redirectErrorStream(true)
                .start();
        String output;
        try (InputStream stream = process.getInputStream()) {
            output = new String(stream.readAllBytes(), StandardCharsets.UTF_8);
        }
        int exitCode = process.waitFor();
        if (exitCode == 0) {
            AgentLogger.log(LogCategory.INFO, "Zainstalowano certyfikat Root CA przy pomocy certutil");
            return true;
        }
        AgentLogger.log(LogCategory.ERROR,
                "certutil zwrócił kod " + exitCode + ". Użytkownik musi ręcznie zainstalować certyfikat: "
                        + certPath + ". Wyjście: " + output.trim());
        return false;
    }

    private void markInstalled() {
        try {
            Files.writeString(installFlag, "installed" + System.lineSeparator());
        } catch (IOException e) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie udało się zapisać informacji o instalacji Root CA: " + e.getMessage(), e);
        }
    }

    private X509Certificate readCertificate() throws Exception {
        CertificateFactory factory = CertificateFactory.getInstance("X.509");
        try (InputStream in = Files.newInputStream(certPath)) {
            Certificate certificate = factory.generateCertificate(in);
            if (certificate instanceof X509Certificate x509) {
                return x509;
            }
        }
        return null;
    }
}

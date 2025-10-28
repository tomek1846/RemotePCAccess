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
import java.security.KeyStoreException;
import java.security.PrivateKey;
import java.security.SecureRandom;
import java.security.Security;
import java.security.cert.Certificate;
import java.security.cert.X509Certificate;
import java.util.ArrayList;
import java.util.Date;
import java.util.Enumeration;
import java.util.List;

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

        boolean installed = tryInstallWithCertutil(false)
                || tryInstallWithCertutil(true)
                || tryInstallWithPowerShell();

        if (installed) {
            try {
                Files.writeString(installFlag, "installed" + System.lineSeparator());
            } catch (IOException e) {
                AgentLogger.log(LogCategory.WARNING,
                        "Nie udało się zapisać flagi instalacji Root CA: " + e.getMessage(), e);
            }
        } else {
            AgentLogger.log(LogCategory.ERROR,
                    "Nie udało się automatycznie zainstalować certyfikatu Root CA. Zainstaluj ręcznie: " + certPath);
        }
    }

    private boolean tryInstallWithCertutil(boolean userStore) {
        List<String> command = new ArrayList<>();
        command.add("certutil");
        if (userStore) {
            command.add("-user");
        }
        command.add("-addstore");
        command.add("-f");
        command.add("Root");
        command.add(certPath.toString());

        String target = userStore ? "(CurrentUser)" : "(LocalMachine)";
        String failureMessage = "certutil " + target + " zakończył się niepowodzeniem";
        return runInstallationCommand(command,
                "Zainstalowano certyfikat Root CA w magazynie " + (userStore ? "bieżącego użytkownika" : "komputerowym"),
                failureMessage);
    }

    private boolean tryInstallWithPowerShell() {
        String escapedPath = certPath.toString().replace("'", "''");
        String psCommand = "Try { Import-Certificate -FilePath '" + escapedPath
                + "' -CertStoreLocation Cert:/CurrentUser/Root -ErrorAction Stop; exit 0 } Catch { exit 1 }";
        List<String> command = List.of(
                "powershell",
                "-NoProfile",
                "-ExecutionPolicy",
                "Bypass",
                "-Command",
                psCommand);
        return runInstallationCommand(command,
                "Zainstalowano certyfikat Root CA w magazynie bieżącego użytkownika przy użyciu PowerShell",
                "Import-Certificate zakończył się niepowodzeniem");
    }

    private boolean runInstallationCommand(List<String> command, String successMessage, String failureMessage) {
        ProcessBuilder builder = new ProcessBuilder(command);
        builder.redirectErrorStream(true);
        try {
            Process process = builder.start();
            byte[] outputBytes = process.getInputStream().readAllBytes();
            int exitCode = process.waitFor();
            String output = new String(outputBytes, StandardCharsets.UTF_8).trim();
            if (exitCode == 0) {
                AgentLogger.log(LogCategory.INFO, successMessage);
                if (!output.isEmpty()) {
                    AgentLogger.log(LogCategory.INFO, output);
                }
                return true;
            }
            AgentLogger.log(LogCategory.WARNING, failureMessage + " (kod: " + exitCode + ")" + (!output.isEmpty()
                    ? ". Wyjście: " + output
                    : ""));
        } catch (Exception e) {
            AgentLogger.log(LogCategory.WARNING, failureMessage + ": " + e.getMessage(), e);
        }
        return false;
    }

    private static boolean isWindows() {
        return System.getProperty("os.name", "").toLowerCase().contains("win");
    }
}

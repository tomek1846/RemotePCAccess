package pl.tomekf1846.Agent.Agent.Proxy.tls;

import org.bouncycastle.asn1.ASN1Encodable;
import org.bouncycastle.asn1.ASN1EncodableVector;
import org.bouncycastle.asn1.DERSequence;
import org.bouncycastle.asn1.x500.X500Name;
import org.bouncycastle.asn1.x509.Extension;
import org.bouncycastle.asn1.x509.GeneralName;
import org.bouncycastle.asn1.x509.GeneralNames;
import org.bouncycastle.asn1.x509.KeyPurposeId;
import org.bouncycastle.asn1.x509.KeyUsage;
import com.google.common.net.InetAddresses;
import org.bouncycastle.cert.X509CertificateHolder;
import org.bouncycastle.cert.jcajce.JcaX509CertificateConverter;
import org.bouncycastle.cert.jcajce.JcaX509ExtensionUtils;
import org.bouncycastle.cert.jcajce.JcaX509v3CertificateBuilder;
import org.bouncycastle.jce.provider.BouncyCastleProvider;
import org.bouncycastle.operator.ContentSigner;
import org.bouncycastle.operator.jcajce.JcaContentSignerBuilder;
import pl.tomekf1846.Agent.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Agent.Logging.LogCategory;

import java.math.BigInteger;
import java.net.IDN;
import java.security.KeyPair;
import java.security.KeyPairGenerator;
import java.security.KeyStore;
import java.security.KeyStoreException;
import java.security.NoSuchAlgorithmException;
import java.security.PrivateKey;
import java.security.SecureRandom;
import java.security.Security;
import java.security.cert.Certificate;
import java.security.cert.X509Certificate;
import java.time.Instant;
import java.time.temporal.ChronoUnit;
import java.util.Date;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.atomic.AtomicBoolean;

public final class HostCertificateGenerator {
    static {
        if (Security.getProvider(BouncyCastleProvider.PROVIDER_NAME) == null) {
            Security.addProvider(new BouncyCastleProvider());
        }
    }

    private final PrivateKey issuerKey;
    private final X509Certificate issuerCertificate;
    private final char[] password;
    private final Certificate[] issuerChain;
    private final Map<String, KeyStore> cache = new ConcurrentHashMap<>();
    private final AtomicBoolean fallbackLogged = new AtomicBoolean();
    private final JcaX509ExtensionUtils extensionUtils;

    public HostCertificateGenerator(KeyStore rootStore, char[] password) throws Exception {
        this.password = password.clone();
        String alias = null;
        var aliases = rootStore.aliases();
        while (aliases.hasMoreElements()) {
            String candidate = aliases.nextElement();
            if (rootStore.isKeyEntry(candidate)) {
                alias = candidate;
                break;
            }
        }
        if (alias == null) {
            throw new IllegalStateException("Brak klucza prywatnego w magazynie Root CA");
        }
        this.issuerKey = (PrivateKey) rootStore.getKey(alias, password);
        if (issuerKey == null) {
            throw new IllegalStateException("Nie udało się odczytać klucza prywatnego Root CA");
        }
        Certificate[] chain = rootStore.getCertificateChain(alias);
        if (chain == null || chain.length == 0) {
            chain = new Certificate[] { rootStore.getCertificate(alias) };
        }
        this.issuerChain = chain.clone();
        this.issuerCertificate = (X509Certificate) issuerChain[0];
        try {
            this.extensionUtils = new JcaX509ExtensionUtils();
        } catch (NoSuchAlgorithmException e) {
            throw new IllegalStateException("Brak wsparcia dla wymaganych algorytmów kryptograficznych", e);
        }
    }

    public KeyStore keystoreForHost(String host) {
        String normalized = normalizeHost(host);
        String cacheKey = normalized.toLowerCase(Locale.ROOT);
        return cache.computeIfAbsent(cacheKey, h -> {
            try {
                return createKeyStoreForHost(normalized);
            } catch (Exception e) {
                throw new RuntimeException(e);
            }
        });
    }

    private KeyStore createKeyStoreForHost(String host) throws Exception {
        SecureRandom strongRandom = SecureRandom.getInstanceStrong();
        KeyPairGenerator generator = KeyPairGenerator.getInstance("RSA");
        generator.initialize(2048, strongRandom);
        KeyPair keyPair = generator.generateKeyPair();
        Instant now = Instant.now();
        Date notBefore = Date.from(now.minus(1, ChronoUnit.DAYS));
        Date notAfter = Date.from(now.plus(825, ChronoUnit.DAYS));
        X500Name subject = new X500Name("CN=" + host);
        X500Name issuer = new X500Name(issuerCertificate.getSubjectX500Principal().getName());
        BigInteger serial = new BigInteger(160, strongRandom);

        JcaX509v3CertificateBuilder builder = new JcaX509v3CertificateBuilder(
                issuer,
                serial,
                notBefore,
                notAfter,
                subject,
                keyPair.getPublic());

        GeneralNames subjectAlt = buildSubjectAlternativeNames(host);
        if (subjectAlt != null) {
            builder.addExtension(Extension.subjectAlternativeName, false, subjectAlt);
        }
        builder.addExtension(Extension.basicConstraints, false, new org.bouncycastle.asn1.x509.BasicConstraints(false));
        builder.addExtension(Extension.keyUsage, true,
                new KeyUsage(KeyUsage.digitalSignature | KeyUsage.keyEncipherment));
        builder.addExtension(Extension.extendedKeyUsage, false,
                new DERSequence(new ASN1Encodable[] {
                        KeyPurposeId.id_kp_serverAuth,
                        KeyPurposeId.id_kp_clientAuth
                }));
        builder.addExtension(Extension.subjectKeyIdentifier, false,
                extensionUtils.createSubjectKeyIdentifier(keyPair.getPublic()));
        builder.addExtension(Extension.authorityKeyIdentifier, false,
                extensionUtils.createAuthorityKeyIdentifier(issuerCertificate));

        ContentSigner signer = new JcaContentSignerBuilder("SHA256withRSA")
                .setProvider(BouncyCastleProvider.PROVIDER_NAME)
                .build(issuerKey);
        X509CertificateHolder holder = builder.build(signer);
        X509Certificate certificate = new JcaX509CertificateConverter()
                .setProvider(BouncyCastleProvider.PROVIDER_NAME)
                .getCertificate(holder);
        certificate.verify(issuerCertificate.getPublicKey());

        Certificate[] chain = buildCertificateChain(certificate);
        try {
            return initializeKeyStore(null, keyPair.getPrivate(), chain);
        } catch (KeyStoreException primaryError) {
            if (fallbackLogged.compareAndSet(false, true)) {
                AgentLogger.log(LogCategory.WARNING,
                        "Domyślny magazyn PKCS12 odrzucił łańcuch certyfikatów MITM. Przełączam na implementację BouncyCastle. "
                                + primaryError.getMessage());
            }
            try {
                return initializeKeyStore(BouncyCastleProvider.PROVIDER_NAME, keyPair.getPrivate(), chain);
            } catch (KeyStoreException secondaryError) {
                primaryError.addSuppressed(secondaryError);
                throw primaryError;
            }
        }
    }

    private Certificate[] buildCertificateChain(X509Certificate certificate) {
        Certificate[] chain = new Certificate[issuerChain.length + 1];
        chain[0] = certificate;
        System.arraycopy(issuerChain, 0, chain, 1, issuerChain.length);
        return chain;
    }

    private KeyStore initializeKeyStore(String provider, PrivateKey privateKey, Certificate[] chain) throws Exception {
        KeyStore keyStore = provider != null ? KeyStore.getInstance("PKCS12", provider) : KeyStore.getInstance("PKCS12");
        keyStore.load(null, null);
        keyStore.setKeyEntry("alias", privateKey, password, chain);
        return keyStore;
    }

    private String normalizeHost(String host) {
        if (host == null) {
            return "unknown-host";
        }
        String trimmed = host.trim();
        if (trimmed.startsWith("[") && trimmed.endsWith("]")) {
            return trimmed.substring(1, trimmed.length() - 1);
        }
        return trimmed;
    }

    private GeneralNames buildSubjectAlternativeNames(String host) {
        if (host == null || host.isBlank()) {
            return null;
        }
        ASN1EncodableVector names = new ASN1EncodableVector();
        addSubjectAlternativeName(names, host);
        if (!isIpAddress(host)) {
            String asciiHost = IDN.toASCII(host, IDN.ALLOW_UNASSIGNED);
            if (!asciiHost.equalsIgnoreCase(host)) {
                addSubjectAlternativeName(names, asciiHost);
            }
        }
        if (names.size() == 0) {
            return null;
        }
        return GeneralNames.getInstance(new DERSequence(names));
    }

    private void addSubjectAlternativeName(ASN1EncodableVector names, String value) {
        if (value == null || value.isBlank()) {
            return;
        }
        String normalized = value.trim();
        if (normalized.isEmpty()) {
            return;
        }
        ASN1Encodable generalName = isIpAddress(normalized)
                ? new GeneralName(GeneralName.iPAddress, normalized)
                : new GeneralName(GeneralName.dNSName, normalized.toLowerCase(Locale.ROOT));
        names.add(generalName);
    }

    private boolean isIpAddress(String value) {
        try {
            InetAddresses.forString(value);
            return true;
        } catch (IllegalArgumentException ex) {
            return false;
        }
    }
}

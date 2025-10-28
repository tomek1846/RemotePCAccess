package pl.tomekf1846.Agent.Proxy.tls;

import org.bouncycastle.asn1.ASN1Encodable;
import org.bouncycastle.asn1.ASN1EncodableVector;
import org.bouncycastle.asn1.DERSequence;
import org.bouncycastle.asn1.x500.X500Name;
import org.bouncycastle.asn1.x509.Extension;
import org.bouncycastle.asn1.x509.GeneralName;
import org.bouncycastle.asn1.x509.GeneralNames;
import org.bouncycastle.asn1.x509.KeyPurposeId;
import org.bouncycastle.asn1.x509.KeyUsage;
import org.bouncycastle.asn1.x509.SubjectPublicKeyInfo;
import org.bouncycastle.cert.X509CertificateHolder;
import org.bouncycastle.cert.jcajce.JcaX509CertificateConverter;
import org.bouncycastle.cert.jcajce.JcaX509v3CertificateBuilder;
import org.bouncycastle.jce.provider.BouncyCastleProvider;
import org.bouncycastle.operator.ContentSigner;
import org.bouncycastle.operator.jcajce.JcaContentSignerBuilder;
import org.bouncycastle.cert.jcajce.JcaX509ExtensionUtils;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.math.BigInteger;
import java.security.KeyPair;
import java.security.KeyPairGenerator;
import java.security.KeyStore;
import java.security.KeyStoreException;
import java.security.PrivateKey;
import java.security.SecureRandom;
import java.security.Security;
import java.security.cert.Certificate;
import java.security.cert.X509Certificate;
import java.time.Instant;
import java.time.temporal.ChronoUnit;
import java.util.Date;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.atomic.AtomicBoolean;
import java.net.IDN;
import java.net.InetAddress;
import java.net.UnknownHostException;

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
    }

    public KeyStore keystoreForHost(String host) throws Exception {
        String normalized = normalizeHost(host);
        return cache.computeIfAbsent(normalized, h -> {
            try {
                return createKeyStoreForHost(h);
            } catch (Exception e) {
                throw new RuntimeException(e);
            }
        });
    }

    private KeyStore createKeyStoreForHost(String host) throws Exception {
        HostNameInfo hostInfo = parseHost(host);
        SecureRandom strongRandom = SecureRandom.getInstanceStrong();
        KeyPairGenerator generator = KeyPairGenerator.getInstance("RSA");
        generator.initialize(2048, strongRandom);
        KeyPair keyPair = generator.generateKeyPair();
        Instant now = Instant.now();
        Date notBefore = Date.from(now.minus(1, ChronoUnit.DAYS));
        Date notAfter = Date.from(now.plus(825, ChronoUnit.DAYS));
        X500Name subject = new X500Name("CN=" + hostInfo.subjectCn());
        X500Name issuer = new X500Name(issuerCertificate.getSubjectX500Principal().getName());
        BigInteger serial = new BigInteger(160, strongRandom);

        JcaX509v3CertificateBuilder builder = new JcaX509v3CertificateBuilder(
                issuer,
                serial,
                notBefore,
                notAfter,
                subject,
                keyPair.getPublic());

        GeneralNames subjectAlt = buildSubjectAlternativeNames(hostInfo);
        builder.addExtension(Extension.subjectAlternativeName, false, subjectAlt);
        builder.addExtension(Extension.basicConstraints, false, new org.bouncycastle.asn1.x509.BasicConstraints(false));
        builder.addExtension(Extension.keyUsage, true,
                new KeyUsage(KeyUsage.digitalSignature | KeyUsage.keyEncipherment));
        builder.addExtension(Extension.extendedKeyUsage, false,
                new DERSequence(new ASN1Encodable[] {
                        KeyPurposeId.id_kp_serverAuth,
                        KeyPurposeId.id_kp_clientAuth
                }));

        JcaX509ExtensionUtils extensionUtils = new JcaX509ExtensionUtils();
        SubjectPublicKeyInfo publicKeyInfo = SubjectPublicKeyInfo.getInstance(keyPair.getPublic().getEncoded());
        builder.addExtension(Extension.subjectKeyIdentifier, false,
                extensionUtils.createSubjectKeyIdentifier(publicKeyInfo));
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

    private static String normalizeHost(String host) {
        if (host == null) {
            return "";
        }
        return host.trim().toLowerCase(Locale.ROOT);
    }

    private static GeneralNames buildSubjectAlternativeNames(HostNameInfo hostInfo) {
        ASN1EncodableVector vector = new ASN1EncodableVector();
        for (String dns : hostInfo.dnsNames()) {
            vector.add(new GeneralName(GeneralName.dNSName, dns));
        }
        for (String ip : hostInfo.ipAddresses()) {
            vector.add(new GeneralName(GeneralName.iPAddress, ip));
        }
        return GeneralNames.getInstance(new DERSequence(vector));
    }

    private HostNameInfo parseHost(String host) {
        String normalized = normalizeHost(host);
        List<String> dnsNames = new ArrayList<>();
        List<String> ipAddresses = new ArrayList<>();
        if (normalized.isBlank()) {
            dnsNames.add("unknown-host");
            return new HostNameInfo("unknown-host", dnsNames, ipAddresses);
        }

        String withoutBrackets = stripIpv6Brackets(normalized);
        if (isIpAddress(withoutBrackets)) {
            ipAddresses.add(withoutBrackets);
            return new HostNameInfo(withoutBrackets, dnsNames, ipAddresses);
        }

        String ascii = IDN.toASCII(normalized, IDN.ALLOW_UNASSIGNED);
        dnsNames.add(ascii);
        if (!ascii.equals(normalized)) {
            dnsNames.add(normalized);
        }
        return new HostNameInfo(ascii, dnsNames, ipAddresses);
    }

    private static String stripIpv6Brackets(String host) {
        if (host.startsWith("[") && host.endsWith("]")) {
            return host.substring(1, host.length() - 1);
        }
        return host;
    }

    private record HostNameInfo(String subjectCn, List<String> dnsNames, List<String> ipAddresses) {}

    private static boolean isIpAddress(String candidate) {
        try {
            InetAddress address = InetAddress.getByName(candidate);
            return address != null;
        } catch (UnknownHostException e) {
            return false;
        }
    }

    private KeyStore initializeKeyStore(String provider, PrivateKey privateKey, Certificate[] chain) throws Exception {
        KeyStore keyStore = provider != null ? KeyStore.getInstance("PKCS12", provider) : KeyStore.getInstance("PKCS12");
        keyStore.load(null, null);
        keyStore.setKeyEntry("alias", privateKey, password, chain);
        return keyStore;
    }
}

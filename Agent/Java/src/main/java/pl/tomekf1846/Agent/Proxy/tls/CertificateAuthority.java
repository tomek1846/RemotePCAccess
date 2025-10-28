package pl.tomekf1846.Agent.Proxy.tls;

import java.security.KeyStore;

public interface CertificateAuthority {
    KeyStore loadKeyStore() throws Exception;

    char[] password();
}

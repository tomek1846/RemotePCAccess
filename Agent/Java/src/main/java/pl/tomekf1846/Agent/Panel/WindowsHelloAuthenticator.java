package pl.tomekf1846.Agent.Panel;

import com.sun.jna.Library;
import com.sun.jna.Memory;
import com.sun.jna.Native;
import com.sun.jna.Pointer;
import com.sun.jna.Structure;
import com.sun.jna.WString;
import com.sun.jna.platform.win32.WinError;
import com.sun.jna.ptr.IntByReference;
import com.sun.jna.ptr.PointerByReference;
import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.net.URI;
import java.net.URISyntaxException;
import java.security.SecureRandom;
import java.util.Base64;
import java.util.List;
import java.util.Locale;

/**
 * Performs Windows Hello authentication by invoking the native WebAuthn API
 * that is shipped with Windows 10+. This avoids the dependency on an external
 * PowerShell process and works as long as the operating system provides the
 * WebAuthn bridge (webauthn.dll).
 */
final class WindowsHelloAuthenticator {
    private static final String HASH_ALGORITHM = "SHA-256";
    private static final String DEFAULT_RELYING_PARTY = "remoteaccessor.local";
    private static final String DEFAULT_ORIGIN = "https://remoteaccessor.local";
    private static final int CLIENT_DATA_VERSION = 1;
    private static final int ASSERTION_OPTIONS_VERSION = 1;
    private static final int AUTHENTICATOR_ATTACHMENT_PLATFORM = 1;
    private static final int USER_VERIFICATION_REQUIRED = 1;
    private static final SecureRandom RANDOM = new SecureRandom();
    private static final int HRESULT_S_OK = WinError.S_OK.intValue();
    private static final int HRESULT_NTE_USER_CANCELLED = 0x80090036;
    private static final int HRESULT_NTE_DEVICE_NOT_FOUND = 0x80090035;
    private static final int HRESULT_NTE_NOT_FOUND = 0x80090011;
    private static final int HRESULT_NTE_NOT_SUPPORTED = 0x80090029;
    private static final int HRESULT_NTE_DEVICE_NOT_READY = 0x80090030;
    private final String relyingPartyId;
    private final String clientOrigin;

    WindowsHelloAuthenticator(String panelUrl) {
        ParsedOrigin parsedOrigin = ParsedOrigin.from(panelUrl);
        this.relyingPartyId = parsedOrigin.rpId();
        this.clientOrigin = parsedOrigin.origin();
    }

    WindowsHelloAuthenticator() {
        this(null);
    }

    boolean isSupported() {
        return checkAvailability().available();
    }

    Result authenticate() {
        Availability availability = checkAvailability();
        if (!availability.available()) {
            return new Result(availability.status(), availability.diagnostic());
        }

        WebAuthnNative nativeLibrary = NativeHolder.LIBRARY;
        if (nativeLibrary == null) {
            return new Result(Status.UNAVAILABLE, "Biblioteka WebAuthn nie jest dostępna na tym systemie.");
        }

        byte[] challenge = new byte[32];
        RANDOM.nextBytes(challenge);
        String challengeBase64 = Base64.getUrlEncoder().withoutPadding().encodeToString(challenge);
        String clientDataJson = "{\"type\":\"webauthn.get\",\"challenge\":\"" + challengeBase64 +
                "\",\"origin\":\"" + clientOrigin + "\"}";
        byte[] clientDataBytes = clientDataJson.getBytes(java.nio.charset.StandardCharsets.UTF_8);
        Memory clientDataMemory = new Memory(clientDataBytes.length);
        clientDataMemory.write(0, clientDataBytes, 0, clientDataBytes.length);

        WEBAUTHN_CLIENT_DATA clientData = new WEBAUTHN_CLIENT_DATA();
        clientData.dwVersion = CLIENT_DATA_VERSION;
        clientData.cbClientDataJSON = clientDataBytes.length;
        clientData.pbClientDataJSON = clientDataMemory;
        clientData.pwszHashAlgId = new WString(HASH_ALGORITHM);
        clientData.write();

        WEBAUTHN_AUTHENTICATOR_GET_ASSERTION_OPTIONS options = new WEBAUTHN_AUTHENTICATOR_GET_ASSERTION_OPTIONS();
        options.dwVersion = ASSERTION_OPTIONS_VERSION;
        options.dwTimeoutMilliseconds = 60_000;
        options.CredentialList.cCredentials = 0;
        options.CredentialList.pCredentials = Pointer.NULL;
        options.Extensions.cExtensions = 0;
        options.Extensions.pExtensions = Pointer.NULL;
        options.dwAuthenticatorAttachment = AUTHENTICATOR_ATTACHMENT_PLATFORM;
        options.dwUserVerificationRequirement = USER_VERIFICATION_REQUIRED;
        options.dwFlags = 0;
        options.CredentialList.write();
        options.Extensions.write();
        options.write();

        PointerByReference assertionRef = new PointerByReference();
        int hr = nativeLibrary.WebAuthNAuthenticatorGetAssertion(new WString(relyingPartyId), clientData, options, assertionRef);
        Pointer assertion = assertionRef.getValue();
        try {
            if (hr == HRESULT_S_OK) {
                AgentLogger.log(LogCategory.INFO, "Pomyślne uwierzytelnienie Windows Hello (WebAuthn)");
                return new Result(Status.SUCCESS, "");
            }
            Status status = mapStatusFromHRESULT(hr);
            String diagnostic = buildDiagnosticMessage(nativeLibrary, hr, status);
            AgentLogger.log(LogCategory.WARNING, "Windows Hello zakończył się kodem 0x" + toHex(hr) +
                    " i statusem " + status + ": " + diagnostic);
            return new Result(status, diagnostic);
        } finally {
            if (assertion != null) {
                nativeLibrary.WebAuthNFreeAssertion(assertion);
            }
        }
    }

    private Availability checkAvailability() {
        if (!isWindows()) {
            return new Availability(false, Status.UNAVAILABLE,
                    "System operacyjny nie wspiera Windows Hello.");
        }
        WebAuthnNative nativeLibrary = NativeHolder.LIBRARY;
        if (nativeLibrary == null) {
            AgentLogger.log(LogCategory.WARNING,
                    "Nie można załadować biblioteki webauthn.dll – Windows Hello niedostępne.");
            return new Availability(false, Status.UNAVAILABLE,
                    "Biblioteka Windows WebAuthn (webauthn.dll) nie jest dostępna.");
        }
        IntByReference available = new IntByReference();
        int hr = nativeLibrary.WebAuthNIsUserVerifyingPlatformAuthenticatorAvailable(available);
        if (!succeeded(hr)) {
            String diagnostic = "Nie udało się sprawdzić dostępności Windows Hello (0x" + toHex(hr) + ")";
            AgentLogger.log(LogCategory.WARNING, diagnostic);
            return new Availability(false, Status.ERROR, diagnostic);
        }
        if (available.getValue() == 0) {
            return new Availability(false, Status.UNAVAILABLE,
                    "Windows Hello nie jest skonfigurowane dla bieżącego użytkownika.");
        }
        return new Availability(true, Status.SUCCESS, "");
    }

    private boolean isWindows() {
        String os = System.getProperty("os.name", "");
        return os.toLowerCase(Locale.ROOT).contains("windows");
    }

    private boolean succeeded(int hr) {
        return hr >= 0;
    }

    private Status mapStatusFromHRESULT(int hr) {
        if (hr == HRESULT_S_OK) {
            return Status.SUCCESS;
        }
        if (hr == HRESULT_NTE_USER_CANCELLED ||
                hr == hresultFromWin32(WinError.ERROR_CANCELLED)) {
            return Status.USER_CANCELLED;
        }
        if (hr == hresultFromWin32(WinError.ERROR_TIMEOUT)) {
            return Status.RETRY;
        }
        if (hr == HRESULT_NTE_DEVICE_NOT_FOUND ||
                hr == HRESULT_NTE_NOT_FOUND ||
                hr == HRESULT_NTE_NOT_SUPPORTED ||
                hr == hresultFromWin32(WinError.ERROR_NOT_SUPPORTED)) {
            return Status.UNAVAILABLE;
        }
        if (hr == HRESULT_NTE_DEVICE_NOT_READY ||
                hr == hresultFromWin32(WinError.ERROR_BUSY)) {
            return Status.RETRY;
        }
        return Status.FAILED;
    }

    private String buildDiagnosticMessage(WebAuthnNative nativeLibrary, int hr, Status status) {
        StringBuilder builder = new StringBuilder();
        builder.append("Kod 0x").append(toHex(hr));
        Pointer namePtr = nativeLibrary.WebAuthNGetErrorName(hr);
        if (namePtr != null) {
            String errorName = namePtr.getWideString(0);
            if (errorName != null && !errorName.isBlank()) {
                builder.append(" (" + errorName.trim() + ")");
            }
        }
        builder.append('.');
        switch (status) {
            case USER_CANCELLED -> builder.append(" Użytkownik anulował żądanie uwierzytelnienia.");
            case UNAVAILABLE -> builder.append(" Windows Hello nie jest dostępne lub poprawnie skonfigurowane.");
            case RETRY -> builder.append(" Windows Hello prosi o ponowienie próby.");
            case FAILED -> builder.append(" Nie udało się potwierdzić tożsamości przy użyciu Windows Hello.");
            default -> {
            }
        }
        return builder.toString().trim();
    }

    private int hresultFromWin32(int error) {
        if (error <= 0) {
            return error;
        }
        return (error & 0x0000FFFF) | 0x80070000;
    }

    private String toHex(int hr) {
        long unsigned = hr & 0xFFFFFFFFL;
        return String.format(Locale.ROOT, "%08X", unsigned);
    }

    enum Status {
        SUCCESS,
        UNAVAILABLE,
        USER_CANCELLED,
        RETRY,
        FAILED,
        ERROR
    }

    record Result(Status status, String diagnostic) {
    }

    private record Availability(boolean available, Status status, String diagnostic) {
    }

    private record ParsedOrigin(String rpId, String origin) {
        static ParsedOrigin from(String panelUrl) {
            if (panelUrl == null || panelUrl.isBlank()) {
                return new ParsedOrigin(DEFAULT_RELYING_PARTY, DEFAULT_ORIGIN);
            }
            try {
                URI uri = new URI(panelUrl.trim());
                String host = uri.getHost();
                if (host == null || host.isBlank()) {
                    return new ParsedOrigin(DEFAULT_RELYING_PARTY, DEFAULT_ORIGIN);
                }
                host = host.toLowerCase(Locale.ROOT);
                String scheme = uri.getScheme();
                if (scheme == null || scheme.isBlank()) {
                    scheme = "https";
                }
                scheme = scheme.toLowerCase(Locale.ROOT);
                int port = uri.getPort();
                int defaultPort = defaultPortForScheme(scheme);
                StringBuilder originBuilder = new StringBuilder(scheme)
                        .append("://")
                        .append(host);
                if (port > 0 && port != defaultPort) {
                    originBuilder.append(':').append(port);
                }
                return new ParsedOrigin(host, originBuilder.toString());
            } catch (URISyntaxException e) {
                return new ParsedOrigin(DEFAULT_RELYING_PARTY, DEFAULT_ORIGIN);
            }
        }

        private static int defaultPortForScheme(String scheme) {
            return switch (scheme) {
                case "https" -> 443;
                case "http" -> 80;
                default -> -1;
            };
        }
    }

    private interface WebAuthnNative extends Library {
        WebAuthnNative INSTANCE = Native.load("webauthn", WebAuthnNative.class);

        int WebAuthNIsUserVerifyingPlatformAuthenticatorAvailable(IntByReference pbIsAvailable);

        int WebAuthNAuthenticatorGetAssertion(WString rpId,
                                              WEBAUTHN_CLIENT_DATA clientData,
                                              WEBAUTHN_AUTHENTICATOR_GET_ASSERTION_OPTIONS options,
                                              PointerByReference assertion);

        void WebAuthNFreeAssertion(Pointer assertion);

        Pointer WebAuthNGetErrorName(int hr);
    }

    private static final class NativeHolder {
        private static final WebAuthnNative LIBRARY = loadLibrary();

        private static WebAuthnNative loadLibrary() {
            try {
                if (!System.getProperty("os.name", "").toLowerCase(Locale.ROOT).contains("windows")) {
                    return null;
                }
                return WebAuthnNative.INSTANCE;
            } catch (UnsatisfiedLinkError error) {
                AgentLogger.log(LogCategory.WARNING,
                        "Nie udało się załadować webauthn.dll: " + error.getMessage());
                return null;
            }
        }
    }

    @SuppressWarnings("unused")
    private static final class WEBAUTHN_CLIENT_DATA extends Structure {
        public int dwVersion;
        public int cbClientDataJSON;
        public Pointer pbClientDataJSON;
        public WString pwszHashAlgId;

        @Override
        protected List<String> getFieldOrder() {
            return List.of("dwVersion", "cbClientDataJSON", "pbClientDataJSON", "pwszHashAlgId");
        }
    }

    @SuppressWarnings("unused")
    private static final class WEBAUTHN_CREDENTIALS extends Structure {
        public int cCredentials;
        public Pointer pCredentials;

        @Override
        protected List<String> getFieldOrder() {
            return List.of("cCredentials", "pCredentials");
        }
    }

    @SuppressWarnings("unused")
    private static final class WEBAUTHN_EXTENSIONS extends Structure {
        public int cExtensions;
        public Pointer pExtensions;

        @Override
        protected List<String> getFieldOrder() {
            return List.of("cExtensions", "pExtensions");
        }
    }

    @SuppressWarnings("unused")
    private static final class WEBAUTHN_AUTHENTICATOR_GET_ASSERTION_OPTIONS extends Structure {
        public int dwVersion;
        public int dwTimeoutMilliseconds;
        public WEBAUTHN_CREDENTIALS CredentialList = new WEBAUTHN_CREDENTIALS();
        public WEBAUTHN_EXTENSIONS Extensions = new WEBAUTHN_EXTENSIONS();
        public int dwAuthenticatorAttachment;
        public int dwUserVerificationRequirement;
        public int dwFlags;

        @Override
        protected List<String> getFieldOrder() {
            return List.of(
                    "dwVersion",
                    "dwTimeoutMilliseconds",
                    "CredentialList",
                    "Extensions",
                    "dwAuthenticatorAttachment",
                    "dwUserVerificationRequirement",
                    "dwFlags"
            );
        }
    }
}

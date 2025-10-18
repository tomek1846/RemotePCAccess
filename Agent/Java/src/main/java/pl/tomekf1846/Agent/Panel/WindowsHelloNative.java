package pl.tomekf1846.Agent.Panel;

import com.sun.jna.Library;
import com.sun.jna.Native;
import com.sun.jna.Pointer;
import com.sun.jna.Structure;
import com.sun.jna.WString;
import com.sun.jna.ptr.IntByReference;
import com.sun.jna.ptr.PointerByReference;
import com.sun.jna.platform.win32.Advapi32;
import com.sun.jna.platform.win32.Kernel32;
import com.sun.jna.platform.win32.WinBase;
import com.sun.jna.platform.win32.WinError;
import com.sun.jna.platform.win32.WinNT.HANDLEByReference;
import com.sun.jna.platform.win32.WinNT.HANDLE;
import com.sun.jna.win32.StdCallLibrary;
import com.sun.jna.win32.W32APIOptions;

import java.util.Arrays;
import java.util.List;

final class WindowsHelloNative {
    private WindowsHelloNative() {
    }

    static Availability queryAvailability() {
        try {
            IntByReference available = new IntByReference();
            int hresult = WebAuthn.INSTANCE.WebAuthNIsUserVerifyingPlatformAuthenticatorAvailable(available);
            if (hresult != 0) {
                return Availability.ERROR;
            }
            return available.getValue() != 0 ? Availability.AVAILABLE : Availability.NOT_CONFIGURED;
        } catch (UnsatisfiedLinkError | NoClassDefFoundError e) {
            return Availability.UNKNOWN;
        } catch (Throwable throwable) {
            return Availability.ERROR;
        }
    }

    static CredentialResult promptForCredential(String caption, String message) {
        try {
            CREDUI_INFO info = new CREDUI_INFO();
            info.pszCaptionText = new WString(caption);
            info.pszMessageText = new WString(message);
            info.cbSize = info.size();
            info.write();

            IntByReference authPackage = new IntByReference();
            PointerByReference credentialBuffer = new PointerByReference();
            IntByReference credentialBufferSize = new IntByReference();
            IntByReference save = new IntByReference();

            int result = Credui.INSTANCE.CredUIPromptForWindowsCredentialsW(
                    info,
                    0,
                    authPackage,
                    Pointer.NULL,
                    0,
                    credentialBuffer,
                    credentialBufferSize,
                    save,
                    CREDUIWIN_GENERIC | CREDUIWIN_CHECKBOX | CREDUIWIN_SECURE_PROMPT |
                            CREDUIWIN_ENUMERATE_CURRENT_USER | CREDUIWIN_IN_CRED_ONLY
            );

            if (result == WinError.ERROR_CANCELLED) {
                return new CredentialResult(CredentialStatus.USER_CANCELLED, "Użytkownik anulował logowanie Windows Hello");
            }
            if (result != WinError.NO_ERROR) {
                return new CredentialResult(CredentialStatus.ERROR,
                        "Kod błędu Windows Hello: 0x" + Integer.toHexString(result));
            }

            Pointer buffer = credentialBuffer.getValue();
            if (buffer == null || credentialBufferSize.getValue() <= 0) {
                return new CredentialResult(CredentialStatus.ERROR, "Brak danych uwierzytelniających");
            }

            try {
                return validateCredentials(buffer, credentialBufferSize.getValue());
            } finally {
                Credui.INSTANCE.CredFree(buffer);
            }
        } catch (UnsatisfiedLinkError error) {
            return new CredentialResult(CredentialStatus.ERROR, "Środowisko Windows Hello jest niedostępne: " + error.getMessage());
        } catch (Throwable throwable) {
            return new CredentialResult(CredentialStatus.ERROR,
                    "Napotkano wyjątek podczas uwierzytelniania Windows Hello: " + throwable.getMessage());
        }
    }

    private static CredentialResult validateCredentials(Pointer buffer, int size) {
        IntByReference usernameLength = new IntByReference();
        IntByReference domainLength = new IntByReference();
        IntByReference passwordLength = new IntByReference();

        boolean lengthResult = Credui.INSTANCE.CredUnPackAuthenticationBufferW(
                CRED_PACK_PROTECTED_CREDENTIALS,
                buffer,
                size,
                null,
                usernameLength,
                null,
                domainLength,
                null,
                passwordLength
        );

        int lastError = Kernel32.INSTANCE.GetLastError();
        if (!lengthResult && lastError != WinError.ERROR_INSUFFICIENT_BUFFER) {
            return new CredentialResult(CredentialStatus.ERROR,
                    "Nie udało się odczytać rozmiarów danych logowania: 0x" + Integer.toHexString(lastError));
        }

        int usernameCapacity = Math.max(usernameLength.getValue(), 1);
        int domainCapacity = Math.max(domainLength.getValue(), 1);
        int passwordCapacity = Math.max(passwordLength.getValue(), 1);

        char[] username = new char[usernameCapacity];
        char[] domain = new char[domainCapacity];
        char[] password = new char[passwordCapacity];
        try {
            if (!Credui.INSTANCE.CredUnPackAuthenticationBufferW(
                    CRED_PACK_PROTECTED_CREDENTIALS,
                    buffer,
                    size,
                    username,
                    usernameLength,
                    domain,
                    domainLength,
                    password,
                    passwordLength
            )) {
                int unpackError = Kernel32.INSTANCE.GetLastError();
                return new CredentialResult(CredentialStatus.ERROR,
                        "Nie udało się rozpakować danych uwierzytelniających: 0x" + Integer.toHexString(unpackError));
            }

            int usernameChars = trimLength(usernameLength.getValue());
            int domainChars = trimLength(domainLength.getValue());
            int passwordChars = trimLength(passwordLength.getValue());

            String usernameValue = usernameChars > 0 ? new String(username, 0, usernameChars) : "";
            String domainValue = domainChars > 0 ? new String(domain, 0, domainChars) : null;
            String passwordValue = passwordChars > 0 ? new String(password, 0, passwordChars) : "";

            CredentialStatus status = authenticateWithSystem(usernameValue, domainValue, passwordValue);
            return new CredentialResult(status, status == CredentialStatus.SUCCESS ? "" : "Niepowodzenie weryfikacji systemu Windows");
        } finally {
            Arrays.fill(username, '\0');
            Arrays.fill(domain, '\0');
            Arrays.fill(password, '\0');
        }
    }

    private static CredentialStatus authenticateWithSystem(String username, String domain, String password) {
        HANDLEByReference token = new HANDLEByReference();
        String normalizedDomain = (domain == null || domain.isBlank()) ? null : domain;
        boolean success = Advapi32.INSTANCE.LogonUser(
                username,
                normalizedDomain,
                password,
                WinBase.LOGON32_LOGON_NETWORK,
                WinBase.LOGON32_PROVIDER_DEFAULT,
                token
        );

        int error = Kernel32.INSTANCE.GetLastError();
        if (success) {
            HANDLE handle = token.getValue();
            if (handle != null) {
                Kernel32.INSTANCE.CloseHandle(handle);
            }
            return CredentialStatus.SUCCESS;
        }

        if (error == WinError.ERROR_LOGON_FAILURE ||
                error == WinError.ERROR_ACCOUNT_RESTRICTION ||
                error == WinError.ERROR_ACCOUNT_DISABLED ||
                error == WinError.ERROR_PASSWORD_EXPIRED ||
                error == WinError.ERROR_INVALID_LOGON_HOURS) {
            return CredentialStatus.FAILED;
        }
        return CredentialStatus.ERROR;
    }

    private static int trimLength(int lengthWithNull) {
        if (lengthWithNull <= 0) {
            return 0;
        }
        return Math.max(0, lengthWithNull - 1);
    }

    enum Availability {
        AVAILABLE,
        NOT_CONFIGURED,
        UNKNOWN,
        ERROR
    }

    enum CredentialStatus {
        SUCCESS,
        USER_CANCELLED,
        FAILED,
        ERROR
    }

    record CredentialResult(CredentialStatus status, String diagnostic) {
    }

    private interface WebAuthn extends Library {
        WebAuthn INSTANCE = Native.load("webauthn", WebAuthn.class);

        int WebAuthNIsUserVerifyingPlatformAuthenticatorAvailable(IntByReference available);
    }

    private interface Credui extends StdCallLibrary {
        Credui INSTANCE = Native.load("Credui", Credui.class, W32APIOptions.UNICODE_OPTIONS);

        int CredUIPromptForWindowsCredentialsW(
                CREDUI_INFO pUiInfo,
                int dwAuthError,
                IntByReference pulAuthPackage,
                Pointer pvInAuthBuffer,
                int ulInAuthBufferSize,
                PointerByReference ppvOutAuthBuffer,
                IntByReference pulOutAuthBufferSize,
                IntByReference pfSave,
                int dwFlags
        );

        boolean CredUnPackAuthenticationBufferW(
                int dwFlags,
                Pointer pAuthBuffer,
                int cbAuthBuffer,
                char[] pszUserName,
                IntByReference pcchMaxUserName,
                char[] pszDomainName,
                IntByReference pcchMaxDomainName,
                char[] pszPassword,
                IntByReference pcchMaxPassword
        );

        void CredFree(Pointer buffer);
    }

    private static final int CREDUIWIN_GENERIC = 0x00000001;
    private static final int CREDUIWIN_CHECKBOX = 0x00000002;
    private static final int CREDUIWIN_SECURE_PROMPT = 0x00000100;
    private static final int CREDUIWIN_ENUMERATE_CURRENT_USER = 0x00000200;
    private static final int CREDUIWIN_IN_CRED_ONLY = 0x00040000;
    private static final int CRED_PACK_PROTECTED_CREDENTIALS = 0x00000001;

    @Structure.FieldOrder({"cbSize", "hwndParent", "pszMessageText", "pszCaptionText", "hbmBanner"})
    public static class CREDUI_INFO extends Structure {
        public int cbSize;
        public Pointer hwndParent = Pointer.NULL;
        public WString pszMessageText;
        public WString pszCaptionText;
        public Pointer hbmBanner = Pointer.NULL;

        @Override
        protected List<String> getFieldOrder() {
            return List.of("cbSize", "hwndParent", "pszMessageText", "pszCaptionText", "hbmBanner");
        }
    }
}

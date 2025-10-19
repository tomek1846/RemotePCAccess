package pl.tomekf1846.Agent.Panel;

import pl.tomekf1846.Agent.Logging.AgentLogger;
import pl.tomekf1846.Agent.Logging.LogCategory;

import java.util.Locale;

/**
 * Performs PassKey Login authentication by relying on native system APIs
 * exposed through JNA. The authenticator verifies platform availability using
 * the WebAuthn subsystem and prompts the operator with the secure Windows
 * credential UI, validating the response against the local security provider.
 */
final class WindowsHelloAuthenticator {
    private static final String AUTH_PROMPT = "Potwierdź swoją tożsamość w Panelu Agenta";

    boolean isSupported() {
        String os = System.getProperty("os.name", "").toLowerCase(Locale.ROOT);
        return os.contains("windows");
    }

    Result authenticate() {
        if (!isSupported()) {
            return new Result(Status.UNAVAILABLE, "System operacyjny nie wspiera PassKey Login");
        }

        WindowsHelloNative.Availability availability = WindowsHelloNative.queryAvailability();
        if (availability == WindowsHelloNative.Availability.ERROR) {
            AgentLogger.log(LogCategory.WARNING, "Nie udało się ustalić dostępności PassKey Login przez WebAuthn");
        } else if (availability == WindowsHelloNative.Availability.NOT_CONFIGURED) {
            return new Result(Status.UNAVAILABLE, "PassKey Login nie jest skonfigurowane na tym urządzeniu");
        }

        WindowsHelloNative.CredentialResult credentialResult =
                WindowsHelloNative.promptForCredential("Panel agenta - PassKey Login", AUTH_PROMPT);

        return switch (credentialResult.status()) {
            case SUCCESS -> new Result(Status.SUCCESS, "");
            case USER_CANCELLED -> new Result(Status.USER_CANCELLED, credentialResult.diagnostic());
            case FAILED -> new Result(Status.FAILED, credentialResult.diagnostic());
            case ERROR -> new Result(Status.ERROR, credentialResult.diagnostic());
        };
    }

    enum Status {
        SUCCESS,
        UNAVAILABLE,
        USER_CANCELLED,
        FAILED,
        ERROR
    }

    record Result(Status status, String diagnostic) {
    }
}

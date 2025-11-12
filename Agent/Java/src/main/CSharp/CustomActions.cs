using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Net;
using System.Text;
using WixToolset.Dtf.WindowsInstaller;
using Microsoft.Win32;
using System.Text.RegularExpressions;

namespace RemoteAccesor.CustomActions;

public static class CustomActions
{
    private const string DefaultLoginBase = "https://remoteaccesor.tomekf1846.pl";
    private const string DefaultApiBase = "https://remoteaccesor.com/API/Instalator";

    [CustomAction]
    public static ActionResult ApplyLanguageSettings(Session session)
    {
        return Execute(session, nameof(ApplyLanguageSettings), () =>
        {
            var language = session.TryGet("SELECTED_LANGUAGE");
            if (string.IsNullOrWhiteSpace(language))
            {
                language = "en-US";
            }

            var translations = ResolveLanguagePack(language!);
            foreach (var pair in translations)
            {
                session[pair.Key] = pair.Value;
            }
        });
    }

    [CustomAction]
    public static ActionResult EvaluateCompatibility(Session session)
    {
        return Execute(session, nameof(EvaluateCompatibility), () =>
        {
            const string minJavaVersion = "17";
            var detectedJava = DetectJavaVersion(session);
            var javaStatus = session.TryGet("LANG_COMPAT_STATUS_PENDING");
            var javaCompatible = "0";

            if (!string.IsNullOrWhiteSpace(detectedJava))
            {
                if (CompareVersions(detectedJava!, minJavaVersion) >= 0)
                {
                    javaCompatible = "1";
                    javaStatus = FormatMessage(session.TryGet("LANG_COMPAT_JAVA_OK"), "[VERSION]", detectedJava);
                }
                else
                {
                    javaStatus = FormatMessage(session.TryGet("LANG_COMPAT_JAVA_OUTDATED"), "[VERSION]", detectedJava, "[MIN_VERSION]", minJavaVersion);
                }
            }
            else
            {
                javaStatus = session.TryGet("LANG_COMPAT_JAVA_MISSING");
            }

            session["JAVA_DETECTED_VERSION"] = detectedJava ?? string.Empty;
            session["JAVA_COMPATIBLE"] = javaCompatible;
            session["JAVA_STATUS_TEXT"] = javaStatus ?? string.Empty;

            var versionNt = session.TryGet("VersionNT");
            var servicePack = ParseInt(session.TryGet("ServicePackLevel"));
            var osStatus = session.TryGet("LANG_COMPAT_STATUS_PENDING");
            var osCompatible = "0";

            if (string.IsNullOrWhiteSpace(versionNt))
            {
                osStatus = session.TryGet("LANG_COMPAT_OS_UNKNOWN");
            }
            else
            {
                var versionValue = ParseInt(versionNt);
                var osName = ResolveOsName(versionValue);
                var osVersionDisplay = FormatOsVersion(versionValue, servicePack);

                if (versionValue > 601)
                {
                    osCompatible = "1";
                    osStatus = FormatMessage(session.TryGet("LANG_COMPAT_OS_OK"), "[OS_NAME]", osName, "[OS_VERSION]", osVersionDisplay);
                }
                else if (versionValue == 601)
                {
                    if (servicePack >= 1)
                    {
                        osCompatible = "1";
                        osStatus = FormatMessage(session.TryGet("LANG_COMPAT_OS_OK"), "[OS_NAME]", osName, "[OS_VERSION]", osVersionDisplay);
                    }
                    else
                    {
                        osStatus = FormatMessage(session.TryGet("LANG_COMPAT_OS_OLD"), "[OS_NAME]", osName, "[OS_VERSION]", osVersionDisplay);
                    }
                }
                else
                {
                    osStatus = FormatMessage(session.TryGet("LANG_COMPAT_OS_OLD"), "[OS_NAME]", osName, "[OS_VERSION]", osVersionDisplay);
                }
            }

            session["OS_COMPATIBLE"] = osCompatible;
            session["OS_STATUS_TEXT"] = osStatus ?? string.Empty;
        });
    }

    [CustomAction]
    public static ActionResult LaunchBrowserForLogin(Session session)
    {
        return Execute(session, nameof(LaunchBrowserForLogin), () =>
        {
            var target = session.TryGet("WIXSHELLEXECTARGET");
            if (string.IsNullOrWhiteSpace(target))
            {
                target = session.TryGet("LOGIN_URL");
            }

            if (string.IsNullOrWhiteSpace(target))
            {
                target = DefaultLoginBase;
            }

            try
            {
                var startInfo = new ProcessStartInfo
                {
                    FileName = target,
                    UseShellExecute = true
                };
                Process.Start(startInfo);
            }
            catch (Exception ex)
            {
                FailWithUserMessage(session, $"Nie można otworzyć przeglądarki. Kod błędu: {ex.Message}");
            }
        });
    }

    [CustomAction]
    public static ActionResult ValidateInstallerLogin(Session session)
    {
        return Execute(session, nameof(ValidateInstallerLogin), () =>
        {
            ResetLoginState(session);

            var method = session.TryGet("AUTH_METHOD");
            if (string.IsNullOrWhiteSpace(method))
            {
                method = "Code";
            }

            if (string.Equals(method, "Code", StringComparison.OrdinalIgnoreCase))
            {
                HandleCodeLogin(session);
            }
            else if (string.Equals(method, "Password", StringComparison.OrdinalIgnoreCase))
            {
                HandlePasswordLogin(session);
            }
            else
            {
                FailWithUserMessage(session, "Wybierz metodę logowania.");
            }
        });
    }

    [CustomAction]
    public static ActionResult CompleteInstallerTwoFactor(Session session)
    {
        return Execute(session, nameof(CompleteInstallerTwoFactor), () =>
        {
            var challenge = session.TryGet("TWO_FACTOR_CHALLENGE").TrimToNull();
            if (string.IsNullOrEmpty(challenge))
            {
                FailWithUserMessage(session, "Brak aktywnej weryfikacji dwuetapowej.");
            }

            var code = session.TryGet("TWO_FACTOR_CODE").TrimToNull();
            if (string.IsNullOrEmpty(code))
            {
                FailWithUserMessage(session, session.TryGet("LANG_TWO_FACTOR_ERROR"));
            }

            var payload = SerializeJson(new Dictionary<string, string>
            {
                ["challenge"] = challenge!,
                ["code"] = code!,
                ["client"] = "installer"
            });

            using var response = PerformHttpPost(session, "verify_two_factor.php", payload);
            HandleLoginResponse(session, response);
            session["TWO_FACTOR_CHALLENGE"] = string.Empty;
            session["TWO_FACTOR_CODE"] = string.Empty;
        });
    }

    private static void HandleCodeLogin(Session session)
    {
        var code = session.TryGet("LOGIN_CODE").TrimToNull();
        if (string.IsNullOrEmpty(code))
        {
            FailWithUserMessage(session, session.TryGet("LANG_ACCOUNT_CODE_ERROR"));
        }

        var payload = SerializeJson(new Dictionary<string, string>
        {
            ["id"] = code!,
            ["client"] = "installer",
            ["method"] = "code"
        });

        using var response = PerformHttpPost(session, "loginkey.php", payload);
        HandleLoginResponse(session, response);
    }

    private static void HandlePasswordLogin(Session session)
    {
        var identifier = session.TryGet("LOGIN_IDENTIFIER").TrimToNull();
        if (string.IsNullOrEmpty(identifier))
        {
            FailWithUserMessage(session, session.TryGet("LANG_ACCOUNT_IDENTIFIER_ERROR"));
        }

        var password = session.TryGet("LOGIN_PASSWORD").TrimToNull();
        if (string.IsNullOrEmpty(password))
        {
            FailWithUserMessage(session, session.TryGet("LANG_ACCOUNT_PASSWORD_ERROR"));
        }

        var payload = SerializeJson(new Dictionary<string, string>
        {
            ["identifier"] = identifier!,
            ["password"] = password!,
            ["client"] = "installer"
        });

        using var response = PerformHttpPost(session, "login_password.php", payload);
        var statusCode = GetStatusCode(response);
        if (statusCode == HttpStatusCode.Accepted)
        {
            var challenge = response.Headers["X-RemoteAccesor-Challenge"].TrimToNull();
            if (string.IsNullOrEmpty(challenge))
            {
                FailWithUserMessage(session, "Serwer nie zwrócił tokenu weryfikacyjnego 2FA.");
            }

            var display = response.Headers["X-RemoteAccesor-Display"].TrimToNull();
            session["TWO_FACTOR_CHALLENGE"] = challenge!;
            session["LOGIN_TWO_FACTOR_REQUIRED"] = "1";
            session["TWO_FACTOR_PROMPT"] = ComposeTwoFactorPrompt(session, display);
            session["TWO_FACTOR_CODE"] = string.Empty;
        }
        else
        {
            HandleLoginResponse(session, response);
        }
    }

    private static void HandleLoginResponse(Session session, HttpWebResponse response)
    {
        var statusCode = GetStatusCode(response);
        if (statusCode == HttpStatusCode.OK)
        {
            var token = response.Headers["X-RemoteAccesor-App-Login"].TrimToNull();
            if (string.IsNullOrEmpty(token))
            {
                FailWithUserMessage(session, "Serwer nie zwrócił identyfikatora logowania.");
            }

            session["APP_LOGIN_TOKEN"] = token!;
            session["LOGIN_TWO_FACTOR_REQUIRED"] = "0";
        }
        else
        {
            var message = response.Headers["X-RemoteAccesor-Message"].TrimToNull();
            if (string.IsNullOrEmpty(message))
            {
                message = ReadResponseBody(response).TrimToNull();
            }

            if (string.IsNullOrEmpty(message))
            {
                message = $"Nie udało się wykonać żądania (HTTP {(int)statusCode}).";
            }

            FailWithUserMessage(session, message!);
        }
    }

    private static void ResetLoginState(Session session)
    {
        session["APP_LOGIN_TOKEN"] = string.Empty;
        session["LOGIN_TWO_FACTOR_REQUIRED"] = "0";
        session["TWO_FACTOR_CHALLENGE"] = string.Empty;
        session["TWO_FACTOR_CODE"] = string.Empty;
        session["TWO_FACTOR_PROMPT"] = session.TryGet("LANG_TWO_FACTOR_DESCRIPTION");
    }

    private static HttpWebResponse PerformHttpPost(Session session, string relativePath, string body)
    {
        var baseUrl = EnsureTrailingSlash(session.TryGet("INSTALLER_API_BASE_URL").TrimToNull() ?? DefaultApiBase);
        var url = baseUrl + relativePath;

        var request = (HttpWebRequest)WebRequest.Create(url);
        request.Method = "POST";
        request.ContentType = "application/json";
        request.Accept = "application/json";
        request.UserAgent = "RemoteAccesor-Installer";

        try
        {
            using var stream = new StreamWriter(request.GetRequestStream());
            stream.Write(body);
        }
        catch (Exception ex)
        {
            FailWithUserMessage(session, $"Nie można przygotować połączenia HTTP: {ex.Message}");
        }

        try
        {
            return (HttpWebResponse)request.GetResponse();
        }
        catch (WebException ex) when (ex.Response is HttpWebResponse response)
        {
            return response;
        }
        catch (WebException ex)
        {
            FailWithUserMessage(session, $"Nie udało się połączyć z serwerem: {ex.Message}");
            throw;
        }
    }

    private static IDictionary<string, string> ResolveLanguagePack(string language)
    {
        return string.Equals(language, "pl-PL", StringComparison.OrdinalIgnoreCase)
            ? PolishLanguagePack
            : EnglishLanguagePack;
    }

    private static readonly Dictionary<string, string> EnglishLanguagePack = new()
    {
        ["LANG_BUTTON_NEXT"] = "Next >",
        ["LANG_BUTTON_BACK"] = "< Back",
        ["LANG_BUTTON_CANCEL"] = "Cancel",
        ["LANG_BUTTON_FINISH"] = "Finish",
        ["LANG_BRANDING_TAGLINE"] = "Secure remote support for modern teams.",
        ["LANG_LANGUAGE_TITLE"] = "Choose installer language",
        ["LANG_LANGUAGE_DESCRIPTION"] = "Select the language that will be used during this setup.",
        ["LANG_LANGUAGE_LABEL"] = "Language:",
        ["LANG_ACCOUNT_TITLE"] = "Connect to RemoteAccesor",
        ["LANG_ACCOUNT_DESCRIPTION"] = "Sign in to your RemoteAccesor account to continue.",
        ["LANG_ACCOUNT_CODE_OPTION"] = "Use login code",
        ["LANG_ACCOUNT_CLASSIC_OPTION"] = "Classic sign-in",
        ["LANG_ACCOUNT_CLASSIC_NOTE"] = "Enter your username or email together with the password.",
        ["LANG_ACCOUNT_IDENTIFIER_LABEL"] = "Nickname or email:",
        ["LANG_ACCOUNT_PASSWORD_LABEL"] = "Password:",
        ["LANG_ACCOUNT_IDENTIFIER_ERROR"] = "Provide your nickname or email.",
        ["LANG_ACCOUNT_PASSWORD_ERROR"] = "Provide your password.",
        ["LANG_ACCOUNT_CODE_NOTE"] = "Enter the one-time login code you generated in the RemoteAccesor portal.",
        ["LANG_ACCOUNT_CODE_LABEL"] = "Login code:",
        ["LANG_ACCOUNT_CODE_ERROR"] = "Provide a login code to continue.",
        ["LANG_TWO_FACTOR_TITLE"] = "Two-factor verification",
        ["LANG_TWO_FACTOR_DESCRIPTION"] = "This account requires an additional verification step.",
        ["LANG_TWO_FACTOR_LABEL"] = "2FA code:",
        ["LANG_TWO_FACTOR_NOTE"] = "Enter the code from your authenticator application.",
        ["LANG_TWO_FACTOR_ERROR"] = "Provide the verification code.",
        ["LANG_PRODUCT_TITLE"] = "Select product to install",
        ["LANG_PRODUCT_DESCRIPTION"] = "Choose which RemoteAccesor component should be installed on this device.",
        ["LANG_PRODUCT_AGENT"] = "RemoteAccesor Agent",
        ["LANG_PRODUCT_AGENT_DESC"] = "Lightweight service that enables secure remote access on managed computers.",
        ["LANG_PRODUCT_PANEL"] = "RemoteAccesor Panel",
        ["LANG_PRODUCT_PANEL_DESC"] = "Administration console used to supervise and control your RemoteAccesor fleet.",
        ["LANG_INSTALLDIR_TITLE"] = "Choose install folder",
        ["LANG_INSTALLDIR_DESCRIPTION"] = "Select where RemoteAccesor will be installed.",
        ["LANG_INSTALLDIR_BROWSE"] = "Browse...",
        ["LANG_VERIFY_TITLE"] = "Ready to install",
        ["LANG_VERIFY_DESCRIPTION"] = "Click Install to begin the installation.",
        ["LANG_VERIFY_INSTALL"] = "Install",
        ["LANG_EXIT_TITLE"] = "Installation complete",
        ["LANG_EXIT_DESCRIPTION_PANEL"] = "RemoteAccesor Panel has been installed successfully.",
        ["LANG_EXIT_DESCRIPTION_AGENT"] = "RemoteAccesor Agent has been installed successfully.",
        ["LANG_EXIT_LAUNCH"] = "Launch RemoteAccesor Panel",
        ["LANG_EXIT_STARTMENU"] = "Add RemoteAccesor Panel to Start menu",
        ["LANG_EXIT_DESKTOP"] = "Create desktop shortcut",
        ["LANG_COMPAT_TITLE"] = "Verify compatibility",
        ["LANG_COMPAT_DESCRIPTION"] = "We checked your system configuration to ensure RemoteAccesor runs smoothly.",
        ["LANG_COMPAT_NOTE"] = "You can continue with the installation, but we recommend meeting the requirements below for the best experience.",
        ["LANG_COMPAT_JAVA_LABEL"] = "Java runtime (version 17 or newer)",
        ["LANG_COMPAT_OS_LABEL"] = "Windows operating system",
        ["LANG_COMPAT_BADGE_OK"] = "MET",
        ["LANG_COMPAT_BADGE_WARN"] = "ACTION NEEDED",
        ["LANG_COMPAT_STATUS_PENDING"] = "Running checks...",
        ["JAVA_STATUS_TEXT"] = "Running checks...",
        ["OS_STATUS_TEXT"] = "Running checks...",
        ["LANG_COMPAT_JAVA_OK"] = "Requirement met - Java [VERSION] detected.",
        ["LANG_COMPAT_JAVA_OUTDATED"] = "Needs attention - Java [VERSION] detected. Version [MIN_VERSION] or newer is required.",
        ["LANG_COMPAT_JAVA_MISSING"] = "Java runtime not found - install Java 17 or newer to unlock all features.",
        ["LANG_COMPAT_JAVA_BUTTON"] = "Download Java",
        ["LANG_COMPAT_OS_OK"] = "Requirement met - [OS_NAME] ([OS_VERSION]) is supported.",
        ["LANG_COMPAT_OS_OLD"] = "Needs attention - [OS_NAME] ([OS_VERSION]) detected. Windows 7 SP1 or newer is required.",
        ["LANG_COMPAT_OS_UNKNOWN"] = "We could not detect your Windows version. Make sure you are running Windows 7 SP1 or newer.",
        ["LANG_COMPAT_OS_BUTTON"] = "Learn more"
    };

    private static readonly Dictionary<string, string> PolishLanguagePack = new()
    {
        ["LANG_BUTTON_NEXT"] = "Dalej >",
        ["LANG_BUTTON_BACK"] = "< Wstecz",
        ["LANG_BUTTON_CANCEL"] = "Anuluj",
        ["LANG_BUTTON_FINISH"] = "Zakończ",
        ["LANG_BRANDING_TAGLINE"] = "Nowoczesne zdalne wsparcie dla Twojego zespołu.",
        ["LANG_LANGUAGE_TITLE"] = "Wybierz język instalatora",
        ["LANG_LANGUAGE_DESCRIPTION"] = "Wskaż język, którego chcesz używać podczas instalacji.",
        ["LANG_LANGUAGE_LABEL"] = "Język:",
        ["LANG_ACCOUNT_TITLE"] = "Połącz z kontem RemoteAccesor",
        ["LANG_ACCOUNT_DESCRIPTION"] = "Zaloguj się do konta RemoteAccesor, aby kontynuować.",
        ["LANG_ACCOUNT_CODE_OPTION"] = "Użyj kodu logowania",
        ["LANG_ACCOUNT_CLASSIC_OPTION"] = "Logowanie klasyczne",
        ["LANG_ACCOUNT_CLASSIC_NOTE"] = "Wpisz login oraz hasło, aby kontynuować.",
        ["LANG_ACCOUNT_IDENTIFIER_LABEL"] = "Nick lub adres e-mail:",
        ["LANG_ACCOUNT_PASSWORD_LABEL"] = "Hasło:",
        ["LANG_ACCOUNT_IDENTIFIER_ERROR"] = "Podaj nick lub adres e-mail.",
        ["LANG_ACCOUNT_PASSWORD_ERROR"] = "Podaj hasło.",
        ["LANG_ACCOUNT_CODE_NOTE"] = "Wprowadź jednorazowy kod logowania wygenerowany w portalu RemoteAccesor.",
        ["LANG_ACCOUNT_CODE_LABEL"] = "Kod logowania:",
        ["LANG_ACCOUNT_CODE_ERROR"] = "Aby kontynuować, podaj kod logowania.",
        ["LANG_TWO_FACTOR_TITLE"] = "Weryfikacja dwuetapowa",
        ["LANG_TWO_FACTOR_DESCRIPTION"] = "To konto wymaga dodatkowej weryfikacji.",
        ["LANG_TWO_FACTOR_LABEL"] = "Kod 2FA:",
        ["LANG_TWO_FACTOR_NOTE"] = "Wpisz kod z aplikacji uwierzytelniającej.",
        ["LANG_TWO_FACTOR_ERROR"] = "Podaj kod weryfikacyjny.",
        ["LANG_PRODUCT_TITLE"] = "Wybierz produkt do instalacji",
        ["LANG_PRODUCT_DESCRIPTION"] = "Wybierz, który komponent RemoteAccesor ma zostać zainstalowany na tym urządzeniu.",
        ["LANG_PRODUCT_AGENT"] = "RemoteAccesor Agent",
        ["LANG_PRODUCT_AGENT_DESC"] = "Lekki serwis umożliwiający bezpieczny dostęp zdalny na zarządzanych komputerach.",
        ["LANG_PRODUCT_PANEL"] = "RemoteAccesor Panel",
        ["LANG_PRODUCT_PANEL_DESC"] = "Konsola administracyjna do nadzoru i sterowania flotą RemoteAccesor.",
        ["LANG_INSTALLDIR_TITLE"] = "Wybierz folder instalacyjny",
        ["LANG_INSTALLDIR_DESCRIPTION"] = "Określ, gdzie ma zostać zainstalowany RemoteAccesor.",
        ["LANG_INSTALLDIR_BROWSE"] = "Przeglądaj...",
        ["LANG_VERIFY_TITLE"] = "Gotowe do instalacji",
        ["LANG_VERIFY_DESCRIPTION"] = "Kliknij Instaluj, aby rozpocząć instalację.",
        ["LANG_VERIFY_INSTALL"] = "Instaluj",
        ["LANG_EXIT_TITLE"] = "Instalacja zakończona",
        ["LANG_EXIT_DESCRIPTION_PANEL"] = "RemoteAccesor Panel został pomyślnie zainstalowany.",
        ["LANG_EXIT_DESCRIPTION_AGENT"] = "RemoteAccesor Agent został pomyślnie zainstalowany.",
        ["LANG_EXIT_LAUNCH"] = "Uruchom RemoteAccesor Panel",
        ["LANG_EXIT_STARTMENU"] = "Dodaj RemoteAccesor Panel do menu Start",
        ["LANG_EXIT_DESKTOP"] = "Utwórz skrót na pulpicie",
        ["LANG_COMPAT_TITLE"] = "Zweryfikuj zgodność",
        ["LANG_COMPAT_DESCRIPTION"] = "Sprawdziliśmy konfigurację systemu, aby upewnić się, że RemoteAccesor będzie działać płynnie.",
        ["LANG_COMPAT_NOTE"] = "Możesz kontynuować instalację, ale zalecamy spełnienie poniższych wymagań dla najlepszego działania.",
        ["LANG_COMPAT_JAVA_LABEL"] = "Środowisko Java (wersja 17 lub nowsza)",
        ["LANG_COMPAT_OS_LABEL"] = "System operacyjny Windows",
        ["LANG_COMPAT_BADGE_OK"] = "SPEŁNIONE",
        ["LANG_COMPAT_BADGE_WARN"] = "WYMAGA DZIAŁANIA",
        ["LANG_COMPAT_STATUS_PENDING"] = "Trwa weryfikacja...",
        ["JAVA_STATUS_TEXT"] = "Trwa weryfikacja...",
        ["OS_STATUS_TEXT"] = "Trwa weryfikacja...",
        ["LANG_COMPAT_JAVA_OK"] = "Spełnione - wykryto Java [VERSION].",
        ["LANG_COMPAT_JAVA_OUTDATED"] = "Wymaga działania - wykryto Java [VERSION]. Wymagana jest wersja [MIN_VERSION] lub nowsza.",
        ["LANG_COMPAT_JAVA_MISSING"] = "Nie znaleziono Java - zainstaluj Java 17 lub nowszą, aby w pełni korzystać z aplikacji.",
        ["LANG_COMPAT_JAVA_BUTTON"] = "Pobierz Javę",
        ["LANG_COMPAT_OS_OK"] = "Spełnione - [OS_NAME] ([OS_VERSION]) jest wspierany.",
        ["LANG_COMPAT_OS_OLD"] = "Wymaga działania - wykryto [OS_NAME] ([OS_VERSION]). Wymagany jest co najmniej Windows 7 SP1 lub nowszy.",
        ["LANG_COMPAT_OS_UNKNOWN"] = "Nie można określić wersji systemu operacyjnego. Upewnij się, że korzystasz z Windows 7 SP1 lub nowszego.",
        ["LANG_COMPAT_OS_BUTTON"] = "Dowiedz się więcej"
    };

    private static string ComposeTwoFactorPrompt(Session session, string? display)
    {
        var baseText = session.TryGet("LANG_TWO_FACTOR_DESCRIPTION");
        if (string.IsNullOrWhiteSpace(display))
        {
            return baseText;
        }

        return string.Concat(baseText, " (", display!.Trim(), ")");
    }

    private static string ReadResponseBody(HttpWebResponse response)
    {
        try
        {
            using var stream = response.GetResponseStream();
            if (stream == null)
            {
                return string.Empty;
            }

            using var reader = new StreamReader(stream, Encoding.UTF8);
            return reader.ReadToEnd();
        }
        catch
        {
            return string.Empty;
        }
    }

    private static string SerializeJson(IDictionary<string, string> payload)
    {
        var builder = new StringBuilder();
        builder.Append('{');
        var first = true;
        foreach (var pair in payload)
        {
            if (!first)
            {
                builder.Append(',');
            }
            first = false;
            builder.Append('"');
            builder.Append(JsonEscape(pair.Key));
            builder.Append('"');
            builder.Append(':');
            builder.Append('"');
            builder.Append(JsonEscape(pair.Value));
            builder.Append('"');
        }
        builder.Append('}');
        return builder.ToString();
    }

    private static string JsonEscape(string value)
    {
        if (value == null)
        {
            return string.Empty;
        }

        var builder = new StringBuilder();
        foreach (var ch in value)
        {
            switch (ch)
            {
                case '\\':
                    builder.Append("\\\\");
                    break;
                case '\"':
                    builder.Append("\\\"");
                    break;
                case '\n':
                    builder.Append("\\n");
                    break;
                case '\r':
                    builder.Append("\\r");
                    break;
                case '\t':
                    builder.Append("\\t");
                    break;
                case '\b':
                    builder.Append("\\b");
                    break;
                case '\f':
                    builder.Append("\\f");
                    break;
                default:
                    if (ch < 32)
                    {
                        builder.Append("\\u");
                        builder.Append(((int)ch).ToString("x4", CultureInfo.InvariantCulture));
                    }
                    else
                    {
                        builder.Append(ch);
                    }
                    break;
            }
        }

        return builder.ToString();
    }

    private static string EnsureTrailingSlash(string value)
    {
        return value.EndsWith("/", StringComparison.Ordinal) ? value : value + "/";
    }

    private static ActionResult Execute(Session session, string actionName, Action action)
    {
        try
        {
            session.Log($"RemoteAccesor CustomAction: {actionName} starting");
            action();
            session.Log($"RemoteAccesor CustomAction: {actionName} completed successfully");
            return ActionResult.Success;
        }
        catch (CustomActionException)
        {
            session.Log($"RemoteAccesor CustomAction: {actionName} failed with a handled error");
            return ActionResult.Failure;
        }
        catch (Exception ex)
        {
            session.Log($"RemoteAccesor CustomAction: {actionName} unexpected error: {ex}");
            ShowError(session, "Wystąpił nieoczekiwany błąd instalatora.");
            return ActionResult.Failure;
        }
    }

    private static void ShowError(Session session, string? message)
    {
        using var record = new Record(0);
        record.FormatString = string.IsNullOrWhiteSpace(message)
            ? "Wystąpił nieoczekiwany błąd podczas łączenia z kontem RemoteAccesor."
            : message;
        session.Message(InstallMessage.Error, record);
    }

    private static void FailWithUserMessage(Session session, string? message)
    {
        ShowError(session, message);
        throw new CustomActionException(message ?? "RemoteAccesor custom action failure");
    }

    private static int ParseInt(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return 0;
        }

        return int.TryParse(value, NumberStyles.Integer, CultureInfo.InvariantCulture, out var parsed)
            ? parsed
            : 0;
    }

    private static HttpStatusCode GetStatusCode(HttpWebResponse response)
    {
        return response?.StatusCode ?? HttpStatusCode.InternalServerError;
    }

    private static string DetectJavaVersion(Session session)
    {
        string? bestVersion = null;
        foreach (var view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
        {
            foreach (var path in JavaRegistryPaths)
            {
                var version = ReadRegistryValue(RegistryHive.LocalMachine, view, path).TrimToNull();
                if (!string.IsNullOrEmpty(version))
                {
                    var normalized = NormalizeJavaVersion(version!);
                    if (string.IsNullOrEmpty(normalized))
                    {
                        continue;
                    }

                    if (bestVersion == null || CompareVersions(normalized, bestVersion) > 0)
                    {
                        bestVersion = normalized;
                    }
                }
            }
        }

        session.Log(bestVersion == null
            ? "Java runtime not detected in registry."
            : $"Java runtime detected: {bestVersion}");
        return bestVersion ?? string.Empty;
    }

    private static readonly string[] JavaRegistryPaths =
    {
        @"SOFTWARE\\JavaSoft\\JDK\\CurrentVersion",
        @"SOFTWARE\\JavaSoft\\JRE\\CurrentVersion",
        @"SOFTWARE\\Eclipse Foundation\\JDK\\CurrentVersion"
    };

    private static string NormalizeJavaVersion(string rawVersion)
    {
        if (string.IsNullOrWhiteSpace(rawVersion))
        {
            return string.Empty;
        }

        var version = rawVersion.Trim();
        var plusIndex = version.IndexOf('+');
        return plusIndex > 0 ? version.Substring(0, plusIndex) : version;
    }

    private static string ResolveOsName(int versionCode)
    {
        return versionCode switch
        {
            501 => "Windows XP",
            600 => "Windows Vista",
            601 => "Windows 7",
            602 => "Windows 8",
            603 => "Windows 8.1",
            1000 => "Windows 10",
            1001 => "Windows 11",
            _ => "Windows"
        };
    }

    private static string FormatOsVersion(int versionCode, int servicePackLevel)
    {
        if (versionCode <= 0)
        {
            return string.Empty;
        }

        var major = versionCode / 100;
        var minor = versionCode % 100;
        var formatted = $"{major}.{minor}";

        if (versionCode == 601 && servicePackLevel > 0)
        {
            formatted += $" SP{servicePackLevel}";
        }

        return formatted;
    }

    private static string? FormatMessage(string? template, string placeholder, string value)
    {
        if (string.IsNullOrWhiteSpace(template))
        {
            return template;
        }

        return Regex.Replace(template, Regex.Escape(placeholder), value, RegexOptions.IgnoreCase);
    }

    private static string? FormatMessage(string? template, string placeholder1, string value1, string placeholder2, string value2)
    {
        var firstPass = FormatMessage(template, placeholder1, value1);
        return firstPass == null ? null : FormatMessage(firstPass, placeholder2, value2);
    }

    private static int CompareVersions(string versionA, string versionB)
    {
        var partsA = versionA.Split('.');
        var partsB = versionB.Split('.');
        var maxParts = Math.Max(partsA.Length, partsB.Length);

        for (var i = 0; i < maxParts; i++)
        {
            var partA = i < partsA.Length ? SafeParse(partsA[i]) : 0;
            var partB = i < partsB.Length ? SafeParse(partsB[i]) : 0;
            if (partA > partB)
            {
                return 1;
            }

            if (partA < partB)
            {
                return -1;
            }
        }

        return 0;
    }

    private static int SafeParse(string? value)
    {
        return int.TryParse(value, NumberStyles.Integer, CultureInfo.InvariantCulture, out var parsed) ? parsed : 0;
    }

    private static string ReadRegistryValue(RegistryHive hive, RegistryView view, string path)
    {
        try
        {
            using var baseKey = RegistryKey.OpenBaseKey(hive, view);
            using var key = baseKey.OpenSubKey(path, false);
            return key?.GetValue(null)?.ToString() ?? string.Empty;
        }
        catch
        {
            return string.Empty;
        }
    }

    private static string TryGet(this Session session, string property)
    {
        try
        {
            return session[property] ?? string.Empty;
        }
        catch
        {
            return string.Empty;
        }
    }

    private static string? TrimToNull(this string? value)
    {
        return string.IsNullOrWhiteSpace(value) ? null : value.Trim();
    }

    private sealed class CustomActionException : Exception
    {
        public CustomActionException(string message)
            : base(message)
        {
        }
    }
}

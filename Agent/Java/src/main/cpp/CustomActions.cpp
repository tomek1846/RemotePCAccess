#include <windows.h>
#include <msi.h>
#include <msiquery.h>
#include <winhttp.h>
#include <shellapi.h>
#include <string>
#include <vector>
#include <map>
#include <functional>
#include <cwctype>
#include <cwchar>
#include <algorithm>
#include <stdexcept>
#include <memory>
#include <sstream>

#pragma comment(lib, "Msi.lib")
#pragma comment(lib, "Winhttp.lib")
#pragma comment(lib, "Shell32.lib")
#pragma comment(lib, "Advapi32.lib")

namespace
{
    constexpr wchar_t kDefaultLoginBase[] = L"https://remoteaccessor.tomekf1846.pl";
    constexpr wchar_t kDefaultApiBase[] = L"https://remoteaccessor.com/API/Instalator/";

    class CustomActionException : public std::runtime_error
    {
    public:
        explicit CustomActionException(std::wstring message)
            : std::runtime_error("CustomActionException"), message_(std::move(message))
        {
        }

        const std::wstring &message() const noexcept
        {
            return message_;
        }

    private:
        std::wstring message_;
    };

    std::wstring SystemMessage(DWORD error)
    {
        LPWSTR buffer = nullptr;
        DWORD size = FormatMessageW(FORMAT_MESSAGE_ALLOCATE_BUFFER | FORMAT_MESSAGE_FROM_SYSTEM | FORMAT_MESSAGE_IGNORE_INSERTS,
                                    nullptr,
                                    error,
                                    MAKELANGID(LANG_NEUTRAL, SUBLANG_DEFAULT),
                                    reinterpret_cast<LPWSTR>(&buffer),
                                    0,
                                    nullptr);
        std::wstring message;
        if (size != 0 && buffer != nullptr)
        {
            message.assign(buffer, size);
            LocalFree(buffer);
        }
        if (!message.empty())
        {
            while (!message.empty() && (message.back() == L'\r' || message.back() == L'\n'))
            {
                message.pop_back();
            }
        }
        if (message.empty())
        {
            message = L"System error " + std::to_wstring(error);
        }
        return message;
    }

    std::wstring Trim(const std::wstring &value)
    {
        if (value.empty())
        {
            return value;
        }
        size_t start = 0;
        size_t end = value.size();
        while (start < end && iswspace(static_cast<unsigned short>(value[start])))
        {
            ++start;
        }
        while (end > start && iswspace(static_cast<unsigned short>(value[end - 1])))
        {
            --end;
        }
        return value.substr(start, end - start);
    }

    std::wstring TrimToEmpty(const std::wstring &value)
    {
        return Trim(value);
    }

    std::wstring TrimToNull(const std::wstring &value)
    {
        auto trimmed = Trim(value);
        return trimmed.empty() ? std::wstring() : trimmed;
    }

    void Log(MSIHANDLE hInstall, const std::wstring &message)
    {
        PMSIHANDLE record = MsiCreateRecord(2);
        if (!record)
        {
            return;
        }
        MsiRecordSetStringW(record, 0, L"REMOTEACCESOR CA: [1]");
        MsiRecordSetStringW(record, 1, message.c_str());
        MsiProcessMessage(hInstall, INSTALLMESSAGE_INFO, record);
    }

    void ShowError(MSIHANDLE hInstall, const std::wstring &message)
    {
        PMSIHANDLE record = MsiCreateRecord(0);
        if (!record)
        {
            return;
        }
        if (message.empty())
        {
            MsiRecordSetStringW(record, 0, L"Wystąpił nieoczekiwany błąd podczas łączenia z kontem RemoteAccessor.");
        }
        else
        {
            MsiRecordSetStringW(record, 0, message.c_str());
        }
        MsiProcessMessage(hInstall, INSTALLMESSAGE_ERROR, record);
    }

    [[noreturn]] void FailWithUserMessage(MSIHANDLE hInstall, const std::wstring &message)
    {
        ShowError(hInstall, message);
        throw CustomActionException(message.empty() ? L"RemoteAccessor custom action failure" : message);
    }

    std::wstring GetProperty(MSIHANDLE hInstall, const std::wstring &name)
    {
        DWORD length = 0;
        UINT status = MsiGetPropertyW(hInstall, name.c_str(), nullptr, &length);
        if (status != ERROR_SUCCESS && status != ERROR_MORE_DATA)
        {
            return std::wstring();
        }
        std::wstring buffer;
        buffer.resize(length + 1);
        status = MsiGetPropertyW(hInstall, name.c_str(), buffer.data(), &length);
        if (status != ERROR_SUCCESS)
        {
            return std::wstring();
        }
        buffer.resize(length);
        return buffer;
    }

    void SetProperty(MSIHANDLE hInstall, const std::wstring &name, const std::wstring &value)
    {
        UINT status = MsiSetPropertyW(hInstall, name.c_str(), value.c_str());
        if (status != ERROR_SUCCESS)
        {
            std::wstring message = L"Nie można ustawić właściwości instalatora: ";
            message += name;
            message += L" (";
            message += std::to_wstring(status);
            message += L")";
            throw CustomActionException(message);
        }
    }

    UINT Execute(MSIHANDLE hInstall, const wchar_t *actionName, const std::function<void()> &callback)
    {
        try
        {
            Log(hInstall, std::wstring(L"RemoteAccessor CustomAction: ") + actionName + L" starting");
            callback();
            Log(hInstall, std::wstring(L"RemoteAccessor CustomAction: ") + actionName + L" completed successfully");
            return ERROR_SUCCESS;
        }
        catch (const CustomActionException &)
        {
            Log(hInstall, std::wstring(L"RemoteAccessor CustomAction: ") + actionName + L" failed with a handled error");
            return ERROR_INSTALL_FAILURE;
        }
        catch (const std::exception &)
        {
            Log(hInstall, std::wstring(L"RemoteAccessor CustomAction: ") + actionName + L" unexpected error");
            ShowError(hInstall, L"Wystąpił nieoczekiwany błąd instalatora.");
            return ERROR_INSTALL_FAILURE;
        }
    }

    std::wstring EnsureTrailingSlash(const std::wstring &value)
    {
        if (!value.empty() && (value.back() == L'/' || value.back() == L'\\'))
        {
            return value;
        }
        return value + L"/";
    }

    std::wstring ToLowerInvariant(const std::wstring &value)
    {
        std::wstring result(value.size(), L'\0');
        std::transform(value.begin(), value.end(), result.begin(), [](wchar_t ch) { return static_cast<wchar_t>(towlower(ch)); });
        return result;
    }

    std::wstring ReplaceInsensitive(const std::wstring &input, const std::wstring &placeholder, const std::wstring &replacement)
    {
        if (input.empty() || placeholder.empty())
        {
            return input;
        }
        std::wstring lowerInput = ToLowerInvariant(input);
        std::wstring lowerPlaceholder = ToLowerInvariant(placeholder);
        std::wstring lowerReplacement = ToLowerInvariant(replacement);
        std::wstring result = input;
        size_t searchPosition = 0;
        while (true)
        {
            size_t found = lowerInput.find(lowerPlaceholder, searchPosition);
            if (found == std::wstring::npos)
            {
                break;
            }
            result.replace(found, placeholder.size(), replacement);
            lowerInput.replace(found, placeholder.size(), lowerReplacement);
            searchPosition = found + replacement.size();
        }
        return result;
    }

    std::wstring FormatMessage(const std::wstring &templateText, const std::wstring &placeholder, const std::wstring &value)
    {
        if (templateText.empty())
        {
            return templateText;
        }
        return ReplaceInsensitive(templateText, placeholder, value);
    }

    std::wstring FormatMessage(const std::wstring &templateText,
                               const std::wstring &placeholder1,
                               const std::wstring &value1,
                               const std::wstring &placeholder2,
                               const std::wstring &value2)
    {
        auto first = FormatMessage(templateText, placeholder1, value1);
        if (first.empty())
        {
            return first;
        }
        return FormatMessage(first, placeholder2, value2);
    }

    int SafeParse(const std::wstring &value)
    {
        if (value.empty())
        {
            return 0;
        }
        wchar_t *end = nullptr;
        long parsed = wcstol(value.c_str(), &end, 10);
        if (end == value.c_str())
        {
            return 0;
        }
        return static_cast<int>(parsed);
    }

    int ParseInt(const std::wstring &value)
    {
        return SafeParse(value);
    }

    int CompareVersions(const std::wstring &versionA, const std::wstring &versionB)
    {
        size_t startA = 0;
        size_t startB = 0;
        while (startA < versionA.size() || startB < versionB.size())
        {
            size_t endA = versionA.find(L'.', startA);
            size_t endB = versionB.find(L'.', startB);
            if (endA == std::wstring::npos)
            {
                endA = versionA.size();
            }
            if (endB == std::wstring::npos)
            {
                endB = versionB.size();
            }
            int partA = SafeParse(versionA.substr(startA, endA - startA));
            int partB = SafeParse(versionB.substr(startB, endB - startB));
            if (partA > partB)
            {
                return 1;
            }
            if (partA < partB)
            {
                return -1;
            }
            startA = endA == versionA.size() ? endA : endA + 1;
            startB = endB == versionB.size() ? endB : endB + 1;
        }
        return 0;
    }

    bool IsHighSurrogate(wchar_t ch)
    {
        return ch >= 0xD800 && ch <= 0xDBFF;
    }

    bool IsLowSurrogate(wchar_t ch)
    {
        return ch >= 0xDC00 && ch <= 0xDFFF;
    }

    void AppendUtf8(const wchar_t *data, size_t length, std::string &output)
    {
        if (length == 0)
        {
            return;
        }
        int required = WideCharToMultiByte(CP_UTF8, 0, data, static_cast<int>(length), nullptr, 0, nullptr, nullptr);
        if (required <= 0)
        {
            return;
        }
        std::string buffer(static_cast<size_t>(required), '\0');
        WideCharToMultiByte(CP_UTF8, 0, data, static_cast<int>(length), buffer.data(), required, nullptr, nullptr);
        output.append(buffer);
    }

    std::string JsonEscape(const std::wstring &value)
    {
        std::string result;
        for (size_t i = 0; i < value.size(); ++i)
        {
            wchar_t ch = value[i];
            switch (ch)
            {
            case L'\\':
                result += "\\\\";
                break;
            case L'\"':
                result += "\\\"";
                break;
            case L'\n':
                result += "\\n";
                break;
            case L'\r':
                result += "\\r";
                break;
            case L'\t':
                result += "\\t";
                break;
            case L'\b':
                result += "\\b";
                break;
            case L'\f':
                result += "\\f";
                break;
            default:
                if (ch < 32)
                {
                    wchar_t buffer[7];
                    swprintf_s(buffer, L"\\u%04x", static_cast<unsigned int>(ch));
                    AppendUtf8(buffer, wcslen(buffer), result);
                }
                else if (IsHighSurrogate(ch) && (i + 1) < value.size() && IsLowSurrogate(value[i + 1]))
                {
                    AppendUtf8(&value[i], 2, result);
                    ++i;
                }
                else
                {
                    AppendUtf8(&value[i], 1, result);
                }
                break;
            }
        }
        return result;
    }

    std::string SerializeJson(const std::map<std::wstring, std::wstring> &payload)
    {
        std::string builder;
        builder.push_back('{');
        bool first = true;
        for (const auto &pair : payload)
        {
            if (!first)
            {
                builder.push_back(',');
            }
            first = false;
            builder.push_back('"');
            builder += JsonEscape(pair.first);
            builder.push_back('"');
            builder.push_back(':');
            builder.push_back('"');
            builder += JsonEscape(pair.second);
            builder.push_back('"');
        }
        builder.push_back('}');
        return builder;
    }

    std::wstring WideFromUtf8(const std::string &value)
    {
        if (value.empty())
        {
            return std::wstring();
        }
        int required = MultiByteToWideChar(CP_UTF8, 0, value.c_str(), static_cast<int>(value.size()), nullptr, 0);
        if (required <= 0)
        {
            return std::wstring();
        }
        std::wstring buffer(static_cast<size_t>(required), L'\0');
        MultiByteToWideChar(CP_UTF8, 0, value.c_str(), static_cast<int>(value.size()), buffer.data(), required);
        return buffer;
    }

    struct HttpResponse
    {
        DWORD statusCode = 0;
        std::wstring appLoginHeader;
        std::wstring messageHeader;
        std::wstring challengeHeader;
        std::wstring displayHeader;
        std::string body;
    };

    std::wstring QueryHeader(HINTERNET request, const wchar_t *name)
    {
        DWORD bufferLength = 0;
        if (!WinHttpQueryHeaders(request,
                                 WINHTTP_QUERY_CUSTOM,
                                 name,
                                 nullptr,
                                 &bufferLength,
                                 WINHTTP_NO_HEADER_INDEX))
        {
            DWORD error = GetLastError();
            if (error == ERROR_WINHTTP_HEADER_NOT_FOUND)
            {
                return std::wstring();
            }
            if (error != ERROR_INSUFFICIENT_BUFFER)
            {
                return std::wstring();
            }
        }
        std::wstring buffer;
        buffer.resize(bufferLength / sizeof(wchar_t));
        if (!WinHttpQueryHeaders(request,
                                 WINHTTP_QUERY_CUSTOM,
                                 name,
                                 buffer.data(),
                                 &bufferLength,
                                 WINHTTP_NO_HEADER_INDEX))
        {
            return std::wstring();
        }
        if (!buffer.empty() && buffer.back() == L'\0')
        {
            buffer.pop_back();
        }
        return Trim(buffer);
    }

    HttpResponse PerformHttpPost(MSIHANDLE hInstall, const std::wstring &relativePath, const std::string &body)
    {
        std::wstring baseUrl = TrimToEmpty(GetProperty(hInstall, L"INSTALLER_API_BASE_URL"));
        if (baseUrl.empty())
        {
            baseUrl = kDefaultApiBase;
        }
        baseUrl = EnsureTrailingSlash(baseUrl);
        std::wstring url = baseUrl + relativePath;

        std::wstring urlBuffer = url;
        URL_COMPONENTSW components;
        ZeroMemory(&components, sizeof(components));
        components.dwStructSize = sizeof(components);
        components.dwSchemeLength = static_cast<DWORD>(-1);
        components.dwHostNameLength = static_cast<DWORD>(-1);
        components.dwUrlPathLength = static_cast<DWORD>(-1);
        components.dwExtraInfoLength = static_cast<DWORD>(-1);

        if (!WinHttpCrackUrl(urlBuffer.data(), 0, 0, &components))
        {
            DWORD error = GetLastError();
            std::wstring message = L"Nie można przygotować połączenia HTTP: ";
            message += SystemMessage(error);
            FailWithUserMessage(hInstall, message);
        }

        std::wstring host(components.lpszHostName, components.dwHostNameLength);
        std::wstring path(components.lpszUrlPath, components.dwUrlPathLength);
        std::wstring extra(components.lpszExtraInfo, components.dwExtraInfoLength);
        std::wstring resource = path + extra;
        if (resource.empty())
        {
            resource = L"/";
        }

        HINTERNET session = WinHttpOpen(L"RemoteAccessor-Installer",
                                        WINHTTP_ACCESS_TYPE_DEFAULT_PROXY,
                                        WINHTTP_NO_PROXY_NAME,
                                        WINHTTP_NO_PROXY_BYPASS,
                                        0);
        if (!session)
        {
            DWORD error = GetLastError();
            std::wstring message = L"Nie można przygotować połączenia HTTP: ";
            message += SystemMessage(error);
            FailWithUserMessage(hInstall, message);
        }

        DWORD secureProtocols = WINHTTP_FLAG_SECURE_PROTOCOL_TLS1 | WINHTTP_FLAG_SECURE_PROTOCOL_TLS1_1 | WINHTTP_FLAG_SECURE_PROTOCOL_TLS1_2;
        WinHttpSetOption(session, WINHTTP_OPTION_SECURE_PROTOCOLS, &secureProtocols, sizeof(secureProtocols));

        HINTERNET connection = WinHttpConnect(session, host.c_str(), components.nPort, 0);
        if (!connection)
        {
            DWORD error = GetLastError();
            WinHttpCloseHandle(session);
            std::wstring message = L"Nie można przygotować połączenia HTTP: ";
            message += SystemMessage(error);
            FailWithUserMessage(hInstall, message);
        }

        DWORD flags = (components.nScheme == INTERNET_SCHEME_HTTPS) ? WINHTTP_FLAG_SECURE : 0;
        HINTERNET request = WinHttpOpenRequest(connection,
                                               L"POST",
                                               resource.c_str(),
                                               nullptr,
                                               WINHTTP_NO_REFERER,
                                               WINHTTP_DEFAULT_ACCEPT_TYPES,
                                               flags);
        if (!request)
        {
            DWORD error = GetLastError();
            WinHttpCloseHandle(connection);
            WinHttpCloseHandle(session);
            std::wstring message = L"Nie można przygotować połączenia HTTP: ";
            message += SystemMessage(error);
            FailWithUserMessage(hInstall, message);
        }

        const wchar_t *userAgentHeader = L"User-Agent: RemoteAccessor-Installer\r\n";
        WinHttpAddRequestHeaders(request, userAgentHeader, -1L, WINHTTP_ADDREQ_FLAG_ADD | WINHTTP_ADDREQ_FLAG_REPLACE);
        const wchar_t *contentHeaders = L"Content-Type: application/json\r\nAccept: application/json\r\n";
        WinHttpAddRequestHeaders(request, contentHeaders, -1L, WINHTTP_ADDREQ_FLAG_ADD);

        DWORD bodyLength = static_cast<DWORD>(body.size());
        if (!WinHttpSendRequest(request,
                                WINHTTP_NO_ADDITIONAL_HEADERS,
                                0,
                                body.empty() ? WINHTTP_NO_REQUEST_DATA : const_cast<char *>(body.data()),
                                bodyLength,
                                bodyLength,
                                0))
        {
            DWORD error = GetLastError();
            WinHttpCloseHandle(request);
            WinHttpCloseHandle(connection);
            WinHttpCloseHandle(session);
            std::wstring message = L"Nie udało się połączyć z serwerem: ";
            message += SystemMessage(error);
            FailWithUserMessage(hInstall, message);
        }

        if (!WinHttpReceiveResponse(request, nullptr))
        {
            DWORD error = GetLastError();
            WinHttpCloseHandle(request);
            WinHttpCloseHandle(connection);
            WinHttpCloseHandle(session);
            std::wstring message = L"Nie udało się połączyć z serwerem: ";
            message += SystemMessage(error);
            FailWithUserMessage(hInstall, message);
        }

        HttpResponse response;
        DWORD statusCode = 0;
        DWORD statusSize = sizeof(statusCode);
        if (WinHttpQueryHeaders(request,
                                WINHTTP_QUERY_STATUS_CODE | WINHTTP_QUERY_FLAG_NUMBER,
                                WINHTTP_HEADER_NAME_BY_INDEX,
                                &statusCode,
                                &statusSize,
                                WINHTTP_NO_HEADER_INDEX))
        {
            response.statusCode = statusCode;
        }
        else
        {
            response.statusCode = 0;
        }

        std::string responseBody;
        DWORD available = 0;
        while (true)
        {
            if (!WinHttpQueryDataAvailable(request, &available))
            {
                DWORD error = GetLastError();
                if (error != ERROR_SUCCESS)
                {
                    WinHttpCloseHandle(request);
                    WinHttpCloseHandle(connection);
                    WinHttpCloseHandle(session);
                    std::wstring message = L"Nie udało się połączyć z serwerem: ";
                    message += SystemMessage(error);
                    FailWithUserMessage(hInstall, message);
                }
                break;
            }

            if (available == 0)
            {
                break;
            }

            std::string buffer;
            buffer.resize(available);
            DWORD read = 0;
            if (!WinHttpReadData(request, buffer.data(), available, &read))
            {
                DWORD error = GetLastError();
                WinHttpCloseHandle(request);
                WinHttpCloseHandle(connection);
                WinHttpCloseHandle(session);
                std::wstring message = L"Nie udało się połączyć z serwerem: ";
                message += SystemMessage(error);
                FailWithUserMessage(hInstall, message);
            }
            buffer.resize(read);
            responseBody.append(buffer);
            if (read == 0)
            {
                break;
            }
        }

        response.body = std::move(responseBody);
        response.appLoginHeader = QueryHeader(request, L"X-RemoteAccessor-App-Login");
        response.messageHeader = QueryHeader(request, L"X-RemoteAccessor-Message");
        response.challengeHeader = QueryHeader(request, L"X-RemoteAccessor-Challenge");
        response.displayHeader = QueryHeader(request, L"X-RemoteAccessor-Display");

        WinHttpCloseHandle(request);
        WinHttpCloseHandle(connection);
        WinHttpCloseHandle(session);

        return response;
    }

    std::wstring ComposeTwoFactorPrompt(MSIHANDLE hInstall, const std::wstring &display)
    {
        std::wstring baseText = GetProperty(hInstall, L"LANG_TWO_FACTOR_DESCRIPTION");
        if (display.empty())
        {
            return baseText;
        }
        std::wstring result = baseText;
        result.append(L" (");
        result.append(display);
        result.append(L")");
        return result;
    }

    std::wstring ResolveOsName(int versionCode)
    {
        switch (versionCode)
        {
        case 501:
            return L"Windows XP";
        case 600:
            return L"Windows Vista";
        case 601:
            return L"Windows 7";
        case 602:
            return L"Windows 8";
        case 603:
            return L"Windows 8.1";
        case 1000:
            return L"Windows 10";
        case 1001:
            return L"Windows 11";
        default:
            return L"Windows";
        }
    }

    std::wstring FormatOsVersion(int versionCode, int servicePackLevel)
    {
        if (versionCode <= 0)
        {
            return std::wstring();
        }
        int major = versionCode / 100;
        int minor = versionCode % 100;
        std::wstring formatted = std::to_wstring(major);
        formatted.push_back(L'.');
        formatted += std::to_wstring(minor);
        if (versionCode == 601 && servicePackLevel > 0)
        {
            formatted += L" SP";
            formatted += std::to_wstring(servicePackLevel);
        }
        return formatted;
    }

    std::wstring NormalizeJavaVersion(const std::wstring &rawVersion)
    {
        if (rawVersion.empty())
        {
            return std::wstring();
        }
        std::wstring version = Trim(rawVersion);
        size_t plusIndex = version.find(L'+');
        if (plusIndex != std::wstring::npos && plusIndex > 0)
        {
            return version.substr(0, plusIndex);
        }
        return version;
    }

    std::wstring ReadRegistryValue(HKEY hive, REGSAM samDesired, const std::wstring &path)
    {
        HKEY key = nullptr;
        LONG status = RegOpenKeyExW(hive, path.c_str(), 0, KEY_READ | samDesired, &key);
        if (status != ERROR_SUCCESS)
        {
            return std::wstring();
        }
        DWORD type = 0;
        DWORD size = 0;
        status = RegQueryValueExW(key, nullptr, nullptr, &type, nullptr, &size);
        if (status != ERROR_SUCCESS || (type != REG_SZ && type != REG_EXPAND_SZ))
        {
            RegCloseKey(key);
            return std::wstring();
        }
        std::wstring buffer;
        buffer.resize(size / sizeof(wchar_t));
        status = RegQueryValueExW(key, nullptr, nullptr, &type, reinterpret_cast<LPBYTE>(buffer.data()), &size);
        RegCloseKey(key);
        if (status != ERROR_SUCCESS)
        {
            return std::wstring();
        }
        if (!buffer.empty() && buffer.back() == L'\0')
        {
            buffer.pop_back();
        }
        return Trim(buffer);
    }

    std::wstring DetectJavaVersion(MSIHANDLE hInstall)
    {
        static const std::wstring paths[] = {
            L"SOFTWARE\\JavaSoft\\JDK\\CurrentVersion",
            L"SOFTWARE\\JavaSoft\\JRE\\CurrentVersion",
            L"SOFTWARE\\Eclipse Foundation\\JDK\\CurrentVersion"};

        std::wstring bestVersion;
        const REGSAM views[] = {KEY_WOW64_64KEY, KEY_WOW64_32KEY};
        for (auto view : views)
        {
            for (const auto &path : paths)
            {
                std::wstring raw = ReadRegistryValue(HKEY_LOCAL_MACHINE, view, path);
                if (raw.empty())
                {
                    continue;
                }
                std::wstring normalized = NormalizeJavaVersion(raw);
                if (normalized.empty())
                {
                    continue;
                }
                if (bestVersion.empty() || CompareVersions(normalized, bestVersion) > 0)
                {
                    bestVersion = normalized;
                }
            }
        }

        if (bestVersion.empty())
        {
            Log(hInstall, L"Java runtime not detected in registry.");
        }
        else
        {
            Log(hInstall, L"Java runtime detected: " + bestVersion);
        }
        return bestVersion;
    }

    void ResetLoginState(MSIHANDLE hInstall)
    {
        SetProperty(hInstall, L"APP_LOGIN_TOKEN", L"");
        SetProperty(hInstall, L"LOGIN_TWO_FACTOR_REQUIRED", L"0");
        SetProperty(hInstall, L"TWO_FACTOR_CHALLENGE", L"");
        SetProperty(hInstall, L"TWO_FACTOR_CODE", L"");
        SetProperty(hInstall, L"TWO_FACTOR_PROMPT", GetProperty(hInstall, L"LANG_TWO_FACTOR_DESCRIPTION"));
    }

    void HandleLoginResponse(MSIHANDLE hInstall, const HttpResponse &response)
    {
        if (response.statusCode == 200)
        {
            std::wstring token = TrimToNull(response.appLoginHeader);
            if (token.empty())
            {
                FailWithUserMessage(hInstall, L"Serwer nie zwrócił identyfikatora logowania.");
            }
            SetProperty(hInstall, L"APP_LOGIN_TOKEN", token);
            SetProperty(hInstall, L"LOGIN_TWO_FACTOR_REQUIRED", L"0");
            return;
        }

        std::wstring message = TrimToNull(response.messageHeader);
        if (message.empty())
        {
            std::wstring bodyMessage = TrimToNull(WideFromUtf8(response.body));
            if (!bodyMessage.empty())
            {
                message = bodyMessage;
            }
        }
        if (message.empty())
        {
            message = L"Nie udało się wykonać żądania (HTTP " + std::to_wstring(response.statusCode) + L").";
        }
        FailWithUserMessage(hInstall, message);
    }

    void HandleCodeLogin(MSIHANDLE hInstall)
    {
        std::wstring code = TrimToEmpty(GetProperty(hInstall, L"LOGIN_CODE"));
        if (code.empty())
        {
            FailWithUserMessage(hInstall, TrimToEmpty(GetProperty(hInstall, L"LANG_ACCOUNT_CODE_ERROR")));
        }

        std::map<std::wstring, std::wstring> payload = {
            {L"id", code},
            {L"client", L"installer"},
            {L"method", L"code"}};

        HttpResponse response = PerformHttpPost(hInstall, L"loginkey.php", SerializeJson(payload));
        HandleLoginResponse(hInstall, response);
    }

    void HandlePasswordLogin(MSIHANDLE hInstall)
    {
        std::wstring identifier = TrimToEmpty(GetProperty(hInstall, L"LOGIN_IDENTIFIER"));
        if (identifier.empty())
        {
            FailWithUserMessage(hInstall, TrimToEmpty(GetProperty(hInstall, L"LANG_ACCOUNT_IDENTIFIER_ERROR")));
        }
        std::wstring password = TrimToEmpty(GetProperty(hInstall, L"LOGIN_PASSWORD"));
        if (password.empty())
        {
            FailWithUserMessage(hInstall, TrimToEmpty(GetProperty(hInstall, L"LANG_ACCOUNT_PASSWORD_ERROR")));
        }

        std::map<std::wstring, std::wstring> payload = {
            {L"identifier", identifier},
            {L"password", password},
            {L"client", L"installer"}};

        HttpResponse response = PerformHttpPost(hInstall, L"login_password.php", SerializeJson(payload));
        if (response.statusCode == 202)
        {
            std::wstring challenge = TrimToNull(response.challengeHeader);
            if (challenge.empty())
            {
                FailWithUserMessage(hInstall, L"Serwer nie zwrócił tokenu weryfikacyjnego 2FA.");
            }
            std::wstring display = TrimToEmpty(response.displayHeader);
            SetProperty(hInstall, L"TWO_FACTOR_CHALLENGE", challenge);
            SetProperty(hInstall, L"LOGIN_TWO_FACTOR_REQUIRED", L"1");
            SetProperty(hInstall, L"TWO_FACTOR_PROMPT", ComposeTwoFactorPrompt(hInstall, display));
            SetProperty(hInstall, L"TWO_FACTOR_CODE", L"");
        }
        else
        {
            HandleLoginResponse(hInstall, response);
        }
    }

    void HandleTwoFactorCompletion(MSIHANDLE hInstall)
    {
        std::wstring challenge = TrimToEmpty(GetProperty(hInstall, L"TWO_FACTOR_CHALLENGE"));
        if (challenge.empty())
        {
            FailWithUserMessage(hInstall, L"Brak aktywnej weryfikacji dwuetapowej.");
        }
        std::wstring code = TrimToEmpty(GetProperty(hInstall, L"TWO_FACTOR_CODE"));
        if (code.empty())
        {
            FailWithUserMessage(hInstall, TrimToEmpty(GetProperty(hInstall, L"LANG_TWO_FACTOR_ERROR")));
        }

        std::map<std::wstring, std::wstring> payload = {
            {L"challenge", challenge},
            {L"code", code},
            {L"client", L"installer"}};

        HttpResponse response = PerformHttpPost(hInstall, L"verify_two_factor.php", SerializeJson(payload));
        HandleLoginResponse(hInstall, response);
        SetProperty(hInstall, L"TWO_FACTOR_CHALLENGE", L"");
        SetProperty(hInstall, L"TWO_FACTOR_CODE", L"");
    }

    struct LanguageEntry
    {
        const wchar_t *key;
        const wchar_t *value;
    };

    const LanguageEntry *ResolveLanguagePack(const std::wstring &language, size_t &count)
    {
        static const LanguageEntry english[] = {
            {L"LANG_BUTTON_NEXT", L"Next >"},
            {L"LANG_BUTTON_BACK", L"< Back"},
            {L"LANG_BUTTON_CANCEL", L"Cancel"},
            {L"LANG_BUTTON_FINISH", L"Finish"},
            {L"LANG_BRANDING_TAGLINE", L"Secure remote support for modern teams."},
            {L"LANG_LANGUAGE_TITLE", L"Choose installer language"},
            {L"LANG_LANGUAGE_DESCRIPTION", L"Select the language that will be used during this setup."},
            {L"LANG_LANGUAGE_LABEL", L"Language:"},
            {L"LANG_ACCOUNT_TITLE", L"Connect to RemoteAccessor"},
            {L"LANG_ACCOUNT_DESCRIPTION", L"Sign in to your RemoteAccessor account to continue."},
            {L"LANG_ACCOUNT_CODE_OPTION", L"Use login code"},
            {L"LANG_ACCOUNT_CLASSIC_OPTION", L"Classic sign-in"},
            {L"LANG_ACCOUNT_CLASSIC_NOTE", L"Enter your username or email together with the password."},
            {L"LANG_ACCOUNT_IDENTIFIER_LABEL", L"Nickname or email:"},
            {L"LANG_ACCOUNT_PASSWORD_LABEL", L"Password:"},
            {L"LANG_ACCOUNT_IDENTIFIER_ERROR", L"Provide your nickname or email."},
            {L"LANG_ACCOUNT_PASSWORD_ERROR", L"Provide your password."},
            {L"LANG_ACCOUNT_CODE_NOTE", L"Enter the one-time login code you generated in the RemoteAccessor portal."},
            {L"LANG_ACCOUNT_CODE_LABEL", L"Login code:"},
            {L"LANG_ACCOUNT_CODE_ERROR", L"Provide a login code to continue."},
            {L"LANG_TWO_FACTOR_TITLE", L"Two-factor verification"},
            {L"LANG_TWO_FACTOR_DESCRIPTION", L"This account requires an additional verification step."},
            {L"LANG_TWO_FACTOR_LABEL", L"2FA code:"},
            {L"LANG_TWO_FACTOR_NOTE", L"Enter the code from your authenticator application."},
            {L"LANG_TWO_FACTOR_ERROR", L"Provide the verification code."},
            {L"LANG_PRODUCT_TITLE", L"Select product to install"},
            {L"LANG_PRODUCT_DESCRIPTION", L"Choose which RemoteAccessor component should be installed on this device."},
            {L"LANG_PRODUCT_AGENT", L"RemoteAccessor Agent"},
            {L"LANG_PRODUCT_AGENT_DESC", L"Lightweight service that enables secure remote access on managed computers."},
            {L"LANG_PRODUCT_PANEL", L"RemoteAccessor Panel"},
            {L"LANG_PRODUCT_PANEL_DESC", L"Administration console used to supervise and control your RemoteAccessor fleet."},
            {L"LANG_INSTALLDIR_TITLE", L"Choose install folder"},
            {L"LANG_INSTALLDIR_DESCRIPTION", L"Select where RemoteAccessor will be installed."},
            {L"LANG_INSTALLDIR_BROWSE", L"Browse..."},
            {L"LANG_VERIFY_TITLE", L"Ready to install"},
            {L"LANG_VERIFY_DESCRIPTION", L"Click Install to begin the installation."},
            {L"LANG_VERIFY_INSTALL", L"Install"},
            {L"LANG_EXIT_TITLE", L"Installation complete"},
            {L"LANG_EXIT_DESCRIPTION_PANEL", L"RemoteAccessor Panel has been installed successfully."},
            {L"LANG_EXIT_DESCRIPTION_AGENT", L"RemoteAccessor Agent has been installed successfully."},
            {L"LANG_EXIT_LAUNCH", L"Launch RemoteAccessor Panel"},
            {L"LANG_EXIT_STARTMENU", L"Add RemoteAccessor Panel to Start menu"},
            {L"LANG_EXIT_DESKTOP", L"Create desktop shortcut"},
            {L"LANG_COMPAT_TITLE", L"Verify compatibility"},
            {L"LANG_COMPAT_DESCRIPTION", L"We checked your system configuration to ensure RemoteAccessor runs smoothly."},
            {L"LANG_COMPAT_NOTE", L"You can continue with the installation, but we recommend meeting the requirements below for the best experience."},
            {L"LANG_COMPAT_JAVA_LABEL", L"Java runtime (version 17 or newer)"},
            {L"LANG_COMPAT_OS_LABEL", L"Windows operating system"},
            {L"LANG_COMPAT_BADGE_OK", L"MET"},
            {L"LANG_COMPAT_BADGE_WARN", L"ACTION NEEDED"},
            {L"LANG_COMPAT_STATUS_PENDING", L"Running checks..."},
            {L"JAVA_STATUS_TEXT", L"Running checks..."},
            {L"OS_STATUS_TEXT", L"Running checks..."},
            {L"LANG_COMPAT_JAVA_OK", L"Requirement met - Java [VERSION] detected."},
            {L"LANG_COMPAT_JAVA_OUTDATED", L"Needs attention - Java [VERSION] detected. Version [MIN_VERSION] or newer is required."},
            {L"LANG_COMPAT_JAVA_MISSING", L"Java runtime not found - install Java 17 or newer to unlock all features."},
            {L"LANG_COMPAT_JAVA_BUTTON", L"Download Java"},
            {L"LANG_COMPAT_OS_OK", L"Requirement met - [OS_NAME] ([OS_VERSION]) is supported."},
            {L"LANG_COMPAT_OS_OLD", L"Needs attention - [OS_NAME] ([OS_VERSION]) detected. Windows 7 SP1 or newer is required."},
            {L"LANG_COMPAT_OS_UNKNOWN", L"We could not detect your Windows version. Make sure you are running Windows 7 SP1 or newer."},
            {L"LANG_COMPAT_OS_BUTTON", L"Learn more"}};

        static const LanguageEntry polish[] = {
            {L"LANG_BUTTON_NEXT", L"Dalej >"},
            {L"LANG_BUTTON_BACK", L"< Wstecz"},
            {L"LANG_BUTTON_CANCEL", L"Anuluj"},
            {L"LANG_BUTTON_FINISH", L"Zakończ"},
            {L"LANG_BRANDING_TAGLINE", L"Nowoczesne zdalne wsparcie dla Twojego zespołu."},
            {L"LANG_LANGUAGE_TITLE", L"Wybierz język instalatora"},
            {L"LANG_LANGUAGE_DESCRIPTION", L"Wskaż język, którego chcesz używać podczas instalacji."},
            {L"LANG_LANGUAGE_LABEL", L"Język:"},
            {L"LANG_ACCOUNT_TITLE", L"Połącz z kontem RemoteAccessor"},
            {L"LANG_ACCOUNT_DESCRIPTION", L"Zaloguj się do konta RemoteAccessor, aby kontynuować."},
            {L"LANG_ACCOUNT_CODE_OPTION", L"Użyj kodu logowania"},
            {L"LANG_ACCOUNT_CLASSIC_OPTION", L"Logowanie klasyczne"},
            {L"LANG_ACCOUNT_CLASSIC_NOTE", L"Wpisz login oraz hasło, aby kontynuować."},
            {L"LANG_ACCOUNT_IDENTIFIER_LABEL", L"Nick lub adres e-mail:"},
            {L"LANG_ACCOUNT_PASSWORD_LABEL", L"Hasło:"},
            {L"LANG_ACCOUNT_IDENTIFIER_ERROR", L"Podaj nick lub adres e-mail."},
            {L"LANG_ACCOUNT_PASSWORD_ERROR", L"Podaj hasło."},
            {L"LANG_ACCOUNT_CODE_NOTE", L"Wprowadź jednorazowy kod logowania wygenerowany w portalu RemoteAccessor."},
            {L"LANG_ACCOUNT_CODE_LABEL", L"Kod logowania:"},
            {L"LANG_ACCOUNT_CODE_ERROR", L"Aby kontynuować, podaj kod logowania."},
            {L"LANG_TWO_FACTOR_TITLE", L"Weryfikacja dwuetapowa"},
            {L"LANG_TWO_FACTOR_DESCRIPTION", L"To konto wymaga dodatkowej weryfikacji."},
            {L"LANG_TWO_FACTOR_LABEL", L"Kod 2FA:"},
            {L"LANG_TWO_FACTOR_NOTE", L"Wpisz kod z aplikacji uwierzytelniającej."},
            {L"LANG_TWO_FACTOR_ERROR", L"Podaj kod weryfikacyjny."},
            {L"LANG_PRODUCT_TITLE", L"Wybierz produkt do instalacji"},
            {L"LANG_PRODUCT_DESCRIPTION", L"Wybierz, który komponent RemoteAccessor ma zostać zainstalowany na tym urządzeniu."},
            {L"LANG_PRODUCT_AGENT", L"RemoteAccessor Agent"},
            {L"LANG_PRODUCT_AGENT_DESC", L"Lekki serwis umożliwiający bezpieczny dostęp zdalny na zarządzanych komputerach."},
            {L"LANG_PRODUCT_PANEL", L"RemoteAccessor Panel"},
            {L"LANG_PRODUCT_PANEL_DESC", L"Konsola administracyjna do nadzoru i sterowania flotą RemoteAccessor."},
            {L"LANG_INSTALLDIR_TITLE", L"Wybierz folder instalacyjny"},
            {L"LANG_INSTALLDIR_DESCRIPTION", L"Określ, gdzie ma zostać zainstalowany RemoteAccessor."},
            {L"LANG_INSTALLDIR_BROWSE", L"Przeglądaj..."},
            {L"LANG_VERIFY_TITLE", L"Gotowe do instalacji"},
            {L"LANG_VERIFY_DESCRIPTION", L"Kliknij Instaluj, aby rozpocząć instalację."},
            {L"LANG_VERIFY_INSTALL", L"Instaluj"},
            {L"LANG_EXIT_TITLE", L"Instalacja zakończona"},
            {L"LANG_EXIT_DESCRIPTION_PANEL", L"RemoteAccessor Panel został pomyślnie zainstalowany."},
            {L"LANG_EXIT_DESCRIPTION_AGENT", L"RemoteAccessor Agent został pomyślnie zainstalowany."},
            {L"LANG_EXIT_LAUNCH", L"Uruchom RemoteAccessor Panel"},
            {L"LANG_EXIT_STARTMENU", L"Dodaj RemoteAccessor Panel do menu Start"},
            {L"LANG_EXIT_DESKTOP", L"Utwórz skrót na pulpicie"},
            {L"LANG_COMPAT_TITLE", L"Zweryfikuj zgodność"},
            {L"LANG_COMPAT_DESCRIPTION", L"Sprawdziliśmy konfigurację systemu, aby upewnić się, że RemoteAccessor będzie działać płynnie."},
            {L"LANG_COMPAT_NOTE", L"Możesz kontynuować instalację, ale zalecamy spełnienie poniższych wymagań dla najlepszego działania."},
            {L"LANG_COMPAT_JAVA_LABEL", L"Środowisko Java (wersja 17 lub nowsza)"},
            {L"LANG_COMPAT_OS_LABEL", L"System operacyjny Windows"},
            {L"LANG_COMPAT_BADGE_OK", L"SPEŁNIONE"},
            {L"LANG_COMPAT_BADGE_WARN", L"WYMAGA DZIAŁANIA"},
            {L"LANG_COMPAT_STATUS_PENDING", L"Trwa weryfikacja..."},
            {L"JAVA_STATUS_TEXT", L"Trwa weryfikacja..."},
            {L"OS_STATUS_TEXT", L"Trwa weryfikacja..."},
            {L"LANG_COMPAT_JAVA_OK", L"Spełnione - wykryto Java [VERSION]."},
            {L"LANG_COMPAT_JAVA_OUTDATED", L"Wymaga działania - wykryto Java [VERSION]. Wymagana jest wersja [MIN_VERSION] lub nowsza."},
            {L"LANG_COMPAT_JAVA_MISSING", L"Nie znaleziono Java - zainstaluj Java 17 lub nowszą, aby w pełni korzystać z aplikacji."},
            {L"LANG_COMPAT_JAVA_BUTTON", L"Pobierz Javę"},
            {L"LANG_COMPAT_OS_OK", L"Spełnione - [OS_NAME] ([OS_VERSION]) jest wspierany."},
            {L"LANG_COMPAT_OS_OLD", L"Wymaga działania - wykryto [OS_NAME] ([OS_VERSION]). Wymagany jest co najmniej Windows 7 SP1 lub nowszy."},
            {L"LANG_COMPAT_OS_UNKNOWN", L"Nie można określić wersji systemu operacyjnego. Upewnij się, że korzystasz z Windows 7 SP1 lub nowszego."},
            {L"LANG_COMPAT_OS_BUTTON", L"Dowiedz się więcej"}};

        if (_wcsicmp(language.c_str(), L"pl-PL") == 0)
        {
            count = sizeof(polish) / sizeof(LanguageEntry);
            return polish;
        }
        count = sizeof(english) / sizeof(LanguageEntry);
        return english;
    }

    void ApplyLanguageSettingsImpl(MSIHANDLE hInstall)
    {
        std::wstring language = TrimToEmpty(GetProperty(hInstall, L"SELECTED_LANGUAGE"));
        if (language.empty())
        {
            language = L"en-US";
        }
        size_t count = 0;
        const LanguageEntry *pack = ResolveLanguagePack(language, count);
        for (size_t i = 0; i < count; ++i)
        {
            SetProperty(hInstall, pack[i].key, pack[i].value);
        }
    }

    void EvaluateCompatibilityImpl(MSIHANDLE hInstall)
    {
        const std::wstring minJavaVersion = L"17";
        std::wstring detectedJava = TrimToNull(DetectJavaVersion(hInstall));
        std::wstring javaStatus = GetProperty(hInstall, L"LANG_COMPAT_STATUS_PENDING");
        std::wstring javaCompatible = L"0";

        if (!detectedJava.empty())
        {
            if (CompareVersions(detectedJava, minJavaVersion) >= 0)
            {
                javaCompatible = L"1";
                javaStatus = FormatMessage(GetProperty(hInstall, L"LANG_COMPAT_JAVA_OK"), L"[VERSION]", detectedJava);
            }
            else
            {
                javaStatus = FormatMessage(GetProperty(hInstall, L"LANG_COMPAT_JAVA_OUTDATED"),
                                           L"[VERSION]",
                                           detectedJava,
                                           L"[MIN_VERSION]",
                                           minJavaVersion);
            }
        }
        else
        {
            javaStatus = GetProperty(hInstall, L"LANG_COMPAT_JAVA_MISSING");
        }

        SetProperty(hInstall, L"JAVA_DETECTED_VERSION", detectedJava);
        SetProperty(hInstall, L"JAVA_COMPATIBLE", javaCompatible);
        SetProperty(hInstall, L"JAVA_STATUS_TEXT", javaStatus);

        std::wstring versionNt = TrimToEmpty(GetProperty(hInstall, L"VersionNT"));
        int servicePack = ParseInt(GetProperty(hInstall, L"ServicePackLevel"));
        std::wstring osStatus = GetProperty(hInstall, L"LANG_COMPAT_STATUS_PENDING");
        std::wstring osCompatible = L"0";

        if (versionNt.empty())
        {
            osStatus = GetProperty(hInstall, L"LANG_COMPAT_OS_UNKNOWN");
        }
        else
        {
            int versionValue = ParseInt(versionNt);
            std::wstring osName = ResolveOsName(versionValue);
            std::wstring osVersionDisplay = FormatOsVersion(versionValue, servicePack);

            if (versionValue > 601)
            {
                osCompatible = L"1";
                osStatus = FormatMessage(GetProperty(hInstall, L"LANG_COMPAT_OS_OK"),
                                         L"[OS_NAME]",
                                         osName,
                                         L"[OS_VERSION]",
                                         osVersionDisplay);
            }
            else if (versionValue == 601)
            {
                if (servicePack >= 1)
                {
                    osCompatible = L"1";
                    osStatus = FormatMessage(GetProperty(hInstall, L"LANG_COMPAT_OS_OK"),
                                             L"[OS_NAME]",
                                             osName,
                                             L"[OS_VERSION]",
                                             osVersionDisplay);
                }
                else
                {
                    osStatus = FormatMessage(GetProperty(hInstall, L"LANG_COMPAT_OS_OLD"),
                                             L"[OS_NAME]",
                                             osName,
                                             L"[OS_VERSION]",
                                             osVersionDisplay);
                }
            }
            else
            {
                osStatus = FormatMessage(GetProperty(hInstall, L"LANG_COMPAT_OS_OLD"),
                                         L"[OS_NAME]",
                                         osName,
                                         L"[OS_VERSION]",
                                         osVersionDisplay);
            }
        }

        SetProperty(hInstall, L"OS_COMPATIBLE", osCompatible);
        SetProperty(hInstall, L"OS_STATUS_TEXT", osStatus);
    }

    void LaunchBrowserForLoginImpl(MSIHANDLE hInstall)
    {
        std::wstring target = TrimToEmpty(GetProperty(hInstall, L"WIXSHELLEXECTARGET"));
        if (target.empty())
        {
            target = TrimToEmpty(GetProperty(hInstall, L"LOGIN_URL"));
        }
        if (target.empty())
        {
            target = kDefaultLoginBase;
        }

        HINSTANCE result = ShellExecuteW(nullptr, L"open", target.c_str(), nullptr, nullptr, SW_SHOWNORMAL);
        if (reinterpret_cast<INT_PTR>(result) <= 32)
        {
            DWORD error = GetLastError();
            std::wstring message = L"Nie można otworzyć przeglądarki. Kod błędu: ";
            if (error != 0)
            {
                message += SystemMessage(error);
            }
            else
            {
                message += std::to_wstring(reinterpret_cast<INT_PTR>(result));
            }
            FailWithUserMessage(hInstall, message);
        }
    }

    void ValidateInstallerLoginImpl(MSIHANDLE hInstall)
    {
        ResetLoginState(hInstall);

        std::wstring method = TrimToEmpty(GetProperty(hInstall, L"AUTH_METHOD"));
        if (method.empty())
        {
            method = L"Code";
        }

        if (_wcsicmp(method.c_str(), L"Code") == 0)
        {
            HandleCodeLogin(hInstall);
        }
        else if (_wcsicmp(method.c_str(), L"Password") == 0)
        {
            HandlePasswordLogin(hInstall);
        }
        else
        {
            FailWithUserMessage(hInstall, L"Wybierz metodę logowania.");
        }
    }

    void CompleteInstallerTwoFactorImpl(MSIHANDLE hInstall)
    {
        HandleTwoFactorCompletion(hInstall);
    }

} // namespace

extern "C"
{

UINT __stdcall ApplyLanguageSettings(MSIHANDLE hInstall)
{
    return Execute(hInstall, L"ApplyLanguageSettings", [hInstall]() { ApplyLanguageSettingsImpl(hInstall); });
}

UINT __stdcall EvaluateCompatibility(MSIHANDLE hInstall)
{
    return Execute(hInstall, L"EvaluateCompatibility", [hInstall]() { EvaluateCompatibilityImpl(hInstall); });
}

UINT __stdcall LaunchBrowserForLogin(MSIHANDLE hInstall)
{
    return Execute(hInstall, L"LaunchBrowserForLogin", [hInstall]() { LaunchBrowserForLoginImpl(hInstall); });
}

UINT __stdcall ValidateInstallerLogin(MSIHANDLE hInstall)
{
    return Execute(hInstall, L"ValidateInstallerLogin", [hInstall]() { ValidateInstallerLoginImpl(hInstall); });
}

UINT __stdcall CompleteInstallerTwoFactor(MSIHANDLE hInstall)
{
    return Execute(hInstall, L"CompleteInstallerTwoFactor", [hInstall]() { CompleteInstallerTwoFactorImpl(hInstall); });
}

}

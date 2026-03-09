<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/account_profile.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/panel_info.php';
require_once __DIR__ . '/../lib/totp.php';
require_once __DIR__ . '/../lib/utils.php';

if (!function_exists('profile_format_monitor_label')) {
    function profile_format_monitor_label(?int $count): string
    {
        if ($count === null) {
            return 'Brak danych';
        }

        if ($count <= 0) {
            return 'Brak monitorów';
        }

        if ($count === 1) {
            return '1 monitor';
        }

        $lastTwo = $count % 100;
        $last = $count % 10;

        if ($lastTwo >= 12 && $lastTwo <= 14) {
            return $count . ' monitorów';
        }

        if (in_array($last, [2, 3, 4], true)) {
            return $count . ' monitory';
        }

        return $count . ' monitorów';
    }
}

if (!function_exists('profile_format_monitor_details')) {
    function profile_format_monitor_details(array $monitors): ?string
    {
        $details = [];

        foreach ($monitors as $monitor) {
            if (!is_array($monitor)) {
                continue;
            }

            $label = trim((string) ($monitor['label'] ?? ''));
            if ($label === '') {
                continue;
            }

            $parts = [$label];
            $meta = [];
            if (!empty($monitor['resolution'])) {
                $meta[] = trim((string) $monitor['resolution']);
            }
            if (!empty($monitor['size'])) {
                $meta[] = trim((string) $monitor['size']);
            }

            if ($meta) {
                $parts[] = '(' . implode(', ', $meta) . ')';
            }

            $details[] = implode(' ', $parts);
        }

        if (!$details) {
            return null;
        }

        return implode('; ', $details);
    }
}

$pdo = remoteaccessor_pdo();
account_profile_ensure_schema($pdo);

$accountId = (int) $currentUser['id'];
$profileUserIdentifier = trim((string) ($currentUser['user_id'] ?? ''));
if ($profileUserIdentifier === '' && isset($currentUser['id'])) {
    $profileUserIdentifier = (string) $currentUser['id'];
}
$profileUserUrl = $profileUserIdentifier !== ''
    ? remoteaccessor_url('Profile/user.php') . '?userid=' . rawurlencode($profileUserIdentifier)
    : null;
$account = account_profile_fetch_account($pdo, $accountId);
if (!$account) {
    http_response_code(500);
    echo 'Nie udało się pobrać danych konta.';
    exit;
}
$isPanelApp = panel_client_is_app();
$panelContext = panel_client_context();
$panelInfo = $isPanelApp ? panel_info_fetch($pdo, $accountId) : null;
$panelInfo = is_array($panelInfo) ? $panelInfo : [];
$panelEnvironment = is_array($panelInfo['environment'] ?? null) ? $panelInfo['environment'] : [];
$panelTokenPreview = $panelInfo['token_preview'] ?? panel_client_token_preview();
$panelTokenPreview = is_string($panelTokenPreview) ? trim($panelTokenPreview) : '';
if ($panelTokenPreview !== '') {
    $panelTokenPreview = substr($panelTokenPreview, 0, 8);
}
$panelVersion = trim((string) ($panelInfo['panel_version'] ?? ($panelContext['version'] ?? '')));
if ($panelVersion === '') {
    $panelVersion = 'n/d';
}
$panelPublicIpRaw = $panelInfo['public_ip'] ?? ($panelContext['public_ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? null));
$panelPublicIpRaw = is_string($panelPublicIpRaw) ? trim($panelPublicIpRaw) : '';
$panelPublicIp = $panelPublicIpRaw !== '' ? $panelPublicIpRaw : 'nieokreślono';
$panelLocalIpRaw = $panelInfo['local_ip'] ?? ($panelContext['local_ip'] ?? null);
$panelLocalIpRaw = is_string($panelLocalIpRaw) ? trim($panelLocalIpRaw) : '';
$panelLocalIp = $panelLocalIpRaw !== '' ? $panelLocalIpRaw : 'niedostępne';
$panelLibrariesRaw = isset($panelInfo['libraries']) && is_array($panelInfo['libraries']) && $panelInfo['libraries']
    ? $panelInfo['libraries']
    : [];
$panelLibraries = [];
foreach ($panelLibrariesRaw as $libraryName => $libraryVersion) {
    $name = trim((string) $libraryName);
    if ($name === '') {
        continue;
    }
    $version = is_scalar($libraryVersion) ? trim((string) $libraryVersion) : '';
    $panelLibraries[$name] = $version !== '' ? $version : 'n/d';
}
if (!$panelLibraries) {
    $panelLibraries = [
        'PHP' => PHP_VERSION,
    ];
    if (defined('OPENSSL_VERSION_TEXT')) {
        $panelLibraries['OpenSSL'] = OPENSSL_VERSION_TEXT;
    }
}
$panelComputerName = $panelInfo['computer_name'] ?? ($panelEnvironment['computer_name'] ?? null);
$panelComputerName = $panelComputerName ? trim((string) $panelComputerName) : 'Nieznany komputer';
$panelSystem = $panelEnvironment['system'] ?? [];
$panelOsName = isset($panelInfo['os_name']) && $panelInfo['os_name']
    ? (string) $panelInfo['os_name']
    : (is_array($panelSystem) ? (string) ($panelSystem['os_name'] ?? '') : '');
$panelOsVersion = isset($panelInfo['os_version']) && $panelInfo['os_version']
    ? (string) $panelInfo['os_version']
    : (is_array($panelSystem) ? (string) ($panelSystem['os_version'] ?? '') : '');
$panelOsArch = isset($panelInfo['os_arch']) && $panelInfo['os_arch']
    ? (string) $panelInfo['os_arch']
    : (is_array($panelSystem) ? (string) ($panelSystem['os_arch'] ?? '') : '');
$panelOsDisplayParts = array_filter([
    $panelOsName ? trim($panelOsName) : null,
    $panelOsVersion ? trim($panelOsVersion) : null,
]);
$panelOsDisplay = $panelOsDisplayParts ? implode(' ', $panelOsDisplayParts) : 'Nieokreślono';
$panelOsArchDisplay = $panelOsArch ? trim($panelOsArch) : 'n/d';
$panelUpdatedAtLabel = null;
if (!empty($panelInfo['updated_at'])) {
    try {
        $panelUpdatedAt = new DateTimeImmutable((string) $panelInfo['updated_at']);
        $panelUpdatedAtLabel = $panelUpdatedAt
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->format('d.m.Y H:i:s');
    } catch (Throwable) {
        $panelUpdatedAtLabel = null;
    }
}

$section = isset($_GET['section']) ? strtolower(trim((string) $_GET['section'])) : 'profile';
$validSections = ['profile', 'security', 'computers', 'logincode'];
if ($isPanelApp) {
    $validSections[] = 'panel-info';
}
if (!in_array($section, $validSections, true)) {
    $section = 'profile';
}

$alerts = [];
$nicknameChanged = false;
$totpFeedback = null;
$totpFeedbackTone = 'info';
$shouldAutoOpenTotp = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $section = isset($_POST['section']) ? strtolower(trim((string) $_POST['section'])) : $section;
    if (!in_array($section, $validSections, true)) {
        $section = 'profile';
    }

    $csrf = (string) ($_POST['csrf'] ?? '');
    if ($csrf === '' || !auth_validate_csrf($csrf)) {
        $alerts[] = ['type' => 'error', 'message' => 'Sesja wygasła. Odśwież stronę i spróbuj ponownie.'];
    } else {
        $action = (string) ($_POST['form_action'] ?? '');
        try {
            switch ($action) {
                case 'update_profile':
                    $section = 'profile';
                    $firstName = trim((string) ($_POST['first_name'] ?? ''));
                    $lastName = trim((string) ($_POST['last_name'] ?? ''));
                    $nickname = trim((string) ($_POST['nickname'] ?? ''));
                    $discord = account_profile_normalize_discord($_POST['discord'] ?? null);
                    $website = account_profile_validate_website($_POST['website'] ?? null);
                    $bio = isset($_POST['bio']) ? trim((string) $_POST['bio']) : null;
                    if ($bio !== null && $bio !== '' && function_exists('mb_strlen') && mb_strlen($bio) > 800) {
                        throw new AuthException('Opis BIO może mieć maksymalnie 800 znaków.');
                    }
                    if ($bio !== null && $bio !== '') {
                        $bio = $bio;
                    } else {
                        $bio = null;
                    }

                    if ($nickname === '') {
                        throw new AuthException('Podaj swój nick.');
                    }
                    if (function_exists('mb_strlen')) {
                        $length = mb_strlen($nickname);
                    } else {
                        $length = strlen($nickname);
                    }
                    if ($length < 3 || $length > 32) {
                        throw new AuthException('Nick musi mieć od 3 do 32 znaków.');
                    }
                    if (!preg_match('/^[\p{L}\p{N}\s_.-]+$/u', $nickname)) {
                        throw new AuthException('Nick może zawierać litery, cyfry, spacje oraz znaki _ . -');
                    }

                    if ($nickname !== $account['nickname']) {
                        auth_update_nickname($pdo, $accountId, $nickname);
                        $nicknameChanged = true;
                    }

                    $stmt = $pdo->prepare('UPDATE accounts SET first_name = :first_name, last_name = :last_name, discord_handle = :discord, website_url = :website, bio = :bio WHERE id = :id');
                    $stmt->execute([
                        ':first_name' => $firstName !== '' ? $firstName : null,
                        ':last_name' => $lastName !== '' ? $lastName : null,
                        ':discord' => $discord,
                        ':website' => $website,
                        ':bio' => $bio,
                        ':id' => $accountId,
                    ]);

                    account_profile_log($pdo, $accountId, 'profile.updated', [
                        'nickname_changed' => $nicknameChanged,
                        'fields' => [
                            'first_name' => $firstName !== '' ? 'set' : 'cleared',
                            'last_name' => $lastName !== '' ? 'set' : 'cleared',
                            'discord' => $discord !== null,
                            'website' => $website !== null,
                            'bio' => $bio !== null,
                        ],
                    ]);

                    $alerts[] = ['type' => 'success', 'message' => 'Dane profilu zostały zaktualizowane.'];
                    break;

                case 'update_email':
                    $section = 'security';
                    $emailInput = trim((string) ($_POST['email'] ?? ''));
                    $normalizedEmail = $emailInput !== '' ? auth_normalize_email($emailInput) : null;
                    if ($normalizedEmail !== null) {
                        if (!filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
                            throw new AuthException('Podaj prawidłowy adres e-mail.');
                        }
                        if (auth_email_exists($pdo, $normalizedEmail, $accountId)) {
                            throw new AuthException('Podany adres e-mail jest już zajęty.');
                        }
                    }
                    account_profile_require_verification($pdo, $account);

                    $stmt = $pdo->prepare('UPDATE accounts SET email = :email WHERE id = :id');
                    $stmt->execute([
                        ':email' => $normalizedEmail,
                        ':id' => $accountId,
                    ]);

                    account_profile_log($pdo, $accountId, 'email.updated', [
                        'previous' => $account['email'],
                        'updated' => $normalizedEmail,
                    ]);

                    $alerts[] = ['type' => 'success', 'message' => 'Adres e-mail został zaktualizowany.'];
                    break;

                case 'update_password':
                    $section = 'security';
                    $newPassword = (string) ($_POST['new_password'] ?? '');
                    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
                    if ($newPassword === '') {
                        throw new AuthException('Wprowadź nowe hasło.');
                    }
                    if ($newPassword !== $confirmPassword) {
                        throw new AuthException('Podane hasła nie są takie same.');
                    }
                    account_profile_require_verification($pdo, $account);
                    account_profile_set_password($pdo, $accountId, $newPassword);

                    account_profile_log($pdo, $accountId, 'password.updated');
                    $alerts[] = ['type' => 'success', 'message' => 'Hasło zostało zaktualizowane.'];
                    break;

                case 'remove_password':
                    $section = 'security';
                    if (!account_profile_has_webauthn($pdo, $accountId)) {
                        throw new AuthException('Najpierw dodaj klucz bezpieczeństwa, aby móc usunąć hasło.');
                    }
                    account_profile_require_verification($pdo, $account);
                    account_profile_disable_password($pdo, $accountId);
                    account_profile_log($pdo, $accountId, 'password.removed');
                    $alerts[] = ['type' => 'success', 'message' => 'Hasło zostało usunięte.'];
                    break;

                case 'upload_avatar':
                    $section = 'profile';
                    if (!isset($_FILES['avatar'])) {
                        throw new AuthException('Nie przesłano pliku.');
                    }
                    account_profile_save_avatar($pdo, $account, $_FILES['avatar']);
                    $alerts[] = ['type' => 'success', 'message' => 'Avatar został zaktualizowany.'];
                    break;

                case 'remove_avatar':
                    $section = 'profile';
                    account_profile_remove_avatar($pdo, $account);
                    $alerts[] = ['type' => 'success', 'message' => 'Avatar został usunięty.'];
                    break;

                case 'upload_banner':
                    $section = 'profile';
                    if (!isset($_FILES['banner'])) {
                        throw new AuthException('Nie przesłano pliku baneru.');
                    }
                    account_profile_save_banner($pdo, $account, $_FILES['banner']);
                    $alerts[] = ['type' => 'success', 'message' => 'Baner został zaktualizowany.'];
                    break;

                case 'remove_banner':
                    $section = 'profile';
                    account_profile_remove_banner($pdo, $account);
                    $alerts[] = ['type' => 'success', 'message' => 'Baner został usunięty.'];
                    break;

                case 'start_totp':
                    $section = 'security';
                    account_profile_require_verification($pdo, $account);
                    $secret = totp_generate_secret(32);
                    $stmt = $pdo->prepare('UPDATE accounts SET two_factor_secret = :secret, two_factor_enabled = 0, two_factor_confirmed_at = NULL, two_factor_recovery_json = NULL WHERE id = :id');
                    $stmt->execute([
                        ':secret' => $secret,
                        ':id' => $accountId,
                    ]);
                    account_profile_log($pdo, $accountId, 'totp.started');
                    $totpFeedback = null;
                    $totpFeedbackTone = 'info';
                    $shouldAutoOpenTotp = true;
                    break;

                case 'cancel_totp':
                    $section = 'security';
                    account_profile_require_verification($pdo, $account);
                    if ($account['two_factor_secret'] && empty($account['two_factor_enabled'])) {
                        account_profile_cancel_totp($pdo, $accountId);
                        account_profile_log($pdo, $accountId, 'totp.cancelled');
                    }
                    $alerts[] = ['type' => 'info', 'message' => 'Konfiguracja weryfikacji dwuetapowej została anulowana.'];
                    $totpFeedback = 'Konfiguracja weryfikacji dwuetapowej została anulowana.';
                    $totpFeedbackTone = 'info';
                    break;

                case 'confirm_totp':
                    $section = 'security';
                    account_profile_require_verification($pdo, $account);
                    $code = preg_replace('/\s+/', '', (string) ($_POST['totp_code'] ?? ''));
                    if (!$account['two_factor_secret']) {
                        throw new AuthException('Najpierw wygeneruj klucz TOTP.');
                    }
                    if ($code === '' || !totp_verify_code((string) $account['two_factor_secret'], $code)) {
                        throw new AuthException('Podany kod jednorazowy jest niepoprawny.');
                    }
                    $codes = totp_generate_recovery_codes();
                    $storedCodes = account_profile_store_recovery_codes($codes);
                    $generatedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                    $timestamp = $generatedAt->format('Y-m-d H:i:s');
                    $stmt = $pdo->prepare('UPDATE accounts SET two_factor_enabled = 1, two_factor_confirmed_at = :confirmed, two_factor_recovery_json = :codes, two_factor_last_regenerated_at = :regenerated WHERE id = :id');
                    $stmt->execute([
                        ':confirmed' => $timestamp,
                        ':codes' => $storedCodes,
                        ':regenerated' => $timestamp,
                        ':id' => $accountId,
                    ]);
                    account_profile_store_recovery_session($codes, $generatedAt);
                    account_profile_log($pdo, $accountId, 'totp.enabled');
                    $alerts[] = ['type' => 'success', 'message' => 'Weryfikacja dwuetapowa została włączona. Zapisz kody zapasowe w bezpiecznym miejscu.'];
                    $totpFeedback = null;
                    $shouldAutoOpenTotp = false;
                    break;

                case 'regenerate_recovery':
                    $section = 'security';
                    if (!$account['two_factor_secret'] || empty($account['two_factor_enabled'])) {
                        throw new AuthException('Weryfikacja dwuetapowa nie jest aktywna.');
                    }
                    account_profile_require_verification($pdo, $account);
                    $codes = totp_generate_recovery_codes();
                    $storedCodes = account_profile_store_recovery_codes($codes);
                    $generatedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                    $timestamp = $generatedAt->format('Y-m-d H:i:s');
                    $stmt = $pdo->prepare('UPDATE accounts SET two_factor_recovery_json = :codes, two_factor_last_regenerated_at = :regenerated WHERE id = :id');
                    $stmt->execute([
                        ':codes' => $storedCodes,
                        ':regenerated' => $timestamp,
                        ':id' => $accountId,
                    ]);
                    account_profile_store_recovery_session($codes, $generatedAt);
                    account_profile_log($pdo, $accountId, 'totp.recovery_regenerated');
                    $alerts[] = ['type' => 'success', 'message' => 'Wygenerowano nowe kody zapasowe.'];
                    break;

                case 'disable_totp':
                    $section = 'security';
                    account_profile_require_verification($pdo, $account);
                    $stmt = $pdo->prepare('UPDATE accounts SET two_factor_secret = NULL, two_factor_enabled = 0, two_factor_confirmed_at = NULL, two_factor_recovery_json = NULL, two_factor_last_regenerated_at = NULL WHERE id = :id');
                    $stmt->execute([':id' => $accountId]);
                    account_profile_log($pdo, $accountId, 'totp.disabled');
                    $alerts[] = ['type' => 'success', 'message' => 'Weryfikacja dwuetapowa została wyłączona.'];
                    break;

                case 'add_computer':
                    $section = 'computers';
                    $token = trim((string) ($_POST['token'] ?? ''));
                    if ($token === '') {
                        throw new AuthException('Podaj token komputera.');
                    }
                    $result = auth_grant_agent_access($pdo, $accountId, $token);
                    if (!empty($result['granted'])) {
                        account_profile_log($pdo, $accountId, 'computer.added', $result['agent'] ?? []);
                        $alerts[] = ['type' => 'success', 'message' => 'Komputer został dodany do konta.'];
                    } else {
                        $alerts[] = ['type' => 'info', 'message' => 'Ten komputer jest już przypisany do konta.'];
                    }
                    break;

                case 'remove_computer':
                    $section = 'computers';
                    $applicationId = trim((string) ($_POST['application_id'] ?? ''));
                    if ($applicationId === '') {
                        throw new AuthException('Brak identyfikatora komputera.');
                    }
                    if (account_profile_revoke_agent($pdo, $accountId, $applicationId)) {
                        account_profile_log($pdo, $accountId, 'computer.removed', ['application_id' => $applicationId]);
                        $alerts[] = ['type' => 'success', 'message' => 'Komputer został usunięty z konta.'];
                    } else {
                        throw new AuthException('Nie znaleziono przypisanego komputera.');
                    }
                    break;

                case 'verify_password':
                    $passwordInput = trim((string) ($_POST['verification_password'] ?? ''));
                    if ($passwordInput === '') {
                        throw new AuthException('Wprowadź hasło, aby potwierdzić tożsamość.');
                    }
                    if (!account_profile_has_password($account)) {
                        throw new AuthException('To konto nie ma skonfigurowanego hasła. Użyj PassKey Login.');
                    }
                    if (!account_profile_verify_password($pdo, $account, $passwordInput)) {
                        throw new AuthException('Nieprawidłowe hasło. Spróbuj ponownie.');
                    }
                    $alerts[] = ['type' => 'success', 'message' => 'Tożsamość została potwierdzona. Możesz kontynuować edycję profilu.'];
                    break;

                default:
                    $alerts[] = ['type' => 'error', 'message' => 'Nieznane działanie formularza.'];
                    break;
            }
        } catch (AuthException $exception) {
            $alerts[] = ['type' => 'error', 'message' => $exception->getMessage()];
            if (in_array($action, ['start_totp', 'confirm_totp', 'cancel_totp'], true)) {
                $totpFeedback = $exception->getMessage();
                $totpFeedbackTone = 'error';
                $shouldAutoOpenTotp = $action !== 'cancel_totp';
            }
        } catch (Throwable $exception) {
            $alerts[] = ['type' => 'error', 'message' => 'Wystąpił nieoczekiwany błąd: ' . $exception->getMessage()];
            if (in_array($action, ['start_totp', 'confirm_totp', 'cancel_totp'], true)) {
                $totpFeedback = 'Wystąpił nieoczekiwany błąd: ' . $exception->getMessage();
                $totpFeedbackTone = 'error';
                $shouldAutoOpenTotp = $action !== 'cancel_totp';
            }
        }
    }

    $account = account_profile_fetch_account($pdo, $accountId);
    if ($nicknameChanged) {
        auth_refresh_session($pdo, $accountId);
    }
}

$computers = account_profile_fetch_computers($pdo, $accountId);
foreach ($computers as &$computer) {
    $monitors = [];
    if (!empty($computer['monitors']) && is_array($computer['monitors'])) {
        $monitors = $computer['monitors'];
    }

    $monitorCount = isset($computer['monitor_count']) ? $computer['monitor_count'] : null;
    if ($monitorCount === null && $monitors) {
        $monitorCount = count($monitors);
    }

    $computer['monitors'] = $monitors;
    $computer['monitor_count'] = $monitorCount;
    $computer['monitor_label'] = profile_format_monitor_label($monitorCount);
    $computer['monitor_details'] = profile_format_monitor_details($monitors);
    $computer['cpu_label'] = isset($computer['cpu_model']) && $computer['cpu_model'] !== '' ? (string) $computer['cpu_model'] : null;
    $computer['formatted_ram'] = format_ram_mb($computer['ram_mb'] ?? null);
    $computer['display_name'] = $computer['computer_name'] ?: ($computer['hostname'] ?: $computer['application_id']);

    $createdAt = isset($computer['created_at']) ? parse_datetime((string) $computer['created_at']) : null;
    $computer['created_at_dt'] = $createdAt;
    $computer['created_at_label'] = $createdAt instanceof DateTimeImmutable ? format_datetime($createdAt) : '—';
}
unset($computer);
$webauthnCredentials = account_profile_webauthn_credentials($pdo, $accountId);
$recoverySession = account_profile_take_recovery_session();
$recoveryCodes = $recoverySession['codes'];
$recoveryGeneratedAt = $recoverySession['generated_at'] instanceof DateTimeImmutable ? $recoverySession['generated_at'] : null;
$recoveryGeneratedIso = $recoveryGeneratedAt ? $recoveryGeneratedAt->format(DateTimeInterface::ATOM) : null;
$localTimezone = new DateTimeZone(date_default_timezone_get());
$recoveryGeneratedLabel = $recoveryGeneratedAt ? $recoveryGeneratedAt->setTimezone($localTimezone)->format('d.m.Y H:i') : null;
$recoveryFilenameSlug = 'kody-zapasowe-' . ($recoveryGeneratedAt ? $recoveryGeneratedAt->format('Ymd_His') : date('Ymd_His'));
$hasPassword = account_profile_has_password($account);
$hasWebAuthn = !empty($webauthnCredentials);

if (!empty($alerts)) {
    $seenAlerts = [];
    $uniqueAlerts = [];
    foreach ($alerts as $alert) {
        $message = isset($alert['message']) ? (string) $alert['message'] : '';
        if ($message === '') {
            continue;
        }
        $type = isset($alert['type']) ? (string) $alert['type'] : 'info';
        if (!in_array($type, ['success', 'info', 'error'], true)) {
            $type = 'info';
        }
        $key = $type . '|' . $message;
        if (isset($seenAlerts[$key])) {
            continue;
        }
        $seenAlerts[$key] = true;
        $uniqueAlerts[] = [
            'type' => $type,
            'message' => $message,
        ];
    }
    $alerts = $uniqueAlerts;
}

$totpSecret = (string) ($account['two_factor_secret'] ?? '');
$totpEnabled = !empty($account['two_factor_enabled']);
$totpPending = $totpSecret !== '' && !$totpEnabled;
$totpAutoOpen = $totpPending && $shouldAutoOpenTotp;
$totpFeedback = $totpPending ? $totpFeedback : null;
$totpFeedbackTone = $totpFeedback !== null ? $totpFeedbackTone : 'info';
$totpIssuer = 'RemoteAccessor';
$identityLabel = $account['email'] ?: ($account['nickname'] ?: ('user-' . $accountId));
$otpauthUri = $totpSecret !== '' ? totp_build_otpauth_uri($totpSecret, $identityLabel, $totpIssuer) : null;

$avatarUrl = account_profile_avatar_url($account);
$bannerUrl = account_profile_banner_url($account);
$initialSource = $account['nickname'] ?: ($account['email'] ?: 'R');
if (function_exists('mb_substr')) {
    $avatarInitial = mb_strtoupper(mb_substr($initialSource, 0, 1));
} else {
    $avatarInitial = strtoupper(substr($initialSource, 0, 1));
}

$now = new DateTimeImmutable('now');
$identityVerificationTimeout = 300;
$identityVerificationRemaining = account_profile_verification_remaining($identityVerificationTimeout);
$isVerified = $identityVerificationRemaining > 0;
$stylesVersion = @filemtime(__DIR__ . '/assets/styles.css') ?: time();
$profileStylesVersion = @filemtime(__DIR__ . '/assets/profile.css') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/assets/app.js') ?: time();
$profileScriptVersion = @filemtime(__DIR__ . '/assets/profile.js') ?: time();
$qrScriptVersion = @filemtime(__DIR__ . '/assets/qrcode.js') ?: time();
$csrfToken = auth_generate_csrf();
$basePath = remoteaccessor_base_path();
$identityVerificationTimer = gmdate('i:s', $isVerified ? $identityVerificationRemaining : $identityVerificationTimeout);
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>RemoteAccessor – mój profil</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_asset('profile.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $profileStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccessor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(remoteaccessor_asset('qrcode.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $qrScriptVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(remoteaccessor_asset('profile.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $profileScriptVersion) ?>"></script>
</head>
<body class="layout layout--profile<?= $isPanelApp ? ' layout--panel-app' : ' layout--browser' ?>"
    data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>"
    data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"
    data-require-password="<?= $hasPassword ? '1' : '0' ?>"
    data-verified="<?= $isVerified ? '1' : '0' ?>"
    data-totp-pending="<?= $totpPending ? '1' : '0' ?>"
    data-totp-enabled="<?= $totpEnabled ? '1' : '0' ?>"
    <?= $totpFeedback !== null ? 'data-totp-feedback="' . htmlspecialchars($totpFeedback, ENT_QUOTES) . '"' : '' ?>
    <?= $totpFeedback !== null ? 'data-totp-feedback-tone="' . htmlspecialchars($totpFeedbackTone, ENT_QUOTES) . '"' : '' ?>
    <?= $totpAutoOpen ? 'data-totp-auto-open="1"' : '' ?>
    <?= $recoveryCodes ? 'data-recovery-open="1"' : '' ?>
    data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>"
    <?= $panelTokenPreview ? 'data-panel-token-prefix="' . htmlspecialchars($panelTokenPreview, ENT_QUOTES) . '"' : '' ?>
>
<?php remoteaccessor_render_block_notice(); ?>
<header class="topbar">
    <div class="topbar__brand">
        <a href="<?= htmlspecialchars(remoteaccessor_url('index.php'), ENT_QUOTES) ?>" class="topbar__brand-link">
            <div class="topbar__logo topbar__logo--image">
                <img src="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="RemoteAccessor" loading="lazy" />
            </div>
            <div>
                <h1>RemoteAccessor</h1>
                <p>Panel profilu użytkownika</p>
            </div>
        </a>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Godzina i Data: <strong data-live-clock><?= $now->format('d.m.Y H:i:s') ?></strong></span>
    </div>
    <div class="topbar__actions">
        <div class="topbar__account" data-account>
            <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
                <span><?= htmlspecialchars($account['nickname'] ?? $currentUser['nickname'] ?? 'Użytkownik') ?></span>
                <?php if (!empty($currentUser['is_admin'])): ?>
                    <span class="badge badge--admin">Administrator</span>
                <?php endif; ?>
                <span class="topbar__caret" aria-hidden="true"></span>
            </button>
            <div class="topbar__dropdown" data-account-menu>
                <?php if (!empty($currentUser['is_admin'])): ?>
                    <a href="<?= htmlspecialchars(remoteaccessor_url('Admin/index.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Panel Admina</a>
                <?php endif; ?>
                <?php if ($profileUserUrl !== null): ?>
                    <a href="<?= htmlspecialchars($profileUserUrl, ENT_QUOTES) ?>" class="topbar__dropdown-item">Mój Profil</a>
                <?php endif; ?>
                <a href="<?= htmlspecialchars(remoteaccessor_url('Profile/profile.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zarządzanie Profilem</a>
                <a href="<?= htmlspecialchars(remoteaccessor_url('Profile/profile.php#security'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zabezpieczenia</a>
                <a href="<?= htmlspecialchars(remoteaccessor_url('Profile/profile.php#computers'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Dodawanie Komputera</a>
                <a href="<?= htmlspecialchars(remoteaccessor_url('Profile/profile.php#logincode'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Kod logowania</a>
                <?php if (!$isPanelApp): ?>
                    <a href="<?= htmlspecialchars(remoteaccessor_url('logout.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Wyloguj się</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</header>
<main class="profile-shell">
    <aside class="profile-sidebar">
        <div class="profile-hero">
            <div
                class="profile-avatar"
                data-profile-avatar-target
                data-avatar-original-url="<?= htmlspecialchars((string) $avatarUrl, ENT_QUOTES) ?>"
                data-avatar-original-initial="<?= htmlspecialchars($avatarInitial, ENT_QUOTES) ?>"
            >
                <img
                    data-avatar-image
                    src="<?= htmlspecialchars((string) $avatarUrl, ENT_QUOTES) ?>"
                    alt="Avatar użytkownika"
                    <?= $avatarUrl ? '' : 'hidden' ?>
                />
                <span data-avatar-initial <?= $avatarUrl ? 'hidden' : '' ?>><?= htmlspecialchars($avatarInitial) ?></span>
            </div>
            <div>
                <h2><?= htmlspecialchars($account['first_name'] && $account['last_name'] ? $account['first_name'] . ' ' . $account['last_name'] : $account['nickname']) ?></h2>
                <p class="profile-userid">UserID: <?= htmlspecialchars((string) ($account['user_id'] ?? $accountId)) ?></p>
            </div>
        </div>
        <nav class="profile-nav">
            <?php if (!empty($currentUser['is_admin'])): ?>
                <a href="<?= htmlspecialchars(remoteaccessor_url('Admin/index.php'), ENT_QUOTES) ?>">Panel admina</a>
            <?php endif; ?>
            <button type="button" data-profile-nav="profile" class="<?= $section === 'profile' ? 'is-active' : '' ?>">Zarządzanie profilem</button>
            <button type="button" data-profile-nav="security" class="<?= $section === 'security' ? 'is-active' : '' ?>">Zabezpieczenia</button>
            <button type="button" data-profile-nav="computers" class="<?= $section === 'computers' ? 'is-active' : '' ?>">Dodawanie Komputera</button>
            <button type="button" data-profile-nav="logincode" class="<?= $section === 'logincode' ? 'is-active' : '' ?>">Kod logowania</button>
            <?php if ($isPanelApp): ?>
                <button type="button" data-profile-nav="panel-info" class="<?= $section === 'panel-info' ? 'is-active' : '' ?>">Informacje o panelu</button>
            <?php endif; ?>
        </nav>
        <div class="profile-summary">
            <div class="profile-chip">
                <span>Adres e-mail</span>
                <strong><?= htmlspecialchars($account['email'] ?? 'nie podano') ?></strong>
            </div>
            <div class="profile-chip">
                <span>Hasło</span>
                <strong><?= $hasPassword ? 'Skonfigurowane' : 'Brak' ?></strong>
            </div>
            <div class="profile-chip">
                <span>Klucze PassKey Login</span>
                <strong><?= count($webauthnCredentials) ?></strong>
            </div>
            <div class="profile-chip">
                <span>2FA</span>
                <strong><?= $totpEnabled ? 'Aktywne' : ($totpPending ? 'W trakcie konfiguracji' : 'Wyłączone') ?></strong>
            </div>
        </div>
    </aside>
    <div class="profile-main">
        <div class="profile-flash" data-flash-container>
            <?php foreach ($alerts as $alert): ?>
                <?php
                    $alertType = $alert['type'];
                    $alertToneClass = $alertType === 'success'
                        ? ' alert--success'
                        : ($alertType === 'info' ? ' alert--info' : ' alert--error');
                    $alertRole = $alertType === 'error' ? 'alert' : 'status';
                ?>
                <div
                    class="alert<?= $alertToneClass ?>"
                    role="<?= $alertRole ?>"
                    data-flash-message
                    data-flash-type="<?= htmlspecialchars($alertType, ENT_QUOTES) ?>"
                >
                    <?= htmlspecialchars($alert['message']) ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="profile-content">
            <section id="profile" data-profile-section="profile" class="profile-section<?= $section === 'profile' ? ' is-active' : '' ?>">
            <header>
                <div>
                    <h2>Informacje o koncie</h2>
                    <p class="section-description">Zaktualizuj dane widoczne dla administratorów oraz swoje dane kontaktowe.</p>
                </div>
            </header>
            <form method="post" class="profile-form" enctype="multipart/form-data">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                <input type="hidden" name="section" value="profile" />
                <fieldset>
                    <div class="profile-grid profile-grid--two">
                        <label>
                            Imię
                            <input type="text" name="first_name" value="<?= htmlspecialchars((string) ($account['first_name'] ?? ''), ENT_QUOTES) ?>" maxlength="120" />
                        </label>
                        <label>
                            Nazwisko
                            <input type="text" name="last_name" value="<?= htmlspecialchars((string) ($account['last_name'] ?? ''), ENT_QUOTES) ?>" maxlength="120" />
                        </label>
                    </div>
                    <label>
                        Nick
                        <input type="text" name="nickname" value="<?= htmlspecialchars((string) ($account['nickname'] ?? ''), ENT_QUOTES) ?>" maxlength="32" required />
                        <span class="profile-inline-hint">Nick jest widoczny w panelu i dla administratorów.</span>
                    </label>
                    <label>
                        Discord
                        <input type="text" name="discord" value="<?= htmlspecialchars((string) ($account['discord_handle'] ?? ''), ENT_QUOTES) ?>" maxlength="120" placeholder="np. Tomek#0001" />
                    </label>
                    <label>
                        Strona WWW
                        <input type="url" name="website" value="<?= htmlspecialchars((string) ($account['website_url'] ?? ''), ENT_QUOTES) ?>" placeholder="https://twojastrona.pl" />
                    </label>
                    <label>
                        BIO
                        <textarea name="bio" maxlength="800" placeholder="Krótki opis widoczny w panelu administratora."><?= htmlspecialchars((string) ($account['bio'] ?? '')) ?></textarea>
                    </label>
                    <div class="form-actions">
                        <button type="submit" name="form_action" value="update_profile" class="profile-button profile-button--primary">Zapisz zmiany</button>
                    </div>
                </fieldset>
                <div class="profile-avatar-card">
                    <div>
                        <h3>Avatar</h3>
                        <p class="profile-inline-hint">Zmień zdjęcie profilowe widoczne w panelu. Obsługujemy PNG, JPG oraz WebP do 5&nbsp;MB.</p>
                    </div>
                    <div class="profile-avatar-upload">
                        <div
                            class="profile-avatar-preview"
                            data-profile-avatar-target
                            data-avatar-original-url="<?= htmlspecialchars((string) $avatarUrl, ENT_QUOTES) ?>"
                            data-avatar-original-initial="<?= htmlspecialchars($avatarInitial, ENT_QUOTES) ?>"
                        >
                            <img
                                data-avatar-image
                                src="<?= htmlspecialchars((string) $avatarUrl, ENT_QUOTES) ?>"
                                alt="Aktualny avatar"
                                <?= $avatarUrl ? '' : 'hidden' ?>
                            />
                            <span data-avatar-initial <?= $avatarUrl ? 'hidden' : '' ?>><?= htmlspecialchars($avatarInitial) ?></span>
                        </div>
                        <div class="profile-avatar-actions">
                            <label class="profile-button profile-button--ghost profile-button--outline profile-button--upload">
                                <input type="file" name="avatar" accept="image/png,image/jpeg,image/webp" data-profile-avatar-input />
                                <span>Wybierz avatar</span>
                            </label>
                            <button type="submit" name="form_action" value="upload_avatar" class="profile-button profile-button--primary">Zapisz avatar</button>
                            <?php if ($avatarUrl): ?>
                                <button type="submit" name="form_action" value="remove_avatar" class="profile-button profile-button--ghost">Usuń avatar</button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="profile-banner-card">
                    <div>
                        <h3>Baner profilu</h3>
                        <p class="profile-inline-hint">Baner pojawia się na stronie Twojego profilu. Najlepiej 1920×480&nbsp;px, maks. 5&nbsp;MB.</p>
                    </div>
                    <div class="profile-banner-upload">
                        <div
                            class="profile-banner-preview"
                            data-profile-banner-target
                            data-banner-original-url="<?= htmlspecialchars((string) $bannerUrl, ENT_QUOTES) ?>"
                        >
                            <img
                                data-banner-image
                                src="<?= htmlspecialchars((string) $bannerUrl, ENT_QUOTES) ?>"
                                alt="Aktualny baner profilu"
                                <?= $bannerUrl ? '' : 'hidden' ?>
                            />
                            <div class="profile-banner-placeholder" data-banner-placeholder <?= $bannerUrl ? 'hidden' : '' ?>>
                                <span aria-hidden="true">+</span>
                                <p>Dodaj baner</p>
                                <small>Podgląd przed zapisaniem</small>
                            </div>
                        </div>
                        <div class="profile-banner-actions">
                            <label class="profile-button profile-button--ghost profile-button--outline profile-button--upload">
                                <input type="file" name="banner" accept="image/png,image/jpeg,image/webp" data-profile-banner-input />
                                <span>Wybierz baner</span>
                            </label>
                            <button type="submit" name="form_action" value="upload_banner" class="profile-button profile-button--primary">Zapisz baner</button>
                            <?php if ($bannerUrl): ?>
                                <button type="submit" name="form_action" value="remove_banner" class="profile-button profile-button--ghost">Usuń baner</button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </form>
            <div class="profile-divider"></div>
        </section>

            <section id="security" data-profile-section="security" data-verification-target class="profile-section<?= $section === 'security' ? ' is-active' : '' ?><?= $isVerified ? '' : ' is-locked' ?>">
            <header>
                <div>
                    <h2>Zabezpieczenia</h2>
                    <p class="section-description">Zarządzaj hasłem, kluczami PassKey Login i weryfikacją dwuetapową.</p>
                </div>
                <div class="profile-security-status">
                    <div
                        class="profile-status profile-status--identity<?= $isVerified ? ' profile-status--success' : ' profile-status--danger' ?>"
                        data-verification-identity
                        data-identity-locked="Tożsamość niezweryfikowana"
                        data-identity-unlocked="Tożsamość zweryfikowana"
                        data-identity-timeout="<?= $identityVerificationTimeout ?>"
                        data-identity-remaining="<?= $isVerified ? $identityVerificationRemaining : 0 ?>"
                        data-lock-message="Tożsamość została zablokowana. Potwierdź ją ponownie, aby kontynuować."
                        data-timeout-message="Sesja potwierdzenia wygasła. Potwierdź tożsamość ponownie, aby kontynuować."
                        data-lock-aria-label="Zablokuj sekcję zabezpieczeń"
                    >
                        <span data-identity-label><?= $isVerified ? 'Tożsamość zweryfikowana' : 'Tożsamość niezweryfikowana' ?></span>
                        <button
                            type="button"
                            class="profile-status__lock"
                            data-verification-lock<?= $isVerified ? '' : ' disabled' ?>
                            aria-label="Zablokuj sekcję zabezpieczeń"
                            aria-disabled="<?= $isVerified ? 'false' : 'true' ?>"
                            title="Zablokuj sekcję zabezpieczeń"
                        >
                            <span aria-hidden="true">🔒</span>
                        </button>
                        <span class="profile-status__timer" data-verification-timer<?= $isVerified ? '' : ' hidden' ?>><?= $identityVerificationTimer ?></span>
                    </div>
                </div>
            </header>
            <div class="profile-verification" data-verification-area>
                <div class="profile-alert profile-alert--info" data-security-feedback hidden></div>
                <div class="profile-verification-card" data-verification-card <?= $isVerified ? 'hidden' : '' ?>>
                    <div class="profile-verification-card__header">
                        <div>
                            <h3>Potwierdź tożsamość</h3>
                            <p class="section-description">Uwierzytelnij się, aby zarządzać zabezpieczeniami konta.</p>
                        </div>
                        <div
                            class="profile-status<?= $isVerified ? ' profile-status--success' : '' ?>"
                            data-verification-status
                            data-status-locked="Wymaga potwierdzenia"
                            data-status-unlocked="Odblokowano"
                        >
                            <?= $isVerified ? 'Odblokowano' : 'Wymaga potwierdzenia' ?>
                        </div>
                    </div>
                    <div class="profile-verification-card__grid">
                        <?php if ($hasPassword): ?>
                            <div class="profile-verification-card__option profile-verification-card__option--password">
                                <h4>Potwierdź hasłem</h4>
                                <p class="profile-secondary">Wpisz hasło, aby odblokować ustawienia zabezpieczeń.</p>
                                <button type="button" class="profile-button profile-button--primary profile-button--wide" data-password-open>Potwierdź hasłem</button>
                            </div>
                        <?php endif; ?>
                        <?php if ($hasWebAuthn): ?>
                            <div class="profile-verification-card__option">
                                <h4>Potwierdź PassKey Login</h4>
                                <p class="profile-secondary">Użyj skonfigurowanego klucza bezpieczeństwa na tym urządzeniu.</p>
                                <button type="button" class="profile-button profile-button--primary profile-button--wide" data-webauthn-verify>Potwierdź PassKey Login</button>
                                <?php if (!$hasPassword): ?>
                                    <p class="profile-inline-hint">Konto nie ma ustawionego hasła – skorzystaj z PassKey Login.</p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!$hasPassword && !$hasWebAuthn): ?>
                            <p class="profile-inline-hint">Brak skonfigurowanych metod weryfikacji. Dodaj hasło lub klucz bezpieczeństwa.</p>
                        <?php endif; ?>
                    </div>
                    <div
                        class="profile-note profile-note--inline"
                        data-verification-message
                        data-locked-text="Aby kontynuować, potwierdź swoją tożsamość hasłem lub PassKey Login."
                        data-unlocked-text="Tożsamość została potwierdzona. Edycja zabezpieczeń jest odblokowana."
                    >
                        <?= $isVerified ? 'Tożsamość została potwierdzona. Edycja zabezpieczeń jest odblokowana.' : 'Aby kontynuować, potwierdź swoją tożsamość hasłem lub PassKey Login.' ?>
                    </div>
                </div>
            </div>
            <section class="profile-subsection">
                <header>
                    <div>
                        <h3>Adres e-mail</h3>
                        <p class="section-description">Adres e-mail służy do odzyskiwania dostępu i kontaktu.</p>
                    </div>
                </header>
                <form method="post" class="profile-form" data-requires-verification>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <input type="hidden" name="section" value="security" />
                    <input type="hidden" name="form_action" value="update_email" />
                    <fieldset data-verification-fields <?= $isVerified ? '' : 'disabled' ?>>
                        <label>
                            Adres e-mail
                            <input type="email" name="email" value="<?= htmlspecialchars((string) ($account['email'] ?? ''), ENT_QUOTES) ?>" placeholder="twoj.email@domena.pl" />
                        </label>
                        <div class="form-actions">
                            <button type="submit" class="profile-button profile-button--primary">Zapisz adres</button>
                        </div>
                    </fieldset>
                </form>
            </section>
            <div class="profile-divider"></div>
            <section class="profile-subsection">
                <header>
                    <div>
                        <h3>Zmień hasło</h3>
                        <p class="section-description">Zaktualizuj hasło konta lub usuń je, jeśli korzystasz z PassKey Login.</p>
                    </div>
                </header>
                <form method="post" class="profile-form" data-requires-verification>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <input type="hidden" name="form_action" value="update_password" />
                    <input type="hidden" name="section" value="security" />
                    <fieldset data-verification-fields <?= $isVerified ? '' : 'disabled' ?>>
                        <label>
                            Nowe hasło
                            <input type="password" name="new_password" autocomplete="new-password" required minlength="8" />
                        </label>
                        <label>
                            Powtórz hasło
                            <input type="password" name="confirm_password" autocomplete="new-password" required minlength="8" />
                        </label>
                        <div class="form-actions">
                            <button type="submit" class="profile-button profile-button--primary">Zaktualizuj hasło</button>
                            <?php if ($hasPassword && $hasWebAuthn): ?>
                                <button type="submit" name="form_action" value="remove_password" class="profile-button profile-button--ghost">Usuń hasło</button>
                            <?php endif; ?>
                        </div>
                    </fieldset>
                </form>
            </section>
            <div class="profile-divider"></div>
            <section>
                <header>
                    <div>
                        <h3>Weryfikacja dwuetapowa (TOTP)</h3>
                        <p class="section-description">Skonfiguruj aplikację uwierzytelniającą, aby zabezpieczyć konto.</p>
                    </div>
                </header>
                <?php if ($totpEnabled): ?>
                    <div class="profile-highlight">
                        <strong>Weryfikacja dwuetapowa jest aktywna.</strong>
                        <p class="profile-secondary">Użyj jednorazowych kodów w razie utraty dostępu do aplikacji.</p>
                        <?php if ($recoveryCodes): ?>
                            <div class="profile-note profile-note--success profile-note--floating" data-recovery-note>
                                <strong>Nowe kody zapasowe są gotowe.</strong>
                                <span>Zapisz je w bezpiecznym miejscu, zanim zamkniesz to okno.</span>
                            </div>
                            <div class="profile-actions-row profile-actions-row--center" data-recovery-actions>
                                <button type="button" class="profile-button profile-button--primary" data-recovery-trigger>Zobacz kody zapasowe</button>
                            </div>
                            <p class="profile-inline-hint" data-recovery-hint>Po zamknięciu okna kody nie będą ponownie dostępne.</p>
                        <?php endif; ?>
                        <form method="post" class="profile-form profile-form--inline" style="margin-top:1rem;" data-requires-verification>
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                            <input type="hidden" name="section" value="security" />
                            <fieldset data-verification-fields <?= $isVerified ? '' : 'disabled' ?>>
                                <div class="profile-actions-row">
                                    <button type="submit" name="form_action" value="regenerate_recovery" class="profile-button profile-button--ghost">Nowe kody zapasowe</button>
                                    <button type="submit" name="form_action" value="disable_totp" class="profile-button profile-button--ghost">Wyłącz 2FA</button>
                                </div>
                            </fieldset>
                        </form>
                    </div>
                <?php elseif ($totpPending): ?>
                    <div class="profile-note">Konfiguracja jest w toku. Dokończ ją w oknie konfiguracji 2FA.</div>
                    <div class="form-actions">
                        <button type="button" class="profile-button profile-button--primary" data-totp-open data-verification-toggle<?= $isVerified ? '' : ' disabled' ?>>Dokończ konfigurację</button>
                    </div>
                <?php else: ?>
                    <div class="form-actions">
                        <button type="button" class="profile-button profile-button--primary" data-totp-open data-verification-toggle<?= $isVerified ? '' : ' disabled' ?>>Skonfiguruj 2FA</button>
                    </div>
                    <p class="profile-inline-hint">Po potwierdzeniu tożsamości rozpocznij konfigurację w wyskakującym oknie.</p>
                <?php endif; ?>
            </section>
            <div class="profile-divider"></div>
            <section>
                <header>
                    <div>
                        <h3>Klucze bezpieczeństwa PassKey Login</h3>
                        <p class="section-description">Dodawaj nowe klucze, nadawaj im nazwy i usuwaj nieużywane urządzenia.</p>
                    </div>
                    <button type="button" class="profile-button profile-button--primary" data-webauthn-add data-verification-toggle<?= $isVerified ? '' : ' disabled' ?>>Dodaj klucz</button>
                </header>
                <?php if ($webauthnCredentials): ?>
                    <div class="webauthn-list" data-webauthn-list>
                        <?php foreach ($webauthnCredentials as $credential): ?>
                            <article class="webauthn-item" data-credential-id="<?= (int) $credential['id'] ?>">
                                <header>
                                    <h3><?= htmlspecialchars($credential['name'] ?: 'Klucz #' . $credential['id']) ?></h3>
                                    <span class="profile-tag">ID <?= (int) $credential['id'] ?></span>
                                </header>
                                <div class="webauthn-meta">
                                    <?php if (!empty($credential['created_at'])): ?>
                                        <span>Zarejestrowano: <?= htmlspecialchars($credential['created_at']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($credential['sign_count'])): ?>
                                        <span>Użycia: <?= (int) $credential['sign_count'] ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="webauthn-actions">
                                    <button type="button" data-credential-action="rename" data-verification-toggle<?= $isVerified ? '' : ' disabled' ?>>Zmień nazwę</button>
                                    <button type="button" data-credential-action="remove" class="danger" data-verification-toggle<?= $isVerified ? '' : ' disabled' ?>>Usuń klucz</button>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="profile-empty">Nie dodano jeszcze żadnych kluczy PassKey Login.</p>
                <?php endif; ?>
            </section>
        </section>

            <section id="computers" data-profile-section="computers" class="profile-section<?= $section === 'computers' ? ' is-active' : '' ?>">
                <header>
                    <div>
                        <h2>Przypisane komputery</h2>
                        <p class="section-description">Zarządzaj komputerami połączonymi z Twoim kontem.</p>
                    </div>
                </header>
                <?php if ($computers): ?>
                    <table class="profile-table">
                        <thead>
                            <tr>
                                <th>Nazwa</th>
                                <th>Procesor</th>
                                <th>Pamięć RAM</th>
                                <th>Monitory</th>
                                <th>Dodano</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($computers as $computer): ?>
                                <tr>
                                    <td>
                                        <div><?= htmlspecialchars($computer['display_name'] ?? 'Nieznany komputer') ?></div>
                                        <div class="profile-secondary">
                                            ID: <?= htmlspecialchars($computer['application_id']) ?>
                                            <?php if (!empty($computer['hostname'])): ?>
                                                • Host: <?= htmlspecialchars($computer['hostname']) ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td><?= $computer['cpu_label'] ? htmlspecialchars($computer['cpu_label']) : 'Brak danych' ?></td>
                                    <td><?= htmlspecialchars($computer['formatted_ram'] ?? 'Nieokreślono') ?></td>
                                    <td>
                                        <?php if (!empty($computer['monitor_details'])): ?>
                                            <span title="<?= htmlspecialchars($computer['monitor_details'], ENT_QUOTES) ?>"><?= htmlspecialchars($computer['monitor_label']) ?></span>
                                        <?php else: ?>
                                            <?= htmlspecialchars($computer['monitor_label']) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($computer['created_at_label']) ?></td>
                                    <td>
                                        <form method="post" class="profile-list-actions">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                                            <input type="hidden" name="section" value="computers" />
                                            <input type="hidden" name="application_id" value="<?= htmlspecialchars($computer['application_id'], ENT_QUOTES) ?>" />
                                            <button type="submit" name="form_action" value="remove_computer" class="profile-button profile-button--ghost">Usuń</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p class="profile-empty">Brak przypisanych komputerów. Dodaj pierwszy token, aby rozpocząć.</p>
                <?php endif; ?>
                <form method="post" class="profile-token-form">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <input type="hidden" name="section" value="computers" />
                    <input type="text" name="token" placeholder="Token komputera" autocomplete="off" />
                    <button type="submit" name="form_action" value="add_computer" class="profile-button profile-button--primary">Dodaj komputer</button>
                    <p class="profile-inline-hint">Token znajdziesz w aplikacji agenta RemoteAccessor.</p>
                </form>
            </section>
            <section id="logincode" data-profile-section="logincode" class="profile-section<?= $section === 'logincode' ? ' is-active' : '' ?>">
                <header>
                    <div>
                        <h2>Kod logowania</h2>
                        <p class="section-description">Wygeneruj 6-cyfrowy kod, aby szybko zalogować się do panelu w ciągu 10 minut.</p>
                    </div>
                </header>
                <div class="profile-grid profile-grid--two profile-grid--stack">
                    <article class="login-code-card" data-login-code-section>
                        <div class="login-code-card__header">
                            <div>
                                <p class="profile-secondary">Aktualny kod</p>
                                <h3>Jednorazowe logowanie</h3>
                            </div>
                            <span class="login-code-timer" data-login-code-countdown>--:--</span>
                        </div>
                        <p class="profile-secondary">Kod odświeża się automatycznie po upływie czasu ważności lub na Twoje żądanie.</p>
                        <div class="login-code-value" data-login-code-value aria-live="polite">------</div>
                        <div class="login-code-actions">
                            <button type="button" class="profile-button profile-button--primary" data-login-code-refresh>Generuj nowy</button>
                            <button type="button" class="profile-button profile-button--ghost" data-login-code-copy>Skopiuj kod</button>
                        </div>
                        <p class="profile-inline-hint" data-login-code-feedback aria-live="polite"></p>
                    </article>
                    <article class="login-code-info">
                        <h3>Jak to działa?</h3>
                        <ul>
                            <li>Przy każdym wejściu generujemy nowy 6-cyfrowy kod.</li>
                            <li>Kod jest ważny przez 10 minut, po czym automatycznie pojawi się kolejny.</li>
                            <li>Wpisz kod w metodzie „Kod logowania” na ekranie logowania, aby zalogować się bez hasła.</li>
                            <li>Możesz wymusić zmianę kodu przyciskiem „Generuj nowy”.</li>
                        </ul>
                    </article>
                </div>
            </section>
            <?php if ($isPanelApp): ?>
                <section id="panel-info" data-profile-section="panel-info" class="profile-section<?= $section === 'panel-info' ? ' is-active' : '' ?>">
                    <header>
                        <div>
                            <h2>Informacje o panelu</h2>
                            <p class="section-description">Status połączenia aplikacji panelu z serwerem RemoteAccessor.</p>
                        </div>
                    </header>
                    <div class="panel-info">
                        <div class="panel-info__grid">
                            <article class="panel-info__card">
                                <h3>Wersja panelu</h3>
                                <p><?= htmlspecialchars($panelVersion) ?></p>
                            </article>
                            <article class="panel-info__card">
                                <h3>Adres publiczny</h3>
                                <p><?= htmlspecialchars($panelPublicIp) ?></p>
                            </article>
                            <article class="panel-info__card">
                                <h3>Adres lokalny</h3>
                                <p><?= htmlspecialchars($panelLocalIp) ?></p>
                            </article>
                            <article class="panel-info__card panel-info__card--stack">
                                <h3>Komputer panelu</h3>
                                <ul>
                                    <li><strong>Nazwa:</strong> <?= htmlspecialchars($panelComputerName) ?></li>
                                    <li><strong>System:</strong> <?= htmlspecialchars($panelOsDisplay) ?></li>
                                    <li><strong>Architektura:</strong> <?= htmlspecialchars($panelOsArchDisplay) ?></li>
                                    <?php if ($panelUpdatedAtLabel): ?>
                                        <li><strong>Ostatnia aktualizacja:</strong> <?= htmlspecialchars($panelUpdatedAtLabel) ?></li>
                                    <?php endif; ?>
                                </ul>
                            </article>
                            <article class="panel-info__card panel-info__card--stack">
                                <h3>Biblioteki</h3>
                                <ul>
                                    <?php foreach ($panelLibraries as $libraryName => $libraryVersion): ?>
                                        <li><strong><?= htmlspecialchars($libraryName) ?>:</strong> <?= htmlspecialchars($libraryVersion) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </article>
                            <article class="panel-info__card panel-info__card--actions">
                                <h3>Token logowania</h3>
                                <p data-panel-token-display><?= $panelTokenPreview ? str_repeat('*', 32) : 'Niedostępne' ?></p>
                                <div class="panel-info__actions">
                                    <button type="button" class="profile-button profile-button--ghost" data-panel-token-preview-button<?= $panelTokenPreview ? '' : ' disabled' ?>>Pokaż pierwsze 8 znaków</button>
                                    <button type="button" class="profile-button profile-button--danger" data-panel-token-revoke>Wyloguj się z panelu</button>
                                    <a class="profile-button profile-button--ghost" href="<?= htmlspecialchars(remoteaccessor_url('logout.php'), ENT_QUOTES) ?>">Wyloguj się z konta</a>
                                </div>
                            </article>
                        </div>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </div>

</main>

    <div class="profile-modal" data-password-modal hidden role="dialog" aria-modal="true" aria-labelledby="password-modal-title">
        <div class="profile-modal__backdrop" data-password-dismiss></div>
        <div class="profile-modal__dialog">
            <button type="button" class="profile-modal__close" data-password-dismiss aria-label="Zamknij okno">&times;</button>
            <h3 class="profile-modal__title" id="password-modal-title">Potwierdź hasłem</h3>
            <p class="profile-secondary">Wpisz hasło, aby potwierdzić tożsamość i odblokować ustawienia zabezpieczeń.</p>
            <form class="profile-form profile-form--compact" data-password-form>
                <label>
                    Hasło
                    <input type="password" name="verification_password" placeholder="Twoje hasło" autocomplete="current-password" data-password-input />
                </label>
                <div class="form-actions">
                    <button type="button" class="profile-button profile-button--ghost" data-password-dismiss>Anuluj</button>
                    <button type="submit" class="profile-button profile-button--primary">Potwierdź</button>
                </div>
            </form>
        </div>
    </div>
    <div class="profile-modal" data-panel-token-modal hidden role="dialog" aria-modal="true" aria-labelledby="panel-token-modal-title">
        <div class="profile-modal__backdrop" data-panel-token-dismiss></div>
        <div class="profile-modal__dialog profile-modal__dialog--compact profile-modal__dialog--token">
            <button type="button" class="profile-modal__close" data-panel-token-dismiss aria-label="Zamknij okno">&times;</button>
            <h3 class="profile-modal__title" id="panel-token-modal-title">Token logowania</h3>
            <p class="profile-secondary">Pierwsze 8 znaków tokenu aplikacji panelu:</p>
            <p class="profile-token-preview"><code data-panel-token-value></code><span class="profile-token-mask"><?= str_repeat('*', 24) ?></span></p>
            <div class="profile-modal__actions">
                <button type="button" class="profile-button profile-button--primary" data-panel-token-dismiss>Zamknij</button>
            </div>
        </div>
    </div>

    <div class="profile-modal" data-key-name-modal hidden role="dialog" aria-modal="true" aria-labelledby="key-name-modal-title">
        <div class="profile-modal__backdrop" data-key-name-dismiss></div>
        <div class="profile-modal__dialog">
            <button type="button" class="profile-modal__close" data-key-name-dismiss aria-label="Zamknij okno">&times;</button>
            <h3 class="profile-modal__title" id="key-name-modal-title">Nazwa klucza PassKey Login</h3>
            <p class="profile-secondary">Nazwij nowy klucz, aby łatwiej go rozpoznać w przyszłości.</p>
            <form class="profile-form profile-form--compact" data-key-name-form>
                <label>
                    Nazwa klucza
                    <input type="text" name="key_name" maxlength="120" autocomplete="off" placeholder="np. Laptop służbowy" />
                </label>
                <div class="form-actions">
                    <button type="button" class="profile-button profile-button--ghost" data-key-name-dismiss>Anuluj</button>
                    <button type="submit" class="profile-button profile-button--primary">Kontynuuj</button>
                </div>
            </form>
        </div>
    </div>

    <div class="profile-modal" data-key-rename-modal hidden role="dialog" aria-modal="true" aria-labelledby="key-rename-modal-title">
        <div class="profile-modal__backdrop" data-key-rename-dismiss></div>
        <div class="profile-modal__dialog">
            <button type="button" class="profile-modal__close" data-key-rename-dismiss aria-label="Zamknij okno">&times;</button>
            <h3 class="profile-modal__title" id="key-rename-modal-title">Zmień nazwę klucza</h3>
            <p class="profile-secondary">Wpisz nową nazwę klucza PassKey Login, aby łatwiej go rozpoznać.</p>
            <form class="profile-form profile-form--compact" data-key-rename-form>
                <label>
                    Nowa nazwa klucza
                    <input type="text" name="rename_name" maxlength="120" autocomplete="off" placeholder="np. Laptop służbowy" />
                </label>
                <div class="form-actions">
                    <button type="button" class="profile-button profile-button--ghost" data-key-rename-dismiss>Anuluj</button>
                    <button type="submit" class="profile-button profile-button--primary">Kontynuuj</button>
                </div>
            </form>
        </div>
    </div>

    <div class="profile-modal" data-qr-modal hidden role="dialog" aria-modal="true" aria-labelledby="qr-modal-title">
        <div class="profile-modal__backdrop" data-qr-dismiss></div>
        <div class="profile-modal__dialog">
            <button type="button" class="profile-modal__close" data-qr-dismiss data-qr-dismiss-button aria-label="Zamknij okno">&times;</button>
            <h3 class="profile-modal__title" id="qr-modal-title">Kod QR</h3>
            <p class="profile-secondary">Zeskanuj kod w aplikacji uwierzytelniającej.</p>
            <div class="profile-modal__qr">
                <div class="profile-qr__canvas" data-qr-modal-render aria-hidden="true"></div>
            </div>
        </div>
    </div>

    <div class="profile-modal" data-totp-modal hidden role="dialog" aria-modal="true" aria-labelledby="totp-modal-title">
        <div class="profile-modal__backdrop" data-totp-dismiss></div>
        <div class="profile-modal__dialog profile-modal__dialog--wide">
            <button type="button" class="profile-modal__close" data-totp-dismiss aria-label="Zamknij okno">&times;</button>
            <h3 class="profile-modal__title" id="totp-modal-title">Konfiguracja weryfikacji dwuetapowej</h3>
            <div class="profile-alert" data-totp-feedback hidden></div>
            <?php if ($totpPending): ?>
                <p class="profile-secondary">Zeskanuj kod QR lub wpisz klucz ręcznie, a następnie potwierdź kodem z aplikacji.</p>
                <div class="profile-secret">
                    <span id="totp-secret" data-copy-source="totp-secret"><?= htmlspecialchars($totpSecret) ?></span>
                    <button type="button" data-copy-target="totp-secret">Skopiuj</button>
                </div>
                <?php if ($otpauthUri): ?>
                    <div class="profile-qr" data-qr-code="<?= htmlspecialchars($otpauthUri, ENT_QUOTES) ?>">
                        <div class="profile-qr__canvas" data-qr-render aria-hidden="true"></div>
                        <button type="button" class="profile-button profile-button--ghost" data-qr-toggle>Powiększ kod QR</button>
                    </div>
                <?php endif; ?>
                <form method="post" class="profile-form profile-form--compact" data-requires-verification>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <input type="hidden" name="section" value="security" />
                    <fieldset data-verification-fields <?= $isVerified ? '' : 'disabled' ?>>
                        <label>
                            Kod z aplikacji
                            <input type="text" name="totp_code" inputmode="numeric" pattern="[0-9]{6}" placeholder="123456" required />
                        </label>
                        <div class="form-actions">
                            <button type="submit" name="form_action" value="confirm_totp" class="profile-button profile-button--primary">Potwierdź kod</button>
                            <button type="submit" name="form_action" value="start_totp" class="profile-button profile-button--ghost" formnovalidate>Wygeneruj ponownie</button>
                        </div>
                    </fieldset>
                </form>
                <form method="post" class="profile-form profile-form--compact profile-form--inline" data-requires-verification>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <input type="hidden" name="section" value="security" />
                    <fieldset data-verification-fields <?= $isVerified ? '' : 'disabled' ?>>
                        <button type="submit" name="form_action" value="cancel_totp" class="profile-button profile-button--ghost">Anuluj konfigurację</button>
                    </fieldset>
                </form>
            <?php else: ?>
                <p class="profile-secondary">Po wygenerowaniu klucza zeskanujesz go w aplikacji i potwierdzisz kodem jednorazowym.</p>
                <form method="post" class="profile-form profile-form--compact" data-requires-verification>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <input type="hidden" name="section" value="security" />
                    <fieldset data-verification-fields <?= $isVerified ? '' : 'disabled' ?>>
                        <p class="profile-inline-hint">Przycisk wygeneruje nowy klucz TOTP przypisany do Twojego konta.</p>
                        <div class="form-actions">
                            <button type="submit" name="form_action" value="start_totp" class="profile-button profile-button--primary">Wygeneruj klucz</button>
                        </div>
                    </fieldset>
                </form>
            <?php endif; ?>
        </div>
    </div>

<?php if ($recoveryCodes): ?>
    <div class="profile-modal" data-recovery-modal hidden role="dialog" aria-modal="true" aria-labelledby="recovery-modal-title"
        data-generated-at="<?= htmlspecialchars($recoveryGeneratedIso ?? '', ENT_QUOTES) ?>"
        data-generated-label="<?= htmlspecialchars($recoveryGeneratedLabel ?? '', ENT_QUOTES) ?>"
        data-generated-filename="<?= htmlspecialchars($recoveryFilenameSlug ?? '', ENT_QUOTES) ?>"
    >
        <div class="profile-modal__backdrop" data-recovery-dismiss></div>
        <div class="profile-modal__dialog profile-modal__dialog--recovery">
            <button type="button" class="profile-modal__close" data-recovery-dismiss aria-label="Zamknij okno">&times;</button>
            <h3 class="profile-modal__title" id="recovery-modal-title">Kody zapasowe 2FA</h3>
            <p class="profile-secondary">Zachowaj te kody w bezpiecznym miejscu. Każdy można wykorzystać tylko raz.</p>
            <?php if ($recoveryGeneratedLabel): ?>
                <p class="profile-recovery-meta">Wygenerowano: <time datetime="<?= htmlspecialchars($recoveryGeneratedIso ?? '', ENT_QUOTES) ?>"><?= htmlspecialchars($recoveryGeneratedLabel) ?></time></p>
            <?php endif; ?>
            <div class="profile-recovery-grid">
                <?php foreach ($recoveryCodes as $code): ?>
                    <code data-recovery-code><?= htmlspecialchars($code) ?></code>
                <?php endforeach; ?>
            </div>
            <div class="profile-recovery-actions">
                <button type="button" class="profile-button profile-button--primary" data-recovery-download>Pobierz jako TXT</button>
                <button type="button" class="profile-button profile-button--ghost" data-recovery-dismiss>Zamknij</button>
            </div>
        </div>
    </div>
<?php endif; ?>

<footer class="footer">
    <small>&copy; <?= date('Y') ?> RemoteAccessor. Wszelkie prawa zastrzeżone.</small>
</footer>
</body>
</html>

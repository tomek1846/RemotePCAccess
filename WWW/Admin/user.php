<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/admin_users.php';
require_once __DIR__ . '/../lib/account_profile.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/totp.php';
require_once __DIR__ . '/../lib/roles.php';
require_once __DIR__ . '/layout.php';

$currentUser = auth_require_admin();
auth_start_session();

$defaultTimezone = date_default_timezone_get();
if (!is_string($defaultTimezone) || $defaultTimezone === '') {
    $defaultTimezone = 'UTC';
}

$accountId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($accountId <= 0) {
    http_response_code(404);
    echo 'Nie znaleziono konta.';
    exit;
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    http_response_code(500);
    echo 'Brak połączenia z bazą danych.';
    exit;
}

admin_users_ensure_schema($pdo);
account_profile_ensure_schema($pdo);

$account = account_profile_fetch_account($pdo, $accountId);
if (!$account) {
    http_response_code(404);
    echo 'Nie znaleziono konta.';
    exit;
}
$accountRoles = $account['roles'] ?? [];

$alerts = $_SESSION['admin_user_alerts'][$accountId] ?? [];
$errors = $_SESSION['admin_user_errors'][$accountId] ?? [];
$totpFlash = $_SESSION['admin_user_totp'][$accountId] ?? null;
unset($_SESSION['admin_user_alerts'][$accountId], $_SESSION['admin_user_errors'][$accountId], $_SESSION['admin_user_totp'][$accountId]);
if (empty($_SESSION['admin_user_alerts'])) {
    unset($_SESSION['admin_user_alerts']);
}
if (empty($_SESSION['admin_user_errors'])) {
    unset($_SESSION['admin_user_errors']);
}
if (empty($_SESSION['admin_user_totp'])) {
    unset($_SESSION['admin_user_totp']);
}

$recoveryFlash = account_profile_take_recovery_session();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string) ($_POST['csrf'] ?? '');
    $action = (string) ($_POST['action'] ?? '');
    $acceptHeader = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    $requestedWith = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    $isAjax = str_contains(strtolower($acceptHeader), 'application/json') || $requestedWith === 'xmlhttprequest';
    $ajaxActions = ['begin_passkey', 'finish_passkey'];

    if (!auth_validate_csrf($csrf)) {
        if (in_array($action, $ajaxActions, true)) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok' => false,
                'error' => 'Sesja wygasła. Odśwież stronę i spróbuj ponownie.',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $errors[] = 'Sesja wygasła. Odśwież stronę i spróbuj ponownie.';
    } else {
        if (in_array($action, $ajaxActions, true)) {
            if (!$isAjax) {
                http_response_code(400);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => false,
                    'error' => 'Operacja PassKey wymaga żądania AJAX.',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            }

            try {
                if ($action === 'begin_passkey') {
                    $options = admin_users_start_passkey_registration($pdo, $account);
                    account_profile_log($pdo, $accountId, 'admin.passkey.begin');
                    admin_log_action('admin_passkey_begin', [
                        'account_id' => $accountId,
                    ]);
                    $responsePayload = [
                        'ok' => true,
                        'options' => $options,
                    ];
                } else {
                    $payloadJson = (string) ($_POST['payload'] ?? '');
                    if ($payloadJson === '') {
                        throw new AuthException('Brak danych rejestracji PassKey.');
                    }
                    try {
                        $payloadData = json_decode($payloadJson, true, 512, JSON_THROW_ON_ERROR);
                    } catch (Throwable $exception) {
                        throw new AuthException('Niepoprawne dane rejestracji: ' . $exception->getMessage());
                    }
                    $label = isset($_POST['label']) ? (string) $_POST['label'] : null;
                    $result = admin_users_finish_passkey_registration($pdo, $account, $payloadData, $label);
                    $message = 'Dodano nowy klucz bezpieczeństwa.';
                    account_profile_log($pdo, $accountId, 'admin.passkey.registered', [
                        'name' => $result['name'],
                    ]);
                    admin_log_action('admin_passkey_registered', [
                        'account_id' => $accountId,
                        'credential_id' => $result['id'],
                    ]);
                    $_SESSION['admin_user_alerts'][$accountId] = array_merge($_SESSION['admin_user_alerts'][$accountId] ?? [], [$message]);
                    $responsePayload = [
                        'ok' => true,
                        'message' => $message,
                    ];
                }
            } catch (AuthException $exception) {
                http_response_code(400);
                $responsePayload = [
                    'ok' => false,
                    'error' => $exception->getMessage(),
                ];
            } catch (Throwable $exception) {
                http_response_code(500);
                $responsePayload = [
                    'ok' => false,
                    'error' => 'Wystąpił błąd: ' . $exception->getMessage(),
                ];
            }

            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($responsePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        try {
            switch ($action) {
                case 'update_profile':
                    $firstName = trim((string) ($_POST['first_name'] ?? ''));
                    $lastName = trim((string) ($_POST['last_name'] ?? ''));
                    $nickname = trim((string) ($_POST['nickname'] ?? ''));
                    $discord = account_profile_normalize_discord($_POST['discord'] ?? null);
                    $website = account_profile_validate_website($_POST['website'] ?? null);
                    $bio = isset($_POST['bio']) ? trim((string) $_POST['bio']) : null;
                    if ($bio !== null && $bio !== '' && function_exists('mb_strlen') && mb_strlen($bio) > 800) {
                        throw new AuthException('Opis BIO może mieć maksymalnie 800 znaków.');
                    }
                    if ($bio === '') {
                        $bio = null;
                    }
                    if ($nickname === '') {
                        throw new AuthException('Podaj nick użytkownika.');
                    }
                    $length = function_exists('mb_strlen') ? mb_strlen($nickname) : strlen($nickname);
                    if ($length < 3 || $length > 32) {
                        throw new AuthException('Nick musi mieć od 3 do 32 znaków.');
                    }
                    if (!preg_match('/^[\p{L}\p{N}\s_.-]+$/u', $nickname)) {
                        throw new AuthException('Nick może zawierać litery, cyfry, spacje oraz znaki _ . -');
                    }
                    if ($nickname !== $account['nickname']) {
                        auth_update_nickname($pdo, $accountId, $nickname);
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
                    account_profile_log($pdo, $accountId, 'admin.profile.updated', [
                        'by' => $currentUser['id'],
                        'nickname_changed' => $nickname !== $account['nickname'],
                    ]);
                    admin_log_action('admin_update_profile', [
                        'account_id' => $accountId,
                        'nickname' => $nickname,
                    ]);
                    $alerts[] = 'Profil użytkownika został zaktualizowany.';
                    break;

                case 'update_email':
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
                    $stmt = $pdo->prepare('UPDATE accounts SET email = :email WHERE id = :id');
                    $stmt->execute([
                        ':email' => $normalizedEmail,
                        ':id' => $accountId,
                    ]);
                    account_profile_log($pdo, $accountId, 'admin.email.updated', [
                        'previous' => $account['email'],
                        'updated' => $normalizedEmail,
                    ]);
                    admin_log_action('admin_update_email', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Adres e-mail został zaktualizowany.';
                    break;

                case 'mark_email_verified':
                    $stmt = $pdo->prepare('UPDATE accounts SET email_verified_at = NOW() WHERE id = :id');
                    $stmt->execute([':id' => $accountId]);
                    account_profile_log($pdo, $accountId, 'admin.email.mark_verified');
                    admin_log_action('admin_email_mark_verified', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Adres e-mail oznaczono jako zweryfikowany.';
                    break;

                case 'reset_email_verification':
                    $stmt = $pdo->prepare('UPDATE accounts SET email_verified_at = NULL WHERE id = :id');
                    $stmt->execute([':id' => $accountId]);
                    account_profile_log($pdo, $accountId, 'admin.email.reset_verification');
                    admin_log_action('admin_email_reset_verification', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Wymagane ponowne potwierdzenie adresu e-mail.';
                    break;

                case 'update_password':
                    $newPassword = (string) ($_POST['new_password'] ?? '');
                    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
                    if ($newPassword === '') {
                        throw new AuthException('Wprowadź nowe hasło.');
                    }
                    if ($newPassword !== $confirmPassword) {
                        throw new AuthException('Podane hasła nie są takie same.');
                    }
                    account_profile_set_password($pdo, $accountId, $newPassword);
                    account_profile_log($pdo, $accountId, 'admin.password.updated');
                    admin_log_action('admin_update_password', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Hasło zostało ustawione.';
                    break;

                case 'update_avatar':
                    if (empty($_FILES['avatar']) || !is_array($_FILES['avatar'])) {
                        throw new AuthException('Prześlij plik avatara.');
                    }
                    $file = $_FILES['avatar'];
                    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_OK);
                    if ($errorCode !== UPLOAD_ERR_OK) {
                        throw new AuthException('Nie udało się przesłać pliku avatara (kod błędu: ' . $errorCode . ').');
                    }
                    $path = account_profile_save_avatar($pdo, $account, $file);
                    account_profile_log($pdo, $accountId, 'admin.avatar.updated');
                    admin_log_action('admin_update_avatar', [
                        'account_id' => $accountId,
                        'path' => $path,
                    ]);
                    $alerts[] = 'Avatar został zaktualizowany.';
                    break;

                case 'remove_avatar':
                    account_profile_remove_avatar($pdo, $account);
                    account_profile_log($pdo, $accountId, 'admin.avatar.removed');
                    admin_log_action('admin_remove_avatar', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Avatar został usunięty.';
                    break;

                case 'force_nickname_reset':
                    auth_ensure_profile_completion_token($accountId, true);
                    account_profile_log($pdo, $accountId, 'admin.nickname.reset_required');
                    admin_log_action('admin_require_nickname_update', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Przy następnym logowaniu użytkownik zostanie poproszony o zmianę nicku.';
                    break;

                case 'generate_backup_codes':
                    $codes = totp_generate_recovery_codes();
                    $stored = account_profile_store_recovery_codes($codes);
                    $stmt = $pdo->prepare('UPDATE accounts SET two_factor_recovery_json = :codes, two_factor_last_regenerated_at = NOW() WHERE id = :id');
                    $stmt->execute([
                        ':codes' => $stored !== '' ? $stored : null,
                        ':id' => $accountId,
                    ]);
                    account_profile_store_recovery_session($codes, new DateTimeImmutable('now'));
                    account_profile_log($pdo, $accountId, 'admin.recovery_codes.regenerated', [
                        'count' => count($codes),
                    ]);
                    admin_log_action('admin_generate_recovery_codes', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Nowe kody odzyskiwania zostały wygenerowane.';
                    break;

                case 'disable_totp':
                    account_profile_cancel_totp($pdo, $accountId);
                    account_profile_log($pdo, $accountId, 'admin.totp.disabled');
                    admin_log_action('admin_disable_totp', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Uwierzytelnianie TOTP zostało wyłączone.';
                    break;

                case 'regenerate_totp':
                    $secret = totp_generate_secret(32);
                    $stmt = $pdo->prepare('UPDATE accounts SET two_factor_secret = :secret, two_factor_enabled = 1, two_factor_confirmed_at = NOW(), two_factor_last_regenerated_at = NOW(), two_factor_recovery_json = NULL WHERE id = :id');
                    $stmt->execute([
                        ':secret' => $secret,
                        ':id' => $accountId,
                    ]);
                    $displayName = $account['nickname'] ?: ($account['user_id'] ?? ('user-' . $accountId));
                    $otpauth = totp_build_otpauth_uri($secret, $displayName, 'RemoteAccessor');
                    $_SESSION['admin_user_totp'][$accountId] = [
                        'secret' => $secret,
                        'otpauth' => $otpauth,
                    ];
                    account_profile_log($pdo, $accountId, 'admin.totp.regenerated');
                    admin_log_action('admin_regenerate_totp', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Wygenerowano nowy klucz TOTP. Przekaż go użytkownikowi.';
                    break;

                case 'toggle_admin':
                    $makeAdmin = isset($_POST['make_admin']) ? (bool) $_POST['make_admin'] : false;
                    $stmt = $pdo->prepare('UPDATE accounts SET is_admin = :flag WHERE id = :id');
                    $stmt->execute([
                        ':flag' => $makeAdmin ? 1 : 0,
                        ':id' => $accountId,
                    ]);
                    account_profile_log($pdo, $accountId, 'admin.role.changed', [
                        'is_admin' => $makeAdmin,
                        'by' => $currentUser['id'],
                    ]);
                    admin_log_action('admin_toggle_role', [
                        'account_id' => $accountId,
                        'is_admin' => $makeAdmin,
                    ]);
                    $alerts[] = $makeAdmin ? 'Użytkownik otrzymał uprawnienia administratora.' : 'Uprawnienia administratora zostały odebrane.';
                    break;

                case 'block_account':
                    $blockType = (string) ($_POST['block_type'] ?? 'permanent');
                    $blockReason = trim((string) ($_POST['block_reason'] ?? ''));
                    $blockUntilInput = (string) ($_POST['block_until'] ?? '');
                    $blockTimezoneInput = trim((string) ($_POST['block_timezone'] ?? ''));
                    $hideAdmin = !empty($_POST['block_hide_admin']);
                    $blockedUntil = null;
                    if ($blockType === 'temporary') {
                        if ($blockUntilInput === '') {
                            throw new AuthException('Podaj datę zakończenia blokady.');
                        }
                        try {
                            $timezoneId = $blockTimezoneInput !== '' ? $blockTimezoneInput : $defaultTimezone;
                            $timezone = new DateTimeZone($timezoneId);
                            $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $blockUntilInput, $timezone);
                            if (!$dt) {
                                $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $blockUntilInput, $timezone);
                            }
                            if (!$dt) {
                                throw new AuthException('Niepoprawny format daty zakończenia blokady.');
                            }
                            $blockedUntil = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                        } catch (AuthException $exception) {
                            throw $exception;
                        } catch (Throwable $exception) {
                            throw new AuthException('Nie udało się przetworzyć daty zakończenia blokady.');
                        }
                    }
                    $stmt = $pdo->prepare('UPDATE accounts SET is_blocked = 1, blocked_type = :type, blocked_reason = :reason, blocked_by = :by, blocked_by_public = :public, blocked_at = NOW(), blocked_until = :until WHERE id = :id');
                    $stmt->execute([
                        ':type' => $blockType,
                        ':reason' => $blockReason !== '' ? $blockReason : null,
                        ':by' => $currentUser['id'],
                        ':public' => $hideAdmin ? 0 : 1,
                        ':until' => $blockedUntil,
                        ':id' => $accountId,
                    ]);
                    account_profile_log($pdo, $accountId, 'admin.block.imposed', [
                        'type' => $blockType,
                        'reason' => $blockReason,
                        'until' => $blockedUntil,
                        'admin_hidden' => $hideAdmin,
                        'timezone' => $blockType === 'temporary' ? ($blockTimezoneInput !== '' ? $blockTimezoneInput : $defaultTimezone) : null,
                    ]);
                    admin_log_action('admin_block_account', [
                        'account_id' => $accountId,
                        'type' => $blockType,
                        'until' => $blockedUntil,
                        'admin_hidden' => $hideAdmin,
                    ]);
                    $alerts[] = 'Na konto nałożono blokadę.';
                    break;

                case 'unblock_account':
                    $stmt = $pdo->prepare('UPDATE accounts SET is_blocked = 0, blocked_type = NULL, blocked_reason = NULL, blocked_by = NULL, blocked_by_public = 1, blocked_at = NULL, blocked_until = NULL WHERE id = :id');
                    $stmt->execute([':id' => $accountId]);
                    account_profile_log($pdo, $accountId, 'admin.block.removed');
                    admin_log_action('admin_unblock_account', [
                        'account_id' => $accountId,
                    ]);
                    $alerts[] = 'Blokada konta została zdjęta.';
                    break;

                case 'delete_account':
                    $stmt = $pdo->prepare('DELETE FROM accounts WHERE id = :id');
                    $stmt->execute([':id' => $accountId]);
                    admin_log_action('admin_delete_account', [
                        'account_id' => $accountId,
                    ]);
                    $_SESSION['admin_user_alerts_global'] = 'Konto zostało usunięte.';
                    header('Location: ' . remoteaccessor_url('Admin/users.php'));
                    exit;

                case 'assign_agent':
                    $identifier = (string) ($_POST['agent_identifier'] ?? '');
                    $result = admin_users_assign_agent($pdo, $accountId, $identifier);
                    account_profile_log($pdo, $accountId, 'admin.agent.assigned', [
                        'application_id' => $result['agent']['application_id'] ?? null,
                    ]);
                    admin_log_action('admin_assign_agent', [
                        'account_id' => $accountId,
                        'application_id' => $result['agent']['application_id'] ?? null,
                    ]);
                    if (!empty($result['granted'])) {
                        $alerts[] = 'Agent został przypisany do konta.';
                    } else {
                        $alerts[] = 'Agent był już przypisany do konta.';
                    }
                    break;

                case 'revoke_agent':
                    $applicationId = trim((string) ($_POST['application_id'] ?? ''));
                    if ($applicationId === '') {
                        throw new AuthException('Brakuje identyfikatora agenta.');
                    }
                    $revoked = account_profile_revoke_agent($pdo, $accountId, $applicationId);
                    if (!$revoked) {
                        throw new AuthException('Nie udało się odłączyć wskazanego agenta.');
                    }
                    account_profile_log($pdo, $accountId, 'admin.agent.revoked', [
                        'application_id' => $applicationId,
                    ]);
                    admin_log_action('admin_revoke_agent', [
                        'account_id' => $accountId,
                        'application_id' => $applicationId,
                    ]);
                    $alerts[] = 'Agent został odłączony od konta.';
                    break;

                case 'rename_passkey':
                    $credentialId = (int) ($_POST['credential_id'] ?? 0);
                    $newName = (string) ($_POST['passkey_name'] ?? '');
                    if ($credentialId <= 0) {
                        throw new AuthException('Brakuje identyfikatora klucza bezpieczeństwa.');
                    }
                    $updated = admin_users_rename_passkey($pdo, $accountId, $credentialId, $newName);
                    if (!$updated) {
                        throw new AuthException('Nie udało się zaktualizować nazwy klucza bezpieczeństwa.');
                    }
                    account_profile_log($pdo, $accountId, 'admin.passkey.renamed', [
                        'credential_id' => $credentialId,
                        'name' => trim($newName),
                    ]);
                    admin_log_action('admin_passkey_renamed', [
                        'account_id' => $accountId,
                        'credential_id' => $credentialId,
                    ]);
                    $alerts[] = 'Nazwa klucza bezpieczeństwa została zaktualizowana.';
                    break;

                case 'delete_passkey':
                    $credentialId = (int) ($_POST['credential_id'] ?? 0);
                    if ($credentialId <= 0) {
                        throw new AuthException('Brakuje identyfikatora klucza bezpieczeństwa.');
                    }
                    $removed = admin_users_remove_passkey($pdo, $accountId, $credentialId);
                    if (!$removed) {
                        throw new AuthException('Nie znaleziono wskazanego klucza bezpieczeństwa.');
                    }
                    account_profile_log($pdo, $accountId, 'admin.passkey.deleted', [
                        'credential_id' => $credentialId,
                    ]);
                    admin_log_action('admin_passkey_deleted', [
                        'account_id' => $accountId,
                        'credential_id' => $credentialId,
                    ]);
                    $alerts[] = 'Klucz bezpieczeństwa został usunięty.';
                    break;

                case 'revoke_session':
                    $sessionId = (int) ($_POST['session_id'] ?? 0);
                    if ($sessionId <= 0) {
                        throw new AuthException('Brakuje identyfikatora sesji.');
                    }
                    $revoked = admin_users_revoke_session($pdo, $accountId, $sessionId);
                    if (!$revoked) {
                        throw new AuthException('Nie udało się zakończyć wybranej sesji.');
                    }
                    admin_log_action('admin_revoke_session', [
                        'account_id' => $accountId,
                        'session_id' => $sessionId,
                    ]);
                    $alerts[] = 'Sesja została zakończona.';
                    break;

                case 'logout_everywhere':
                    $count = admin_users_logout_everywhere($pdo, $accountId);
                    admin_log_action('admin_logout_everywhere', [
                        'account_id' => $accountId,
                        'sessions' => $count,
                    ]);
                    $alerts[] = 'Wszystkie sesje użytkownika zostały zakończone.';
                    break;

                default:
                    throw new AuthException('Nieznane działanie administracyjne.');
            }
        } catch (AuthException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable $exception) {
            $errors[] = 'Wystąpił błąd: ' . $exception->getMessage();
        }
    }

    if (!$errors) {
        $_SESSION['admin_user_alerts'][$accountId] = $alerts;
        if (!empty($_SESSION['admin_user_totp'][$accountId]) || $totpFlash) {
            /* Keep TOTPs in session. */
        }
        header('Location: ' . remoteaccessor_url('Admin/user.php') . '?id=' . $accountId);
        exit;
    }
}

$account = account_profile_fetch_account($pdo, $accountId);
$computers = account_profile_fetch_computers($pdo, $accountId);
$sessions = admin_users_fetch_sessions($pdo, $accountId);
$auditLogs = admin_users_fetch_audit_logs($pdo, $accountId, 12);
$passkeys = account_profile_webauthn_credentials($pdo, $accountId);
foreach ($passkeys as &$passkey) {
    $passkey['created_at_dt'] = isset($passkey['created_at']) ? parse_datetime((string) $passkey['created_at']) : null;
    if (!empty($passkey['transports']) && is_array($passkey['transports'])) {
        $passkey['transports_label'] = implode(', ', array_map('strval', $passkey['transports']));
    } else {
        $passkey['transports_label'] = null;
    }
}
unset($passkey);

$blockedUntil = parse_datetime($account['blocked_until'] ?? null);
$blockedAt = parse_datetime($account['blocked_at'] ?? null);
$blockNotice = auth_account_is_blocked($account) ? auth_block_notice_payload($account, $pdo) : null;
$createdAt = parse_datetime($account['created_at'] ?? null);
$updatedAt = parse_datetime($account['updated_at'] ?? null);
$emailVerifiedAt = parse_datetime($account['email_verified_at'] ?? null);
$lastLogin = null;
if ($sessions) {
    $lastLogin = $sessions[0]['last_seen_at'] ?? $sessions[0]['created_at'] ?? null;
}

$csrfToken = auth_generate_csrf();

$avatarUrl = account_profile_avatar_url($account);
$avatarInitialSource = $account['nickname'] ?: ($account['user_id'] ?? 'U');
if (function_exists('mb_substr')) {
    $avatarInitial = mb_substr($avatarInitialSource, 0, 2);
} else {
    $avatarInitial = substr($avatarInitialSource, 0, 2);
}
if ($avatarInitial === null || $avatarInitial === '') {
    $avatarInitial = 'U';
}

admin_page_start(
    'Panel administratora – ' . admin_format_account_label($account),
    $currentUser,
    'users',
    [
        'subtitle' => 'Zarządzaj kontem użytkownika i jego dostępami',
        'page_id' => 'admin-user-detail',
        'scripts' => ['admin-user.js'],
        'body_data' => ['default-timezone' => $defaultTimezone],
    ]
);
?>
<section class="user-overview">
    <div class="user-overview__identity">
        <div
            class="user-avatar"
            data-admin-avatar-target
            data-avatar-original-url="<?= htmlspecialchars((string) $avatarUrl, ENT_QUOTES) ?>"
            data-avatar-original-initial="<?= htmlspecialchars($avatarInitial, ENT_QUOTES) ?>"
        >
            <img
                data-avatar-image
                src="<?= htmlspecialchars((string) $avatarUrl, ENT_QUOTES) ?>"
                alt="Avatar użytkownika"
                <?= $avatarUrl ? '' : 'hidden' ?>
            >
            <span data-avatar-initial <?= $avatarUrl ? 'hidden' : '' ?>><?= htmlspecialchars($avatarInitial) ?></span>
        </div>
        <div>
            <h1><?= htmlspecialchars(admin_format_account_label($account)) ?></h1>
            <p><?= htmlspecialchars($account['email'] ?? 'Brak adresu e-mail') ?></p>
            <div class="user-overview__badges">
                <?php if (!empty($account['is_admin'])): ?>
                    <span class="badge badge--admin">ADMIN</span>
                <?php endif; ?>
                <?php if (auth_account_is_blocked($account)): ?>
                    <span class="status-badge status-badge--blocked">Zablokowany</span>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <dl class="user-overview__meta">
        <div>
            <dt>UserID</dt>
            <dd><?= htmlspecialchars($account['user_id'] ?? '-') ?></dd>
        </div>
        <div>
            <dt>Utworzono</dt>
            <dd><?= $createdAt ? htmlspecialchars(format_datetime($createdAt)) : 'brak danych' ?></dd>
        </div>
        <div>
            <dt>Ostatnia aktywność</dt>
            <dd><?= $lastLogin instanceof DateTimeImmutable ? htmlspecialchars(format_datetime($lastLogin)) : 'brak danych' ?></dd>
        </div>
        <div>
            <dt>Blokada wygasa</dt>
            <dd><?= $blockedUntil instanceof DateTimeImmutable ? htmlspecialchars(format_datetime($blockedUntil)) : '—' ?></dd>
        </div>
    </dl>
</section>
<?php if ($alerts): ?>
    <div class="admin-alert admin-alert--success" role="status">
        <ul>
            <?php foreach ($alerts as $message): ?>
                <li><?= htmlspecialchars($message) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<?php if ($errors): ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <ul>
            <?php foreach ($errors as $message): ?>
                <li><?= htmlspecialchars($message) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<section class="user-grid">
    <article class="user-card">
        <h2>Dane profilowe</h2>
        <form method="post" class="user-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="update_profile">
            <div class="user-form__group">
                <label for="first_name">Imię</label>
                <input type="text" id="first_name" name="first_name" value="<?= htmlspecialchars($account['first_name'] ?? '') ?>">
            </div>
            <div class="user-form__group">
                <label for="last_name">Nazwisko</label>
                <input type="text" id="last_name" name="last_name" value="<?= htmlspecialchars($account['last_name'] ?? '') ?>">
            </div>
            <div class="user-form__group">
                <label for="nickname">Nick</label>
                <input type="text" id="nickname" name="nickname" value="<?= htmlspecialchars($account['nickname'] ?? '') ?>" required>
            </div>
            <div class="user-form__group">
                <label for="discord">Discord</label>
                <input type="text" id="discord" name="discord" value="<?= htmlspecialchars($account['discord_handle'] ?? '') ?>">
            </div>
            <div class="user-form__group">
                <label for="website">Strona WWW</label>
                <input type="url" id="website" name="website" value="<?= htmlspecialchars($account['website_url'] ?? '') ?>">
            </div>
            <div class="user-form__group user-form__group--full">
                <label for="bio">Opis BIO</label>
                <textarea id="bio" name="bio" rows="4"><?= htmlspecialchars($account['bio'] ?? '') ?></textarea>
            </div>
            <div class="user-form__actions">
                <button type="submit" class="btn">Zapisz zmiany</button>
                <button type="submit" name="action" value="force_nickname_reset" class="btn btn--ghost">Wymuś zmianę nicku</button>
            </div>
        </form>
        <form method="post" class="user-form user-form--avatar" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="update_avatar">
            <div class="user-form__group user-form__group--full">
                <label for="avatar">Avatar użytkownika</label>
                <div class="user-avatar-upload">
                    <div
                        class="user-avatar-upload__preview"
                        data-admin-avatar-target
                        data-avatar-original-url="<?= htmlspecialchars((string) $avatarUrl, ENT_QUOTES) ?>"
                        data-avatar-original-initial="<?= htmlspecialchars($avatarInitial, ENT_QUOTES) ?>"
                    >
                        <img
                            data-avatar-image
                            src="<?= htmlspecialchars((string) $avatarUrl, ENT_QUOTES) ?>"
                            alt="Aktualny avatar użytkownika"
                            <?= $avatarUrl ? '' : 'hidden' ?>
                        >
                        <span data-avatar-initial <?= $avatarUrl ? 'hidden' : '' ?>><?= htmlspecialchars($avatarInitial) ?></span>
                    </div>
                    <div class="user-avatar-upload__controls">
                        <input type="file" id="avatar" name="avatar" accept="image/png,image/jpeg,image/webp" required data-admin-avatar-input>
                        <button type="submit" class="btn">Zapisz avatar</button>
                    </div>
                </div>
                <p class="user-hint user-hint--compact">Obsługujemy pliki PNG, JPG oraz WebP do 5&nbsp;MB.</p>
            </div>
        </form>
        <?php if (!empty($account['avatar_path'])): ?>
            <form method="post" class="user-form user-form--inline user-form--avatar-remove">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="remove_avatar">
                <button type="submit" class="btn btn--ghost">Usuń avatar</button>
            </form>
        <?php endif; ?>
    </article>
    <article class="user-card">
        <h2>Kontakt i role</h2>
        <form method="post" class="user-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="update_email">
            <div class="user-form__group user-form__group--full">
                <label for="email">Adres e-mail</label>
                <input type="email" id="email" name="email" value="<?= htmlspecialchars($account['email'] ?? '') ?>">
            </div>
            <div class="user-form__actions">
                <button type="submit" class="btn">Aktualizuj e-mail</button>
            </div>
        </form>
        <div class="user-email-status">
            <?php if ($emailVerifiedAt instanceof DateTimeImmutable): ?>
                <span class="status-badge status-badge--verified">E-mail zweryfikowany</span>
                <span class="user-email-status__meta">od <?= htmlspecialchars(format_datetime($emailVerifiedAt)) ?></span>
            <?php else: ?>
                <span class="status-badge status-badge--pending">E-mail niezweryfikowany</span>
            <?php endif; ?>
        </div>
        <div class="user-email-actions">
            <?php if ($emailVerifiedAt instanceof DateTimeImmutable): ?>
                <form method="post" class="user-form user-form--inline">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="reset_email_verification">
                    <button type="submit" class="btn btn--ghost">Wymuś ponowną weryfikację</button>
                </form>
            <?php else: ?>
                <form method="post" class="user-form user-form--inline">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="mark_email_verified">
                    <button type="submit" class="btn btn--ghost">Oznacz jako zweryfikowany</button>
                </form>
            <?php endif; ?>
        </div>
        <form method="post" class="user-form user-form--inline">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="toggle_admin">
            <input type="hidden" name="make_admin" value="<?= $account['is_admin'] ? '0' : '1' ?>">
            <button type="submit" class="btn btn--ghost">
                <?= $account['is_admin'] ? 'Odbierz uprawnienia administratora' : 'Nadaj uprawnienia administratora' ?>
            </button>
        </form>
        <section class="user-roles">
            <h3>Role użytkownika</h3>
            <?php if (!$accountRoles): ?>
                <p class="user-hint user-hint--compact">Użytkownik nie ma przypisanych żadnych ról.</p>
            <?php else: ?>
                <div class="user-roles__badges">
                    <?php foreach ($accountRoles as $role): ?>
                        <?php $tokens = $role['badge_tokens'] ?? roles_badge_tokens($role['badge_config'] ?? []); ?>
                        <span class="role-badge-wrapper" style="<?= htmlspecialchars(roles_style_attribute($tokens)) ?>"<?= roles_badge_data_attribute_string($tokens) ?>>
                            <span class="role-badge"><?= htmlspecialchars($role['display_name'] ?? '') ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <a class="btn btn--ghost user-roles__manage" href="<?= htmlspecialchars(remoteaccessor_url('Admin/user_permissions.php'), ENT_QUOTES) ?>?id=<?= (int) $accountId ?>">
                Zarządzaj rolami i uprawnieniami
            </a>
        </section>
    </article>
    <article class="user-card">
        <h2>Bezpieczeństwo logowania</h2>
        <form method="post" class="user-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="update_password">
            <div class="user-form__group">
                <label for="new_password">Nowe hasło</label>
                <input type="password" id="new_password" name="new_password" required>
            </div>
            <div class="user-form__group">
                <label for="confirm_password">Powtórz hasło</label>
                <input type="password" id="confirm_password" name="confirm_password" required>
            </div>
            <div class="user-form__actions">
                <button type="submit" class="btn">Ustaw nowe hasło</button>
            </div>
        </form>
        <div class="user-actions">
            <form method="post">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="generate_backup_codes">
                <button type="submit" class="btn btn--ghost">Generuj kody zapasowe</button>
            </form>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="regenerate_totp">
                <button type="submit" class="btn btn--ghost">Wygeneruj nowy klucz TOTP</button>
            </form>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="disable_totp">
                <button type="submit" class="btn btn--ghost">Wyłącz TOTP</button>
            </form>
        </div>
        <?php if (!empty($totpFlash)): ?>
            <div class="user-hint">
                <h3>Nowy klucz TOTP</h3>
                <p><?= htmlspecialchars($totpFlash['secret']) ?></p>
                <p><small><?= htmlspecialchars($totpFlash['otpauth']) ?></small></p>
            </div>
        <?php endif; ?>
        <?php if (!empty($recoveryFlash['codes'])): ?>
            <div class="user-hint">
                <h3>Kody zapasowe</h3>
                <pre><?php foreach ($recoveryFlash['codes'] as $code): ?><?= htmlspecialchars($code) ?>
<?php endforeach; ?></pre>
            </div>
        <?php endif; ?>
    </article>
    <article class="user-card">
        <h2>Blokada konta</h2>
        <form method="post" class="user-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="block_account">
            <input type="hidden" name="block_timezone" value="<?= htmlspecialchars($defaultTimezone) ?>" data-timezone-field>
            <div class="user-form__group">
                <label for="block_type">Rodzaj blokady</label>
                <select id="block_type" name="block_type">
                    <option value="permanent">Stała</option>
                    <option value="temporary">Tymczasowa</option>
                </select>
            </div>
            <div class="user-form__group">
                <label for="block_until">Blokada do (<span data-timezone-label><?= htmlspecialchars($defaultTimezone) ?></span>)</label>
                <input type="datetime-local" id="block_until" name="block_until">
            </div>
            <div class="user-form__group user-form__group--full">
                <label for="block_reason">Powód blokady</label>
                <textarea id="block_reason" name="block_reason" rows="3"></textarea>
            </div>
            <div class="user-form__group user-form__group--checkbox">
                <label class="user-form__checkbox">
                    <input type="checkbox" name="block_hide_admin" value="1">
                    <span>Ukryj informację o administratorze nakładającym blokadę</span>
                </label>
                <p class="user-form__hint">Gdy zaznaczone, komunikat dla użytkownika nie ujawni osoby nadającej blokadę.</p>
            </div>
            <div class="user-form__actions">
                <button type="submit" class="btn btn--danger">Nałóż blokadę</button>
            </div>
        </form>
        <p class="user-hint user-hint--compact" data-timezone-note>Data blokady zostanie przeliczona na czas UTC. Aktualna strefa: <strong data-timezone-display><?= htmlspecialchars($defaultTimezone) ?></strong>.</p>
        <form method="post" class="user-form user-form--inline">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="unblock_account">
            <button type="submit" class="btn btn--ghost">Zdejmij blokadę</button>
        </form>
        <?php if ($blockNotice): ?>
            <div class="user-hint">
                <p><strong>Status blokady:</strong> <?= htmlspecialchars($blockNotice['status_label'] ?? 'nieznany') ?></p>
                <?php if (!empty($blockNotice['blocked_reason'])): ?>
                    <p><?= nl2br(htmlspecialchars((string) $blockNotice['blocked_reason'])) ?></p>
                <?php endif; ?>
                <?php if (!empty($blockNotice['blocked_at_display'])): ?>
                    <p>Nałożono: <?= htmlspecialchars($blockNotice['blocked_at_display']) ?></p>
                <?php endif; ?>
                <?php if (($blockNotice['blocked_type'] ?? null) === 'temporary' && !empty($blockNotice['blocked_until_display'])): ?>
                    <p>Wygasa: <?= htmlspecialchars($blockNotice['blocked_until_display']) ?></p>
                <?php endif; ?>
                <?php if (!empty($blockNotice['duration_display'])): ?>
                    <p>Czas trwania: <?= htmlspecialchars($blockNotice['duration_display']) ?></p>
                <?php endif; ?>
                <?php if (!empty($blockNotice['blocked_by_label'])): ?>
                    <p>Nałożył: <?= htmlspecialchars($blockNotice['blocked_by_label']) ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </article>
    <article class="user-card user-card--danger">
        <h2>Usunięcie konta</h2>
        <form method="post" onsubmit="return confirm('Czy na pewno chcesz trwale usunąć to konto?');">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="delete_account">
            <button type="submit" class="btn btn--danger">Usuń konto</button>
        </form>
    </article>
</section>
<section class="user-sessions">
    <h2>Aktywne sesje</h2>
    <?php if (!$sessions): ?>
        <p>Brak aktywnych sesji.</p>
    <?php else: ?>
        <table class="dashboard-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Adres IP</th>
                    <th>Agent</th>
                    <th>Utworzono</th>
                    <th>Ostatnia aktywność</th>
                    <th>Stan</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($sessions as $session): ?>
                    <tr>
                        <td><?= (int) $session['id'] ?></td>
                        <td><?= htmlspecialchars(admin_users_format_session_ip($session) ?? '—') ?></td>
                        <td><?= htmlspecialchars($session['user_agent'] ?? '—') ?></td>
                        <td><?= $session['created_at'] instanceof DateTimeImmutable ? htmlspecialchars(format_datetime($session['created_at'])) : '—' ?></td>
                        <td><?= $session['last_seen_at'] instanceof DateTimeImmutable ? htmlspecialchars(format_datetime($session['last_seen_at'])) : '—' ?></td>
                        <td><?= !empty($session['is_active']) ? 'Aktywna' : 'Zakończona' ?></td>
                        <td>
                            <?php if (!empty($session['is_active'])): ?>
                                <form method="post">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="action" value="revoke_session">
                                    <input type="hidden" name="session_id" value="<?= (int) $session['id'] ?>">
                                    <button type="submit" class="btn btn--ghost">Wyloguj</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <form method="post" class="user-form user-form--inline">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="logout_everywhere">
            <button type="submit" class="btn btn--ghost">Wyloguj ze wszystkich urządzeń</button>
        </form>
    <?php endif; ?>
</section>
<section class="user-agents">
    <h2>Przypisane agenty</h2>
    <form method="post" class="user-form user-form--inline">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="action" value="assign_agent">
        <input type="text" name="agent_identifier" placeholder="Application ID lub token" required>
        <button type="submit" class="btn">Dodaj dostęp</button>
    </form>
    <?php if (!$computers): ?>
        <p>Użytkownik nie ma przypisanych agentów.</p>
    <?php else: ?>
        <ul class="user-agent-list">
            <?php foreach ($computers as $computer): ?>
                <li>
                    <div>
                        <strong><?= htmlspecialchars($computer['application_id'] ?? 'Nieznany') ?></strong>
                        <span><?= htmlspecialchars($computer['computer_name'] ?? $computer['hostname'] ?? '') ?></span>
                    </div>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="revoke_agent">
                        <input type="hidden" name="application_id" value="<?= htmlspecialchars($computer['application_id'] ?? '') ?>">
                        <button type="submit" class="btn btn--ghost">Usuń dostęp</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
<section class="user-audit">
    <h2>Ostatnie działania na koncie</h2>
    <?php if (!$auditLogs): ?>
        <p>Brak zarejestrowanych zdarzeń.</p>
    <?php else: ?>
        <ul class="dashboard-audit__list">
            <?php foreach ($auditLogs as $entry): ?>
                <li>
                    <div class="dashboard-audit__header">
                        <strong><?= htmlspecialchars($entry['action'] ?? 'zdarzenie') ?></strong>
                        <span><?= $entry['created_at'] instanceof DateTimeImmutable ? htmlspecialchars(format_datetime($entry['created_at'])) : '—' ?></span>
                    </div>
                    <?php if (!empty($entry['details'])): ?>
                        <pre class="dashboard-audit__raw"><?= htmlspecialchars(json_encode($entry['details'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
<section class="user-passkeys">
    <h2>Klucze bezpieczeństwa (PassKey)</h2>
    <?php if (!$passkeys): ?>
        <p>Brak zarejestrowanych kluczy bezpieczeństwa.</p>
    <?php else: ?>
        <ul class="user-passkey-list">
            <?php foreach ($passkeys as $passkey): ?>
                <li>
                    <div class="user-passkey-list__meta">
                        <strong><?= htmlspecialchars($passkey['name'] ?? ('Klucz #' . $passkey['id'])) ?></strong>
                        <span>Rejestracja: <?= $passkey['created_at_dt'] instanceof DateTimeImmutable ? htmlspecialchars(format_datetime($passkey['created_at_dt'])) : '—' ?></span>
                        <span>Użycia: <?= isset($passkey['sign_count']) ? (int) $passkey['sign_count'] : 0 ?></span>
                        <?php if (!empty($passkey['transports_label'])): ?>
                            <span>Transporty: <?= htmlspecialchars($passkey['transports_label']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="user-passkey-actions">
                        <form method="post" class="user-passkey-actions__form">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="rename_passkey">
                            <input type="hidden" name="credential_id" value="<?= (int) $passkey['id'] ?>">
                            <input type="text" name="passkey_name" value="<?= htmlspecialchars($passkey['name'] ?? '') ?>" placeholder="Opis klucza">
                            <button type="submit" class="btn btn--ghost">Zapisz nazwę</button>
                        </form>
                        <form method="post" class="user-passkey-actions__form" onsubmit="return confirm('Usunąć ten klucz bezpieczeństwa? Nie będzie można z niego korzystać.');">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="delete_passkey">
                            <input type="hidden" name="credential_id" value="<?= (int) $passkey['id'] ?>">
                            <button type="submit" class="btn btn--ghost btn--danger">Usuń</button>
                        </form>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <div class="user-passkeys__actions">
        <input type="hidden" value="<?= htmlspecialchars($csrfToken) ?>" data-passkey-csrf>
        <input type="text" class="user-passkey-label" placeholder="Opis nowego klucza (opcjonalnie)" data-passkey-label>
        <button type="button" class="btn" data-passkey-register>Dodaj nowy klucz PassKey</button>
    </div>
    <div class="user-passkey-status" data-passkey-status role="status" aria-live="polite"></div>
    <noscript>
        <p class="user-hint">Aby dodać nowy klucz PassKey, włącz obsługę JavaScript w przeglądarce.</p>
    </noscript>
    <p class="user-hint">Dodawanie nowych kluczy PassKey odbywa się w przeglądarce administratora. Po udanej rejestracji klucz będzie dostępny dla użytkownika przy logowaniu.</p>
</section>
<?php admin_page_end(); ?>

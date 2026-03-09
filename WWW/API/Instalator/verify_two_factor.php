<?php

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/installer_auth.php';
require_once __DIR__ . '/_helpers.php';

header('Content-Type: application/json; charset=utf-8');

$payload = installer_read_json_payload();

$challenge = trim((string) ($payload['challenge'] ?? ''));
$code = trim((string) ($payload['code'] ?? ''));

if ($challenge === '' || $code === '') {
    installer_api_error(400, 'Podaj token weryfikacyjny oraz kod 2FA.', 'missing_two_factor_data');
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    installer_api_error(500, 'Nie udało się połączyć z bazą danych: ' . $exception->getMessage(), 'database_error');
}

try {
    $accountId = installer_validate_two_factor_challenge($challenge);
} catch (AuthException $exception) {
    installer_api_error(400, $exception->getMessage(), 'invalid_challenge');
}

$account = auth_fetch_account_by_id($pdo, $accountId);
if (!$account) {
    installer_api_error(404, 'Nie udało się pobrać danych konta.', 'account_not_found');
}

try {
    auth_guard_not_blocked($account);
} catch (AuthException $exception) {
    installer_api_error(423, $exception->getMessage(), 'account_blocked');
}

try {
    $method = auth_verify_two_factor_code($pdo, $account, $code);
} catch (AuthException $exception) {
    installer_api_error(400, $exception->getMessage(), 'two_factor_error');
}

if ($method === null) {
    installer_api_error(401, 'Nieprawidłowy kod weryfikacyjny.', 'invalid_two_factor_code');
}

try {
    $token = installer_issue_login_token($pdo, $account, 'two_factor');
} catch (Throwable $exception) {
    installer_api_error(500, 'Nie udało się wygenerować tokenu logowania: ' . $exception->getMessage(), 'token_generation_failed');
}

installer_api_response(200, [
    'success' => true,
    'token' => $token,
    'account' => [
        'id' => (int) ($account['id'] ?? 0),
        'user_id' => $account['user_id'] ?? null,
        'nickname' => $account['nickname'] ?? null,
    ],
    'method' => $method,
], [
    'X-RemoteAccessor-App-Login' => $token,
    'X-RemoteAccessor-Display' => installer_resolve_username($account),
]);

<?php

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/installer_auth.php';
require_once __DIR__ . '/_helpers.php';

header('Content-Type: application/json; charset=utf-8');

$payload = installer_read_json_payload();

$identifier = trim((string) ($payload['identifier'] ?? ''));
$password = (string) ($payload['password'] ?? '');

if ($identifier === '' || $password === '') {
    installer_api_error(400, 'Podaj nick lub adres e-mail oraz hasło.', 'missing_credentials');
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    installer_api_error(500, 'Nie udało się połączyć z bazą danych: ' . $exception->getMessage(), 'database_error');
}

$normalized = mb_strtolower($identifier, 'UTF-8');
$stmt = $pdo->prepare('SELECT id, password_hash FROM accounts WHERE password_hash IS NOT NULL AND (LOWER(email) = :identifier OR LOWER(nickname) = :identifier) LIMIT 1');
$stmt->execute([':identifier' => $normalized]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    installer_api_error(401, 'Nieprawidłowy login lub hasło.', 'authentication_failed');
}

$hash = (string) ($row['password_hash'] ?? '');
if ($hash === '' || !password_verify($password, $hash)) {
    installer_api_error(401, 'Nieprawidłowy login lub hasło.', 'authentication_failed');
}

$account = auth_fetch_account_by_id($pdo, (int) $row['id']);
if (!$account) {
    installer_api_error(404, 'Nie udało się pobrać danych konta.', 'account_not_found');
}

try {
    auth_guard_not_blocked($account);
} catch (AuthException $exception) {
    installer_api_error(423, $exception->getMessage(), 'account_blocked');
}

if (auth_account_requires_two_factor($account)) {
    try {
        $challenge = installer_generate_two_factor_challenge($account);
    } catch (Throwable $exception) {
        installer_api_error(500, 'Nie udało się zainicjować weryfikacji dwuetapowej: ' . $exception->getMessage(), 'two_factor_unavailable');
    }

    $display = installer_resolve_username($account);

    installer_api_response(202, [
        'success' => true,
        'two_factor_required' => true,
        'challenge' => $challenge,
        'account' => [
            'id' => (int) ($account['id'] ?? 0),
            'user_id' => $account['user_id'] ?? null,
            'nickname' => $account['nickname'] ?? null,
        ],
    ], [
        'X-RemoteAccessor-TwoFactor' => '1',
        'X-RemoteAccessor-Challenge' => $challenge,
        'X-RemoteAccessor-Display' => $display,
    ]);

    return;
}

try {
    $token = installer_issue_login_token($pdo, $account, 'password');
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
    'two_factor_required' => false,
], [
    'X-RemoteAccessor-App-Login' => $token,
    'X-RemoteAccessor-Display' => installer_resolve_username($account),
]);

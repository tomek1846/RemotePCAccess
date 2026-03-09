<?php

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/installer_auth.php';
require_once __DIR__ . '/_helpers.php';

header('Content-Type: application/json; charset=utf-8');

$payload = installer_read_json_payload();

$id = preg_replace('/\D+/', '', (string) ($payload['id'] ?? ''));
if ($id === '') {
    installer_api_error(400, 'Podaj identyfikator użytkownika.', 'missing_identifier');
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    installer_api_error(500, 'Nie udało się połączyć z bazą danych: ' . $exception->getMessage(), 'database_error');
}

$stmt = $pdo->prepare('SELECT id FROM accounts WHERE user_id = :user_id LIMIT 1');
$stmt->execute([':user_id' => $id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    installer_api_error(404, 'Nie znaleziono konta o podanym identyfikatorze.', 'account_not_found');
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

try {
    $token = installer_issue_login_token($pdo, $account, 'code');
} catch (Throwable $exception) {
    installer_api_error(500, 'Nie udało się wygenerować tokenu logowania: ' . $exception->getMessage(), 'token_generation_failed');
}

$hasTwoFactor = auth_account_requires_two_factor($account);
$display = installer_resolve_username($account);

installer_api_response(200, [
    'success' => true,
    'token' => $token,
    'account' => [
        'id' => (int) ($account['id'] ?? 0),
        'user_id' => $account['user_id'] ?? null,
        'nickname' => $account['nickname'] ?? null,
    ],
    'has_two_factor' => $hasTwoFactor,
], [
    'X-RemoteAccessor-App-Login' => $token,
    'X-RemoteAccessor-TwoFactor' => $hasTwoFactor ? '1' : '0',
    'X-RemoteAccessor-Display' => $display,
]);

<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api_guard.php';
require_once __DIR__ . '/../../lib/account_profile.php';

header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
try {
    $payload = json_decode($raw ?: '[]', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Nieprawidłowy format danych wejściowych.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$csrf = (string) ($payload['csrf'] ?? '');
if ($csrf === '' || !auth_validate_csrf($csrf)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_csrf',
        'message' => 'Nieprawidłowy token bezpieczeństwa.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$currentPassword = isset($payload['current_password']) ? (string) $payload['current_password'] : '';
$newPassword = isset($payload['new_password']) ? (string) $payload['new_password'] : '';
$confirmPassword = isset($payload['confirm_password']) ? (string) $payload['confirm_password'] : '';
$credential = $payload['credential'] ?? null;

if ($newPassword === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_password',
        'message' => 'Wprowadź nowe hasło.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

if ($confirmPassword !== '' && $newPassword !== $confirmPassword) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'password_mismatch',
        'message' => 'Hasła nie są identyczne.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = systeminfo_pdo();
    $accountId = (int) $currentUser['id'];
    $account = auth_fetch_account_by_id($pdo, $accountId);
    if (!$account) {
        throw new RuntimeException('Nie znaleziono konta.');
    }

    $hasPassword = auth_account_has_password($account);
    $keyCount = auth_count_webauthn_credentials($pdo, $accountId);

    $verified = false;
    if ($hasPassword && $currentPassword !== '' && auth_verify_password($pdo, $accountId, $currentPassword)) {
        $verified = true;
    }

    if (!$verified && is_array($credential)) {
        auth_verify_webauthn_for_account($pdo, $accountId, $credential);
        $verified = true;
    }

    if (!$verified && !$hasPassword && $keyCount === 0) {
        $verified = true; // pierwsze hasło na koncie
    }

    if (!$verified) {
        throw new AuthException('Potwierdź tożsamość hasłem lub kluczem bezpieczeństwa, aby ustawić nowe hasło.');
    }

    auth_set_password($pdo, $accountId, $newPassword);

    account_profile_record_event($pdo, $accountId, 'password_changed');

    echo json_encode([
        'success' => true,
        'has_password' => true,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'password_update_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'password_error',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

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

$password = isset($payload['password']) ? (string) $payload['password'] : '';
$credential = $payload['credential'] ?? null;
$labelInput = account_profile_normalize_string($payload['label'] ?? null, 120);

try {
    $pdo = systeminfo_pdo();
    $accountId = (int) $currentUser['id'];
    $account = auth_fetch_account_by_id($pdo, $accountId);
    if (!$account) {
        throw new RuntimeException('Nie znaleziono konta.');
    }

    $profile = account_profile_fetch($pdo, $accountId);
    $hasPassword = auth_account_has_password($account);
    $keyCount = auth_count_webauthn_credentials($pdo, $accountId);

    $verified = false;
    if ($password !== '' && auth_verify_password($pdo, $accountId, $password)) {
        $verified = true;
    }
    if (!$verified && is_array($credential)) {
        auth_verify_webauthn_for_account($pdo, $accountId, $credential);
        $verified = true;
    }
    if (!$verified && !$hasPassword && $keyCount === 0) {
        $verified = true;
    }

    if (!$verified) {
        throw new AuthException('Potwierdź tożsamość, aby wygenerować sekret 2FA.');
    }

    $secret = account_profile_generate_totp_secret();
    $label = $labelInput ?: account_profile_prepare_label($account, $profile);
    $updated = account_profile_set_totp($pdo, $accountId, $secret, $label);

    $uri = account_profile_provisioning_uri($secret, $label);

    echo json_encode([
        'success' => true,
        'secret' => $secret,
        'label' => $label,
        'uri' => $uri,
        'profile' => [
            'totp_enabled_at' => $updated['totp_enabled_at'],
        ],
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'totp_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'totp_error',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

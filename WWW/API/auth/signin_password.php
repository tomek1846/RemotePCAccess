<?php

declare(strict_types=1);

require_once __DIR__ . '/../../lib/auth.php';

header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
try {
    $payload = json_decode($raw ?: '[]', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Nieprawidłowy format danych.',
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
    ], JSON_THROW_ON_ERROR);
    return;
}

$identifier = trim((string) ($payload['identifier'] ?? ''));
$password = (string) ($payload['password'] ?? '');

if ($identifier === '' || $password === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'missing_fields',
        'message' => 'Podaj login oraz hasło.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = systeminfo_pdo();
    $account = auth_login_with_password($pdo, $identifier, $password);

    $needsNickname = empty($account['nickname']);
    $profileToken = null;
    if ($needsNickname) {
        $profileToken = auth_ensure_profile_completion_token((int) $account['id'], true);
    } else {
        auth_clear_profile_completion();
    }

    echo json_encode([
        'success' => true,
        'account' => [
            'id' => (int) $account['id'],
            'nickname' => $account['nickname'],
            'is_admin' => (bool) ($account['is_admin'] ?? false),
        ],
        'pendingProfile' => $needsNickname,
        'profileToken' => $profileToken,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $e) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'authentication_failed',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'authentication_failed',
        'message' => 'Nie udało się zalogować: ' . $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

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
        'message' => 'Nieprawidłowy format danych wejściowych.',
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

$email = trim((string) ($payload['email'] ?? ''));
$password = (string) ($payload['password'] ?? '');

if ($email === '' || $password === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'missing_fields',
        'message' => 'Podaj adres e-mail oraz hasło.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
    $account = auth_register_with_password($pdo, $email, $password);

    $needsNickname = empty($account['nickname']);
    $profileToken = auth_ensure_profile_completion_token((int) $account['id'], true);

    echo json_encode([
        'success' => true,
        'needsNickname' => $needsNickname,
        'account' => [
            'id' => (int) $account['id'],
            'nickname' => $account['nickname'],
            'email' => $account['email'] ?? null,
        ],
        'profileToken' => $profileToken,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'registration_failed',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'registration_failed',
        'message' => 'Nie udało się utworzyć konta: ' . $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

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
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$token = trim((string) ($payload['token'] ?? ''));
$code = trim((string) ($payload['code'] ?? ''));

if ($token === '' || $code === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'missing_fields',
        'message' => 'Podaj token weryfikacyjny oraz kod z aplikacji.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
    $result = auth_complete_two_factor($pdo, $token, $code);

    echo json_encode([
        'success' => true,
        'account' => $result['account'] ?? null,
        'pendingProfile' => (bool) ($result['pendingProfile'] ?? false),
        'profileToken' => $result['profileToken'] ?? null,
        'panelToken' => $result['panelToken'] ?? null,
        'twoFactorRequired' => false,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'verification_failed',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'verification_failed',
        'message' => 'Nie udało się zweryfikować kodu: ' . $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

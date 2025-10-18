<?php

declare(strict_types=1);

require_once __DIR__ . '/../api_guard.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_method',
        'message' => 'Dozwolona jest tylko metoda POST.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$raw = file_get_contents('php://input');
try {
    $payload = json_decode($raw ?: '[]', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Nieprawidłowy format danych.',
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

try {
    $pdo = systeminfo_pdo();
    auth_require_recent_reauthentication((int) $currentUser['id']);
    $options = auth_start_account_webauthn_registration($pdo, (int) $currentUser['id']);

    echo json_encode([
        'success' => true,
        'options' => $options,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'security_key_start_failed',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'security_key_start_error',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

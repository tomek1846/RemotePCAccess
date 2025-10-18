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

$method = strtolower(trim((string) ($payload['method'] ?? '')));

try {
    $pdo = systeminfo_pdo();
    $summary = auth_security_summary($pdo, (int) $currentUser['id']);
    $hasPassword = (bool) ($summary['has_password'] ?? false);
    $keys = $summary['keys'] ?? [];
    $hasKeys = is_array($keys) && count($keys) > 0;

    $response = [
        'success' => true,
        'methods' => [
            'password' => $hasPassword,
            'webauthn' => $hasKeys,
        ],
        'csrf' => auth_generate_csrf(),
    ];

    if ($method === 'webauthn') {
        if (!$hasKeys) {
            http_response_code(400);
            $response['success'] = false;
            $response['error'] = 'webauthn_unavailable';
            $response['message'] = 'Brak zarejestrowanych kluczy bezpieczeństwa.';
            echo json_encode($response, JSON_THROW_ON_ERROR);
            return;
        }

        $options = auth_start_account_webauthn_authentication($pdo, (int) $currentUser['id']);
        $response['options'] = $options;
    }

    echo json_encode($response, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'reauth_start_failed',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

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
    if ($method === 'webauthn') {
        $credential = $payload['credential'] ?? null;
        if (!is_array($credential)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'missing_credential',
                'message' => 'Brak danych klucza bezpieczeństwa.',
                'csrf' => auth_generate_csrf(),
            ], JSON_THROW_ON_ERROR);
            return;
        }

        auth_finish_account_webauthn_authentication($pdo, $credential);
    } else {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'unsupported_method',
            'message' => 'Nieobsługiwana metoda potwierdzenia.',
            'csrf' => auth_generate_csrf(),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    echo json_encode([
        'success' => true,
        'reauthenticated' => true,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'reauth_failed',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'reauth_error',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

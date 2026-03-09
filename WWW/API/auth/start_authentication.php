<?php

declare(strict_types=1);

require_once __DIR__ . '/../../lib/auth.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = remoteaccessor_pdo();
    $options = auth_start_webauthn_authentication($pdo, null);
    $csrf = auth_generate_csrf();

    echo json_encode([
        'success' => true,
        'options' => $options,
        'csrf' => $csrf,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'authentication_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
}

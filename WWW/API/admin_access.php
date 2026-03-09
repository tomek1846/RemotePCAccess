<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computer_onboarding.php';
require_once __DIR__ . '/../lib/block_template.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

$raw = file_get_contents('php://input');
$payload = [];

if (!empty($_SERVER['CONTENT_TYPE']) && str_contains($_SERVER['CONTENT_TYPE'], 'application/json')) {
    try {
        $decoded = json_decode($raw ?: '{}', true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    } catch (Throwable) {
        $payload = [];
    }
} else {
    $payload = $_POST;
}

$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
$password = isset($payload['password']) ? trim((string) $payload['password']) : '';
$originalUrl = isset($payload['original_url']) ? trim((string) $payload['original_url']) : '';
$originalHost = isset($payload['original_host']) ? trim((string) $payload['original_host']) : '';

if ($applicationId === '' || $password === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brakuje danych logowania administratora.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
    computer_onboarding_ensure_schema($pdo);

    if (!computer_onboarding_verify_password($pdo, $applicationId, $password)) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_password',
            'message' => 'Hasło administratora jest nieprawidłowe.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $hostToUnlock = $originalHost;
    if ($hostToUnlock === '' && $originalUrl !== '') {
        $parsed = parse_url($originalUrl, PHP_URL_HOST);
        if (is_string($parsed)) {
            $hostToUnlock = $parsed;
        }
    }

    if ($hostToUnlock !== '') {
        try {
            block_template_add_device_unblocks($pdo, $applicationId, [$hostToUnlock], null);
        } catch (Throwable) {
            // odblokowanie hosta jest opcjonalne
        }
    }

    echo json_encode([
        'success' => true,
        'redirect_url' => $originalUrl !== '' ? $originalUrl : null,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'server_error',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
}

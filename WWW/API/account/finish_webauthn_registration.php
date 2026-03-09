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

$name = isset($payload['name']) ? trim((string) $payload['name']) : '';
if ($name !== '' && function_exists('mb_strlen') && mb_strlen($name) > 120) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'name_too_long',
        'message' => 'Nazwa klucza jest zbyt długa (maksymalnie 120 znaków).',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
    account_profile_ensure_schema($pdo);
    $attestation = auth_finish_webauthn_registration($pdo, $payload);
    $label = $name !== '' ? $name : null;
    auth_store_webauthn_credential($pdo, (int) $currentUser['id'], $attestation, $label);
    account_profile_log($pdo, (int) $currentUser['id'], 'webauthn.added', [
        'name' => $label,
        'transports' => $attestation->transports ?? null,
    ]);

    echo json_encode([
        'success' => true,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'registration_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'registration_error',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

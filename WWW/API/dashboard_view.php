<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../api_guard.php';
require_once __DIR__ . '/../lib/dashboard_preferences.php';

header('Content-Type: application/json; charset=utf-8');

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
        'message' => 'Nieobsługiwana metoda.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$accountId = (int) ($currentUser['id'] ?? 0);
if ($accountId <= 0) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'forbidden',
        'message' => 'Brak dostępu.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$raw = file_get_contents('php://input');
try {
    $payload = json_decode($raw ?: '{}', true, 512, JSON_THROW_ON_ERROR);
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

$csrfToken = (string) ($payload['csrf'] ?? '');
if ($csrfToken === '' || !auth_validate_csrf($csrfToken)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_csrf',
        'message' => 'Nieprawidłowy token bezpieczeństwa.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$mode = isset($payload['view_mode']) ? strtolower(trim((string) $payload['view_mode'])) : '';
if (!in_array($mode, DASHBOARD_VIEW_MODES, true)) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_view_mode',
        'message' => 'Nieznany tryb wyświetlania.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $saved = dashboard_preferences_set_view_mode($pdo, $accountId, $mode);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'persist_failed',
        'message' => 'Nie udało się zapisać preferencji.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

echo json_encode([
    'success' => true,
    'view_mode' => $saved,
    'csrf' => auth_generate_csrf(),
], JSON_THROW_ON_ERROR);

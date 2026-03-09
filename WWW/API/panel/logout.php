<?php

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/panel_info.php';

auth_start_session();
$currentUser = auth_require_user();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
        'message' => 'Dozwolone są tylko żądania POST.',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

$context = panel_client_context();
if (!panel_client_is_app()) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'not_panel_client',
        'message' => 'Żądanie nie pochodzi z aplikacji panelu.',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

$rawPayload = file_get_contents('php://input');
try {
    $payload = json_decode($rawPayload ?: '{}', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $decodeError) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Nieprawidłowy format danych żądania.',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}
$csrf = isset($payload['csrf']) ? (string) $payload['csrf'] : '';
if ($csrf === '' || !auth_validate_csrf($csrf)) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'invalid_csrf',
        'message' => 'Sesja wygasła. Odśwież stronę i spróbuj ponownie.',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

$token = $context['token'] ?? '';
if (!is_string($token) || $token === '') {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'missing_token',
        'message' => 'Brakuje tokenu logowania panelu.',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = remoteaccessor_pdo();
    $stmt = $pdo->prepare('UPDATE installer_login_tokens SET status = 0 WHERE token = :token');
    $stmt->execute([':token' => $token]);
    panel_info_clear_by_token($pdo, $token);
} catch (Throwable $exception) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'database_error',
        'message' => 'Nie udało się unieważnić tokenu panelu.',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success' => true,
    'command' => 'remoteaccessor://logout',
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api_guard.php';

header('Content-Type: application/json; charset=utf-8');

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

$token = trim((string) ($payload['token'] ?? ''));
if ($token === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_token',
        'message' => 'Podaj token komputera.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
    $result = auth_grant_agent_access($pdo, (int) $currentUser['id'], $token);
    $updatedAccount = auth_fetch_account_by_id($pdo, (int) $currentUser['id']);

    echo json_encode([
        'success' => true,
        'granted' => $result['granted'],
        'agent' => $result['agent'],
        'account' => [
            'id' => (int) $updatedAccount['id'],
            'nickname' => $updatedAccount['nickname'],
            'is_admin' => (bool) $updatedAccount['is_admin'],
            'agents' => $updatedAccount['agents'],
        ],
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $e) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'token_not_found',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'token_attach_failed',
        'message' => $e->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

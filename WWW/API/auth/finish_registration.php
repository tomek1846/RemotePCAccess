<?php

declare(strict_types=1);

require_once __DIR__ . '/../../lib/auth.php';

header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
try {
    $payload = json_decode($raw ?: '[]', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Nieprawidłowy format danych wejściowych.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$credential = $payload['credential'] ?? null;
if (!is_array($credential)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'missing_credential',
        'message' => 'Brak danych rejestracyjnych WebAuthn.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = systeminfo_pdo();
    $attestation = auth_finish_webauthn_registration($pdo, $credential);

    $pdo->beginTransaction();
    try {
        $placeholder = 'Użytkownik ' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $account = auth_create_account($pdo, $placeholder);
        auth_store_webauthn_credential($pdo, (int) $account['id'], $attestation, 'Windows Hello');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $sessionAccount = auth_create_session($pdo, (int) $account['id']);

    auth_start_session();
    $profileToken = auth_ensure_profile_completion_token((int) $account['id'], true);
    $_SESSION['pending_profile_code'] = null;

    echo json_encode([
        'success' => true,
        'needsNickname' => true,
        'account' => [
            'id' => (int) $account['id'],
            'nickname' => $sessionAccount['nickname'],
        ],
        'profileToken' => $profileToken,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'registration_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
}

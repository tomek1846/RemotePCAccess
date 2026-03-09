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
    $pdo = remoteaccessor_pdo();
    $attestation = auth_finish_webauthn_registration($pdo, $credential);

    auth_ensure_user_id_column($pdo);
    $pendingUserId = null;
    if (isset($attestation->userId) && is_string($attestation->userId) && $attestation->userId !== '') {
        $pendingUserId = $attestation->userId;
    } elseif (isset($_SESSION['webauthn_pending_user_id']) && is_string($_SESSION['webauthn_pending_user_id'])) {
        $candidate = trim((string) $_SESSION['webauthn_pending_user_id']);
        $pendingUserId = $candidate !== '' ? $candidate : null;
    }

    $registrationIp = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null;

    $startedTransaction = false;
    if (!$pdo->inTransaction()) {
        try {
            $startedTransaction = $pdo->beginTransaction();
        } catch (Throwable $e) {
            $startedTransaction = false;
        }
    }

    try {
        $account = auth_create_account($pdo, null, null, null, $pendingUserId, $registrationIp);
        $credentialName = (string) ($account['user_id'] ?? 'PassKey Login');
        auth_store_webauthn_credential($pdo, (int) $account['id'], $attestation, $credentialName);
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $sessionAccount = auth_create_session($pdo, (int) $account['id']);

    auth_start_session();
    $profileToken = auth_ensure_profile_completion_token((int) $account['id'], true);
    $_SESSION['pending_profile_code'] = null;
    unset($_SESSION['webauthn_pending_user_id']);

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

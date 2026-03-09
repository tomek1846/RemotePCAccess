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

$credentialId = (int) ($payload['credential_id'] ?? 0);
if ($credentialId <= 0) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_credential',
        'message' => 'Brak identyfikatora klucza.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$passwordInput = isset($payload['password']) ? trim((string) $payload['password']) : '';

try {
    $pdo = remoteaccessor_pdo();
    account_profile_ensure_schema($pdo);
    $account = account_profile_fetch_account($pdo, (int) $currentUser['id']);
    if ($account === null) {
        throw new AuthException('Konto nie zostało znalezione.');
    }

    if ($passwordInput !== '') {
        account_profile_require_verification($pdo, $account, $passwordInput);
    } elseif (!account_profile_recently_verified()) {
        throw new AuthException('Potwierdź swoją tożsamość przed usunięciem klucza.');
    }

    $stmt = $pdo->prepare('SELECT id FROM account_webauthn_credentials WHERE id = :id AND account_id = :account LIMIT 1');
    $stmt->execute([
        ':id' => $credentialId,
        ':account' => (int) $currentUser['id'],
    ]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        throw new AuthException('Klucz bezpieczeństwa nie istnieje.');
    }

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM account_webauthn_credentials WHERE account_id = :account');
    $countStmt->execute([':account' => (int) $currentUser['id']]);
    $totalKeys = (int) $countStmt->fetchColumn();

    if ($totalKeys <= 1 && !account_profile_has_password($account)) {
        throw new AuthException('Nie możesz usunąć ostatniego klucza, gdy konto nie ma ustawionego hasła.');
    }

    $delete = $pdo->prepare('DELETE FROM account_webauthn_credentials WHERE id = :id AND account_id = :account');
    $delete->execute([
        ':id' => $credentialId,
        ':account' => (int) $currentUser['id'],
    ]);

    if ($delete->rowCount() > 0) {
        account_profile_log($pdo, (int) $currentUser['id'], 'webauthn.removed', [
            'credential_id' => $credentialId,
        ]);
    }

    echo json_encode([
        'success' => true,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'removal_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'removal_error',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

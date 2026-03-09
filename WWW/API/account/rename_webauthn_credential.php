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
$name = isset($payload['name']) ? trim((string) $payload['name']) : '';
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
    $stmt = $pdo->prepare('UPDATE account_webauthn_credentials SET name = :name WHERE id = :id AND account_id = :account');
    $stmt->execute([
        ':name' => $name !== '' ? $name : null,
        ':id' => $credentialId,
        ':account' => (int) $currentUser['id'],
    ]);

    if ($stmt->rowCount() === 0) {
        throw new AuthException('Nie udało się zaktualizować nazwy klucza.');
    }

    account_profile_log($pdo, (int) $currentUser['id'], 'webauthn.renamed', [
        'credential_id' => $credentialId,
        'name' => $name !== '' ? $name : null,
    ]);

    echo json_encode([
        'success' => true,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'rename_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'rename_error',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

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
        'message' => 'Nieprawidłowy format danych wejściowych.',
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

$credential = $payload['credential'] ?? null;
if (!is_array($credential)) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'missing_credential',
        'message' => 'Brak danych rejestracyjnych klucza bezpieczeństwa.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$name = account_profile_normalize_string($payload['name'] ?? null, 80);

try {
    $pdo = systeminfo_pdo();
    $accountId = (int) $currentUser['id'];
    $account = auth_fetch_account_by_id($pdo, $accountId);
    if (!$account) {
        throw new RuntimeException('Nie znaleziono konta.');
    }

    $attestation = auth_finish_webauthn_registration($pdo, $credential);
    $credentialId = auth_store_webauthn_credential($pdo, $accountId, $attestation, $name ?: 'Windows Hello');

    $credentials = auth_fetch_webauthn_credentials($pdo, $accountId);
    $created = null;
    foreach ($credentials as $entry) {
        if ((int) ($entry['id'] ?? 0) === $credentialId) {
            $created = $entry;
            break;
        }
    }

    account_profile_record_event($pdo, $accountId, 'webauthn_added', [
        'credential_id' => $credentialId,
        'name' => $created['name'] ?? ($name ?: 'Windows Hello'),
    ]);

    echo json_encode([
        'success' => true,
        'credential' => $created,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(422);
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

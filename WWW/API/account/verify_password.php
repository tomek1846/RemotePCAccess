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

$password = trim((string) ($payload['password'] ?? ''));
if ($password === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'missing_password',
        'message' => 'Wprowadź hasło, aby potwierdzić tożsamość.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
    account_profile_ensure_schema($pdo);

    $accountId = (int) $currentUser['id'];
    $account = account_profile_fetch_account($pdo, $accountId);
    if (!$account) {
        throw new AuthException('Nie udało się odnaleźć konta.');
    }

    if (!account_profile_has_password($account)) {
        throw new AuthException('To konto nie ma ustawionego hasła.');
    }

    if (!account_profile_verify_password($pdo, $account, $password)) {
        throw new AuthException('Nieprawidłowe hasło. Spróbuj ponownie.');
    }

    echo json_encode([
        'success' => true,
        'message' => 'Tożsamość została potwierdzona.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'verification_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'verification_error',
        'message' => 'Wystąpił nieoczekiwany błąd. Spróbuj ponownie później.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

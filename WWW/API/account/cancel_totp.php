<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api_guard.php';
require_once __DIR__ . '/../../lib/account_profile.php';
require_once __DIR__ . '/../../lib/totp.php';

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

try {
    $pdo = remoteaccessor_pdo();
    account_profile_ensure_schema($pdo);

    $accountId = (int) $currentUser['id'];
    $account = account_profile_fetch_account($pdo, $accountId);
    if (!$account) {
        throw new AuthException('Nie udało się odnaleźć konta.');
    }

    account_profile_require_verification($pdo, $account);

    if (!empty($account['two_factor_enabled'])) {
        throw new AuthException('Weryfikacja dwuetapowa jest już aktywna.');
    }

    if (empty($account['two_factor_secret'])) {
        echo json_encode([
            'success' => true,
            'message' => 'Nie znaleziono oczekującej konfiguracji 2FA.',
            'csrf' => auth_generate_csrf(),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    account_profile_cancel_totp($pdo, $accountId);
    account_profile_log($pdo, $accountId, 'totp.cancelled');

    echo json_encode([
        'success' => true,
        'message' => 'Konfiguracja 2FA została anulowana.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'cancel_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'cancel_error',
        'message' => 'Wystąpił nieoczekiwany błąd. Spróbuj ponownie później.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api_guard.php';
require_once __DIR__ . '/../../lib/account_profile.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = systeminfo_pdo();
    $account = auth_fetch_account_by_id($pdo, (int) $currentUser['id']);
    if (!$account) {
        throw new RuntimeException('Nie znaleziono konta.');
    }

    $options = auth_start_webauthn_registration_for_account($pdo, $account);

    echo json_encode([
        'success' => true,
        'options' => $options,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'registration_unavailable',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'registration_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

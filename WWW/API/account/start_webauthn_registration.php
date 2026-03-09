<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api_guard.php';
require_once __DIR__ . '/../../lib/account_profile.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $raw = file_get_contents('php://input');
    $displayName = null;
    if ($raw !== false && trim((string) $raw) !== '') {
        try {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new AuthException('Nieprawidłowy format danych.');
        }
        $provided = isset($payload['displayName']) ? trim((string) $payload['displayName']) : '';
        if ($provided !== '') {
            if (function_exists('mb_strlen') && mb_strlen($provided) > 120) {
                throw new AuthException('Nazwa klucza jest zbyt długa (maksymalnie 120 znaków).');
            }
            $displayName = $provided;
        }
    }

    $pdo = remoteaccessor_pdo();
    account_profile_ensure_schema($pdo);
    $options = auth_start_webauthn_registration($pdo, $displayName);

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

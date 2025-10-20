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

$nickname = trim((string) ($payload['nickname'] ?? ''));
if ($nickname === '' || mb_strlen($nickname) < 3 || mb_strlen($nickname) > 32) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_nickname',
        'message' => 'Nick musi mieć od 3 do 32 znaków.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

if (!preg_match('/^[\p{L}0-9 _.-]+$/u', $nickname)) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_nickname',
        'message' => 'Nick może zawierać litery, cyfry, spacje oraz znaki _.-',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccesor_pdo();
    $accountId = (int) ($currentUser['id'] ?? 0);
    $token = (string) ($payload['token'] ?? '');

    if ($accountId <= 0 || !auth_validate_profile_completion_token($token, $accountId)) {
        http_response_code(403);
        $freshToken = $accountId > 0 ? auth_ensure_profile_completion_token($accountId, true) : null;
        echo json_encode([
            'success' => false,
            'error' => 'invalid_profile_token',
            'message' => 'Sesja konfiguracji profilu wygasła. Odśwież stronę i spróbuj ponownie.',
            'profileToken' => $freshToken,
            'csrf' => auth_generate_csrf(),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    auth_update_nickname($pdo, $accountId, $nickname);
    $accessCode = auth_generate_access_code();
    auth_set_access_code($pdo, $accountId, $accessCode);

    auth_start_session();
    $payload = $_SESSION[AUTH_SESSION_STORAGE] ?? null;
    if (is_string($payload)) {
        $data = auth_decrypt_payload($payload);
        if (is_array($data)) {
            $data['nickname'] = $nickname;
            auth_store_session($data);
        }
    }

    auth_clear_profile_completion();
    $_SESSION['pending_profile_code'] = $accessCode;

    echo json_encode([
        'success' => true,
        'nickname' => $nickname,
        'accessCode' => $accessCode,
        'profileToken' => null,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $e) {
    http_response_code(409);
    echo json_encode([
        'success' => false,
        'error' => 'nickname_taken',
        'message' => $e->getMessage(),
        'profileToken' => auth_ensure_profile_completion_token($accountId, true),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'profile_update_failed',
        'message' => $e->getMessage(),
        'profileToken' => auth_ensure_profile_completion_token($accountId, true),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

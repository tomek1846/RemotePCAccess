<?php
declare(strict_types=1);

require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/block_notice.php';

auth_start_session();

$currentUser = auth_current_user();
if (!$currentUser) {
    http_response_code(401);
    try {
        echo json_encode([
            'success' => false,
            'error' => 'unauthorized',
            'message' => 'Sesja wygasła. Zaloguj się ponownie.',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        echo '{"success":false,"error":"unauthorized"}';
    }
    return;
}

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    try {
        echo json_encode([
            'success' => false,
            'error' => 'method_not_allowed',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        echo '{"success":false,"error":"method_not_allowed"}';
    }
    return;
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    http_response_code(500);
    try {
        echo json_encode([
            'success' => false,
            'error' => 'database_unavailable',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $jsonException) {
        echo '{"success":false,"error":"database_unavailable"}';
    }
    return;
}

try {
    $accountId = (int) ($currentUser['id'] ?? 0);
    if ($accountId <= 0) {
        throw new RuntimeException('Brak aktywnej sesji użytkownika.');
    }

    $account = auth_fetch_account_by_id($pdo, $accountId);
    if (!$account) {
        throw new RuntimeException('Nie znaleziono konta użytkownika.');
    }

    $blocked = auth_account_is_blocked($account);
    $notice = null;

    if ($blocked) {
        $notice = auth_block_notice_payload($account, $pdo);
        auth_set_block_notice($notice);
        remoteaccessor_set_block_notice($notice);
    } else {
        auth_set_block_notice(null);
        remoteaccessor_set_block_notice(null);
    }

    http_response_code(200);
    try {
        echo json_encode([
            'success' => true,
            'blocked' => $blocked,
            'notice' => $notice,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        echo '{"success":true,"blocked":' . ($blocked ? 'true' : 'false') . '}';
    }
} catch (Throwable $exception) {
    http_response_code(500);
    try {
        echo json_encode([
            'success' => false,
            'error' => 'status_error',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $jsonException) {
        echo '{"success":false,"error":"status_error"}';
    }
}

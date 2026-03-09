<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

auth_start_session();
$currentUser = auth_require_user_for_api();
$scriptName = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));

if ($scriptName === 'set_nickname.php' && empty($currentUser['nickname'])) {
    auth_ensure_profile_completion_token((int) $currentUser['id']);
}
if (empty($currentUser['nickname']) && $scriptName !== 'set_nickname.php') {
    $token = auth_ensure_profile_completion_token((int) $currentUser['id']);
    $redirect = remoteaccessor_url('Account/account_profile.php?view=nickname');
    if ($token !== '') {
        $redirect .= (str_contains($redirect, '?') ? '&' : '?') . 'token=' . urlencode($token);
    }

    http_response_code(409);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'profile_incomplete',
        'message' => 'Aby kontynuować, ustaw nick.',
        'redirect' => $redirect,
        'profileToken' => $token,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    exit;
}

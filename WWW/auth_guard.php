<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

auth_start_session();
$currentUser = auth_require_user();

if (empty($currentUser['nickname'])) {
    $token = auth_ensure_profile_completion_token((int) $currentUser['id']);
    $location = remoteaccesor_url('Account/account_profile.php?view=nickname');
    if ($token !== '') {
        $location .= (str_contains($location, '?') ? '&' : '?') . 'token=' . urlencode($token);
    }

    header('Location: ' . $location);
    exit;
}

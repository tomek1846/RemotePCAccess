<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/block_notice.php';

auth_start_session();
$currentUser = auth_require_user();

$activeBlockNotice = $currentUser['block_notice'] ?? auth_get_block_notice();
remoteaccessor_set_block_notice($activeBlockNotice);

if (empty($currentUser['nickname'])) {
    $token = auth_ensure_profile_completion_token((int) $currentUser['id']);
    $location = remoteaccessor_url('Account/account_profile.php?view=nickname');
    if ($token !== '') {
        $location .= (str_contains($location, '?') ? '&' : '?') . 'token=' . urlencode($token);
    }

    header('Location: ' . $location);
    exit;
}

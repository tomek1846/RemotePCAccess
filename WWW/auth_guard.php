<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

auth_start_session();
$currentUser = auth_require_user();

if (empty($currentUser['nickname'])) {
    $pendingAccount = $_SESSION['pending_profile_account'] ?? null;
    if ((int) $pendingAccount !== (int) $currentUser['id']) {
        $_SESSION['pending_profile_account'] = (int) $currentUser['id'];
    }

    header('Location: ' . systeminfo_url('Account/nickname.php'));
    exit;
}

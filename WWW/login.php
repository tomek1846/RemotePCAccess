<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

auth_start_session();

header('Location: ' . remoteaccessor_url('Account/account_entry.php'));
exit;

<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

try {
    $pdo = remoteaccessor_pdo();
    auth_logout($pdo);
} catch (Throwable $e) {
    /* Intentionally ignore logout errors. */
}

header('Location: ' . remoteaccessor_url('login.php'));
exit;

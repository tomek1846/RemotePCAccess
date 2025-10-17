<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

try {
    $pdo = systeminfo_pdo();
    auth_logout($pdo);
} catch (Throwable $e) {
    // ignore
}

header('Location: ' . systeminfo_url('login.php'));
exit;

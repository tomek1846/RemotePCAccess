<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

$currentUser = auth_require_user_for_api();

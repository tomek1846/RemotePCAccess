<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/account_profile.php';

$pdo = remoteaccessor_pdo();
account_profile_ensure_schema($pdo);

$requestedId = isset($_GET['account_id']) ? (int) $_GET['account_id'] : (int) $currentUser['id'];
if ($requestedId !== (int) $currentUser['id'] && empty($currentUser['is_admin'])) {
    http_response_code(403);
    exit;
}

$account = account_profile_fetch_account($pdo, $requestedId);
if (!$account || empty($account['avatar_path'])) {
    http_response_code(404);
    exit;
}

$relative = $account['avatar_path'];
$path = realpath(__DIR__ . '/../storage/' . $relative);
$storageDir = realpath(__DIR__ . '/../storage');
if (!$path || !$storageDir || strncmp($path, $storageDir, strlen($storageDir)) !== 0 || !is_file($path)) {
    http_response_code(404);
    exit;
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($path) ?: 'application/octet-stream';
$filename = basename($path);

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Content-Disposition: inline; filename="' . rawurlencode($filename) . '"');
header('Cache-Control: private, max-age=86400');
header('Pragma: private');

$handle = fopen($path, 'rb');
if ($handle !== false) {
    fpassthru($handle);
    fclose($handle);
}

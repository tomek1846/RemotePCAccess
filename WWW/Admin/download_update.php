<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/agent_updates.php';

$currentUser = auth_require_admin();

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    http_response_code(500);
    echo 'Błąd bazy danych: ' . htmlspecialchars($exception->getMessage());
    return;
}

$updateId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($updateId <= 0) {
    http_response_code(404);
    echo 'Aktualizacja nie istnieje.';
    return;
}

$update = agent_updates_find($pdo, $updateId);
if (!$update || empty($update['archive_path'])) {
    http_response_code(404);
    echo 'Aktualizacja nie istnieje lub nie ma powiązanego pliku.';
    return;
}

$path = agent_updates_storage_path($update['archive_path']);
if (!$path || !is_file($path) || !is_readable($path)) {
    http_response_code(404);
    echo 'Plik aktualizacji nie został odnaleziony.';
    return;
}

$version = trim((string) ($update['version'] ?? 'aktualizacja'));
if ($version === '') {
    $version = 'aktualizacja';
}
$safeVersion = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $version) ?: 'aktualizacja';
$downloadName = 'RemoteAccessor-Agent-' . $safeVersion . '.zip';
$fileSize = filesize($path);

header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . addslashes($downloadName) . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
header('Content-Length: ' . $fileSize);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');

$handle = fopen($path, 'rb');
if ($handle === false) {
    http_response_code(500);
    echo 'Nie można otworzyć pliku aktualizacji.';
    return;
}

while (!feof($handle)) {
    echo fread($handle, 8192);
    @ob_flush();
    flush();
}

fclose($handle);

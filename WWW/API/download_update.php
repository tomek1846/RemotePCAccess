<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/agent_updates.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ]);
    return;
}

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
$token = isset($_GET['token']) ? trim((string) $_GET['token']) : '';
$updateId = isset($_GET['update_id']) ? (int) $_GET['update_id'] : 0;

if ($applicationId === '' || $token === '' || $updateId <= 0) {
    http_response_code(422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych parametrów pobierania.',
    ]);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $exception->getMessage(),
    ]);
    return;
}

$stmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
$stmt->execute([':app' => $applicationId]);
$agent = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$agent || !hash_equals((string) $agent['token'], $token)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'unauthorized',
    ]);
    return;
}

$update = agent_updates_find($pdo, $updateId);
if (!$update || empty($update['archive_path'])) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'update_not_found',
    ]);
    return;
}

$path = agent_updates_storage_path($update['archive_path']);
if (!$path || !is_file($path) || !is_readable($path)) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'file_missing',
    ]);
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
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'open_failed',
    ]);
    return;
}

while (!feof($handle)) {
    echo fread($handle, 8192);
    @ob_flush();
    flush();
}

fclose($handle);

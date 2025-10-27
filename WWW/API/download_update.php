<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/agent_updates.php';

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id <= 0) {
    http_response_code(404);
    echo 'Nie znaleziono aktualizacji.';
    exit;
}

try {
    $pdo = remoteaccesor_pdo();
} catch (Throwable $exception) {
    http_response_code(503);
    echo 'Baza danych jest chwilowo niedostępna.';
    exit;
}

$update = agent_updates_find($pdo, $id);
if (!$update) {
    http_response_code(404);
    echo 'Nie znaleziono aktualizacji.';
    exit;
}

$filePath = $update['file_path'] ?? '';
if ($filePath === '' || !is_file($filePath) || !is_readable($filePath)) {
    http_response_code(404);
    echo 'Plik aktualizacji jest niedostępny.';
    exit;
}

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
$token = isset($_GET['token']) ? trim((string) $_GET['token']) : '';

$authorized = false;

if ($applicationId !== '' || $token !== '') {
    if ($applicationId === '' || $token === '') {
        http_response_code(403);
        echo 'Brak uprawnień do pobrania aktualizacji.';
        exit;
    }

    $stmt = $pdo->prepare('SELECT token FROM agents WHERE application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && isset($row['token']) && hash_equals((string) $row['token'], $token)) {
        $authorized = true;
    }
} else {
    require_once __DIR__ . '/../auth_guard.php';
    try {
        $currentUser = auth_current_user();
        if (!empty($currentUser['is_admin'])) {
            $authorized = true;
        }
    } catch (Throwable $exception) {
        $authorized = false;
    }
}

if (!$authorized) {
    http_response_code(403);
    echo 'Brak uprawnień do pobrania aktualizacji.';
    exit;
}

$filename = $update['file_name'] ?: basename($filePath);
$filesize = (int) filesize($filePath);

header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . addslashes($filename) . '"');
header('Content-Length: ' . $filesize);
header('X-Content-Type-Options: nosniff');

$chunkSize = 8192;
$handle = fopen($filePath, 'rb');
if ($handle === false) {
    http_response_code(500);
    echo 'Nie udało się odczytać pliku.';
    exit;
}

while (!feof($handle)) {
    $buffer = fread($handle, $chunkSize);
    if ($buffer === false) {
        break;
    }
    echo $buffer;
}

fclose($handle);
exit;

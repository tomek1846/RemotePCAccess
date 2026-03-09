<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/screen_history.php';

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
$sessionId = isset($_GET['session_id']) ? trim((string) $_GET['session_id']) : '';
$monitorId = isset($_GET['monitor']) && is_numeric($_GET['monitor']) ? (int) $_GET['monitor'] : null;
$format = isset($_GET['format']) ? strtolower(trim((string) $_GET['format'])) : 'mp4';
$forceDownload = isset($_GET['download']);

if ($applicationId === '' || $sessionId === '' || $monitorId === null) {
    http_response_code(422);
    echo 'Brakuje wymaganych parametrów.';
    return;
}

if ($format !== 'mp4') {
    http_response_code(415);
    echo 'Obsługiwany jest jedynie format MP4.';
    return;
}

$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];
if (!$isAdmin) {
    $allowedSet = array_flip(array_map('strval', $accessibleAgents));
    if (!isset($allowedSet[$applicationId])) {
        http_response_code(403);
        echo 'Brak dostępu do wskazanego komputera.';
        return;
    }
}

try {
    $pdo = remoteaccessor_pdo();
    $computer = fetch_computer($pdo, $applicationId);
} catch (Throwable $exception) {
    http_response_code(500);
    echo 'Nie udało się zweryfikować uprawnień użytkownika.';
    return;
}

if (!$computer) {
    http_response_code(404);
    echo 'Nie znaleziono komputera.';
    return;
}

$session = screen_history_find_session($applicationId, $sessionId, $monitorId);
if (!$session || empty($session['has_source']) || empty($session['playlist_path'])) {
    http_response_code(404);
    echo 'Nie znaleziono nagrania.';
    return;
}

$playlistPath = $session['playlist_path'];
if (!is_file($playlistPath) || !is_readable($playlistPath)) {
    http_response_code(404);
    echo 'Plik źródłowy nagrania jest niedostępny.';
    return;
}

$targetPath = null;
if (!empty($session['mp4_path']) && is_file((string) $session['mp4_path'])) {
    $targetPath = (string) $session['mp4_path'];
}

$cacheDir = screen_history_cache_directory($applicationId);
if ($targetPath === null) {
    if (!is_dir($cacheDir) && !mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
        http_response_code(500);
        echo 'Nie udało się utworzyć katalogu na pliki tymczasowe.';
        return;
    }
    $targetPath = rtrim($cacheDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $session['slug'] . '-monitor-' . $monitorId . '.mp4';
}

$needsConversion = true;
if (is_file($targetPath)) {
    $playlistMtime = @filemtime($playlistPath) ?: 0;
    $targetMtime = @filemtime($targetPath) ?: 0;
    if ($targetMtime >= $playlistMtime) {
        $needsConversion = false;
    }
}

if ($needsConversion) {
    $ffmpegBinary = getenv('FFMPEG_BINARY') ?: 'ffmpeg';
    $command = sprintf(
        '%s -y -i %s -c copy -movflags +faststart %s',
        escapeshellcmd($ffmpegBinary),
        escapeshellarg($playlistPath),
        escapeshellarg($targetPath)
    );
    $descriptorSpec = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptorSpec, $pipes, dirname($playlistPath));
    if (!is_resource($process)) {
        http_response_code(500);
        echo 'Nie udało się rozpocząć konwersji nagrania.';
        return;
    }
    $stderr = stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || !is_file($targetPath)) {
        http_response_code(500);
        echo 'Konwersja nagrania do formatu MP4 nie powiodła się.';
        if ($stderr) {
            error_log('[ScreenHistory] ffmpeg error: ' . $stderr);
        }
        return;
    }
}

if (!is_file($targetPath) || !is_readable($targetPath)) {
    http_response_code(500);
    echo 'Plik MP4 nie jest dostępny.';
    return;
}

$filenameBase = $session['slug'] . '-monitor-' . $monitorId . '.mp4';
$filesize = filesize($targetPath);
if ($filesize === false) {
    http_response_code(500);
    echo 'Nie udało się odczytać pliku nagrania.';
    return;
}

$rangeHeader = $_SERVER['HTTP_RANGE'] ?? null;
$start = 0;
$end = $filesize - 1;
if ($rangeHeader && preg_match('/bytes=([0-9]*)-([0-9]*)/', $rangeHeader, $matches)) {
    if ($matches[1] !== '') {
        $start = max(0, (int) $matches[1]);
    }
    if ($matches[2] !== '') {
        $end = min($filesize - 1, (int) $matches[2]);
    }
    if ($start > $end) {
        $start = 0;
        $end = $filesize - 1;
    }
}

$length = $end - $start + 1;
if ($rangeHeader) {
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $filesize);
} else {
    http_response_code(200);
}

header('Content-Type: video/mp4');
header('Accept-Ranges: bytes');
header('Content-Length: ' . $length);
$disposition = $forceDownload ? 'attachment' : 'inline';
header('Content-Disposition: ' . $disposition . '; filename="' . $filenameBase . '"');

$handle = fopen($targetPath, 'rb');
if ($handle === false) {
    http_response_code(500);
    echo 'Nie udało się otworzyć pliku nagrania.';
    return;
}

set_time_limit(0);
if ($start > 0) {
    fseek($handle, $start);
}
$bufferSize = 8192;
$bytesLeft = $length;
while ($bytesLeft > 0 && !feof($handle)) {
    $chunk = ($bytesLeft > $bufferSize) ? $bufferSize : $bytesLeft;
    $data = fread($handle, $chunk);
    if ($data === false) {
        break;
    }
    echo $data;
    flush();
    $bytesLeft -= strlen($data);
}

fclose($handle);
exit;

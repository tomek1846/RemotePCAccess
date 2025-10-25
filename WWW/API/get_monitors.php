<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'missing_application_id',
        'message' => 'Brakuje identyfikatora komputera.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccesor_pdo();
    $computer = fetch_computer($pdo, $applicationId);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_error',
        'message' => 'Nie udało się pobrać informacji o monitorach.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$monitorsFromHardware = [];
$hardwareMonitors = normalize_monitor_payload($computer['monitors'] ?? null);
foreach ($hardwareMonitors as $index => $monitor) {
    $monitorsFromHardware[(int) $index] = $monitor;
}

$monitorCountDeclared = isset($computer['monitor_count']) ? (int) $computer['monitor_count'] : null;

$storageDirectory = __DIR__ . '/../storage/stream_status';
$sanitizedId = preg_replace('~[^a-zA-Z0-9_-]+~', '_', $applicationId);
$filePath = $storageDirectory . '/' . $sanitizedId . '.json';
$statusData = [];
if (is_file($filePath)) {
    $json = file_get_contents($filePath);
    if ($json !== false && $json !== '') {
        $decoded = json_decode($json, true);
        if (is_array($decoded) && isset($decoded['monitors']) && is_array($decoded['monitors'])) {
            $statusData = $decoded['monitors'];
        }
    }
}

$now = time();
$statusById = [];
$maxStatusId = -1;
foreach ($statusData as $entry) {
    if (!is_array($entry)) {
        continue;
    }
    $monitorId = isset($entry['id']) && is_numeric($entry['id']) ? (int) $entry['id'] : null;
    if ($monitorId === null || $monitorId < 0) {
        continue;
    }
    $statusById[$monitorId] = $entry;
    if ($monitorId > $maxStatusId) {
        $maxStatusId = $monitorId;
    }
}

$segmentsRoot = realpath(__DIR__ . '/../RemoteAccesor/StreamSegments');
if ($segmentsRoot === false) {
    $segmentsRoot = __DIR__ . '/../RemoteAccesor/StreamSegments';
}

$playlistById = [];
$maxPlaylistId = -1;
if (is_dir($segmentsRoot)) {
    $pattern = rtrim($segmentsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'monitor-*';
    foreach (glob($pattern, GLOB_ONLYDIR) ?: [] as $directory) {
        $playlist = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'playlist.m3u8';
        if (!is_file($playlist)) {
            continue;
        }
        if (!preg_match('~monitor-(\d+)~', $directory, $matches)) {
            continue;
        }
        $monitorId = (int) $matches[1];
        $relative = '/RemoteAccesor/StreamSegments/monitor-' . $monitorId . '/playlist.m3u8';
        $playlistById[$monitorId] = $relative;
        if ($monitorId > $maxPlaylistId) {
            $maxPlaylistId = $monitorId;
        }
    }
}

$maxHardwareIndex = $monitorsFromHardware ? max(array_keys($monitorsFromHardware)) : -1;
$declaredCount = $monitorCountDeclared !== null ? max(0, $monitorCountDeclared) : 0;
$maxIndex = max($declaredCount - 1, $maxHardwareIndex, $maxStatusId, $maxPlaylistId);

$monitors = [];
if ($maxIndex < 0 && $declaredCount > 0) {
    $maxIndex = $declaredCount - 1;
}

for ($i = 0; $i <= $maxIndex; $i++) {
    $monitorId = $i;
    $hardware = $monitorsFromHardware[$i] ?? [];
    $status = $statusById[$monitorId] ?? [];

    $lastSeen = isset($status['last_seen']) && is_numeric($status['last_seen']) ? (int) $status['last_seen'] : 0;
    $online = false;
    if ($lastSeen > 0 && ($now - $lastSeen) <= 20) {
        $online = true;
    }
    if (!$online && isset($playlistById[$monitorId])) {
        $online = true;
    }

    $width = isset($status['width']) && is_numeric($status['width']) ? (int) $status['width'] : null;
    $height = isset($status['height']) && is_numeric($status['height']) ? (int) $status['height'] : null;
    $resolution = null;
    if (!empty($hardware['resolution'])) {
        $resolution = (string) $hardware['resolution'];
    } elseif ($width && $height) {
        $resolution = $width . 'x' . $height;
    }

    $label = '';
    if (!empty($hardware['label'])) {
        $label = (string) $hardware['label'];
    }
    if ($label === '') {
        $label = 'Monitor ' . ($i + 1);
    }

    $monitors[] = [
        'id' => $monitorId,
        'display_number' => $i + 1,
        'label' => $label,
        'status' => $online ? 'online' : 'offline',
        'fps' => isset($status['fps']) ? (int) $status['fps'] : 0,
        'resolution' => $resolution,
        'width' => $width,
        'height' => $height,
        'last_seen' => $lastSeen,
        'playlist' => $playlistById[$monitorId] ?? null,
    ];
}

$response = [
    'success' => true,
    'application_id' => $applicationId,
    'monitors' => array_values($monitors),
];

echo json_encode($response, JSON_THROW_ON_ERROR);

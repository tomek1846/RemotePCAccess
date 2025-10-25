<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';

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
$monitors = [];
foreach ($statusData as $entry) {
    if (!is_array($entry)) {
        continue;
    }
    $monitorId = (int) ($entry['id'] ?? 0);
    $lastSeen = isset($entry['last_seen']) && is_numeric($entry['last_seen']) ? (int) $entry['last_seen'] : 0;
    $online = ($now - $lastSeen) <= 15;
    $monitors[$monitorId] = [
        'id' => $monitorId,
        'status' => $online ? 'online' : 'offline',
        'fps' => (int) ($entry['fps'] ?? 0),
        'resolution' => sprintf('%dx%d', (int) ($entry['width'] ?? 0), (int) ($entry['height'] ?? 0)),
        'last_seen' => $lastSeen,
        'playlist' => null,
    ];
}

$segmentsRoot = realpath(__DIR__ . '/../RemoteAccesor/StreamSegments');
if ($segmentsRoot === false) {
    $segmentsRoot = __DIR__ . '/../RemoteAccesor/StreamSegments';
}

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
        if (!isset($monitors[$monitorId])) {
            $monitors[$monitorId] = [
                'id' => $monitorId,
                'status' => 'online',
                'fps' => 0,
                'resolution' => '0x0',
                'last_seen' => 0,
                'playlist' => $relative,
            ];
        } else {
            $monitors[$monitorId]['playlist'] = $relative;
        }
    }
}

ksort($monitors);

$response = [
    'success' => true,
    'application_id' => $applicationId,
    'monitors' => array_values($monitors),
];

echo json_encode($response, JSON_THROW_ON_ERROR);

<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/stream_config.php';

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

$parseMonitorIndex = static function ($value): ?int {
    if ($value === null) {
        return null;
    }

    if (is_int($value) || is_float($value)) {
        return (int) round($value);
    }

    if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (is_numeric($trimmed)) {
            return (int) round((float) $trimmed);
        }

        if (preg_match('/(\d+)/', $trimmed, $matches)) {
            return (int) $matches[1];
        }
    }

    return null;
};

$resolveMonitorIndex = static function (array $hardware, int $fallback) use ($parseMonitorIndex): int {
    $candidates = [
        $hardware['display_number'] ?? null,
        $hardware['number'] ?? null,
        $hardware['index'] ?? null,
        $hardware['label'] ?? null,
        $hardware['name'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $parsed = $parseMonitorIndex($candidate);
        if ($parsed !== null) {
            return $parsed;
        }
    }

    return max(0, $fallback);
};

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

$segmentsRoot = realpath(__DIR__ . '/../RemoteAccesor/StreamSegments/' . $sanitizedId);
if ($segmentsRoot === false) {
    $segmentsRoot = __DIR__ . '/../RemoteAccesor/StreamSegments/' . $sanitizedId;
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
        $relative = '/RemoteAccesor/StreamSegments/' . $sanitizedId . '/monitor-' . $monitorId . '/playlist.m3u8';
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
    if ($width && $height) {
        $resolution = $width . 'x' . $height;
    } elseif (!empty($hardware['resolution'])) {
        $resolution = (string) $hardware['resolution'];
    }

    $screenIndex = $resolveMonitorIndex(is_array($hardware) ? $hardware : [], $monitorId);
    $originalLabel = '';
    if (!empty($hardware['label'])) {
        $originalLabel = (string) $hardware['label'];
    } elseif (!empty($hardware['name'])) {
        $originalLabel = (string) $hardware['name'];
    }

    $label = 'Ekran ' . $screenIndex;

    $monitors[] = [
        'id' => $monitorId,
        'display_number' => $screenIndex,
        'label' => $label,
        'original_label' => $originalLabel,
        'status' => $online ? 'online' : 'offline',
        'fps' => isset($status['fps']) ? (int) $status['fps'] : 0,
        'resolution' => $resolution,
        'width' => $width,
        'height' => $height,
        'last_seen' => $lastSeen,
        'playlist' => $playlistById[$monitorId] ?? null,
        'agent_latency_ms' => isset($status['agent_latency_ms']) && is_numeric($status['agent_latency_ms'])
            ? max(0, (int) $status['agent_latency_ms'])
            : null,
    ];
}

$heartbeatThresholdSeconds = max((int) ($computer['status']['heartbeat_interval_seconds'] ?? 0), 7);
$statusSummary = $computer['status_summary'] ?? determine_status($computer, $heartbeatThresholdSeconds);
$lastHeartbeat = $statusSummary['last_heartbeat'] ?? null;
$timezone = $computer['timezone'] ?? null;
$lastHeartbeatIso = null;
$lastHeartbeatLabel = null;
if ($lastHeartbeat instanceof DateTimeImmutable) {
    $lastHeartbeatIso = $lastHeartbeat->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    $lastHeartbeatLabel = format_datetime($lastHeartbeat, $timezone);
}

$config = remoteaccesor_stream_load_configuration($applicationId);
$allowedResolutions = remoteaccesor_stream_allowed_resolutions();
$allowedFps = remoteaccesor_stream_allowed_fps();
$allowedLatencies = remoteaccesor_stream_latency_options();
$currentResolutionKey = remoteaccesor_stream_detect_resolution_key($config);
$monitorConfigurations = remoteaccesor_stream_configuration_monitor_map($config);

$currentUser = auth_current_user();
$userPreferences = [];
if ($currentUser && isset($currentUser['id'])) {
    try {
        $userPreferences = remoteaccesor_stream_fetch_user_preferences(
            $pdo,
            (int) $currentUser['id'],
            $applicationId
        );
    } catch (Throwable $exception) {
        $userPreferences = [];
    }
}

$allowedResolutionList = [];
foreach ($allowedResolutions as $key => $definition) {
    $allowedResolutionList[] = [
        'key' => (string) $key,
        'label' => (string) $key,
        'width' => (int) ($definition['width'] ?? 0),
        'height' => (int) ($definition['height'] ?? 0),
        'bitrate' => isset($definition['bitrate']) ? (string) $definition['bitrate'] : null,
    ];
}

$response = [
    'success' => true,
    'application_id' => $applicationId,
    'monitors' => array_values($monitors),
    'agent_state' => $statusSummary['state'] ?? 'unknown',
    'agent_state_label' => $statusSummary['label'] ?? null,
    'agent_offline_reason' => $statusSummary['offline_reason'] ?? null,
    'agent_last_heartbeat' => $lastHeartbeatIso,
    'agent_last_heartbeat_label' => $lastHeartbeatLabel,
    'agent_heartbeat_threshold_seconds' => $heartbeatThresholdSeconds,
    'allowed_resolutions' => $allowedResolutionList,
    'allowed_fps' => array_values(array_map('intval', $allowedFps)),
    'allowed_latencies' => $allowedLatencies,
    'stream_preferences' => [
        'resolution' => $currentResolutionKey,
        'width' => (int) ($config['width'] ?? 0),
        'height' => (int) ($config['height'] ?? 0),
        'fps' => (int) ($config['fps'] ?? 0),
        'bitrate' => isset($config['bitrate']) ? (string) $config['bitrate'] : null,
        'latency_ms' => isset($config['latency_ms']) ? (int) $config['latency_ms'] : 0,
        'monitors' => $monitorConfigurations,
    ],
    'user_stream_preferences' => $userPreferences,
];

echo json_encode($response, JSON_THROW_ON_ERROR);

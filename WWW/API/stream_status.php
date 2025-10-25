<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $payload = json_decode(file_get_contents('php://input') ?: '{}', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_json',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
$monitorId = isset($payload['monitor']) && is_numeric($payload['monitor']) ? (int) $payload['monitor'] : null;
$status = isset($payload['status']) ? strtolower(trim((string) $payload['status'])) : '';
$fps = isset($payload['fps']) && is_numeric($payload['fps']) ? max(1, (int) $payload['fps']) : 0;
$width = isset($payload['width']) && is_numeric($payload['width']) ? max(1, (int) $payload['width']) : 0;
$height = isset($payload['height']) && is_numeric($payload['height']) ? max(1, (int) $payload['height']) : 0;
$timestamp = isset($payload['timestamp']) && is_numeric($payload['timestamp']) ? (int) $payload['timestamp'] : time();
$agentLatency = null;
if (isset($payload['agent_latency_ms']) && is_numeric($payload['agent_latency_ms'])) {
    $agentLatency = max(0, (int) round((float) $payload['agent_latency_ms']));
} elseif (isset($payload['agent_latency']) && is_numeric($payload['agent_latency'])) {
    $agentLatency = max(0, (int) round((float) $payload['agent_latency']));
} elseif (isset($payload['capture_latency_ms']) && is_numeric($payload['capture_latency_ms'])) {
    $agentLatency = max(0, (int) round((float) $payload['capture_latency_ms']));
}

if ($applicationId === '' || $monitorId === null) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych informacji o monitorze.',
    ], JSON_THROW_ON_ERROR);
    return;
}

if ($status === '' || !in_array($status, ['online', 'offline'], true)) {
    $status = 'online';
}

$storageDirectory = __DIR__ . '/../storage/stream_status';
if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0775, true) && !is_dir($storageDirectory)) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'storage_unavailable',
        'message' => 'Nie udało się utworzyć katalogu na statusy.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$sanitizedId = preg_replace('~[^a-zA-Z0-9_-]+~', '_', $applicationId);
$filePath = $storageDirectory . '/' . $sanitizedId . '.json';

$existing = [];
if (is_file($filePath)) {
    $json = file_get_contents($filePath);
    if ($json !== false && $json !== '') {
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            $existing = $decoded;
        }
    }
}

$existing['application_id'] = $applicationId;
$monitors = isset($existing['monitors']) && is_array($existing['monitors']) ? $existing['monitors'] : [];
$monitorEntry = [
    'id' => $monitorId,
    'status' => $status,
    'fps' => $fps,
    'width' => $width,
    'height' => $height,
    'last_seen' => $timestamp,
];
if ($agentLatency !== null) {
    $monitorEntry['agent_latency_ms'] = $agentLatency;
}
$monitors[(string) $monitorId] = $monitorEntry;
$existing['monitors'] = $monitors;

if (false === file_put_contents($filePath, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'storage_write_failed',
    ], JSON_THROW_ON_ERROR);
    return;
}

$responseMonitors = [];
foreach ($monitors as $entry) {
    if (!is_array($entry)) {
        continue;
    }
    $lastSeen = isset($entry['last_seen']) && is_numeric($entry['last_seen']) ? (int) $entry['last_seen'] : $timestamp;
    $isOnline = ($timestamp - $lastSeen) <= 15;
    $agentLatencyMs = null;
    if (isset($entry['agent_latency_ms']) && is_numeric($entry['agent_latency_ms'])) {
        $agentLatencyMs = max(0, (int) $entry['agent_latency_ms']);
    }
    $responseEntry = [
        'id' => (int) ($entry['id'] ?? 0),
        'status' => $isOnline ? 'online' : 'offline',
        'fps' => (int) ($entry['fps'] ?? 0),
        'resolution' => sprintf('%dx%d', (int) ($entry['width'] ?? 0), (int) ($entry['height'] ?? 0)),
        'last_seen' => $lastSeen,
    ];
    if ($agentLatencyMs !== null) {
        $responseEntry['agent_latency_ms'] = $agentLatencyMs;
    }
    $responseMonitors[] = $responseEntry;
}

usort($responseMonitors, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

echo json_encode([
    'success' => true,
    'application_id' => $applicationId,
    'monitors' => $responseMonitors,
], JSON_THROW_ON_ERROR);

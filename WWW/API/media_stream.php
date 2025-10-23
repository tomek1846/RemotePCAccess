<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

const STREAM_STORAGE_BASE = __DIR__ . '/../storage/media-streams';
const MAX_FRAME_BYTES = 15728640; /* 15 MiB */
const LIVE_THRESHOLD_SECONDS = 8;

function respond_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    try {
        echo json_encode($payload, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'encoding_failed',
            'message' => $e->getMessage(),
        ]);
    }
}

function stream_storage_dir(string $applicationId): string
{
    $safe = preg_replace('/[^a-zA-Z0-9_.-]+/', '_', $applicationId);
    $safe = $safe !== null ? trim($safe, '._-') : '';
    if ($safe === '') {
        $safe = 'agent';
    }

    return STREAM_STORAGE_BASE . '/' . $safe;
}

function ensure_stream_storage(string $applicationId): string
{
    if (!is_dir(STREAM_STORAGE_BASE) && !mkdir(STREAM_STORAGE_BASE, 0775, true) && !is_dir(STREAM_STORAGE_BASE)) {
        throw new RuntimeException('Nie można utworzyć katalogu bazowego dla strumieni.');
    }
    $dir = stream_storage_dir($applicationId);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie można utworzyć katalogu strumienia.');
    }

    return realpath($dir) ?: $dir;
}

function normalize_monitor_key(string $rawId, array &$taken = []): string
{
    $normalized = strtolower(trim($rawId));
    if ($normalized === '') {
        $normalized = 'monitor';
    }
    $normalized = preg_replace('/[^a-z0-9_.-]+/', '-', $normalized) ?? 'monitor';
    $normalized = trim($normalized, '.-');
    if ($normalized === '') {
        $normalized = 'monitor';
    }
    if (isset($taken[$normalized])) {
        $suffix = 2;
        $base = $normalized;
        while (isset($taken[$normalized])) {
            $normalized = $base . '-' . $suffix;
            ++$suffix;
        }
    }
    $taken[$normalized] = true;

    return substr($normalized, 0, 64);
}

function read_monitors_descriptor(string $storageDir): array
{
    $file = $storageDir . '/monitors.json';
    if (!is_file($file)) {
        return [];
    }

    try {
        $raw = file_get_contents($file);
        if ($raw === false || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    } catch (Throwable $e) {
        return [];
    }
}

function read_monitor_meta(string $storageDir): array
{
    $meta = [];
    $pattern = $storageDir . '/monitor-*.json';
    foreach (glob($pattern) ?: [] as $file) {
        try {
            $raw = file_get_contents($file);
            if ($raw === false || $raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                continue;
            }
            $id = isset($decoded['id']) ? (string) $decoded['id'] : null;
            if (!$id) {
                $basename = basename($file);
                $id = preg_replace('/^monitor-|\.json$/', '', $basename);
            }
            if (!$id) {
                continue;
            }
            $meta[$id] = $decoded;
        } catch (Throwable $e) {
            continue;
        }
    }

    return $meta;
}

function sanitize_iso_datetime(?string $value): ?string
{
    if ($value === null) {
        return null;
    }
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($value);
        return $dt->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM);
    } catch (Throwable $e) {
        return null;
    }
}

function normalize_transport_descriptor(mixed $value): ?array
{
    if (is_array($value)) {
        $result = [];
        if (!empty($value['type'])) {
            $result['type'] = (string) $value['type'];
        }
        if (!empty($value['format'])) {
            $result['format'] = (string) $value['format'];
        }
        if (isset($value['quality']) && $value['quality'] !== '' && $value['quality'] !== null) {
            $result['quality'] = (float) $value['quality'];
        }
        if (!empty($value['codec'])) {
            $result['codec'] = (string) $value['codec'];
        }
        return $result ?: null;
    }
    if (is_string($value) && trim($value) !== '') {
        return ['type' => trim($value)];
    }

    return null;
}

function build_monitor_payload(
    string $applicationId,
    string $storageDir,
    array $descriptor,
    array $meta
): array {
    $monitors = [];
    $listed = [];
    $list = isset($descriptor['monitors']) && is_array($descriptor['monitors']) ? $descriptor['monitors'] : [];
    foreach ($list as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $id = isset($entry['id']) ? (string) $entry['id'] : '';
        if ($id === '') {
            continue;
        }
        $listed[$id] = true;
        $monitors[] = compose_monitor_entry($applicationId, $storageDir, $id, $entry, $meta[$id] ?? null, $descriptor);
    }

    foreach ($meta as $id => $data) {
        if (isset($listed[$id])) {
            continue;
        }
        $monitors[] = compose_monitor_entry($applicationId, $storageDir, $id, null, $data, $descriptor);
    }

    return $monitors;
}

function compose_monitor_entry(
    string $applicationId,
    string $storageDir,
    string $monitorId,
    ?array $descriptor,
    ?array $meta,
    array $rootDescriptor
): array {
    $label = null;
    if ($descriptor && isset($descriptor['label'])) {
        $label = trim((string) $descriptor['label']);
    }
    if (!$label && $meta && isset($meta['label'])) {
        $label = trim((string) $meta['label']);
    }
    if (!$label && $descriptor && isset($descriptor['source_id'])) {
        $label = trim((string) $descriptor['source_id']);
    }
    if (!$label && $meta && isset($meta['source_id'])) {
        $label = trim((string) $meta['source_id']);
    }
    if (!$label) {
        $label = 'Monitor ' . ($monitorId ?: '1');
    }

    $frameFilename = $meta['frame_filename'] ?? null;
    if ($frameFilename && !is_file($storageDir . '/' . $frameFilename)) {
        $frameFilename = null;
    }

    $contentType = $meta['content_type'] ?? null;
    if (!is_string($contentType) || trim($contentType) === '') {
        $contentType = 'image/jpeg';
    }

    $frameUrl = null;
    if ($frameFilename) {
        $frameUrl = 'API/media_stream.php?application_id='
            . rawurlencode($applicationId)
            . '&monitor=' . rawurlencode($monitorId)
            . '&frame=1';
    }

    $receivedAt = $meta['received_at'] ?? null;
    $capturedAt = $meta['captured_at'] ?? null;
    $receivedTs = $receivedAt ? strtotime((string) $receivedAt) : false;
    $isLive = false;
    if ($receivedTs !== false) {
        $isLive = (time() - $receivedTs) <= LIVE_THRESHOLD_SECONDS;
    }

    $isStreaming = false;
    if ($descriptor && array_key_exists('streaming', $descriptor)) {
        $isStreaming = (bool) $descriptor['streaming'];
    }

    $activeMonitorIds = [];
    if (!empty($rootDescriptor['active_monitors']) && is_array($rootDescriptor['active_monitors'])) {
        foreach ($rootDescriptor['active_monitors'] as $activeId) {
            if (!is_scalar($activeId)) {
                continue;
            }
            $activeMonitorIds[] = (string) $activeId;
        }
    }
    if (!$isStreaming && $activeMonitorIds) {
        $isStreaming = in_array($monitorId, $activeMonitorIds, true);
    }

    if ($isStreaming) {
        $isLive = true;
    }

    $width = $meta['width'] ?? $descriptor['width'] ?? null;
    $height = $meta['height'] ?? $descriptor['height'] ?? null;
    $refresh = $descriptor['refresh_hz'] ?? $meta['refresh_hz'] ?? null;

    $targetFps = null;
    if (isset($meta['target_fps'])) {
        $targetFps = (float) $meta['target_fps'];
    } elseif (isset($descriptor['target_fps'])) {
        $targetFps = (float) $descriptor['target_fps'];
    } elseif (isset($rootDescriptor['target_fps'])) {
        $targetFps = (float) $rootDescriptor['target_fps'];
    }

    $quality = null;
    if (isset($meta['quality'])) {
        $quality = (float) $meta['quality'];
    } elseif (isset($descriptor['quality'])) {
        $quality = (float) $descriptor['quality'];
    } elseif (isset($rootDescriptor['quality'])) {
        $quality = (float) $rootDescriptor['quality'];
    }

    return [
        'id' => $monitorId,
        'label' => $label,
        'source_id' => $meta['source_id'] ?? $descriptor['source_id'] ?? $monitorId,
        'width' => $width !== null ? (int) $width : null,
        'height' => $height !== null ? (int) $height : null,
        'refresh_hz' => $refresh !== null ? (float) $refresh : null,
        'frame_url' => $frameUrl,
        'content_type' => $contentType,
        'last_frame_at' => $receivedAt,
        'captured_at' => $capturedAt,
        'bytes' => isset($meta['bytes']) ? (int) $meta['bytes'] : null,
        'is_live' => $isLive,
        'streaming' => $isStreaming,
        'target_fps' => $targetFps,
        'quality' => $quality,
        'primary' => (bool) ($descriptor['primary'] ?? false),
        'transport' => normalize_transport_descriptor($descriptor['transport'] ?? $rootDescriptor['transport'] ?? null),
        'ice_servers' => $descriptor['ice_servers'] ?? $rootDescriptor['ice_servers'] ?? null,
        'ice_transport_policy' => $descriptor['ice_transport_policy'] ?? $rootDescriptor['ice_transport_policy'] ?? null,
    ];
}

function handle_get_request(PDO $pdo, string $applicationId): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    $agent = fetch_agent_row($pdo, $applicationId);
    if (!$agent) {
        respond_json([
            'success' => false,
            'error' => 'not_found',
            'message' => 'Agent nie istnieje.',
        ], 404);
        return;
    }

    $monitorParam = isset($_GET['monitor']) ? trim((string) $_GET['monitor']) : '';
    $frameRequested = isset($_GET['frame']) && (string) $_GET['frame'] !== '' && (string) $_GET['frame'] !== '0';

    $storageDir = stream_storage_dir($applicationId);

    if ($frameRequested) {
        output_frame($applicationId, $monitorParam, $storageDir);
        return;
    }

    $descriptor = [];
    $meta = [];
    if (is_dir($storageDir)) {
        $descriptor = read_monitors_descriptor($storageDir);
        $meta = read_monitor_meta($storageDir);
    }

    $monitors = build_monitor_payload($applicationId, $storageDir, $descriptor, $meta);
    $hasLive = false;
    foreach ($monitors as $monitor) {
        if (!empty($monitor['is_live'])) {
            $hasLive = true;
            break;
        }
    }
    $streaming = $descriptor['streaming'] ?? null;
    if ($streaming === null) {
        $streaming = $hasLive;
    } else {
        $streaming = (bool) $streaming;
    }

    $activeMonitors = [];
    if (!empty($descriptor['active_monitors']) && is_array($descriptor['active_monitors'])) {
        foreach ($descriptor['active_monitors'] as $activeId) {
            if (!is_scalar($activeId)) {
                continue;
            }
            $activeMonitors[] = (string) $activeId;
        }
    }
    if (!$hasLive && $activeMonitors) {
        $hasLive = true;
    }

    $defaultMonitor = null;
    if ($descriptor && isset($descriptor['monitors']) && is_array($descriptor['monitors']) && $descriptor['monitors']) {
        $defaultMonitor = (string) ($descriptor['monitors'][0]['id'] ?? '');
    }
    if (!$defaultMonitor && $monitors) {
        $defaultMonitor = (string) ($monitors[0]['id'] ?? '');
    }

    respond_json([
        'success' => true,
        'application_id' => $applicationId,
        'monitors' => $monitors,
        'default_monitor' => $defaultMonitor,
        'streaming' => (bool) $streaming,
        'active_monitors' => $activeMonitors,
        'generated_at' => gmdate(DateTimeInterface::ATOM),
    ]);
}

function content_type_normalized(): string
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $parts = explode(';', $contentType);
    $value = strtolower(trim($parts[0] ?? ''));
    return $value;
}

function output_frame(string $applicationId, string $monitorParam, string $storageDir): void
{
    if (!is_dir($storageDir)) {
        http_response_code(404);
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo 'Brak obrazu';
        return;
    }

    $descriptor = read_monitors_descriptor($storageDir);
    $meta = read_monitor_meta($storageDir);

    $monitorId = trim($monitorParam);
    if ($monitorId === '') {
        if (!empty($descriptor['monitors'][0]['id'])) {
            $monitorId = (string) $descriptor['monitors'][0]['id'];
        } elseif ($meta) {
            $keys = array_keys($meta);
            $monitorId = (string) ($keys[0] ?? '');
        }
    }

    if ($monitorId === '') {
        http_response_code(404);
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo 'Monitor nieznaleziony';
        return;
    }

    $monitorKey = $monitorId;
    if (!isset($meta[$monitorKey])) {
        foreach ($meta as $key => $info) {
            if (isset($info['source_id']) && (string) $info['source_id'] === $monitorId) {
                $monitorKey = $key;
                break;
            }
        }
    }

    if (!isset($meta[$monitorKey])) {
        http_response_code(404);
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo 'Monitor nieznaleziony';
        return;
    }

    $frameFilename = $meta[$monitorKey]['frame_filename'] ?? ('monitor-' . $monitorKey . '.jpg');
    $path = $storageDir . '/' . $frameFilename;
    if (!is_file($path)) {
        http_response_code(404);
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo 'Brak obrazu';
        return;
    }

    $contentType = $meta[$monitorKey]['content_type'] ?? 'image/jpeg';
    $modifiedTime = filemtime($path);
    if ($modifiedTime) {
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modifiedTime) . ' GMT');
    }
    header('Content-Type: ' . $contentType);
    header('Content-Length: ' . (string) filesize($path));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('X-Accel-Buffering: no');
    readfile($path);
}

function handle_metadata_update(string $storageDir, array $payload): void
{
    $monitors = [];
    $taken = [];
    $normalizationMap = [];
    $input = $payload['monitors'] ?? [];
    if (is_array($input)) {
        $index = 0;
        foreach ($input as $entry) {
            if (!is_array($entry)) {
                ++$index;
                continue;
            }
            $rawId = isset($entry['id']) ? trim((string) $entry['id']) : '';
            $rawId = $rawId !== '' ? $rawId : (string) $index;
            $key = normalize_monitor_key($rawId, $taken);
            $normalizationMap[$rawId] = $key;
            $normalizationMap[(string) $key] = $key;
            if (isset($entry['source_id'])) {
                $sourceId = trim((string) $entry['source_id']);
                if ($sourceId !== '') {
                    $normalizationMap[$sourceId] = $key;
                }
            }
            $label = isset($entry['label']) ? trim((string) $entry['label']) : '';
            if ($label === '') {
                $label = 'Monitor ' . ($index + 1);
            }
            $monitors[] = [
                'id' => $key,
                'source_id' => $rawId,
                'label' => $label,
                'width' => isset($entry['width']) ? (int) $entry['width'] : null,
                'height' => isset($entry['height']) ? (int) $entry['height'] : null,
                'refresh_hz' => isset($entry['refresh_hz']) ? (float) $entry['refresh_hz'] : null,
                'device_id' => isset($entry['device_id']) ? substr(trim((string) $entry['device_id']), 0, 120) : null,
                'primary' => !empty($entry['primary']),
                'transport' => normalize_transport_descriptor($entry['transport'] ?? null),
                'streaming' => !empty($entry['streaming']),
            ];
            ++$index;
        }
    }

    $activeNormalized = [];
    if (!empty($payload['active_monitors']) && is_array($payload['active_monitors'])) {
        foreach ($payload['active_monitors'] as $activeId) {
            if (!is_scalar($activeId)) {
                continue;
            }
            $raw = trim((string) $activeId);
            if ($raw === '') {
                continue;
            }
            $normalized = $normalizationMap[$raw] ?? null;
            if ($normalized === null) {
                continue;
            }
            if (!in_array($normalized, $activeNormalized, true)) {
                $activeNormalized[] = $normalized;
            }
        }
    }

    $descriptor = [
        'monitors' => $monitors,
        'streaming' => isset($payload['streaming']) ? (bool) $payload['streaming'] : null,
        'active_monitors' => $activeNormalized,
        'target_fps' => isset($payload['target_fps']) ? (float) $payload['target_fps'] : null,
        'quality' => isset($payload['quality']) ? (float) $payload['quality'] : null,
        'transport' => normalize_transport_descriptor($payload['transport'] ?? null),
        'webrtc' => isset($payload['webrtc']) && is_array($payload['webrtc']) ? $payload['webrtc'] : null,
        'updated_at' => gmdate(DateTimeInterface::ATOM),
    ];

    $file = $storageDir . '/monitors.json';
    file_put_contents($file, json_encode($descriptor, JSON_THROW_ON_ERROR), LOCK_EX);

    respond_json([
        'success' => true,
        'kind' => 'metadata',
        'monitors' => $monitors,
        'active_monitors' => $activeNormalized,
    ]);
}

function handle_frame_upload(string $storageDir, string $monitorParam): void
{
    $body = file_get_contents('php://input');
    if ($body === false || $body === '') {
        respond_json([
            'success' => false,
            'error' => 'empty_payload',
            'message' => 'Brak danych obrazu.',
        ], 422);
        return;
    }

    if (strlen($body) > MAX_FRAME_BYTES) {
        respond_json([
            'success' => false,
            'error' => 'frame_too_large',
            'message' => 'Ramka jest zbyt duża.',
        ], 413);
        return;
    }

    $contentType = content_type_normalized();
    $extension = 'jpg';
    if ($contentType === 'image/png') {
        $extension = 'png';
    } elseif ($contentType === 'image/webp') {
        $extension = 'webp';
    } else {
        $contentType = 'image/jpeg';
    }

    $imageInfo = @getimagesizefromstring($body);
    if (!$imageInfo) {
        respond_json([
            'success' => false,
            'error' => 'invalid_image',
            'message' => 'Przesłany obraz jest nieprawidłowy.',
        ], 422);
        return;
    }

    $taken = [];
    $monitorKey = normalize_monitor_key($monitorParam !== '' ? $monitorParam : 'monitor', $taken);

    $filename = 'monitor-' . $monitorKey . '.' . $extension;
    $path = $storageDir . '/' . $filename;

    $tmp = tempnam($storageDir, 'frame_');
    if ($tmp === false) {
        respond_json([
            'success' => false,
            'error' => 'tmp_failed',
            'message' => 'Nie można utworzyć pliku tymczasowego.',
        ], 500);
        return;
    }

    file_put_contents($tmp, $body, LOCK_EX);
    rename($tmp, $path);

    foreach (['jpg', 'jpeg', 'png', 'webp'] as $candidate) {
        if ($candidate === $extension) {
            continue;
        }
        $other = $storageDir . '/monitor-' . $monitorKey . '.' . $candidate;
        if (is_file($other)) {
            @unlink($other);
        }
    }

    $width = isset($_GET['width']) ? (int) $_GET['width'] : $imageInfo[0];
    $height = isset($_GET['height']) ? (int) $_GET['height'] : $imageInfo[1];
    $capturedAt = sanitize_iso_datetime($_GET['captured_at'] ?? null);
    $quality = isset($_GET['quality']) ? (float) $_GET['quality'] : null;
    $fps = isset($_GET['fps']) ? (float) $_GET['fps'] : null;

    $meta = [
        'id' => $monitorKey,
        'source_id' => $monitorParam !== '' ? $monitorParam : $monitorKey,
        'frame_filename' => $filename,
        'content_type' => $contentType,
        'width' => $width,
        'height' => $height,
        'captured_at' => $capturedAt,
        'received_at' => gmdate(DateTimeInterface::ATOM),
        'quality' => $quality,
        'target_fps' => $fps,
        'bytes' => strlen($body),
    ];

    $metaFile = $storageDir . '/monitor-' . $monitorKey . '.json';
    file_put_contents($metaFile, json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX);

    respond_json([
        'success' => true,
        'kind' => 'frame',
        'monitor' => $monitorKey,
    ]);
}

function handle_post_request(PDO $pdo, string $applicationId, string $token): void
{
    $agent = fetch_agent_row($pdo, $applicationId);
    if (!$agent || !isset($agent['token']) || !hash_equals((string) $agent['token'], $token)) {
        respond_json([
            'success' => false,
            'error' => 'unauthorized',
        ], 403);
        return;
    }

    try {
        $storageDir = ensure_stream_storage($applicationId);
    } catch (Throwable $e) {
        respond_json([
            'success' => false,
            'error' => 'storage_unavailable',
            'message' => $e->getMessage(),
        ], 500);
        return;
    }

    $contentType = content_type_normalized();
    if ($contentType === 'application/json') {
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            respond_json([
                'success' => false,
                'error' => 'invalid_payload',
                'message' => 'Brak danych JSON.',
            ], 422);
            return;
        }
        try {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            respond_json([
                'success' => false,
                'error' => 'invalid_json',
                'message' => $e->getMessage(),
            ], 422);
            return;
        }
        if (!is_array($payload)) {
            respond_json([
                'success' => false,
                'error' => 'invalid_payload',
                'message' => 'Nieprawidłowa struktura JSON.',
            ], 422);
            return;
        }
        handle_metadata_update($storageDir, $payload);
        return;
    }

    $monitorParam = isset($_GET['monitor']) ? trim((string) $_GET['monitor']) : '';
    if ($monitorParam === '') {
        $monitorParam = isset($_POST['monitor']) ? trim((string) $_POST['monitor']) : '';
    }
    handle_frame_upload($storageDir, $monitorParam);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond_json([
        'success' => false,
        'error' => 'method_not_allowed',
    ], 405);
    return;
}

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    respond_json([
        'success' => false,
        'error' => 'invalid_application',
        'message' => 'Brak identyfikatora agenta.',
    ], 422);
    return;
}

try {
    $pdo = remoteaccesor_pdo();
} catch (Throwable $e) {
    respond_json([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $e->getMessage(),
    ], 500);
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    handle_get_request($pdo, $applicationId);
    return;
}

$token = isset($_GET['token']) ? trim((string) $_GET['token']) : '';
if ($token === '' && isset($_POST['token'])) {
    $token = trim((string) $_POST['token']);
}
if ($token === '') {
    respond_json([
        'success' => false,
        'error' => 'invalid_token',
        'message' => 'Brak tokenu autoryzacyjnego.',
    ], 422);
    return;
}

handle_post_request($pdo, $applicationId, $token);

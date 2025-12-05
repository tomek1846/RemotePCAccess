<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/stream_config.php';
require_once __DIR__ . '/../lib/screen_history.php';

auth_start_session();

if (!defined('STREAM_STORAGE_BASE')) {
    define('STREAM_STORAGE_BASE', REMOTEACCESOR_STREAM_STORAGE_BASE);
}

if (!defined('LEGACY_STREAM_BASE')) {
    define('LEGACY_STREAM_BASE', __DIR__ . '/../RemoteAccesor/StreamSegments');
}

if (!defined('CONFIG_FILE_NAME')) {
    define('CONFIG_FILE_NAME', REMOTEACCESOR_STREAM_CONFIG_FILE);
}
const MANIFEST_FILE_NAME = 'manifest.json';
const INIT_SEGMENT_NAME = 'init.m4s';
const SEGMENT_DIRECTORY = 'segments';
const MAX_SEGMENTS_PER_MONITOR = 60;
const RECORDING_STATE_FILE = 'recording_state.json';
const RECORDING_MAX_DURATION_MS = 15 * 60 * 1000;

function respond_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    echo json_encode($payload, JSON_THROW_ON_ERROR);
}

function sanitize_application_id(string $applicationId): string
{
    return remoteaccesor_stream_sanitize_application_id($applicationId);
}

function storage_dir(string $applicationId): string
{
    return remoteaccesor_stream_storage_dir($applicationId);
}

function ensure_storage_dir(string $applicationId): string
{
    return remoteaccesor_stream_ensure_storage_dir($applicationId);
}

function normalize_monitor_id(string $monitorId): string
{
    $normalized = preg_replace('/[^a-zA-Z0-9_.-]+/', '-', $monitorId) ?? '';
    $normalized = trim($normalized, '.-');
    return $normalized !== '' ? $normalized : 'monitor';
}

function monitor_dir(string $applicationId, string $monitorId, bool $create = false): string
{
    $base = ensure_storage_dir($applicationId);
    $dir = $base . '/monitor-' . normalize_monitor_id($monitorId);
    if ($create && !is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie można przygotować katalogu monitora.');
    }

    return $dir;
}

function legacy_stream_dir(string $applicationId, string $monitorId, bool $create = false): string
{
    $dir =
        LEGACY_STREAM_BASE .
        '/' .
        remoteaccesor_stream_sanitize_application_id($applicationId) .
        '/monitor-' .
        normalize_monitor_id($monitorId);
    if ($create && !is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie można przygotować katalogu strumienia HLS.');
    }

    return $dir;
}

function write_legacy_playlist(string $legacyDir, array $manifest): void
{
    $segments = $manifest['segments'] ?? [];
    if (!is_array($segments)) {
        $segments = [];
    }
    usort($segments, static fn($a, $b) => ((int) ($a['sequence'] ?? 0)) <=> ((int) ($b['sequence'] ?? 0)));

    $durationMs = isset($manifest['segment_duration_ms']) ? (int) $manifest['segment_duration_ms'] : 2000;
    if ($durationMs <= 0) {
        $durationMs = 2000;
    }
    $durationSeconds = max(0.001, $durationMs / 1000);
    $targetDuration = max(1, (int) ceil($durationSeconds + 0.5));
    $mediaSequence = isset($segments[0]['sequence']) ? (int) $segments[0]['sequence'] : 0;

    $lines = [
        '#EXTM3U',
        '#EXT-X-VERSION:7',
        '#EXT-X-TARGETDURATION:' . $targetDuration,
        '#EXT-X-MEDIA-SEQUENCE:' . $mediaSequence,
    ];
    if (!empty($manifest['init_segment'])) {
        $lines[] = '#EXT-X-MAP:URI="init.m4s"';
    }
    foreach ($segments as $segment) {
        $sequence = (int) ($segment['sequence'] ?? 0);
        $filename = isset($segment['filename']) && is_string($segment['filename'])
            ? $segment['filename']
            : sprintf('segment-%05d.m4s', $sequence);
        $lines[] = '#EXTINF:' . number_format($durationSeconds, 3, '.', '');
        $lines[] = $filename;
    }
    $payload = implode("\n", $lines) . "\n";
    file_put_contents($legacyDir . '/playlist.m3u8', $payload, LOCK_EX);
}

function synchronize_legacy_stream(string $applicationId, string $monitorId, array $manifest): void
{
    $monitorDir = monitor_dir($applicationId, $monitorId, true);
    $legacyDir = legacy_stream_dir($applicationId, $monitorId, true);

    if (!empty($manifest['init_segment'])) {
        $sourceInit = $monitorDir . '/' . $manifest['init_segment'];
        if (is_file($sourceInit)) {
            @copy($sourceInit, $legacyDir . '/init.m4s');
        }
    }

    $segments = $manifest['segments'] ?? [];
    if (!is_array($segments)) {
        $segments = [];
    }
    $available = [];
    foreach ($segments as $segment) {
        if (empty($segment['filename'])) {
            continue;
        }
        $filename = (string) $segment['filename'];
        $source = $monitorDir . '/' . SEGMENT_DIRECTORY . '/' . $filename;
        if (!is_file($source)) {
            continue;
        }
        $target = $legacyDir . '/' . $filename;
        @copy($source, $target);
        $available[] = $filename;
    }

    foreach (glob($legacyDir . '/segment-*.m4s') ?: [] as $existing) {
        if (!in_array(basename($existing), $available, true)) {
            @unlink($existing);
        }
    }

    write_legacy_playlist($legacyDir, $manifest);
}

function configuration_defaults(): array
{
    return remoteaccesor_stream_configuration_defaults();
}

function allowed_resolutions(): array
{
    return remoteaccesor_stream_allowed_resolutions();
}

function allowed_fps(): array
{
    return remoteaccesor_stream_allowed_fps();
}

function allowed_latencies(): array
{
    return remoteaccesor_stream_latency_options();
}

function load_configuration(string $applicationId): array
{
    return remoteaccesor_stream_load_configuration($applicationId);
}

function save_configuration(string $applicationId, array $config): void
{
    remoteaccesor_stream_save_configuration($applicationId, $config);
}

function validate_agent(PDO $pdo, string $applicationId, string $token): ?array
{
    $agent = fetch_agent_row($pdo, $applicationId);
    if (!$agent) {
        return null;
    }
    $storedToken = isset($agent['token']) ? (string) $agent['token'] : '';
    if ($storedToken === '' || !hash_equals($storedToken, $token)) {
        return null;
    }

    return $agent;
}

function read_manifest(string $monitorDir): array
{
    $path = $monitorDir . '/' . MANIFEST_FILE_NAME;
    if (!is_file($path)) {
        return [];
    }
    try {
        $raw = file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    } catch (Throwable $exception) {
        error_log('RemoteAccesor: read_manifest failed: ' . $exception->getMessage());
        return [];
    }
}

function write_manifest(string $monitorDir, array $manifest): void
{
    $path = $monitorDir . '/' . MANIFEST_FILE_NAME;
    file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
}

function ensure_segments_dir(string $monitorDir): string
{
    $segments = $monitorDir . '/' . SEGMENT_DIRECTORY;
    if (!is_dir($segments) && !mkdir($segments, 0775, true) && !is_dir($segments)) {
        throw new RuntimeException('Nie można utworzyć katalogu segmentów.');
    }

    return $segments;
}

function cleanup_old_segments(string $monitorDir, array &$manifest): void
{
    if (!isset($manifest['segments']) || !is_array($manifest['segments'])) {
        $manifest['segments'] = [];
        return;
    }
    usort($manifest['segments'], static fn($a, $b) => ($a['sequence'] ?? 0) <=> ($b['sequence'] ?? 0));
    while (count($manifest['segments']) > MAX_SEGMENTS_PER_MONITOR) {
        $removed = array_shift($manifest['segments']);
        if (!empty($removed['filename'])) {
            $candidate = $monitorDir . '/' . SEGMENT_DIRECTORY . '/' . $removed['filename'];
            if (is_file($candidate)) {
                @unlink($candidate);
            }
        }
    }
}

function recording_state_path(string $monitorDir): string
{
    return rtrim($monitorDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . RECORDING_STATE_FILE;
}

function load_recording_state(string $monitorDir): array
{
    $path = recording_state_path($monitorDir);
    if (!is_file($path)) {
        return [];
    }
    try {
        $json = file_get_contents($path);
        if ($json === false || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    } catch (Throwable $exception) {
        error_log('RemoteAccesor: load_recording_state failed: ' . $exception->getMessage());
        return [];
    }
}

function save_recording_state(string $monitorDir, array $state): void
{
    $path = recording_state_path($monitorDir);
    file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
}

function clear_recording_state(string $monitorDir): void
{
    $path = recording_state_path($monitorDir);
    if (is_file($path)) {
        @unlink($path);
    }
}

function recording_archive_dir(string $applicationId, string $sessionId, string $monitorId, bool $create = false): string
{
    $root = screen_history_archive_root();
    $dir =
        rtrim($root, DIRECTORY_SEPARATOR) .
        DIRECTORY_SEPARATOR .
        remoteaccesor_stream_sanitize_application_id($applicationId) .
        DIRECTORY_SEPARATOR .
        $sessionId .
        DIRECTORY_SEPARATOR .
        'monitor-' .
        normalize_monitor_id($monitorId);
    if ($create && !is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie można przygotować katalogu na nagranie.');
    }

    return $dir;
}

function prune_history_entries(string $applicationId): void
{
    $metadataPath = screen_history_metadata_path($applicationId);
    if (!is_file($metadataPath)) {
        return;
    }
    try {
        $decoded = json_decode((string) file_get_contents($metadataPath), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return;
        }
        $entries = $decoded['sessions'] ?? ($decoded['records'] ?? []);
        $filtered = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (!is_array($entry) || empty($entry['playlist_path'])) {
                continue;
            }
            if (is_file((string) $entry['playlist_path'])) {
                $filtered[] = $entry;
            }
        }
        $decoded['sessions'] = $filtered;
        file_put_contents($metadataPath, json_encode($decoded, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
    } catch (Throwable $exception) {
        error_log('RemoteAccesor: prune_history_entries failed: ' . $exception->getMessage());
    }
}

function register_recording_session(
    string $applicationId,
    string $sessionId,
    string $monitorId,
    string $archiveDir,
    int $startedAtMs,
    int $endedAtMs,
    array $manifest
): void {
    $metadataPath = screen_history_metadata_path($applicationId);
    $payload = ['sessions' => []];
    if (is_file($metadataPath)) {
        try {
            $decoded = json_decode((string) file_get_contents($metadataPath), true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        } catch (Throwable $exception) {
            error_log('RemoteAccesor: register_recording_session read failed: ' . $exception->getMessage());
        }
    }

    $sessions = $payload['sessions'] ?? [];
    if (!is_array($sessions)) {
        $sessions = [];
    }

    $durationSeconds = max(0, (int) floor(($endedAtMs - $startedAtMs) / 1000));
    $entry = [
        'id' => $sessionId,
        'monitor' => (int) $monitorId,
        'monitor_label' => 'Ekran ' . $monitorId,
        'playlist_path' => rtrim($archiveDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'playlist.m3u8',
        'segments_path' => rtrim($archiveDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . SEGMENT_DIRECTORY,
        'started_at' => (int) floor($startedAtMs / 1000),
        'ended_at' => (int) floor($endedAtMs / 1000),
        'duration_seconds' => $durationSeconds,
        'codec' => $manifest['codec'] ?? 'h264',
    ];

    $sessions = array_filter(
        $sessions,
        static fn($existing) => !is_array($existing)
            || ($existing['id'] ?? '') !== $sessionId
            || (int) ($existing['monitor'] ?? -1) !== (int) $monitorId
    );
    $sessions[] = $entry;
    $payload['sessions'] = array_values($sessions);

    file_put_contents($metadataPath, json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
}

function ensure_recording_manifest(
    string $applicationId,
    string $sessionId,
    string $monitorId,
    array $liveManifest
): array {
    $archiveDir = recording_archive_dir($applicationId, $sessionId, $monitorId, true);
    $manifest = read_manifest($archiveDir);
    $manifest['monitor'] = $monitorId;
    $manifest['width'] = $liveManifest['width'] ?? $manifest['width'] ?? null;
    $manifest['height'] = $liveManifest['height'] ?? $manifest['height'] ?? null;
    $manifest['fps'] = $liveManifest['fps'] ?? $manifest['fps'] ?? null;
    $manifest['bitrate'] = $liveManifest['bitrate'] ?? $manifest['bitrate'] ?? null;
    $manifest['segment_duration_ms'] = $liveManifest['segment_duration_ms'] ?? ($manifest['segment_duration_ms'] ?? null);
    $manifest['codec'] = $liveManifest['codec'] ?? 'h264';

    return [$archiveDir, $manifest];
}

function record_segment(
    string $applicationId,
    string $monitorId,
    string $monitorDir,
    array $liveManifest,
    bool $isInit,
    int $sequence,
    int $timestampMs
): void {
    $state = load_recording_state($monitorDir);
    $startedAt = isset($state['started_at']) ? (int) $state['started_at'] : 0;
    $expiresAt = isset($state['expires_at']) ? (int) $state['expires_at'] : 0;
    if ($startedAt <= 0 || $expiresAt <= 0 || $expiresAt < (int) floor(microtime(true) * 1000)) {
        if ($state) {
            clear_recording_state($monitorDir);
        }
        return;
    }

    $sessionId = (string) ($state['session_id'] ?? '');
    if ($sessionId === '') {
        clear_recording_state($monitorDir);
        return;
    }

    [$archiveDir, $recordManifest] = ensure_recording_manifest($applicationId, $sessionId, $monitorId, $liveManifest);

    if ($isInit && !empty($liveManifest['init_segment'])) {
        $sourceInit = $monitorDir . '/' . $liveManifest['init_segment'];
        if (is_file($sourceInit)) {
            @copy($sourceInit, $archiveDir . '/' . INIT_SEGMENT_NAME);
            $recordManifest['init_segment'] = INIT_SEGMENT_NAME;
        }
    }

    if (!$isInit && $sequence > 0) {
        $segmentsDir = ensure_segments_dir($archiveDir);
        $source = $monitorDir . '/' . SEGMENT_DIRECTORY . '/' . sprintf('segment-%05d.m4s', $sequence);
        $target = $segmentsDir . '/' . sprintf('segment-%05d.m4s', $sequence);
        if (is_file($source)) {
            @copy($source, $target);
            $recordManifest['last_sequence'] = $sequence;
            if (!isset($recordManifest['segments']) || !is_array($recordManifest['segments'])) {
                $recordManifest['segments'] = [];
            }
            $recordManifest['segments'][] = [
                'sequence' => $sequence,
                'filename' => sprintf('segment-%05d.m4s', $sequence),
                'timestamp' => gmdate(DateTimeInterface::ATOM, (int) floor($timestampMs / 1000)),
            ];
        }
    }

    write_manifest($archiveDir, $recordManifest);
    try {
        write_legacy_playlist($archiveDir, $recordManifest);
    } catch (Throwable $exception) {
        error_log('RemoteAccesor: write_legacy_playlist(recording) failed: ' . $exception->getMessage());
    }

    $nowMs = (int) floor(microtime(true) * 1000);
    if ($nowMs >= $expiresAt) {
        clear_recording_state($monitorDir);
        register_recording_session($applicationId, $sessionId, $monitorId, $archiveDir, $startedAt, $expiresAt, $recordManifest);
    } else {
        $state['last_sequence'] = $sequence;
        save_recording_state($monitorDir, $state);
    }
}

function handle_start_recording(PDO $pdo, ?array $user, string $applicationId, ?int $monitorId): void
{
    if (!ensure_user_can_access($pdo, $user, $applicationId)) {
        respond_json([
            'success' => false,
            'error' => 'unauthorized',
            'message' => 'Brak uprawnień do uruchomienia nagrywania.',
        ], 403);
        return;
    }

    if ($monitorId === null || $monitorId < 0) {
        respond_json([
            'success' => false,
            'error' => 'invalid_monitor',
            'message' => 'Niepoprawny monitor do nagrywania.',
        ], 422);
        return;
    }

    $monitorDir = monitor_dir($applicationId, (string) $monitorId, true);
    $state = load_recording_state($monitorDir);
    $nowMs = (int) floor(microtime(true) * 1000);
    $expiresAt = isset($state['expires_at']) ? (int) $state['expires_at'] : 0;
    if ($expiresAt > $nowMs && !empty($state['session_id'])) {
        respond_json([
            'success' => true,
            'session' => $state['session_id'],
            'monitor' => $monitorId,
            'expires_at' => gmdate(DateTimeInterface::ATOM, (int) floor($expiresAt / 1000)),
            'duration_ms' => $expiresAt - $nowMs,
            'message' => 'Nagrywanie jest już aktywne.',
        ]);
        return;
    }

    $sessionId = 'recording-' . gmdate('Ymd-His');
    $expiresAt = $nowMs + RECORDING_MAX_DURATION_MS;

    try {
        recording_archive_dir($applicationId, $sessionId, (string) $monitorId, true);
    } catch (Throwable $exception) {
        respond_json([
            'success' => false,
            'error' => 'storage_unavailable',
            'message' => 'Nie udało się przygotować katalogu na nagranie.',
        ], 500);
        return;
    }

    $state = [
        'session_id' => $sessionId,
        'monitor' => $monitorId,
        'started_at' => $nowMs,
        'expires_at' => $expiresAt,
    ];

    save_recording_state($monitorDir, $state);

    respond_json([
        'success' => true,
        'session' => $sessionId,
        'monitor' => $monitorId,
        'expires_at' => gmdate(DateTimeInterface::ATOM, (int) floor($expiresAt / 1000)),
        'duration_ms' => RECORDING_MAX_DURATION_MS,
        'message' => 'Nagrywanie rozpoczęte. Maksymalny czas to 15 minut.',
    ]);
}

function handle_configuration(PDO $pdo, string $applicationId, string $token): void
{
    if ($applicationId === '' || $token === '') {
        respond_json([
            'success' => false,
            'error' => 'missing_credentials',
            'message' => 'Brakuje identyfikatora aplikacji lub tokenu.',
        ], 422);
        return;
    }

    if (!validate_agent($pdo, $applicationId, $token)) {
        respond_json([
            'success' => false,
            'error' => 'unauthorized',
            'message' => 'Niepoprawne uwierzytelnienie agenta.',
        ], 403);
        return;
    }

    $config = load_configuration($applicationId);
    respond_json([
        'success' => true,
        'configuration' => $config,
        'allowed_resolutions' => allowed_resolutions(),
        'allowed_fps' => allowed_fps(),
        'allowed_latencies' => allowed_latencies(),
    ]);
}

function ensure_user_can_access(PDO $pdo, ?array $user, string $applicationId): bool
{
    if (!$user) {
        return false;
    }
    if (!empty($user['is_admin'])) {
        return true;
    }
    $allowed = $user['agents'] ?? [];
    $ids = array_map('strval', is_array($allowed) ? $allowed : []);
    return in_array((string) $applicationId, $ids, true);
}

function handle_set_preferences(PDO $pdo, ?array $user, string $applicationId, array $payload): void
{
    if (!ensure_user_can_access($pdo, $user, $applicationId)) {
        respond_json([
            'success' => false,
            'error' => 'unauthorized',
            'message' => 'Brak uprawnień do zmiany ustawień strumienia.',
        ], 403);
        return;
    }

    $resolutionInput = isset($payload['resolution']) ? trim((string) $payload['resolution']) : '';
    $fpsInput = isset($payload['fps']) ? (int) $payload['fps'] : 0;
    $bitrateInput = isset($payload['bitrate']) ? trim((string) $payload['bitrate']) : '';
    $latencyInput = isset($payload['latency_ms']) ? (int) $payload['latency_ms'] : 0;
    $monitorId = isset($payload['monitor']) ? (int) $payload['monitor'] : 0;
    if ($monitorId < 0) {
        $monitorId = 0;
    }

    if ($latencyInput < 0) {
        $latencyInput = 0;
    }

    $resolutions = allowed_resolutions();
    if ($resolutionInput === '' || !isset($resolutions[$resolutionInput])) {
        respond_json([
            'success' => false,
            'error' => 'invalid_resolution',
            'message' => 'Nieobsługiwana rozdzielczość.',
        ], 422);
        return;
    }
    $resolution = $resolutions[$resolutionInput];

    if (!in_array($fpsInput, allowed_fps(), true)) {
        respond_json([
            'success' => false,
            'error' => 'invalid_fps',
            'message' => 'Nieobsługiwana liczba klatek na sekundę.',
        ], 422);
        return;
    }

    $allowedLatenciesMap = remoteaccesor_stream_allowed_latencies();
    if (!array_key_exists($latencyInput, $allowedLatenciesMap)) {
        respond_json([
            'success' => false,
            'error' => 'invalid_latency',
            'message' => 'Nieobsługiwane opóźnienie strumienia.',
        ], 422);
        return;
    }

    $bitrate = $bitrateInput !== '' ? $bitrateInput : ($resolution['bitrate'] ?? '6M');

    $config = load_configuration($applicationId);
    $config['width'] = (int) $resolution['width'];
    $config['height'] = (int) $resolution['height'];
    $config['fps'] = $fpsInput;
    $config['bitrate'] = $bitrate;
    $config['latency_ms'] = $latencyInput;
    if (!isset($config['monitors']) || !is_array($config['monitors'])) {
        $config['monitors'] = [];
    }
    $config['monitors'][(string) $monitorId] = [
        'resolution' => $resolutionInput,
        'width' => (int) $resolution['width'],
        'height' => (int) $resolution['height'],
        'fps' => $fpsInput,
        'bitrate' => $bitrate,
        'latency_ms' => $latencyInput,
    ];
    save_configuration($applicationId, $config);

    if ($user && isset($user['id'])) {
        try {
            remoteaccesor_stream_save_user_preference($pdo, (int) $user['id'], $applicationId, $monitorId, [
                'resolution' => $resolutionInput,
                'width' => (int) $resolution['width'],
                'height' => (int) $resolution['height'],
                'fps' => $fpsInput,
                'bitrate' => $bitrate,
                'latency_ms' => $latencyInput,
            ]);
        } catch (Throwable $exception) {
            error_log('RemoteAccesor: failed to persist stream preference: ' . $exception->getMessage());
        }
    }

    $monitorConfiguration = remoteaccesor_stream_configuration_monitor_map($config)[(string) $monitorId] ?? null;

    respond_json([
        'success' => true,
        'configuration' => $config,
        'monitor' => $monitorId,
        'monitor_configuration' => $monitorConfiguration,
    ]);
}

function handle_push_segment(PDO $pdo, string $applicationId, string $token, string $monitorId): void
{
    if ($applicationId === '' || $token === '' || $monitorId === '') {
        respond_json([
            'success' => false,
            'error' => 'invalid_request',
            'message' => 'Brakuje wymaganych parametrów.',
        ], 422);
        return;
    }

    if (!validate_agent($pdo, $applicationId, $token)) {
        respond_json([
            'success' => false,
            'error' => 'unauthorized',
            'message' => 'Niepoprawne uwierzytelnienie agenta.',
        ], 403);
        return;
    }

    $sequence = isset($_GET['sequence']) ? (int) $_GET['sequence'] : (int) ($_POST['sequence'] ?? 0);
    $isInit = isset($_GET['init']) ? (string) $_GET['init'] === '1' : ((string) ($_POST['init'] ?? '') === '1');
    $fps = isset($_GET['fps']) ? (int) $_GET['fps'] : (int) ($_POST['fps'] ?? 0);
    $width = isset($_GET['width']) ? (int) $_GET['width'] : (int) ($_POST['width'] ?? 0);
    $height = isset($_GET['height']) ? (int) $_GET['height'] : (int) ($_POST['height'] ?? 0);
    $bitrate = isset($_GET['bitrate']) ? trim((string) $_GET['bitrate']) : trim((string) ($_POST['bitrate'] ?? ''));
    $segmentDuration = isset($_GET['segment_duration'])
        ? (int) $_GET['segment_duration']
        : (int) ($_POST['segment_duration'] ?? 0);
    $timestamp = isset($_GET['timestamp']) ? (int) $_GET['timestamp'] : (int) ($_POST['timestamp'] ?? time() * 1000);

    $payload = file_get_contents('php://input');
    if ($payload === false || $payload === '') {
        respond_json([
            'success' => false,
            'error' => 'empty_body',
            'message' => 'Brak danych segmentu.',
        ], 422);
        return;
    }

    $monitorDir = monitor_dir($applicationId, $monitorId, true);
    $manifest = read_manifest($monitorDir);
    $manifest['monitor'] = $monitorId;
    $manifest['width'] = $width ?: ($manifest['width'] ?? 0);
    $manifest['height'] = $height ?: ($manifest['height'] ?? 0);
    $manifest['fps'] = $fps ?: ($manifest['fps'] ?? 0);
    if ($bitrate !== '') {
        $manifest['bitrate'] = $bitrate;
    }
    if ($segmentDuration > 0) {
        $manifest['segment_duration_ms'] = $segmentDuration;
    }
    $manifest['codec'] = 'h264';
    $manifest['updated_at'] = gmdate(DateTimeInterface::ATOM);

    if ($isInit) {
        file_put_contents($monitorDir . '/' . INIT_SEGMENT_NAME, $payload, LOCK_EX);
        $manifest['init_segment'] = INIT_SEGMENT_NAME;
    } else {
        if ($sequence <= 0) {
            respond_json([
                'success' => false,
                'error' => 'invalid_sequence',
                'message' => 'Brak numeru sekwencji segmentu.',
            ], 422);
            return;
        }
        $segmentsDir = ensure_segments_dir($monitorDir);
        $filename = sprintf('segment-%05d.m4s', $sequence);
        file_put_contents($segmentsDir . '/' . $filename, $payload, LOCK_EX);
        $manifest['last_sequence'] = $sequence;
        $manifest['segments'] = $manifest['segments'] ?? [];
        $manifest['segments'][] = [
            'sequence' => $sequence,
            'filename' => $filename,
            'timestamp' => $timestamp > 0
                ? gmdate(DateTimeInterface::ATOM, (int) floor($timestamp / 1000))
                : gmdate(DateTimeInterface::ATOM),
        ];
        cleanup_old_segments($monitorDir, $manifest);
    }

    write_manifest($monitorDir, $manifest);

    try {
        synchronize_legacy_stream($applicationId, $monitorId, $manifest);
    } catch (Throwable $exception) {
        error_log('RemoteAccesor: synchronize_legacy_stream failed: ' . $exception->getMessage());
    }

    try {
        record_segment($applicationId, $monitorId, $monitorDir, $manifest, $isInit, $sequence, $timestamp);
    } catch (Throwable $exception) {
        error_log('RemoteAccesor: record_segment failed: ' . $exception->getMessage());
    }

    respond_json(['success' => true]);
}

function describe_monitors(string $applicationId): array
{
    $dir = storage_dir($applicationId);
    if (!is_dir($dir)) {
        return [];
    }
    $monitors = [];
    foreach (glob($dir . '/monitor-*') ?: [] as $monitorPath) {
        if (!is_dir($monitorPath)) {
            continue;
        }
        $manifest = read_manifest($monitorPath);
        if (!$manifest) {
            continue;
        }
        $id = $manifest['monitor'] ?? basename($monitorPath);
        $normalizedId = preg_replace('/^monitor-/', '', (string) $id);
        $segments = $manifest['segments'] ?? [];
        usort($segments, static fn($a, $b) => ($a['sequence'] ?? 0) <=> ($b['sequence'] ?? 0));
        $available = [];
        foreach ($segments as $segment) {
            if (!isset($segment['sequence'])) {
                continue;
            }
            $available[] = [
                'sequence' => (int) $segment['sequence'],
                'timestamp' => $segment['timestamp'] ?? null,
            ];
        }
        $monitors[] = [
            'id' => (string) $normalizedId,
            'label' => 'Monitor ' . (string) $normalizedId,
            'width' => isset($manifest['width']) ? (int) $manifest['width'] : null,
            'height' => isset($manifest['height']) ? (int) $manifest['height'] : null,
            'fps' => isset($manifest['fps']) ? (int) $manifest['fps'] : null,
            'bitrate' => $manifest['bitrate'] ?? null,
            'codec' => $manifest['codec'] ?? 'h264',
            'segment_duration_ms' => isset($manifest['segment_duration_ms'])
                ? (int) $manifest['segment_duration_ms']
                : configuration_defaults()['segment_duration_ms'],
            'last_sequence' => isset($manifest['last_sequence']) ? (int) $manifest['last_sequence'] : null,
            'updated_at' => $manifest['updated_at'] ?? null,
            'init_available' => isset($manifest['init_segment']) && $manifest['init_segment'] !== '',
            'available_segments' => $available,
        ];
    }

    return $monitors;
}

function handle_describe(PDO $pdo, ?array $user, string $applicationId): void
{
    if (!ensure_user_can_access($pdo, $user, $applicationId)) {
        respond_json([
            'success' => false,
            'error' => 'unauthorized',
            'message' => 'Brak dostępu do wskazanego komputera.',
        ], 403);
        return;
    }

    prune_history_entries($applicationId);

    $config = load_configuration($applicationId);
    $monitors = describe_monitors($applicationId);

    respond_json([
        'success' => true,
        'application_id' => $applicationId,
        'configuration' => $config,
        'monitors' => $monitors,
        'allowed_resolutions' => allowed_resolutions(),
        'allowed_fps' => allowed_fps(),
        'allowed_latencies' => allowed_latencies(),
        'generated_at' => gmdate(DateTimeInterface::ATOM),
    ]);
}

function handle_segment_download(PDO $pdo, ?array $user, string $applicationId, string $monitorId, string $type, ?int $sequence): void
{
    if (!ensure_user_can_access($pdo, $user, $applicationId)) {
        respond_json([
            'success' => false,
            'error' => 'unauthorized',
            'message' => 'Brak dostępu do strumienia.',
        ], 403);
        return;
    }

    $monitorDir = monitor_dir($applicationId, $monitorId);
    if (!is_dir($monitorDir)) {
        respond_json([
            'success' => false,
            'error' => 'not_found',
            'message' => 'Monitor nie posiada danych.',
        ], 404);
        return;
    }

    if ($type === 'init') {
        $file = $monitorDir . '/' . INIT_SEGMENT_NAME;
        if (!is_file($file)) {
            respond_json([
                'success' => false,
                'error' => 'not_found',
                'message' => 'Brak segmentu inicjalizacyjnego.',
            ], 404);
            return;
        }
        header('Content-Type: video/mp4');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        readfile($file);
        return;
    }

    if ($sequence === null || $sequence <= 0) {
        respond_json([
            'success' => false,
            'error' => 'invalid_sequence',
            'message' => 'Brakuje numeru segmentu.',
        ], 422);
        return;
    }

    $file = $monitorDir . '/' . SEGMENT_DIRECTORY . '/' . sprintf('segment-%05d.m4s', $sequence);
    if (!is_file($file)) {
        respond_json([
            'success' => false,
            'error' => 'not_found',
            'message' => 'Segment nie istnieje.',
        ], 404);
        return;
    }

    header('Content-Type: video/mp4');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    readfile($file);
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$query = $_GET ?? [];
$body = [];

$action = strtolower((string) ($query['action'] ?? ''));
if ($action === '' && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
    $raw = file_get_contents('php://input');
    if ($raw !== false && $raw !== '') {
        try {
            $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($body) && isset($body['action'])) {
                $action = strtolower((string) $body['action']);
            }
        } catch (Throwable $exception) {
            $body = [];
        }
    }
}

$applicationId = (string) ($query['application_id'] ?? $body['application_id'] ?? '');
$token = (string) ($query['token'] ?? $body['token'] ?? '');
$monitorId = (string) ($query['monitor'] ?? $body['monitor'] ?? '');

$pdo = remoteaccesor_pdo();
$currentUser = null;
try {
    $currentUser = auth_current_user();
} catch (Throwable $exception) {
    $currentUser = null;
}

switch ($action) {
    case 'configuration':
        handle_configuration($pdo, $applicationId, $token);
        break;
    case 'set_preferences':
        handle_set_preferences($pdo, $currentUser, $applicationId, is_array($body) ? $body : []);
        break;
    case 'push_segment':
        if ($method !== 'POST') {
            respond_json([
                'success' => false,
                'error' => 'method_not_allowed',
                'message' => 'Oczekiwano żądania POST.',
            ], 405);
            break;
        }
        handle_push_segment($pdo, $applicationId, $token, $monitorId);
        break;
    case 'start_recording':
        if ($method !== 'POST') {
            respond_json([
                'success' => false,
                'error' => 'method_not_allowed',
                'message' => 'Oczekiwano żądania POST.',
            ], 405);
            break;
        }
        $monitorNumeric = isset($body['monitor']) ? (int) $body['monitor'] : (isset($query['monitor']) ? (int) $query['monitor'] : null);
        handle_start_recording($pdo, $currentUser, $applicationId, $monitorNumeric);
        break;
    case 'describe':
        handle_describe($pdo, $currentUser, $applicationId);
        break;
    case 'segment':
        $type = strtolower((string) ($query['type'] ?? 'media'));
        $sequence = isset($query['sequence']) ? (int) $query['sequence'] : null;
        handle_segment_download($pdo, $currentUser, $applicationId, $monitorId, $type, $sequence);
        break;
    default:
        respond_json([
            'success' => false,
            'error' => 'unknown_action',
            'message' => 'Nieznane polecenie.',
        ], 400);
        break;
}


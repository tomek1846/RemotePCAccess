<?php
declare(strict_types=1);

if (!defined('REMOTEACCESOR_STREAM_STORAGE_BASE')) {
    define('REMOTEACCESOR_STREAM_STORAGE_BASE', __DIR__ . '/../storage/media-streams');
}

if (!defined('REMOTEACCESOR_STREAM_CONFIG_FILE')) {
    define('REMOTEACCESOR_STREAM_CONFIG_FILE', 'configuration.json');
}

if (!defined('REMOTEACCESOR_STREAM_DEFAULTS')) {
    define('REMOTEACCESOR_STREAM_DEFAULTS', [
        'width' => 1920,
        'height' => 1080,
        'fps' => 60,
        'bitrate' => '6M',
        'segment_duration_ms' => 250,
        'latency_ms' => 0,
        'monitors' => [],
    ]);
}

if (!defined('REMOTEACCESOR_STREAM_ALLOWED_RESOLUTIONS')) {
    define('REMOTEACCESOR_STREAM_ALLOWED_RESOLUTIONS', [
        '256x144' => ['width' => 256, 'height' => 144, 'bitrate' => '450k'],
        '426x240' => ['width' => 426, 'height' => 240, 'bitrate' => '700k'],
        '640x360' => ['width' => 640, 'height' => 360, 'bitrate' => '1.2M'],
        '854x480' => ['width' => 854, 'height' => 480, 'bitrate' => '2.5M'],
        '960x540' => ['width' => 960, 'height' => 540, 'bitrate' => '3.5M'],
        '1280x720' => ['width' => 1280, 'height' => 720, 'bitrate' => '5M'],
        '1600x900' => ['width' => 1600, 'height' => 900, 'bitrate' => '6.5M'],
        '1920x1080' => ['width' => 1920, 'height' => 1080, 'bitrate' => '8M'],
        '2560x1440' => ['width' => 2560, 'height' => 1440, 'bitrate' => '12M'],
        '3840x2160' => ['width' => 3840, 'height' => 2160, 'bitrate' => '20M'],
    ]);
}

if (!defined('REMOTEACCESOR_STREAM_ALLOWED_FPS')) {
    define('REMOTEACCESOR_STREAM_ALLOWED_FPS', [15, 30, 45, 60, 75, 90, 120, 144]);
}

if (!defined('REMOTEACCESOR_STREAM_ALLOWED_LATENCIES')) {
    define('REMOTEACCESOR_STREAM_ALLOWED_LATENCIES', [
        0 => 'Najmniejsze opóźnienie',
        1000 => '1 s',
        2000 => '2 s',
        3000 => '3 s',
        4000 => '4 s',
        5000 => '5 s',
        10000 => '10 s',
        15000 => '15 s',
        20000 => '20 s',
        25000 => '25 s',
    ]);
}

if (!defined('REMOTEACCESOR_STREAM_PREFERENCES_TABLE')) {
    define('REMOTEACCESOR_STREAM_PREFERENCES_TABLE', 'screen_stream_preferences');
}

function remoteaccessor_stream_configuration_defaults(): array
{
    return REMOTEACCESOR_STREAM_DEFAULTS;
}

function remoteaccessor_stream_allowed_resolutions(): array
{
    return REMOTEACCESOR_STREAM_ALLOWED_RESOLUTIONS;
}

function remoteaccessor_stream_allowed_fps(): array
{
    return REMOTEACCESOR_STREAM_ALLOWED_FPS;
}

function remoteaccessor_stream_allowed_latencies(): array
{
    $allowed = [];
    foreach (REMOTEACCESOR_STREAM_ALLOWED_LATENCIES as $milliseconds => $label) {
        $allowed[(int) $milliseconds] = (string) $label;
    }

    return $allowed;
}

function remoteaccessor_stream_latency_options(): array
{
    $options = [];
    foreach (remoteaccessor_stream_allowed_latencies() as $milliseconds => $label) {
        $options[] = [
            'latency_ms' => (int) $milliseconds,
            'label' => $label,
            'value' => (string) $milliseconds,
        ];
    }

    usort($options, static fn($a, $b) => ($a['latency_ms'] ?? 0) <=> ($b['latency_ms'] ?? 0));

    return $options;
}

function remoteaccessor_stream_sanitize_application_id(string $applicationId): string
{
    $clean = preg_replace('/[^a-zA-Z0-9_.-]+/', '_', $applicationId) ?? '';
    $clean = trim($clean, '._-');
    return $clean !== '' ? $clean : 'agent';
}

function remoteaccessor_stream_storage_dir(string $applicationId): string
{
    return REMOTEACCESOR_STREAM_STORAGE_BASE . '/' . remoteaccessor_stream_sanitize_application_id($applicationId);
}

function remoteaccessor_stream_ensure_storage_dir(string $applicationId): string
{
    $base = REMOTEACCESOR_STREAM_STORAGE_BASE;
    if (!is_dir($base) && !mkdir($base, 0775, true) && !is_dir($base)) {
        throw new RuntimeException('Nie można utworzyć katalogu na strumienie.');
    }
    $dir = remoteaccessor_stream_storage_dir($applicationId);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie można utworzyć katalogu strumienia.');
    }

    return realpath($dir) ?: $dir;
}

function remoteaccessor_stream_configuration_path(string $applicationId): string
{
    return remoteaccessor_stream_storage_dir($applicationId) . '/' . REMOTEACCESOR_STREAM_CONFIG_FILE;
}

function remoteaccessor_stream_load_configuration(string $applicationId): array
{
    $path = remoteaccessor_stream_configuration_path($applicationId);
    if (!is_file($path)) {
        return remoteaccessor_stream_configuration_defaults();
    }

    try {
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            return remoteaccessor_stream_configuration_defaults();
        }
        $defaults = remoteaccessor_stream_configuration_defaults();
        $merged = array_merge($defaults, array_intersect_key($data, $defaults));
        $allowedLatencies = remoteaccessor_stream_allowed_latencies();
        $latency = isset($merged['latency_ms']) ? (int) $merged['latency_ms'] : 0;
        if (!array_key_exists($latency, $allowedLatencies)) {
            $latency = 0;
        }
        $merged['latency_ms'] = $latency;
        if (!isset($merged['monitors']) || !is_array($merged['monitors'])) {
            $merged['monitors'] = [];
        } else {
            $normalized = [];
            foreach ($merged['monitors'] as $key => $value) {
                if (!is_array($value)) {
                    continue;
                }
                $monitorKey = (string) $key;
                $normalized[$monitorKey] = remoteaccessor_stream_normalize_preference($value);
            }
            $merged['monitors'] = $normalized;
        }
        return $merged;
    } catch (Throwable $exception) {
        error_log('RemoteAccessor: stream_load_configuration failed: ' . $exception->getMessage());
        return remoteaccessor_stream_configuration_defaults();
    }
}

function remoteaccessor_stream_save_configuration(string $applicationId, array $config): void
{
    $dir = remoteaccessor_stream_ensure_storage_dir($applicationId);
    $path = $dir . '/' . REMOTEACCESOR_STREAM_CONFIG_FILE;
    $payload = $config;
    $allowedLatencies = remoteaccessor_stream_allowed_latencies();
    $latency = isset($payload['latency_ms']) ? (int) $payload['latency_ms'] : 0;
    if (!array_key_exists($latency, $allowedLatencies)) {
        $latency = 0;
    }
    $payload['latency_ms'] = $latency;
    if (!isset($payload['monitors']) || !is_array($payload['monitors'])) {
        $payload['monitors'] = [];
    } else {
        $normalized = [];
        foreach ($payload['monitors'] as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            $normalized[(string) $key] = remoteaccessor_stream_normalize_preference($value);
        }
        $payload['monitors'] = $normalized;
    }
    file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
}

function remoteaccessor_stream_detect_resolution_key(array $config): ?string
{
    $width = isset($config['width']) ? (int) $config['width'] : null;
    $height = isset($config['height']) ? (int) $config['height'] : null;

    return remoteaccessor_stream_detect_resolution_key_from_values($width, $height);
}

function remoteaccessor_stream_detect_resolution_key_from_values(?int $width, ?int $height): ?string
{
    if (!$width || !$height) {
        return null;
    }

    foreach (remoteaccessor_stream_allowed_resolutions() as $key => $definition) {
        if ((int) $definition['width'] === $width && (int) $definition['height'] === $height) {
            return $key;
        }
    }

    return $width . 'x' . $height;
}

function remoteaccessor_stream_normalize_preference(array $data): array
{
    $width = isset($data['width']) ? (int) $data['width'] : 0;
    $height = isset($data['height']) ? (int) $data['height'] : 0;
    $fps = isset($data['fps']) ? (int) $data['fps'] : 0;
    $bitrate = isset($data['bitrate']) ? (string) $data['bitrate'] : '';
    $latencyRaw = $data['latency_ms'] ?? $data['latencyMs'] ?? $data['latency'] ?? null;
    if ($latencyRaw === null && isset($data['latencySeconds'])) {
        $latencyRaw = (int) $data['latencySeconds'] * 1000;
    }
    $latencyMs = (int) (is_numeric($latencyRaw) ? $latencyRaw : 0);
    if ($latencyMs < 0) {
        $latencyMs = 0;
    }
    $allowedLatencies = remoteaccessor_stream_allowed_latencies();
    if (!array_key_exists($latencyMs, $allowedLatencies)) {
        $latencyMs = 0;
    }

    return [
        'width' => $width > 0 ? $width : 0,
        'height' => $height > 0 ? $height : 0,
        'fps' => $fps > 0 ? $fps : 0,
        'bitrate' => $bitrate !== '' ? $bitrate : null,
        'resolution' => remoteaccessor_stream_detect_resolution_key_from_values($width, $height),
        'latency_ms' => $latencyMs,
    ];
}

function remoteaccessor_stream_configuration_monitor_map(array $config): array
{
    $monitors = [];
    $entries = $config['monitors'] ?? [];
    if (!is_array($entries)) {
        return $monitors;
    }

    foreach ($entries as $key => $value) {
        if (!is_array($value)) {
            continue;
        }
        $monitors[(string) $key] = remoteaccessor_stream_normalize_preference($value);
    }

    return $monitors;
}

function remoteaccessor_stream_ensure_preferences_table(PDO $pdo): void
{
    static $ensured = false;

    if ($ensured) {
        return;
    }

    $table = REMOTEACCESOR_STREAM_PREFERENCES_TABLE;
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS `{$table}` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `account_id` BIGINT UNSIGNED NOT NULL,
    `application_id` VARCHAR(191) NOT NULL,
    `monitor_id` INT NOT NULL DEFAULT 0,
    `resolution_key` VARCHAR(32) DEFAULT NULL,
    `width` INT NOT NULL DEFAULT 0,
    `height` INT NOT NULL DEFAULT 0,
    `fps` INT NOT NULL DEFAULT 0,
    `latency_ms` INT NOT NULL DEFAULT 0,
    `bitrate` VARCHAR(32) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_stream_pref_account` (`account_id`, `application_id`, `monitor_id`),
    KEY `idx_stream_pref_app_monitor` (`application_id`, `monitor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;

    $pdo->exec($sql);
    try {
        $columnStmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE 'latency_ms'");
        $columnStmt->execute();
        if ($columnStmt->fetchColumn() === false) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `latency_ms` INT NOT NULL DEFAULT 0 AFTER `fps`");
        }
    } catch (Throwable $exception) {
        error_log('RemoteAccessor: failed to ensure latency_ms column: ' . $exception->getMessage());
    }
    $ensured = true;
}

function remoteaccessor_stream_save_user_preference(
    PDO $pdo,
    int $accountId,
    string $applicationId,
    int $monitorId,
    array $preference
): void {
    remoteaccessor_stream_ensure_preferences_table($pdo);

    $table = REMOTEACCESOR_STREAM_PREFERENCES_TABLE;
    $sql = <<<SQL
INSERT INTO `{$table}` (account_id, application_id, monitor_id, resolution_key, width, height, fps, latency_ms, bitrate)
VALUES (:account_id, :application_id, :monitor_id, :resolution_key, :width, :height, :fps, :latency_ms, :bitrate)
ON DUPLICATE KEY UPDATE
    resolution_key = VALUES(resolution_key),
    width = VALUES(width),
    height = VALUES(height),
    fps = VALUES(fps),
    latency_ms = VALUES(latency_ms),
    bitrate = VALUES(bitrate),
    updated_at = CURRENT_TIMESTAMP
SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':account_id' => $accountId,
        ':application_id' => $applicationId,
        ':monitor_id' => $monitorId,
        ':resolution_key' => $preference['resolution'] ?? null,
        ':width' => (int) ($preference['width'] ?? 0),
        ':height' => (int) ($preference['height'] ?? 0),
        ':fps' => (int) ($preference['fps'] ?? 0),
        ':latency_ms' => (int) ($preference['latency_ms'] ?? 0),
        ':bitrate' => $preference['bitrate'] ?? null,
    ]);
}

function remoteaccessor_stream_fetch_user_preferences(PDO $pdo, int $accountId, string $applicationId): array
{
    remoteaccessor_stream_ensure_preferences_table($pdo);

    $table = REMOTEACCESOR_STREAM_PREFERENCES_TABLE;
    $stmt = $pdo->prepare(<<<SQL
SELECT monitor_id, resolution_key, width, height, fps, latency_ms, bitrate
FROM `{$table}`
WHERE account_id = :account_id AND application_id = :application_id
ORDER BY monitor_id ASC
SQL);
    $stmt->execute([
        ':account_id' => $accountId,
        ':application_id' => $applicationId,
    ]);

    $preferences = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $monitorId = (string) ($row['monitor_id'] ?? '0');
        $preferences[$monitorId] = [
            'resolution' => $row['resolution_key'] ?? remoteaccessor_stream_detect_resolution_key_from_values(
                isset($row['width']) ? (int) $row['width'] : null,
                isset($row['height']) ? (int) $row['height'] : null
            ),
            'width' => isset($row['width']) ? (int) $row['width'] : 0,
            'height' => isset($row['height']) ? (int) $row['height'] : 0,
            'fps' => isset($row['fps']) ? (int) $row['fps'] : 0,
            'bitrate' => isset($row['bitrate']) && $row['bitrate'] !== '' ? (string) $row['bitrate'] : null,
        ];
        $latency = isset($row['latency_ms']) ? max(0, (int) $row['latency_ms']) : 0;
        if (!array_key_exists($latency, remoteaccessor_stream_allowed_latencies())) {
            $latency = 0;
        }
        $preferences[$monitorId]['latency_ms'] = $latency;
    }

    return $preferences;
}

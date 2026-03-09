<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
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
$token = isset($payload['token']) ? trim((string) $payload['token']) : '';
$metrics = isset($payload['metrics']) && is_array($payload['metrics']) ? $payload['metrics'] : [];
$collectedAt = isset($payload['collected_at']) ? trim((string) $payload['collected_at']) : '';

if ($applicationId === '' || $token === '' || !$metrics) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych danych pomiarowych.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$agentStmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
$agentStmt->execute([':app' => $applicationId]);
$agent = $agentStmt->fetch(PDO::FETCH_ASSOC);

if (!$agent || !hash_equals((string) $agent['token'], $token)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'unauthorized',
    ], JSON_THROW_ON_ERROR);
    return;
}

$agentId = (int) $agent['id'];

$tableSql = "CREATE TABLE IF NOT EXISTS agent_performance_snapshots (
    id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    agent_id BIGINT(20) UNSIGNED NOT NULL,
    cpu_model VARCHAR(255) NULL,
    cpu_frequency_mhz INT NULL,
    cpu_threads INT NULL,
    cpu_cores INT NULL,
    cpu_tdp_w INT NULL,
    cpu_usage DECIMAL(6,2) NULL,
    cpu_temperature DECIMAL(6,2) NULL,
    gpu_model VARCHAR(255) NULL,
    gpu_frequency_mhz INT NULL,
    gpu_vram_mb INT NULL,
    gpu_usage DECIMAL(6,2) NULL,
    gpu_temperature DECIMAL(6,2) NULL,
    motherboard_model VARCHAR(255) NULL,
    motherboard_manufacturer VARCHAR(255) NULL,
    motherboard_version VARCHAR(255) NULL,
    motherboard_serial VARCHAR(255) NULL,
    motherboard_bios VARCHAR(255) NULL,
    motherboard_temperature DECIMAL(6,2) NULL,
    ram_type VARCHAR(64) NULL,
    ram_model VARCHAR(255) NULL,
    ram_modules INT NULL,
    ram_module_capacity_mb INT NULL,
    ram_total_mb INT NULL,
    ram_clock_mhz INT NULL,
    ram_is_ecc TINYINT(1) NULL,
    ram_cl VARCHAR(32) NULL,
    ram_usage DECIMAL(6,2) NULL,
    disk_count INT NULL,
    disk_usage DECIMAL(6,2) NULL,
    disks_json LONGTEXT NULL,
    monitor_count INT NULL,
    monitors_json LONGTEXT NULL,
    collected_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_agent_time(agent_id, collected_at),
    CONSTRAINT fk_agent_perf_agent
        FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";


try {
    $pdo->exec($tableSql);
    $pdo->exec('ALTER TABLE agent_performance_snapshots ADD COLUMN IF NOT EXISTS motherboard_manufacturer VARCHAR(255) NULL AFTER motherboard_model');
    $pdo->exec('ALTER TABLE agent_performance_snapshots ADD COLUMN IF NOT EXISTS motherboard_version VARCHAR(255) NULL AFTER motherboard_manufacturer');
    $pdo->exec('ALTER TABLE agent_performance_snapshots ADD COLUMN IF NOT EXISTS motherboard_serial VARCHAR(255) NULL AFTER motherboard_version');
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'table_creation_failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$numberOrNull = static function ($value): ?float {
    if ($value === null) {
        return null;
    }
    if (is_int($value) || is_float($value)) {
        return (float) $value;
    }
    if (is_string($value) && is_numeric(trim($value))) {
        return (float) $value;
    }

    return null;
};

$intOrNull = static function ($value): ?int {
    if ($value === null) {
        return null;
    }
    if (is_int($value) || is_float($value)) {
        return (int) round((float) $value);
    }
    if (is_string($value) && is_numeric(trim($value))) {
        return (int) round((float) $value);
    }

    return null;
};

$boolOrNull = static function ($value): ?int {
    if ($value === null) {
        return null;
    }
    if (is_bool($value)) {
        return $value ? 1 : 0;
    }
    if (is_numeric($value)) {
        return ((int) $value) !== 0 ? 1 : 0;
    }
    if (is_string($value)) {
        $normalized = strtolower(trim($value));
        if ($normalized === '') {
            return null;
        }
        if (in_array($normalized, ['true', 'yes', '1', 'tak', 'on', 'enabled'], true)) {
            return 1;
        }
        if (in_array($normalized, ['false', 'no', '0', 'nie', 'off', 'disabled'], true)) {
            return 0;
        }
    }

    return null;
};

$normalizeString = static function ($value): ?string {
    if ($value === null) {
        return null;
    }
    if (is_string($value)) {
        $value = trim($value);
    }
    if ($value === '' || $value === null) {
        return null;
    }
    if (is_scalar($value)) {
        $candidate = trim((string) $value);
        return $candidate === '' ? null : $candidate;
    }

    return null;
};

$disks = $metrics['disks'] ?? [];
$monitors = $metrics['displays'] ?? ($metrics['monitors'] ?? []);

$insert = $pdo->prepare('INSERT INTO agent_performance_snapshots (
    agent_id, cpu_model, cpu_frequency_mhz, cpu_threads, cpu_cores, cpu_tdp_w, cpu_usage, cpu_temperature,
    gpu_model, gpu_frequency_mhz, gpu_vram_mb, gpu_usage, gpu_temperature,
    motherboard_model, motherboard_manufacturer, motherboard_version, motherboard_serial, motherboard_bios, motherboard_temperature,
    ram_type, ram_model, ram_modules, ram_module_capacity_mb, ram_total_mb, ram_clock_mhz, ram_is_ecc, ram_cl, ram_usage,
    disk_count, disk_usage, disks_json, monitor_count, monitors_json, collected_at
) VALUES (
    :agent_id, :cpu_model, :cpu_frequency_mhz, :cpu_threads, :cpu_cores, :cpu_tdp_w, :cpu_usage, :cpu_temperature,
    :gpu_model, :gpu_frequency_mhz, :gpu_vram_mb, :gpu_usage, :gpu_temperature,
    :motherboard_model, :motherboard_manufacturer, :motherboard_version, :motherboard_serial, :motherboard_bios, :motherboard_temperature,
    :ram_type, :ram_model, :ram_modules, :ram_module_capacity_mb, :ram_total_mb, :ram_clock_mhz, :ram_is_ecc, :ram_cl, :ram_usage,
    :disk_count, :disk_usage, :disks_json, :monitor_count, :monitors_json, :collected_at
)');

try {
    $insert->execute([
        ':agent_id' => $agentId,
        ':cpu_model' => $normalizeString($metrics['cpu_model'] ?? null),
        ':cpu_frequency_mhz' => $intOrNull($metrics['cpu_frequency_mhz'] ?? ($metrics['cpu_mhz'] ?? null)),
        ':cpu_threads' => $intOrNull($metrics['cpu_threads'] ?? null),
        ':cpu_cores' => $intOrNull($metrics['cpu_cores'] ?? null),
        ':cpu_tdp_w' => $intOrNull($metrics['cpu_tdp_w'] ?? null),
        ':cpu_usage' => $numberOrNull($metrics['cpu_usage'] ?? null),
        ':cpu_temperature' => $numberOrNull($metrics['cpu_temperature'] ?? null),
        ':gpu_model' => $normalizeString($metrics['gpu_model'] ?? null),
        ':gpu_frequency_mhz' => $intOrNull($metrics['gpu_frequency_mhz'] ?? null),
        ':gpu_vram_mb' => $intOrNull($metrics['gpu_vram_mb'] ?? $metrics['gpu_vram_total_mb'] ?? null),
        ':gpu_usage' => $numberOrNull($metrics['gpu_usage'] ?? null),
        ':gpu_temperature' => $numberOrNull($metrics['gpu_temperature'] ?? null),
        ':motherboard_model' => $normalizeString($metrics['motherboard_model'] ?? null),
        ':motherboard_manufacturer' => $normalizeString($metrics['motherboard_manufacturer'] ?? null),
        ':motherboard_version' => $normalizeString($metrics['motherboard_version'] ?? null),
        ':motherboard_serial' => $normalizeString($metrics['motherboard_serial'] ?? null),
        ':motherboard_bios' => $normalizeString($metrics['motherboard_bios'] ?? null),
        ':motherboard_temperature' => $numberOrNull($metrics['motherboard_temperature'] ?? null),
        ':ram_type' => $normalizeString($metrics['ram_type'] ?? null),
        ':ram_model' => $normalizeString($metrics['ram_model'] ?? null),
        ':ram_modules' => $intOrNull($metrics['ram_modules'] ?? null),
        ':ram_module_capacity_mb' => $intOrNull($metrics['ram_module_capacity_mb'] ?? null),
        ':ram_total_mb' => $intOrNull($metrics['ram_total_mb'] ?? null),
        ':ram_clock_mhz' => $intOrNull($metrics['ram_clock_mhz'] ?? null),
        ':ram_is_ecc' => $boolOrNull($metrics['ram_is_ecc'] ?? null),
        ':ram_cl' => $normalizeString($metrics['ram_cl'] ?? null),
        ':ram_usage' => $numberOrNull($metrics['ram_usage'] ?? null),
        ':disk_count' => $intOrNull($metrics['disk_count'] ?? ($disks ? count($disks) : null)),
        ':disk_usage' => $numberOrNull($metrics['disk_usage'] ?? null),
        ':disks_json' => json_encode($disks, JSON_THROW_ON_ERROR),
        ':monitor_count' => $intOrNull($metrics['monitor_count'] ?? ($metrics['display_count'] ?? null)),
        ':monitors_json' => json_encode($monitors, JSON_THROW_ON_ERROR),
        ':collected_at' => $collectedAt !== '' ? $collectedAt : ($metrics['collected_at'] ?? gmdate('Y-m-d H:i:s')),
    ]);

    $pdo->prepare('UPDATE agents SET updated_at = NOW() WHERE id = :id')->execute([':id' => $agentId]);

    echo json_encode(['success' => true], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'storage_failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
}

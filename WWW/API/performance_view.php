<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

header('Content-Type: application/json; charset=utf-8');

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'missing_application_id',
    ], JSON_THROW_ON_ERROR);
    return;
}

$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];
if (!$isAdmin) {
    $allowedSet = array_flip(array_map('strval', $accessibleAgents));
    if (!isset($allowedSet[$applicationId])) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'forbidden',
        ], JSON_THROW_ON_ERROR);
        return;
    }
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

$computer = fetch_computer($pdo, $applicationId);
if (!$computer) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'not_found',
    ], JSON_THROW_ON_ERROR);
    return;
}

$agentId = resolve_agent_id($pdo, $applicationId);
if ($agentId === null) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'not_found',
    ], JSON_THROW_ON_ERROR);
    return;
}

$tableSql = "CREATE TABLE IF NOT EXISTS agent_performance_snapshots (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    agent_id INT NOT NULL,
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
    CONSTRAINT fk_agent_perf_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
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
        'error' => 'table_unavailable',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$latestSnapshot = null;
try {
    $stmt = $pdo->prepare('SELECT * FROM agent_performance_snapshots WHERE agent_id = :id ORDER BY collected_at DESC, id DESC LIMIT 1');
    $stmt->execute([':id' => $agentId]);
    $latestSnapshot = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $exception) {
    $latestSnapshot = null;
}

if ($latestSnapshot) {
    $latestSnapshot['disks'] = [];
    $latestSnapshot['monitors'] = [];
    try {
        $latestSnapshot['disks'] = json_decode((string) ($latestSnapshot['disks_json'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR) ?: [];
    } catch (Throwable) {
        $latestSnapshot['disks'] = [];
    }
    try {
        $latestSnapshot['monitors'] = json_decode((string) ($latestSnapshot['monitors_json'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR) ?: [];
    } catch (Throwable) {
        $latestSnapshot['monitors'] = [];
    }

    $allowedKeys = [
        'cpu_model', 'cpu_frequency_mhz', 'cpu_threads', 'cpu_cores', 'cpu_tdp_w', 'cpu_usage', 'cpu_temperature',
        'gpu_model', 'gpu_frequency_mhz', 'gpu_vram_mb', 'gpu_usage', 'gpu_temperature',
        'motherboard_model', 'motherboard_manufacturer', 'motherboard_version', 'motherboard_serial', 'motherboard_bios', 'motherboard_temperature',
        'ram_type', 'ram_model', 'ram_modules', 'ram_module_capacity_mb', 'ram_total_mb', 'ram_clock_mhz', 'ram_is_ecc', 'ram_cl', 'ram_usage',
        'disk_count', 'disk_usage', 'monitor_count', 'collected_at'
    ];

    $sanitized = [];
    foreach ($allowedKeys as $key) {
        if (array_key_exists($key, $latestSnapshot)) {
            $sanitized[$key] = $latestSnapshot[$key];
        }
    }
    $ints = ['cpu_frequency_mhz', 'cpu_threads', 'cpu_cores', 'cpu_tdp_w', 'gpu_frequency_mhz', 'gpu_vram_mb', 'ram_modules', 'ram_module_capacity_mb', 'ram_total_mb', 'ram_clock_mhz', 'ram_is_ecc', 'disk_count', 'monitor_count'];
    $floats = ['cpu_usage', 'cpu_temperature', 'gpu_usage', 'gpu_temperature', 'motherboard_temperature', 'ram_usage', 'disk_usage'];
    foreach ($ints as $field) {
        if (isset($sanitized[$field]) && is_numeric($sanitized[$field])) {
            $sanitized[$field] = (int) round((float) $sanitized[$field]);
        }
    }
    foreach ($floats as $field) {
        if (isset($sanitized[$field]) && is_numeric($sanitized[$field])) {
            $sanitized[$field] = (float) $sanitized[$field];
        }
    }
    $sanitized['disks'] = $latestSnapshot['disks'];
    $sanitized['monitors'] = $latestSnapshot['monitors'];
    $latestSnapshot = $sanitized;
}

$hardwareFallback = [
    'cpu_model' => $computer['cpu_name'] ?? $computer['cpu'] ?? null,
    'gpu_model' => $computer['gpu_name'] ?? $computer['gpu'] ?? null,
    'ram_total_mb' => isset($computer['ram_mb']) ? (int) $computer['ram_mb'] : null,
    'monitor_count' => $computer['monitor_count'] ?? null,
    'monitors' => $computer['monitors'] ?? [],
    'os_name' => $computer['os_name'] ?? null,
    'os_version' => $computer['os_version'] ?? null,
    'os_arch' => $computer['os_arch'] ?? null,
    'os' => $computer['os'] ?? null,
    'agent_version' => $computer['agent_version'] ?? null,
    'agent_is_admin' => $computer['agent_is_admin'] ?? null,
    'agent_autostart_enabled' => $computer['agent_autostart_enabled'] ?? null,
    'local_ip' => $computer['local_ip'] ?? null,
    'public_ip' => $computer['public_ip'] ?? null,
    'current_user' => $computer['current_user'] ?? null,
];

$status = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];

$response = [
    'success' => true,
    'computer' => [
        'application_id' => $computer['application_id'] ?? $applicationId,
        'name' => $computer['custom_display_name'] ?? ($computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer'),
        'display_name' => $computer['custom_display_name'] ?? null,
        'custom_display_name' => $computer['custom_display_name'] ?? null,
        'base_name' => $computer['computer_name'] ?? $computer['hostname'] ?? null,
        'hostname' => $computer['hostname'] ?? null,
        'os' => $computer['os'] ?? null,
        'os_name' => $computer['os_name'] ?? null,
        'os_version' => $computer['os_version'] ?? null,
        'os_arch' => $computer['os_arch'] ?? null,
        'agent_version' => $computer['agent_version'] ?? null,
        'agent_is_admin' => $computer['agent_is_admin'] ?? null,
        'agent_autostart_enabled' => $computer['agent_autostart_enabled'] ?? null,
        'local_ip' => $computer['local_ip'] ?? null,
        'public_ip' => $computer['public_ip'] ?? null,
        'current_user' => $computer['current_user'] ?? null,
        'status' => [
            'state' => $status['state'] ?? 'unknown',
            'label' => $status['label'] ?? 'Brak danych',
        ],
    ],
    'snapshot' => $latestSnapshot,
    'fallback' => $hardwareFallback,
    'refreshed_at' => gmdate('Y-m-d\TH:i:s\Z'),
];

echo json_encode($response, JSON_THROW_ON_ERROR);

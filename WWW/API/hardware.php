<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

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
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_json',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
$token = isset($payload['token']) ? trim((string) $payload['token']) : '';
$hardware = isset($payload['hardware']) && is_array($payload['hardware']) ? $payload['hardware'] : [];

if ($applicationId === '' || $token === '' || !$hardware) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych danych sprzętowych.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = systeminfo_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$stmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
$stmt->execute([':app' => $applicationId]);
$agent = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$agent || !hash_equals((string) $agent['token'], $token)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'unauthorized',
    ], JSON_THROW_ON_ERROR);
    return;
}

$agentId = (int) $agent['id'];

$computerName = isset($hardware['computer_name']) ? trim((string) $hardware['computer_name']) : null;
$hostname = isset($hardware['hostname']) ? trim((string) $hardware['hostname']) : null;

$timezone = isset($hardware['timezone']) ? trim((string) $hardware['timezone']) : '';
if ($timezone !== '') {
    try {
        new DateTimeZone($timezone);
    } catch (Throwable $e) {
        $timezone = '';
    }
}

$updateAgent = $pdo->prepare("UPDATE agents SET computer_name = COALESCE(NULLIF(:name, ''), computer_name), hostname = COALESCE(NULLIF(:hostname, ''), hostname), display_timezone = COALESCE(NULLIF(:timezone, ''), display_timezone), updated_at = NOW() WHERE id = :id");
$updateAgent->execute([
    ':name' => $computerName,
    ':hostname' => $hostname,
    ':timezone' => $timezone,
    ':id' => $agentId,
]);

$cpu = $hardware['cpu_model'] ?? $hardware['cpu'] ?? null;
$gpu = $hardware['gpu_model'] ?? $hardware['gpu'] ?? null;
$ramMb = $hardware['ram_mb'] ?? null;
$osName = $hardware['os_name'] ?? null;
$osVersion = $hardware['os_version'] ?? null;
$agentVersion = $hardware['agent_version'] ?? null;
$monitorCount = $hardware['monitor_count'] ?? null;
$monitors = $hardware['monitors'] ?? null;
$collectedAt = $hardware['collected_at'] ?? $payload['timestamp'] ?? gmdate('Y-m-d H:i:s');
$agentIsAdmin = filter_var($hardware['agent_is_admin'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
$agentAutostart = filter_var($hardware['agent_autostart_enabled'] ?? $hardware['agent_autostart'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

if (is_array($monitors) || is_object($monitors)) {
    try {
        $monitors = json_encode($monitors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        $monitors = null;
    }
} elseif (is_string($monitors)) {
    $monitors = trim($monitors);
    if ($monitors === '') {
        $monitors = null;
    }
} else {
    $monitors = null;
}

$monitorCountValue = null;
if (is_numeric($monitorCount)) {
    $monitorCountValue = (int) $monitorCount;
}

$ramValue = null;
if (is_numeric($ramMb)) {
    $ramValue = (float) $ramMb;
}

$insert = $pdo->prepare('INSERT INTO agent_hardware (agent_id, cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, monitor_count, monitors, collected_at, updated_at)
    VALUES (:agent_id, :cpu, :gpu, :ram, :os_name, :os_version, :agent_version, :monitor_count, :monitors, :collected_at, NOW())
    ON DUPLICATE KEY UPDATE
        cpu_model = VALUES(cpu_model),
        gpu_model = VALUES(gpu_model),
        ram_mb = VALUES(ram_mb),
        os_name = VALUES(os_name),
        os_version = VALUES(os_version),
        agent_version = VALUES(agent_version),
        agent_is_admin = VALUES(agent_is_admin),
        agent_autostart_enabled = VALUES(agent_autostart_enabled),
        monitor_count = VALUES(monitor_count),
        monitors = VALUES(monitors),
        collected_at = VALUES(collected_at),
        updated_at = NOW()');

$insert->execute([
    ':agent_id' => $agentId,
    ':cpu' => $cpu !== null ? (string) $cpu : null,
    ':gpu' => $gpu !== null ? (string) $gpu : null,
    ':ram' => $ramValue,
    ':os_name' => $osName !== null ? (string) $osName : null,
    ':os_version' => $osVersion !== null ? (string) $osVersion : null,
    ':agent_version' => $agentVersion !== null ? (string) $agentVersion : null,
    ':agent_is_admin' => $agentIsAdmin === null ? null : ($agentIsAdmin ? 1 : 0),
    ':agent_autostart_enabled' => $agentAutostart === null ? null : ($agentAutostart ? 1 : 0),
    ':monitor_count' => $monitorCountValue,
    ':monitors' => $monitors,
    ':collected_at' => $collectedAt ? (string) $collectedAt : null,
]);

echo json_encode([
    'success' => true,
], JSON_THROW_ON_ERROR);
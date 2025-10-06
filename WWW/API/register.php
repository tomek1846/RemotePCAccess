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

$local = isset($payload['local']) && is_array($payload['local']) ? $payload['local'] : [];
$ipinfo = isset($payload['ipinfo']) && is_array($payload['ipinfo']) ? $payload['ipinfo'] : [];

if (!$local) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak danych sprzętowych w rejestracji.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$computerName = isset($local['computer_name']) ? trim((string) $local['computer_name']) : 'Nieznany komputer';
$hostname = isset($local['hostname']) ? trim((string) $local['hostname']) : null;
$ipAddress = isset($ipinfo['ip']) ? trim((string) $ipinfo['ip']) : null;
$city = isset($ipinfo['city']) ? trim((string) $ipinfo['city']) : null;
$region = isset($ipinfo['region']) ? trim((string) $ipinfo['region']) : null;
$countryCode = isset($ipinfo['country']) ? strtoupper(trim((string) $ipinfo['country'])) : null;
$countryName = isset($ipinfo['country_name']) ? trim((string) $ipinfo['country_name']) : null;
$timezone = isset($ipinfo['timezone']) ? trim((string) $ipinfo['timezone']) : null;
if ((!$timezone || $timezone === '') && isset($local['timezone'])) {
    $candidate = trim((string) $local['timezone']);
    if ($candidate !== '') {
        try {
            new DateTimeZone($candidate);
            $timezone = $candidate;
        } catch (Throwable $e) {
            $timezone = $timezone ?: null;
        }
    }
} elseif ($timezone) {
    try {
        new DateTimeZone($timezone);
    } catch (Throwable $e) {
        $timezone = null;
    }
}
$loc = isset($ipinfo['loc']) ? trim((string) $ipinfo['loc']) : null;
$latitude = null;
$longitude = null;
if ($loc && str_contains($loc, ',')) {
    [$latRaw, $lngRaw] = array_map('trim', explode(',', $loc, 2));
    if ($latRaw !== '' && is_numeric($latRaw)) {
        $latitude = (float) $latRaw;
    }
    if ($lngRaw !== '' && is_numeric($lngRaw)) {
        $longitude = (float) $lngRaw;
    }
}

if ($latitude === null && isset($ipinfo['latitude']) && is_numeric($ipinfo['latitude'])) {
    $latitude = (float) $ipinfo['latitude'];
}
if ($longitude === null && isset($ipinfo['longitude']) && is_numeric($ipinfo['longitude'])) {
    $longitude = (float) $ipinfo['longitude'];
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

// 🔹 Wygeneruj unikalny 6-cyfrowy application_id
do {
    $applicationId = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM agents WHERE application_id = :id');
    $stmt->execute([':id' => $applicationId]);
    $exists = (bool) $stmt->fetchColumn();
} while ($exists);

// 🔹 Losowy 64-znakowy token
$token = bin2hex(random_bytes(32));

$cpu = $local['cpu_model'] ?? $local['cpu'] ?? null;
$gpu = $local['gpu_model'] ?? $local['gpu'] ?? null;
$ramMb = $local['ram_mb'] ?? null;
$osName = $local['os_name'] ?? null;
$osVersion = $local['os_version'] ?? null;
$agentVersion = $local['agent_version'] ?? null;
$monitorCount = $local['monitor_count'] ?? null;
$monitors = $local['monitors'] ?? null;
$collectedAt = $local['collected_at'] ?? gmdate('Y-m-d H:i:s');
$agentIsAdmin = filter_var($local['agent_is_admin'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
$agentAutostart = filter_var($local['agent_autostart_enabled'] ?? $local['agent_autostart'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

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

$pdo->beginTransaction();
try {
    $insertAgent = $pdo->prepare('INSERT INTO agents (application_id, token, computer_name, hostname, ip_address, city, region, country_code, country_name, latitude, longitude, display_timezone, created_at, updated_at)
        VALUES (:application_id, :token, :computer_name, :hostname, :ip, :city, :region, :country_code, :country_name, :latitude, :longitude, :timezone, NOW(), NOW())');
    $insertAgent->execute([
        ':application_id' => $applicationId,
        ':token' => $token,
        ':computer_name' => $computerName,
        ':hostname' => $hostname,
        ':ip' => $ipAddress,
        ':city' => $city,
        ':region' => $region,
        ':country_code' => $countryCode ?: null,
        ':country_name' => $countryName ?: null,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':timezone' => $timezone,
    ]);

    $agentId = (int) $pdo->lastInsertId();

    $insertHardware = $pdo->prepare('INSERT INTO agent_hardware (agent_id, cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, agent_is_admin, agent_autostart_enabled, monitor_count, monitors, collected_at, updated_at)
        VALUES (:agent_id, :cpu, :gpu, :ram, :os_name, :os_version, :agent_version, :agent_is_admin, :agent_autostart_enabled, :monitor_count, :monitors, :collected_at, NOW())');
    $insertHardware->execute([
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

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'registration_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

echo json_encode([
    'success' => true,
    'application_id' => $applicationId,
    'token' => $token,
], JSON_THROW_ON_ERROR);

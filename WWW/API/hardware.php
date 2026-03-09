<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/network.php';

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
    $pdo = remoteaccessor_pdo();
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

$normalizeBooleanFlag = static function ($value): ?bool {
    if ($value === null) {
        return null;
    }
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return ((int) $value) !== 0;
    }
    if (is_string($value)) {
        $normalized = trim($value);
        if ($normalized === '') {
            return null;
        }
        $lower = function_exists('mb_strtolower') ? mb_strtolower($normalized) : strtolower($normalized);
        if (in_array($lower, ['1', 'true', 'yes', 'tak', 'y', 'on', 'enabled'], true)) {
            return true;
        }
        if (in_array($lower, ['0', 'false', 'no', 'nie', 'n', 'off', 'disabled'], true)) {
            return false;
        }
    }

    return null;
};

$sanitizeString = static function ($value): ?string {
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
        if ($candidate === '') {
            return null;
        }
        $lower = function_exists('mb_strtolower') ? mb_strtolower($candidate) : strtolower($candidate);
        if (in_array($lower, ['unknown', 'nieznany', 'nieokreślono', 'n/a', 'none'], true)) {
            return null;
        }
        return $candidate;
    }
    return null;
};

$extractStringList = static function ($value) use ($sanitizeString): array {
    if ($value === null) {
        return [];
    }

    if (is_string($value)) {
        $decoded = null;
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $decoded = null;
        }
        if (is_array($decoded)) {
            $value = $decoded;
        } else {
            $value = preg_split('/[\r\n,;]+/', $value) ?: [];
        }
    }

    if (!is_array($value)) {
        return [];
    }

    $result = [];
    foreach ($value as $entry) {
        $sanitized = $sanitizeString($entry);
        if ($sanitized !== null && !in_array($sanitized, $result, true)) {
            $result[] = $sanitized;
        }
    }

    return $result;
};

$cpu = $hardware['cpu_model'] ?? $hardware['cpu'] ?? null;
$gpu = $hardware['gpu_model'] ?? $hardware['gpu'] ?? null;
$ramMb = $hardware['ram_mb'] ?? null;
$osName = $hardware['os_name'] ?? null;
$osVersion = $hardware['os_version'] ?? null;
$agentVersion = $hardware['agent_version'] ?? null;
$monitorCount = $hardware['monitor_count'] ?? null;
$monitors = $hardware['monitors'] ?? null;
$collectedAt = $hardware['collected_at'] ?? $payload['timestamp'] ?? gmdate('Y-m-d H:i:s');
$agentIsAdmin = $normalizeBooleanFlag($hardware['agent_is_admin'] ?? null);
$agentAutostart = $normalizeBooleanFlag($hardware['agent_autostart_enabled'] ?? $hardware['agent_autostart'] ?? null);
$gpsSupportedFlag = $normalizeBooleanFlag($hardware['gps_supported'] ?? null);
$gpsModuleName = $hardware['gps_module_name']
    ?? $hardware['gps_module']
    ?? $hardware['gps_device']
    ?? $hardware['gps_device_name']
    ?? null;

$gpsLocationPayload = $hardware['gps_location']
    ?? $hardware['gps']
    ?? $hardware['gps_location_json']
    ?? null;

if (!$gpsLocationPayload && (isset($hardware['gps_latitude']) || isset($hardware['gps_longitude']))) {
    $gpsLocationPayload = [
        'latitude' => $hardware['gps_latitude'] ?? null,
        'longitude' => $hardware['gps_longitude'] ?? null,
        'accuracy' => $hardware['gps_accuracy'] ?? $hardware['gps_accuracy_m'] ?? null,
        'captured_at' => $hardware['gps_captured_at'] ?? $hardware['gps_updated_at'] ?? null,
    ];
}

$gpsNormalized = normalize_incoming_gps_location($gpsLocationPayload, $payload['timestamp'] ?? null);

if ($gpsNormalized && $gpsModuleName === null && isset($gpsNormalized['module'])) {
    $gpsModuleName = $gpsNormalized['module'];
}

if ($gpsModuleName !== null) {
    $gpsModuleName = trim((string) $gpsModuleName);
    if ($gpsModuleName === '') {
        $gpsModuleName = null;
    }
}

$gpsLatitudeValue = $gpsNormalized['latitude'] ?? null;
$gpsLongitudeValue = $gpsNormalized['longitude'] ?? null;
$gpsAccuracyValue = $gpsNormalized['accuracy_m'] ?? null;
$gpsCapturedAtValue = $gpsNormalized['captured_at'] ?? null;
$gpsAltitudeValue = $gpsNormalized['altitude_m'] ?? null;
$gpsSpeedValue = $gpsNormalized['speed_mps'] ?? null;
$gpsProviderValue = $gpsNormalized['provider'] ?? null;

$localIp = $sanitizeString($hardware['local_ip'] ?? $hardware['primary_local_ip'] ?? null);
$localIpList = $extractStringList($hardware['local_ip_addresses'] ?? $hardware['local_ips'] ?? null);
if ($localIp === null && $localIpList) {
    $localIp = $localIpList[0];
}
$localIpsJson = null;
if ($localIpList) {
    try {
        $localIpsJson = json_encode($localIpList, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        $localIpsJson = null;
    }
}

$publicIp = $sanitizeString($hardware['public_ip'] ?? ($payload['public_ip'] ?? null));
$currentUser = $sanitizeString($hardware['current_user'] ?? null);
$localUsers = $extractStringList($hardware['local_users'] ?? $hardware['users'] ?? null);
$localUsersJson = null;
if ($localUsers) {
    try {
        $localUsersJson = json_encode($localUsers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        $localUsersJson = null;
    }
}

$localMacs = network_normalize_mac_list($hardware['local_mac_addresses'] ?? $hardware['mac_addresses'] ?? null);
$localMacsJson = null;
if ($localMacs) {
    try {
        $localMacsJson = json_encode($localMacs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        $localMacsJson = null;
    }
}

if ($publicIp !== null) {
    try {
        $updateIp = $pdo->prepare('UPDATE agents SET ip_address = :ip, updated_at = NOW() WHERE id = :id');
        $updateIp->execute([
            ':ip' => $publicIp,
            ':id' => $agentId,
        ]);
    } catch (Throwable) {
        /* ignore ip update failures */
    }
}

$gpsJson = null;
if ($gpsNormalized) {
    try {
        $gpsJson = json_encode($gpsNormalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        $gpsJson = null;
    }
}

$gpsUpdatedAtValue = $gpsCapturedAtValue ?? ($payload['timestamp'] ?? gmdate('Y-m-d H:i:s'));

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

/** @var callable(Throwable): bool $shouldFallbackWithoutGps */
$shouldFallbackWithoutGps = static function (Throwable $exception): bool {
    if (!$exception instanceof PDOException) {
        return false;
    }
    $code = $exception->getCode();
    if ($code === '42S22') {
        return true;
    }
    $message = $exception->getMessage();
    return is_string($message) && stripos($message, 'gps_supported') !== false;
};

$hardwareParams = [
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
    ':gps_module_name' => $gpsModuleName,
    ':gps_location_json' => $gpsJson,
    ':gps_latitude' => $gpsLatitudeValue !== null ? (float) $gpsLatitudeValue : null,
    ':gps_longitude' => $gpsLongitudeValue !== null ? (float) $gpsLongitudeValue : null,
    ':gps_accuracy_m' => $gpsAccuracyValue !== null ? (float) $gpsAccuracyValue : null,
    ':gps_captured_at' => $gpsCapturedAtValue,
    ':gps_updated_at' => $gpsUpdatedAtValue,
    ':collected_at' => $collectedAt ? (string) $collectedAt : null,
    ':local_ip' => $localIp,
    ':local_ips_json' => $localIpsJson,
    ':public_ip' => $publicIp,
    ':current_user' => $currentUser,
    ':local_users_json' => $localUsersJson,
    ':local_mac_addresses_json' => $localMacsJson,
];

$hardwareParamsWithGps = $hardwareParams;
$hardwareParamsWithGps[':gps_supported'] = $gpsSupportedFlag === null ? null : ($gpsSupportedFlag ? 1 : 0);

$insertSqlWithGps = <<<SQL
INSERT INTO agent_hardware (agent_id, cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, agent_is_admin, agent_autostart_enabled, monitor_count, monitors, gps_module_name, gps_location_json, gps_latitude, gps_longitude, gps_accuracy_m, gps_captured_at, gps_updated_at, collected_at, local_ip, local_ips_json, public_ip, current_user, local_users_json, local_mac_addresses_json, updated_at, gps_supported)
    VALUES (:agent_id, :cpu, :gpu, :ram, :os_name, :os_version, :agent_version, :agent_is_admin, :agent_autostart_enabled, :monitor_count, :monitors, :gps_module_name, :gps_location_json, :gps_latitude, :gps_longitude, :gps_accuracy_m, :gps_captured_at, :gps_updated_at, :collected_at, :local_ip, :local_ips_json, :public_ip, :current_user, :local_users_json, :local_mac_addresses_json, NOW(), :gps_supported)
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
        gps_module_name = COALESCE(VALUES(gps_module_name), gps_module_name),
        gps_location_json = COALESCE(VALUES(gps_location_json), gps_location_json),
        gps_latitude = COALESCE(VALUES(gps_latitude), gps_latitude),
        gps_longitude = COALESCE(VALUES(gps_longitude), gps_longitude),
        gps_accuracy_m = COALESCE(VALUES(gps_accuracy_m), gps_accuracy_m),
        gps_captured_at = COALESCE(VALUES(gps_captured_at), gps_captured_at),
        gps_updated_at = COALESCE(VALUES(gps_updated_at), gps_updated_at),
        gps_supported = VALUES(gps_supported),
        collected_at = VALUES(collected_at),
        local_ip = VALUES(local_ip),
        local_ips_json = COALESCE(VALUES(local_ips_json), local_ips_json),
        public_ip = COALESCE(VALUES(public_ip), public_ip),
        current_user = COALESCE(VALUES(current_user), current_user),
        local_users_json = COALESCE(VALUES(local_users_json), local_users_json),
        local_mac_addresses_json = COALESCE(VALUES(local_mac_addresses_json), local_mac_addresses_json),
        updated_at = NOW()
SQL;

try {
    $insert = $pdo->prepare($insertSqlWithGps);
    $insert->execute($hardwareParamsWithGps);
} catch (Throwable $exception) {
    if (!$shouldFallbackWithoutGps($exception)) {
        throw $exception;
    }

    $fallbackSql = <<<SQL
INSERT INTO agent_hardware (agent_id, cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, agent_is_admin, agent_autostart_enabled, monitor_count, monitors, gps_module_name, gps_location_json, gps_latitude, gps_longitude, gps_accuracy_m, gps_captured_at, gps_updated_at, collected_at, local_ip, local_ips_json, public_ip, current_user, local_users_json, local_mac_addresses_json, updated_at)
    VALUES (:agent_id, :cpu, :gpu, :ram, :os_name, :os_version, :agent_version, :agent_is_admin, :agent_autostart_enabled, :monitor_count, :monitors, :gps_module_name, :gps_location_json, :gps_latitude, :gps_longitude, :gps_accuracy_m, :gps_captured_at, :gps_updated_at, :collected_at, :local_ip, :local_ips_json, :public_ip, :current_user, :local_users_json, :local_mac_addresses_json, NOW())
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
        gps_module_name = COALESCE(VALUES(gps_module_name), gps_module_name),
        gps_location_json = COALESCE(VALUES(gps_location_json), gps_location_json),
        gps_latitude = COALESCE(VALUES(gps_latitude), gps_latitude),
        gps_longitude = COALESCE(VALUES(gps_longitude), gps_longitude),
        gps_accuracy_m = COALESCE(VALUES(gps_accuracy_m), gps_accuracy_m),
        gps_captured_at = COALESCE(VALUES(gps_captured_at), gps_captured_at),
        gps_updated_at = COALESCE(VALUES(gps_updated_at), gps_updated_at),
        collected_at = VALUES(collected_at),
        local_ip = VALUES(local_ip),
        local_ips_json = COALESCE(VALUES(local_ips_json), local_ips_json),
        public_ip = COALESCE(VALUES(public_ip), public_ip),
        current_user = COALESCE(VALUES(current_user), current_user),
        local_users_json = COALESCE(VALUES(local_users_json), local_users_json),
        local_mac_addresses_json = COALESCE(VALUES(local_mac_addresses_json), local_mac_addresses_json),
        updated_at = NOW()
SQL;
    $insert = $pdo->prepare($fallbackSql);
    $insert->execute($hardwareParams);
}

if ($gpsNormalized) {
    try {
        $insertGps = $pdo->prepare('INSERT INTO agent_gps_locations (agent_id, latitude, longitude, accuracy_m, altitude_m, speed_mps, provider, module_name, captured_at, raw_payload, created_at)'
            . ' VALUES (:agent_id, :latitude, :longitude, :accuracy, :altitude, :speed, :provider, :module, :captured_at, :raw_payload, NOW())');
        $insertGps->execute([
            ':agent_id' => $agentId,
            ':latitude' => $gpsLatitudeValue !== null ? (float) $gpsLatitudeValue : null,
            ':longitude' => $gpsLongitudeValue !== null ? (float) $gpsLongitudeValue : null,
            ':accuracy' => $gpsAccuracyValue !== null ? (float) $gpsAccuracyValue : null,
            ':altitude' => $gpsAltitudeValue !== null ? (float) $gpsAltitudeValue : null,
            ':speed' => $gpsSpeedValue !== null ? (float) $gpsSpeedValue : null,
            ':provider' => $gpsProviderValue !== null ? (string) $gpsProviderValue : null,
            ':module' => $gpsModuleName,
            ':captured_at' => $gpsCapturedAtValue ?? gmdate('Y-m-d H:i:s'),
            ':raw_payload' => $gpsJson,
        ]);
    } catch (Throwable $e) {
        /* GPS table missing – ignore. */
    }
}

echo json_encode([
    'success' => true,
], JSON_THROW_ON_ERROR);
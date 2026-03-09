<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';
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
$ipAddressRaw = isset($ipinfo['ip']) ? trim((string) $ipinfo['ip']) : null;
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

/* 🔹 Wygeneruj unikalny 6-cyfrowy application_id */
do {
    $applicationId = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM agents WHERE application_id = :id');
    $stmt->execute([':id' => $applicationId]);
    $exists = (bool) $stmt->fetchColumn();
} while ($exists);

/* 🔹 Losowy 64-znakowy token */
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

$agentIsAdmin = $normalizeBooleanFlag($local['agent_is_admin'] ?? null);
$agentAutostart = $normalizeBooleanFlag($local['agent_autostart_enabled'] ?? $local['agent_autostart'] ?? null);
$gpsSupportedFlag = $normalizeBooleanFlag($local['gps_supported'] ?? null);

$gpsModuleName = $local['gps_module_name']
    ?? $local['gps_module']
    ?? $local['gps_device']
    ?? $local['gps_device_name']
    ?? null;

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
        $string = trim((string) $value);
        if ($string === '') {
            return null;
        }
        $lower = function_exists('mb_strtolower') ? mb_strtolower($string) : strtolower($string);
        if (in_array($lower, ['unknown', 'nieznany', 'nieokreślono', 'n/a', 'none'], true)) {
            return null;
        }
        return $string;
    }
    return null;
};

$ipAddress = $sanitizeString($ipAddressRaw);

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

$localIp = $sanitizeString($local['local_ip'] ?? $local['primary_local_ip'] ?? null);
$localIpList = $extractStringList($local['local_ip_addresses'] ?? $local['local_ips'] ?? null);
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

$publicIp = $sanitizeString($local['public_ip'] ?? $ipAddress ?? $ipAddressRaw ?? null);

$currentUser = $sanitizeString($local['current_user'] ?? null);
$localUsers = $extractStringList($local['local_users'] ?? $local['users'] ?? null);
$localUsersJson = null;
if ($localUsers) {
    try {
        $localUsersJson = json_encode($localUsers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        $localUsersJson = null;
    }
}

$localMacs = network_normalize_mac_list($local['local_mac_addresses'] ?? $local['mac_addresses'] ?? null);
$localMacsJson = null;
if ($localMacs) {
    try {
        $localMacsJson = json_encode($localMacs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        $localMacsJson = null;
    }
}

$storedPublicIp = $publicIp ?? $ipAddress;

$gpsLocationPayload = $local['gps_location']
    ?? $local['gps']
    ?? $local['gps_location_json']
    ?? null;

if (!$gpsLocationPayload && (isset($local['gps_latitude']) || isset($local['gps_longitude']))) {
    $gpsLocationPayload = [
        'latitude' => $local['gps_latitude'] ?? null,
        'longitude' => $local['gps_longitude'] ?? null,
        'accuracy' => $local['gps_accuracy'] ?? $local['gps_accuracy_m'] ?? null,
        'captured_at' => $local['gps_captured_at'] ?? $local['gps_updated_at'] ?? null,
    ];
}

$gpsNormalized = normalize_incoming_gps_location($gpsLocationPayload, $local['collected_at'] ?? null);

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

$gpsJson = null;
if ($gpsNormalized) {
    try {
        $gpsJson = json_encode($gpsNormalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        $gpsJson = null;
    }
}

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

$pdo->beginTransaction();
try {
    $insertAgent = $pdo->prepare('INSERT INTO agents (application_id, token, computer_name, hostname, ip_address, city, region, country_code, country_name, latitude, longitude, display_timezone, created_at, updated_at)
        VALUES (:application_id, :token, :computer_name, :hostname, :ip, :city, :region, :country_code, :country_name, :latitude, :longitude, :timezone, NOW(), NOW())');
    $insertAgent->execute([
        ':application_id' => $applicationId,
        ':token' => $token,
        ':computer_name' => $computerName,
        ':hostname' => $hostname,
        ':ip' => $storedPublicIp,
        ':city' => $city,
        ':region' => $region,
        ':country_code' => $countryCode ?: null,
        ':country_name' => $countryName ?: null,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':timezone' => $timezone,
    ]);

    $agentId = (int) $pdo->lastInsertId();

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
        ':gps_updated_at' => $gpsCapturedAtValue ?? $collectedAt,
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

    $insertHardwareSqlWithGps = <<<SQL
INSERT INTO agent_hardware (`agent_id`, `cpu_model`, `gpu_model`, `ram_mb`, `os_name`, `os_version`, `agent_version`, `agent_is_admin`, `agent_autostart_enabled`, `monitor_count`, `monitors`, `gps_module_name`, `gps_location_json`, `gps_latitude`, `gps_longitude`, `gps_accuracy_m`, `gps_captured_at`, `gps_updated_at`, `collected_at`, `local_ip`, `local_ips_json`, `public_ip`, `current_user`, `local_users_json`, `local_mac_addresses_json`, `updated_at`, `gps_supported`)
    VALUES (:agent_id, :cpu, :gpu, :ram, :os_name, :os_version, :agent_version, :agent_is_admin, :agent_autostart_enabled, :monitor_count, :monitors, :gps_module_name, :gps_location_json, :gps_latitude, :gps_longitude, :gps_accuracy_m, :gps_captured_at, :gps_updated_at, :collected_at, :local_ip, :local_ips_json, :public_ip, :current_user, :local_users_json, :local_mac_addresses_json, NOW(), :gps_supported)
    ON DUPLICATE KEY UPDATE
        `cpu_model` = VALUES(`cpu_model`),
        `gpu_model` = VALUES(`gpu_model`),
        `ram_mb` = VALUES(`ram_mb`),
        `os_name` = VALUES(`os_name`),
        `os_version` = VALUES(`os_version`),
        `agent_version` = VALUES(`agent_version`),
        `agent_is_admin` = VALUES(`agent_is_admin`),
        `agent_autostart_enabled` = VALUES(`agent_autostart_enabled`),
        `monitor_count` = VALUES(`monitor_count`),
        `monitors` = VALUES(`monitors`),
        `gps_module_name` = COALESCE(VALUES(`gps_module_name`), `gps_module_name`),
        `gps_location_json` = COALESCE(VALUES(`gps_location_json`), `gps_location_json`),
        `gps_latitude` = COALESCE(VALUES(`gps_latitude`), `gps_latitude`),
        `gps_longitude` = COALESCE(VALUES(`gps_longitude`), `gps_longitude`),
        `gps_accuracy_m` = COALESCE(VALUES(`gps_accuracy_m`), `gps_accuracy_m`),
        `gps_captured_at` = COALESCE(VALUES(`gps_captured_at`), `gps_captured_at`),
        `gps_updated_at` = COALESCE(VALUES(`gps_updated_at`), `gps_updated_at`),
        `gps_supported` = VALUES(`gps_supported`),
        `collected_at` = VALUES(`collected_at`),
        `local_ip` = VALUES(`local_ip`),
        `local_ips_json` = COALESCE(VALUES(`local_ips_json`), `local_ips_json`),
        `public_ip` = COALESCE(VALUES(`public_ip`), `public_ip`),
        `current_user` = COALESCE(VALUES(`current_user`), `current_user`),
        `local_users_json` = COALESCE(VALUES(`local_users_json`), `local_users_json`),
        `local_mac_addresses_json` = COALESCE(VALUES(`local_mac_addresses_json`), `local_mac_addresses_json`),
        `updated_at` = NOW()
SQL;

    try {
        $insertHardware = $pdo->prepare($insertHardwareSqlWithGps);
        $insertHardware->execute($hardwareParamsWithGps);
    } catch (Throwable $exception) {
        if (!$shouldFallbackWithoutGps($exception)) {
            throw $exception;
        }

        $fallbackSql = <<<SQL
INSERT INTO agent_hardware (`agent_id`, `cpu_model`, `gpu_model`, `ram_mb`, `os_name`, `os_version`, `agent_version`, `agent_is_admin`, `agent_autostart_enabled`, `monitor_count`, `monitors`, `gps_module_name`, `gps_location_json`, `gps_latitude`, `gps_longitude`, `gps_accuracy_m`, `gps_captured_at`, `gps_updated_at`, `collected_at`, `local_ip`, `local_ips_json`, `public_ip`, `current_user`, `local_users_json`, `local_mac_addresses_json`, `updated_at`)
    VALUES (:agent_id, :cpu, :gpu, :ram, :os_name, :os_version, :agent_version, :agent_is_admin, :agent_autostart_enabled, :monitor_count, :monitors, :gps_module_name, :gps_location_json, :gps_latitude, :gps_longitude, :gps_accuracy_m, :gps_captured_at, :gps_updated_at, :collected_at, :local_ip, :local_ips_json, :public_ip, :current_user, :local_users_json, :local_mac_addresses_json, NOW())
    ON DUPLICATE KEY UPDATE
        `cpu_model` = VALUES(`cpu_model`),
        `gpu_model` = VALUES(`gpu_model`),
        `ram_mb` = VALUES(`ram_mb`),
        `os_name` = VALUES(`os_name`),
        `os_version` = VALUES(`os_version`),
        `agent_version` = VALUES(`agent_version`),
        `agent_is_admin` = VALUES(`agent_is_admin`),
        `agent_autostart_enabled` = VALUES(`agent_autostart_enabled`),
        `monitor_count` = VALUES(`monitor_count`),
        `monitors` = VALUES(`monitors`),
        `gps_module_name` = COALESCE(VALUES(`gps_module_name`), `gps_module_name`),
        `gps_location_json` = COALESCE(VALUES(`gps_location_json`), `gps_location_json`),
        `gps_latitude` = COALESCE(VALUES(`gps_latitude`), `gps_latitude`),
        `gps_longitude` = COALESCE(VALUES(`gps_longitude`), `gps_longitude`),
        `gps_accuracy_m` = COALESCE(VALUES(`gps_accuracy_m`), `gps_accuracy_m`),
        `gps_captured_at` = COALESCE(VALUES(`gps_captured_at`), `gps_captured_at`),
        `gps_updated_at` = COALESCE(VALUES(`gps_updated_at`), `gps_updated_at`),
        `collected_at` = VALUES(`collected_at`),
        `local_ip` = VALUES(`local_ip`),
        `local_ips_json` = COALESCE(VALUES(`local_ips_json`), `local_ips_json`),
        `public_ip` = COALESCE(VALUES(`public_ip`), `public_ip`),
        `current_user` = COALESCE(VALUES(`current_user`), `current_user`),
        `local_users_json` = COALESCE(VALUES(`local_users_json`), `local_users_json`),
        `local_mac_addresses_json` = COALESCE(VALUES(`local_mac_addresses_json`), `local_mac_addresses_json`),
        `updated_at` = NOW()
SQL;

        $insertHardware = $pdo->prepare($fallbackSql);
        $insertHardware->execute($hardwareParams);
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
                ':captured_at' => $gpsCapturedAtValue ?? $collectedAt,
                ':raw_payload' => $gpsJson,
            ]);
        } catch (Throwable $e) {
            /* GPS table missing – ignore. */
        }
    }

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

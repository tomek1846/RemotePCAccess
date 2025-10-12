<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';

/**
 * Resolve agent database row by application identifier.
 */
function fetch_agent_row(PDO $pdo, string $applicationId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM agents WHERE application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ? normalize_array_keys_lower($row) : null;
}

/**
 * Resolve internal agent identifier.
 */
function resolve_agent_id(PDO $pdo, string $applicationId): ?int
{
    $agent = fetch_agent_row($pdo, $applicationId);
    if (!$agent) {
        return null;
    }

    return isset($agent['id']) ? (int) $agent['id'] : null;
}

function apply_hardware_data(array &$computer, array $hardware): void
{
    $normalize = static function ($value): ?string {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);
        if ($string === '') {
            return null;
        }

        $lower = function_exists('mb_strtolower') ? mb_strtolower($string) : strtolower($string);
        if (in_array($lower, ['unknown', 'nieznany', 'nieokreślono', 'brak', 'n/a', 'null'], true)) {
            return 'Nieokreślono';
        }

        return $string;
    };

        $normalizeBool = static function ($value): ?bool {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            $lower = function_exists('mb_strtolower') ? mb_strtolower($trimmed) : strtolower($trimmed);
            if (in_array($lower, ['1', 'true', 'yes', 'tak', 'y', 'enabled', 'on'], true)) {
                return true;
            }
            if (in_array($lower, ['0', 'false', 'no', 'nie', 'n', 'disabled', 'off'], true)) {
                return false;
            }
        }

        return null;
    };

    $cpu = $normalize($hardware['cpu_model']
        ?? $hardware['cpu_name']
        ?? $hardware['cpu']
        ?? $hardware['processor']
        ?? null);
    if ($cpu !== null) {
        $computer['cpu_name'] = $cpu;
    }

    $gpu = $normalize($hardware['gpu_model']
        ?? $hardware['gpu_name']
        ?? $hardware['gpu']
        ?? null);
    if ($gpu !== null) {
        $computer['gpu_name'] = $gpu;
    }

    if (isset($hardware['ram_mb']) && $hardware['ram_mb'] !== null && $hardware['ram_mb'] !== '') {
        $computer['ram_mb'] = (float) $hardware['ram_mb'];
    }

    $osName = $normalize($hardware['os_name'] ?? null);
    $osVersion = $normalize($hardware['os_version'] ?? $hardware['os_build'] ?? null);
    if ($osName !== null) {
        $computer['os_name'] = $osName;
    }
    if ($osVersion !== null) {
        $computer['os_version'] = $osVersion;
    }
    if ($osName !== null || $osVersion !== null) {
        $parts = array_filter([$osName, $osVersion], static function ($part) {
            if ($part === null) {
                return false;
            }
            $normalized = function_exists('mb_strtolower') ? mb_strtolower((string) $part) : strtolower((string) $part);
            return $normalized !== 'nieokreślono';
        });
        $computer['os'] = $parts ? implode(' ', $parts) : 'Nieokreślono';
    }

    $agentVersion = $normalize($hardware['agent_version'] ?? null);
    if ($agentVersion !== null) {
        $computer['agent_version'] = $agentVersion;
    }

    $isAdmin = $normalizeBool($hardware['agent_is_admin'] ?? $hardware['is_admin'] ?? null);
    if ($isAdmin !== null) {
        $computer['agent_is_admin'] = $isAdmin;
    }

    $autostart = $normalizeBool($hardware['agent_autostart_enabled'] ?? $hardware['agent_autostart'] ?? null);
    if ($autostart !== null) {
        $computer['agent_autostart_enabled'] = $autostart;
    }

    $gpsSupported = $normalizeBool($hardware['gps_supported'] ?? null);
    if ($gpsSupported !== null) {
        $computer['gps_supported'] = $gpsSupported;
    }

    if (isset($hardware['monitor_count']) && $hardware['monitor_count'] !== null && $hardware['monitor_count'] !== '') {
            $computer['monitor_count'] = (int) $hardware['monitor_count'];
        }

        if (isset($hardware['monitors'])) {
            $computer['monitors'] = normalize_monitor_payload($hardware['monitors']);
        }

    if (!empty($hardware['collected_at'])) {
        $computer['hardware_collected_at'] = $hardware['collected_at'];
    }

    $gpsModule = $hardware['gps_module_name']
        ?? $hardware['gps_module']
        ?? $hardware['gps_device']
        ?? $hardware['gps_device_name']
        ?? null;
    if ($gpsModule !== null && trim((string) $gpsModule) !== '') {
        $computer['gps_module_name'] = trim((string) $gpsModule);
    }

    $gpsLocationPayload = $hardware['gps_location']
        ?? $hardware['gps_location_json']
        ?? null;

    if (!empty($gpsLocationPayload) && empty($computer['gps_location'])) {
        $computer['gps_location'] = $gpsLocationPayload;
    }

    if (!empty($gpsLocationPayload) && !array_key_exists('gps_supported', $computer)) {
        $computer['gps_supported'] = true;
    }
}

function normalize_monitor_payload($monitors): array
{
    if (is_string($monitors)) {
        try {
            $decoded = json_decode($monitors, true, 512, JSON_THROW_ON_ERROR);
            $monitors = is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            $monitors = [];
        }
    }

    if (!is_array($monitors)) {
        return [];
    }

    $result = [];
    foreach ($monitors as $monitor) {
        if (is_array($monitor)) {
            $label = trim((string) ($monitor['label'] ?? $monitor['name'] ?? ''));
            if ($label === '') {
                continue;
            }
            $entry = ['label' => $label];
            if (!empty($monitor['resolution'])) {
                $entry['resolution'] = trim((string) $monitor['resolution']);
            }
            if (!empty($monitor['size'])) {
                $entry['size'] = trim((string) $monitor['size']);
            }
            if (!empty($monitor['serial'])) {
                $entry['serial'] = trim((string) $monitor['serial']);
            }
            $result[] = $entry;
            continue;
        }

        if (is_string($monitor)) {
            $label = trim($monitor);
            if ($label !== '') {
                $result[] = ['label' => $label];
            }
        }
    }

    return $result;
}

function hydrate_location(array &$computer): void
{
    $latitude = $computer['latitude'] ?? null;
    $longitude = $computer['longitude'] ?? null;

    if ((!$latitude || !$longitude) && !empty($computer['loc'])) {
        [$lat, $lng] = explode_loc($computer['loc']);
        $latitude = $latitude ?: $lat;
        $longitude = $longitude ?: $lng;
    }

    $computer['latitude'] = $latitude ? (string) $latitude : null;
    $computer['longitude'] = $longitude ? (string) $longitude : null;
}

function fetch_latest_gps_location(PDO $pdo, int $agentId): ?array
{
    try {
        $stmt = $pdo->prepare('SELECT * FROM agent_gps_locations WHERE agent_id = :id ORDER BY captured_at DESC LIMIT 1');
        $stmt->execute([':id' => $agentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return normalize_array_keys_lower($row);
    } catch (Throwable) {
        return null;
    }
}

function normalize_gps_location($input, ?string $preferredTimezone = null): ?array
{
    if ($input === null) {
        return null;
    }

    if (is_string($input)) {
        $input = trim($input);
        if ($input === '') {
            return null;
        }
        try {
            $decoded = json_decode($input, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $input = $decoded;
            }
        } catch (Throwable) {
            return null;
        }
    }

    if (!is_array($input)) {
        return null;
    }

    $data = normalize_array_keys_lower($input);
    $latitude = $data['latitude'] ?? $data['lat'] ?? null;
    $longitude = $data['longitude'] ?? $data['lon'] ?? $data['lng'] ?? null;

    $latitude = $latitude !== null ? trim((string) $latitude) : null;
    $longitude = $longitude !== null ? trim((string) $longitude) : null;

    if ($latitude === null || $latitude === '' || $longitude === null || $longitude === '') {
        return null;
    }

    $city = isset($data['city']) ? trim((string) $data['city']) : '';
    $region = isset($data['region']) ? trim((string) $data['region']) : '';
    $country = isset($data['country']) && $data['country'] !== ''
        ? trim((string) $data['country'])
        : (isset($data['country_name']) ? trim((string) $data['country_name']) : '');

    $label = isset($data['label']) ? trim((string) $data['label']) : '';
    if ($label === '') {
        $parts = array_filter([$city ?: null, $region ?: null, $country ?: null]);
        $label = $parts ? implode(', ', $parts) : '';
    }

    $accuracyRaw = $data['accuracy']
        ?? $data['accuracy_m']
        ?? $data['accuracy_meters']
        ?? $data['precision']
        ?? $data['horizontal_accuracy']
        ?? null;
    $accuracy = null;
    if ($accuracyRaw !== null) {
        if (is_numeric($accuracyRaw)) {
            $accuracy = (float) $accuracyRaw;
        } elseif (is_string($accuracyRaw)) {
            $normalized = preg_replace('/[^0-9.,\-]/', '', $accuracyRaw);
            if ($normalized !== null && $normalized !== '') {
                $normalized = str_replace(',', '.', $normalized);
                if (is_numeric($normalized)) {
                    $accuracy = (float) $normalized;
                }
            }
        }
    }

    $capturedRaw = $data['captured_at']
        ?? $data['updated_at']
        ?? $data['timestamp']
        ?? $data['recorded_at']
        ?? $data['created_at']
        ?? null;
    $capturedAt = $capturedRaw ? parse_datetime((string) $capturedRaw) : null;
    $capturedIso = $capturedAt ? $capturedAt->format(DATE_ATOM) : null;
    $capturedLocal = $capturedAt ? format_datetime($capturedAt, $preferredTimezone) : null;

    $module = isset($data['module']) ? trim((string) $data['module']) : '';
    if ($module === '' && isset($data['module_name'])) {
        $module = trim((string) $data['module_name']);
    }
    if ($module === '' && isset($data['device'])) {
        $module = trim((string) $data['device']);
    }
    if ($module === '' && isset($data['device_name'])) {
        $module = trim((string) $data['device_name']);
    }

    $provider = isset($data['provider']) ? trim((string) $data['provider']) : '';
    if ($provider === '' && isset($data['source'])) {
        $provider = trim((string) $data['source']);
    }

    $altitude = $data['altitude'] ?? $data['alt'] ?? null;
    $speed = $data['speed'] ?? null;

    return array_filter([
        'label' => $label !== '' ? $label : null,
        'city' => $city !== '' ? $city : null,
        'region' => $region !== '' ? $region : null,
        'country' => $country !== '' ? $country : null,
        'country_code' => isset($data['country_code']) && $data['country_code'] !== '' ? (string) $data['country_code'] : null,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'accuracy_m' => $accuracy,
        'captured_at' => $capturedIso,
        'captured_at_local' => $capturedLocal,
        'module' => $module !== '' ? $module : null,
        'provider' => $provider !== '' ? $provider : null,
        'altitude_m' => $altitude !== null && is_numeric($altitude) ? (float) $altitude : null,
        'speed_mps' => $speed !== null && is_numeric($speed) ? (float) $speed : null,
        'map_url' => 'https://www.google.com/maps?q=' . rawurlencode($latitude . ',' . $longitude),
        'source' => 'gps',
    ], static function ($value) {
        return $value !== null;
    });
}

function hydrate_gps_location(PDO $pdo, array &$computer): void
{
    $agentId = isset($computer['id']) ? (int) $computer['id'] : null;
    if (!$agentId) {
        return;
    }

    if (!empty($computer['gps_location'])) {
        return;
    }

    $gps = fetch_latest_gps_location($pdo, $agentId);
    if ($gps) {
        $computer['gps_location'] = $gps;
        if (empty($computer['gps_module_name'])) {
            $module = $gps['module_name']
                ?? $gps['module']
                ?? $gps['device']
                ?? $gps['device_name']
                ?? null;
            if ($module) {
                $computer['gps_module_name'] = $module;
            }
        }
    }
}

function fetch_computers(PDO $pdo): array
{
    $sqlWithGps = <<<SQL
        SELECT
            a.id,
            a.application_id,
            a.computer_name,
            a.hostname,
            a.display_timezone,
            a.country_code,
            a.country_name,
            a.region,
            a.city,
            a.latitude,
            a.longitude,
            a.ip_address,
            a.last_seen_at,
            a.created_at,
            lbl.display_name AS custom_display_name,
            st.last_status,
            st.last_heartbeat_at,
            st.status_changed_at,
            st.heartbeat_interval_seconds,
            hw.cpu_model,
            hw.gpu_model,
            hw.ram_mb,
            hw.os_name,
            hw.os_version,
            hw.agent_version,
            hw.agent_is_admin,
            hw.agent_autostart_enabled,
            hw.monitor_count,
            hw.monitors,
            hw.collected_at,
            hw.gps_supported
        FROM agents a
        LEFT JOIN agent_labels lbl ON lbl.agent_id = a.id
        LEFT JOIN agent_status st ON st.agent_id = a.id
        LEFT JOIN agent_hardware hw ON hw.agent_id = a.id
        ORDER BY a.application_id ASC
    SQL;

    $sqlWithoutGps = <<<SQL
        SELECT
            a.id,
            a.application_id,
            a.computer_name,
            a.hostname,
            a.display_timezone,
            a.country_code,
            a.country_name,
            a.region,
            a.city,
            a.latitude,
            a.longitude,
            a.ip_address,
            a.last_seen_at,
            a.created_at,
            lbl.display_name AS custom_display_name,
            st.last_status,
            st.last_heartbeat_at,
            st.status_changed_at,
            st.heartbeat_interval_seconds,
            hw.cpu_model,
            hw.gpu_model,
            hw.ram_mb,
            hw.os_name,
            hw.os_version,
            hw.agent_version,
            hw.agent_is_admin,
            hw.agent_autostart_enabled,
            hw.monitor_count,
            hw.monitors,
            hw.collected_at
        FROM agents a
        LEFT JOIN agent_labels lbl ON lbl.agent_id = a.id
        LEFT JOIN agent_status st ON st.agent_id = a.id
        LEFT JOIN agent_hardware hw ON hw.agent_id = a.id
        ORDER BY a.application_id ASC
    SQL;

    try {
        $stmt = $pdo->query($sqlWithGps);
    } catch (Throwable $exception) {
        if (!$exception instanceof PDOException
            || ($exception->getCode() !== '42S22'
                && (stripos((string) $exception->getMessage(), 'gps_supported') === false))) {
            throw $exception;
        }
        $stmt = $pdo->query($sqlWithoutGps);
    }
    $computers = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $row = normalize_array_keys_lower($row);
        hydrate_location($row);
        $id = $row['application_id'] ?? null;
        if (!$id) {
            $id = uniqid('agent_', true);
        }
        $computers[$id] = $row;
    }

    foreach ($computers as &$computer) {
        apply_hardware_data($computer, $computer);
        $status = [
            'application_id' => $computer['application_id'] ?? null,
            'last_status' => $computer['last_status'] ?? null,
            'last_heartbeat_at' => $computer['last_heartbeat_at'] ?? null,
            'status_changed_at' => $computer['status_changed_at'] ?? null,
        ];
        $computer['status'] = $status;
        $computer['search_index'] = build_search_index($computer);
        $computer['status_summary'] = determine_status($computer, (int) ($computer['heartbeat_interval_seconds'] ?? 180));
    }

    usort($computers, static function (array $a, array $b) {
        return strcmp((string)($a['computer_name'] ?? $a['hostname'] ?? $a['application_id']), (string)($b['computer_name'] ?? $b['hostname'] ?? $b['application_id']));
    });

    return $computers;
}

function fetch_computer(PDO $pdo, string $applicationId): ?array
{
    $agent = fetch_agent_row($pdo, $applicationId) ?: ['application_id' => $applicationId];
    hydrate_location($agent);

    try {
        $labelsStmt = $pdo->prepare('SELECT display_name FROM agent_labels WHERE agent_id = :id LIMIT 1');
        $labelsStmt->execute([':id' => $agent['id'] ?? 0]);
        if ($label = $labelsStmt->fetch(PDO::FETCH_ASSOC)) {
            $agent['custom_display_name'] = trim((string) ($label['display_name'] ?? '')) ?: null;
        }
    } catch (Throwable) {
        // labels table missing – ignore
    }

    try {
        $hardwareSqlWithGps = 'SELECT cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, agent_is_admin, agent_autostart_enabled, monitor_count, monitors, collected_at, gps_supported FROM agent_hardware WHERE agent_id = :id LIMIT 1';
        try {
            $hardwareStmt = $pdo->prepare($hardwareSqlWithGps);
            $hardwareStmt->execute([':id' => $agent['id'] ?? 0]);
        } catch (Throwable $exception) {
            if (!$exception instanceof PDOException
                || ($exception->getCode() !== '42S22'
                    && (stripos((string) $exception->getMessage(), 'gps_supported') === false))) {
                throw $exception;
            }
            $hardwareStmt = $pdo->prepare('SELECT cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, agent_is_admin, agent_autostart_enabled, monitor_count, monitors, collected_at FROM agent_hardware WHERE agent_id = :id LIMIT 1');
            $hardwareStmt->execute([':id' => $agent['id'] ?? 0]);
        }
        if ($hardware = $hardwareStmt->fetch(PDO::FETCH_ASSOC)) {
            apply_hardware_data($agent, normalize_array_keys_lower($hardware));
        }
    } catch (Throwable) {
        // hardware table missing – ignore
    }

    try {
        $statusStmt = $pdo->prepare('SELECT last_status, last_heartbeat_at, status_changed_at, heartbeat_interval_seconds FROM agent_status WHERE agent_id = :id LIMIT 1');
        $statusStmt->execute([':id' => $agent['id'] ?? 0]);
        if ($status = $statusStmt->fetch(PDO::FETCH_ASSOC)) {
            $agent['status'] = normalize_array_keys_lower($status);
        }
    } catch (Throwable) {
        // status table missing – ignore
    }

    try {
        hydrate_gps_location($pdo, $agent);
    } catch (Throwable) {
        // gps table missing – ignore
    }

    $agent['search_index'] = build_search_index($agent);
    $agent['status_summary'] = determine_status($agent, (int) ($agent['status']['heartbeat_interval_seconds'] ?? 180));

    return $agent;
}

function summarize_statuses(array $computers): array
{
    $summary = [
        'total' => count($computers),
        'online' => 0,
        'offline' => 0,
        'unknown' => 0,
    ];

    foreach ($computers as $computer) {
        $state = $computer['status_summary']['state'] ?? 'unknown';
        if (isset($summary[$state])) {
            $summary[$state]++;
        } else {
            $summary['unknown']++;
        }
    }

    return $summary;
}

function save_custom_display_name(PDO $pdo, string $applicationId, ?string $displayName): void
{
    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        throw new RuntimeException('Agent not found.');
    }

    $displayName = $displayName !== null ? trim($displayName) : null;

    $pdo->beginTransaction();
    try {
        if ($displayName === null || $displayName === '') {
            $delete = $pdo->prepare('DELETE FROM agent_labels WHERE agent_id = :id');
            $delete->execute([':id' => $agentId]);
        } else {
            $upsert = $pdo->prepare('INSERT INTO agent_labels (agent_id, display_name, updated_at)
                VALUES (:id, :name, NOW())
                ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), updated_at = VALUES(updated_at)');
            $upsert->execute([':id' => $agentId, ':name' => $displayName]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function queue_remote_action(PDO $pdo, string $applicationId, string $actionType, array $payload = [], ?string $requestedBy = null): int
{
    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        throw new RuntimeException('Agent not found.');
    }

    $actionType = strtoupper(trim($actionType));
    $requestedBy = $requestedBy !== null ? trim($requestedBy) : null;

    $stmt = $pdo->prepare('INSERT INTO agent_actions (agent_id, action_type, payload, status, requested_by, requested_at)
        VALUES (:agent_id, :type, :payload, :status, :requested_by, NOW())');

    $stmt->execute([
        ':agent_id' => $agentId,
        ':type' => $actionType,
        ':payload' => $payload ? json_encode($payload, JSON_THROW_ON_ERROR) : null,
        ':status' => 'pending',
        ':requested_by' => $requestedBy,
    ]);

    return (int) $pdo->lastInsertId();
}

function serialize_computer_payload(array $computer, ?string $preferredTimezone = null): array
{
    $summary = $computer['status_summary'] ?? determine_status($computer);
    $installedAt = isset($computer['created_at']) ? parse_datetime((string) $computer['created_at']) : null;
    $baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer';
    $customName = $computer['custom_display_name'] ?? null;
    $displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

    [$lat, $lng] = explode_loc($computer['loc'] ?? null);
    if ((!$lat || !$lng) && !empty($computer['latitude']) && !empty($computer['longitude'])) {
        $lat = $lat ?: (string) $computer['latitude'];
        $lng = $lng ?: (string) $computer['longitude'];
    }

    $locationParts = array_filter([
        $computer['city'] ?? null,
        $computer['region'] ?? null,
        $computer['country_name'] ?? $computer['country'] ?? null,
    ]);
    $locationLabel = $locationParts ? implode(', ', $locationParts) : null;

    $ipMapUrl = ($lat && $lng) ? 'https://www.google.com/maps?q=' . rawurlencode($lat . ',' . $lng) : null;
    $timezone = $computer['display_timezone'] ?? $computer['timezone'] ?? null;

    $ipLocation = [
        'label' => $locationLabel,
        'city' => $computer['city'] ?? null,
        'region' => $computer['region'] ?? null,
        'country' => $computer['country_name'] ?? $computer['country'] ?? null,
        'country_code' => $computer['country_code'] ?? null,
        'latitude' => $lat,
        'longitude' => $lng,
        'ip' => $computer['ip_address'] ?? null,
        'map_url' => $ipMapUrl,
        'timezone' => $timezone,
        'source' => 'ip',
        'accuracy' => 'approximate',
    ];

    $gpsLocation = null;
    $gpsCandidate = $computer['gps_location']
        ?? $computer['gps']
        ?? $computer['gps_location_json']
        ?? null;

    if (!$gpsCandidate && (!empty($computer['gps_latitude']) || !empty($computer['gps_longitude']))) {
        $gpsCandidate = [
            'latitude' => $computer['gps_latitude'] ?? null,
            'longitude' => $computer['gps_longitude'] ?? null,
            'accuracy' => $computer['gps_accuracy'] ?? $computer['gps_accuracy_m'] ?? null,
            'captured_at' => $computer['gps_captured_at'] ?? $computer['gps_updated_at'] ?? null,
            'module_name' => $computer['gps_module_name'] ?? $computer['gps_module'] ?? null,
            'city' => $computer['gps_city'] ?? null,
            'region' => $computer['gps_region'] ?? null,
            'country' => $computer['gps_country'] ?? null,
        ];
    }

    if ($gpsCandidate) {
        $gpsLocation = normalize_gps_location($gpsCandidate, $preferredTimezone);
    }

    if ($gpsLocation && empty($gpsLocation['module']) && !empty($computer['gps_module_name'])) {
        $gpsLocation['module'] = $computer['gps_module_name'];
    }

    $gpsSupported = isset($computer['gps_supported']) ? (bool) $computer['gps_supported'] : null;
    if ($gpsSupported === null && $gpsLocation !== null) {
        $gpsSupported = true;
    }
    if ($gpsSupported === null) {
        $gpsSupported = false;
    }

    $lastHeartbeat = $summary['last_heartbeat'] ?? null;

    return [
        'application_id' => $computer['application_id'] ?? null,
        'display_name' => $displayName,
        'base_name' => $baseName,
        'custom_display_name' => $customName,
        'hostname' => $computer['hostname'] ?? null,
        'agent_version' => $computer['agent_version'] ?? null,
        'status' => [
            'state' => $summary['state'] ?? 'unknown',
            'label' => $summary['label'] ?? 'Brak danych',
            'last_status' => $summary['last_status'] ?? null,
            'last_heartbeat' => $lastHeartbeat instanceof DateTimeImmutable ? $lastHeartbeat->format(DATE_ATOM) : null,
            'last_heartbeat_local' => $lastHeartbeat instanceof DateTimeImmutable ? format_datetime($lastHeartbeat, $preferredTimezone) : null,
            'status_changed_at' => isset($summary['status_changed_at']) && $summary['status_changed_at'] instanceof DateTimeImmutable
                ? $summary['status_changed_at']->format(DATE_ATOM)
                : null,
            'offline_reason' => $summary['offline_reason'] ?? null,
        ],
       'timezone' => $timezone,
        'location' => [
            'label' => $ipLocation['label'],
            'city' => $ipLocation['city'],
            'region' => $ipLocation['region'],
            'country' => $ipLocation['country'],
            'country_code' => $ipLocation['country_code'],
            'latitude' => $ipLocation['latitude'],
            'longitude' => $ipLocation['longitude'],
            'ip' => $ipLocation['ip'],
            'map_url' => $ipLocation['map_url'],
            'timezone' => $ipLocation['timezone'],
            'source' => 'ip',
            'has_gps' => $gpsLocation !== null,
            'sources' => array_filter([
                'ip' => $ipLocation,
                'gps' => $gpsLocation,
            ]),
            'gps' => $gpsLocation,
        ],
        'gps_supported' => $gpsSupported,
        'hardware' => [
            'cpu' => $computer['cpu_name'] ?? null,
            'gpu' => $computer['gpu_name'] ?? null,
            'ram_mb' => isset($computer['ram_mb']) ? (float) $computer['ram_mb'] : null,
            'ram' => format_ram_mb($computer['ram_mb'] ?? null),
            'os_name' => $computer['os_name'] ?? null,
            'os_version' => $computer['os_version'] ?? null,
            'os' => trim(implode(' ', array_filter([
                $computer['os_name'] ?? null,
                $computer['os_version'] ?? null,
            ], static function ($part) {
                if ($part === null) {
                    return false;
                }
                $normalized = function_exists('mb_strtolower') ? mb_strtolower((string) $part) : strtolower((string) $part);
                return $normalized !== 'nieokreślono';
            }))) ?: 'Nieokreślono',
            'agent_version' => $computer['agent_version'] ?? null,
            'monitor_count' => isset($computer['monitor_count']) ? (int) $computer['monitor_count'] : null,
            'monitors' => normalize_monitor_payload($computer['monitors'] ?? null),
            'collected_at' => $computer['hardware_collected_at'] ?? null,
            'gps_supported' => $gpsSupported,
        ],
        'agent' => [
            'version' => $computer['agent_version'] ?? null,
            'installed_at' => $installedAt ? $installedAt->format(DATE_ATOM) : null,
            'installed_at_local' => $installedAt ? format_datetime($installedAt, $preferredTimezone) : null,
            'is_admin' => isset($computer['agent_is_admin']) ? (bool) $computer['agent_is_admin'] : null,
            'autostart_enabled' => isset($computer['agent_autostart_enabled']) ? (bool) $computer['agent_autostart_enabled'] : null,
        ],
        'agent_installed_at' => $installedAt ? $installedAt->format(DATE_ATOM) : null,
        'agent_installed_at_local' => $installedAt ? format_datetime($installedAt, $preferredTimezone) : null,
        'agent_is_admin' => isset($computer['agent_is_admin']) ? (bool) $computer['agent_is_admin'] : null,
        'agent_autostart_enabled' => isset($computer['agent_autostart_enabled']) ? (bool) $computer['agent_autostart_enabled'] : null,
        'search_index' => $computer['search_index'] ?? build_search_index($computer),
        'map_url' => $ipMapUrl,
        'gps_module_name' => $computer['gps_module_name'] ?? ($gpsLocation['module'] ?? null),
        'monitor_count' => isset($computer['monitor_count']) ? (int) $computer['monitor_count'] : null,
        'monitors' => normalize_monitor_payload($computer['monitors'] ?? null),
    ];
}

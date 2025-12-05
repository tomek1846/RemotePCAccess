<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/locks.php';
require_once __DIR__ . '/agent_updates.php';
require_once __DIR__ . '/network.php';

class ComputerPermissionException extends RuntimeException
{
}

function computer_permission_blueprint(): array
{
    return [
        /* Widoczność i podstawowe sterowanie */
        'is_visible' => true,
        'home_access' => true,
        'can_manage' => true,
        'can_rename' => true,
        'can_manage_autostart' => true,
        'can_request_admin' => true,
        'home_manage_panel_visible' => true,
        'home_autostart_visible' => true,
        'home_admin_request_visible' => true,
        'home_rename_visible' => true,
        'home_agent_info' => true,
        'home_agent_info_visible' => true,
        'home_credentials' => true,
        'home_credentials_visible' => true,
        'home_metadata' => true,
        'home_metadata_visible' => true,
        'home_media_zone' => true,

        /* Menedżer plików */
        'file_manager_access' => true,
        'file_manager_download' => true,
        'file_manager_upload' => true,
        'file_manager_delete' => true,
        'file_manager_rename' => true,
        'file_manager_create' => true,
        'file_manager_open_text' => true,
        'file_manager_edit_text' => true,
        'file_manager_open_media' => true,

        /* Blokady */
        'global_lockdown' => false,
    ];
}

function temporarily_disabled_permission_keys(): array
{
    return [];
}

function core_permission_keys(): array
{
    return [];
}

function default_computer_permissions(): array
{
    return computer_permission_blueprint();
}

function normalize_permission_flag($value, bool $default): bool
{
    if ($value === null) {
        return $default;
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
            return $default;
        }

        $lower = function_exists('mb_strtolower') ? mb_strtolower($normalized) : strtolower($normalized);
        if (in_array($lower, ['1', 'true', 'yes', 'tak', 'y', 'on', 'enabled'], true)) {
            return true;
        }
        if (in_array($lower, ['0', 'false', 'no', 'nie', 'n', 'off', 'disabled'], true)) {
            return false;
        }
    }

    return $default;
}

function apply_lockdown_rules(array $permissions): array
{
    if (!empty($permissions['global_lockdown'])) {
        $permissions['can_manage'] = false;
        $permissions['can_rename'] = false;
        $permissions['can_request_admin'] = false;
        $permissions['home_metadata'] = false;
        $permissions['home_metadata_visible'] = false;
        $permissions['file_manager_access'] = false;
        $permissions['file_manager_download'] = false;
        $permissions['file_manager_upload'] = false;
        $permissions['file_manager_delete'] = false;
        $permissions['file_manager_rename'] = false;
        $permissions['file_manager_create'] = false;
        $permissions['file_manager_open_text'] = false;
        $permissions['file_manager_edit_text'] = false;
        $permissions['file_manager_open_media'] = false;
    }

    return $permissions;
}

function ensure_computer_not_locked(array $permissions): void
{
    if (!empty($permissions['global_lockdown'])) {
        throw new ComputerPermissionException('Ten komputer jest całkowicie zablokowany przez administratora.');
    }
}

function hydrate_permissions(array &$computer, ?array $row = null): void
{
    $defaults = default_computer_permissions();
    $result = $defaults;

    $payload = null;
    $source = $row ?? $computer;

    if (array_key_exists('permissions_json', $source)) {
        $payload = $source['permissions_json'];
    } elseif (array_key_exists('permissions', $source) && is_string($source['permissions'])) {
        $payload = $source['permissions'];
    }

    if ($payload !== null) {
        try {
            $decoded = json_decode((string) $payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $decoded = [];
        }

        if (is_array($decoded)) {
            foreach ($defaults as $key => $default) {
                if (array_key_exists($key, $decoded)) {
                    $result[$key] = normalize_permission_flag($decoded[$key], $default);
                }
            }
        }
    } else {
        foreach ($defaults as $key => $default) {
            $columnKey = 'permissions_' . $key;
            $sourceValue = null;
            if (isset($computer[$columnKey])) {
                $sourceValue = $computer[$columnKey];
                unset($computer[$columnKey]);
            } elseif ($row !== null && array_key_exists($key, $row)) {
                $sourceValue = $row[$key];
            } elseif (array_key_exists($key, $computer)) {
                $sourceValue = $computer[$key];
            }

            $result[$key] = normalize_permission_flag($sourceValue, $default);
        }
    }

    foreach (temporarily_disabled_permission_keys() as $key) {
        if (array_key_exists($key, $result)) {
            $result[$key] = false;
        }
    }

    $computer['permissions'] = apply_lockdown_rules($result);
}

function advanced_permission_keys(): array
{
    return [];
}

function ensure_permission_records_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $sql = <<<'SQL'
        CREATE TABLE IF NOT EXISTS agent_permission_records (
            agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            permissions_json LONGTEXT NOT NULL,
            changed_by_ip VARCHAR(45) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_permission_records_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL;

    try {
        $pdo->exec($sql);
    } catch (Throwable) {
        /* Ignoruj – tabela może nie być możliwa do utworzenia, ale operacje odczytu/zapisu poradzą sobie z brakiem. */
    }

    $ensured = true;
}

function fetch_agent_permissions(PDO $pdo, int $agentId): array
{
    $defaults = default_computer_permissions();
    $payload = null;

    try {
        ensure_permission_records_table($pdo);
    } catch (Throwable) {
        /* Table might not be creatable – ignore and fall back to defaults. */
    }

    try {
        $stmt = $pdo->prepare('SELECT permissions_json FROM agent_permission_records WHERE agent_id = :id LIMIT 1');
        $stmt->execute([':id' => $agentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if ($row) {
            $payload = $row['permissions_json'] ?? null;
        }
    } catch (Throwable $exception) {
        $payload = null;
    }

    $decoded = [];
    if (is_string($payload) && $payload !== '') {
        try {
            $maybeArray = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($maybeArray)) {
                $decoded = $maybeArray;
            }
        } catch (Throwable) {
            $decoded = [];
        }
    }

    if (!$decoded) {
        return apply_lockdown_rules($defaults);
    }

    $normalized = [];
    foreach ($defaults as $key => $default) {
        $normalized[$key] = normalize_permission_flag($decoded[$key] ?? null, $default);
    }

    return apply_lockdown_rules($normalized);
}

function resolve_computer_permissions(PDO $pdo, string $applicationId): array
{
    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        return default_computer_permissions();
    }

    return fetch_agent_permissions($pdo, $agentId);
}

function save_computer_permissions(PDO $pdo, string $applicationId, array $permissions, ?string $changedByIp = null): void
{
    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        throw new RuntimeException('Agent not found.');
    }

    $defaults = default_computer_permissions();
    $normalized = [];
    foreach ($defaults as $key => $default) {
        $normalized[$key] = normalize_permission_flag($permissions[$key] ?? null, $default);
    }

    $normalized = apply_lockdown_rules($normalized);

    try {
        ensure_permission_records_table($pdo);
    } catch (Throwable) {
        /* Brak możliwości utworzenia tabeli nie blokuje zapisu – logika operuje dalej. */
    }

    $payload = json_encode($normalized, JSON_THROW_ON_ERROR);

    $stmt = $pdo->prepare(
        'INSERT INTO agent_permission_records (agent_id, permissions_json, changed_by_ip, created_at, updated_at)'
        . ' VALUES (:agent_id, :payload, :ip, NOW(), NOW())'
        . ' ON DUPLICATE KEY UPDATE permissions_json = VALUES(permissions_json), changed_by_ip = VALUES(changed_by_ip), updated_at = NOW()'
    );

    $stmt->execute([
        ':agent_id' => $agentId,
        ':payload' => $payload,
        ':ip' => $changedByIp !== null ? substr($changedByIp, 0, 45) : null,
    ]);
}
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

    $decodeStringList = static function ($value): array {
        if ($value === null) {
            return [];
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return [];
            }
            $decoded = null;
            try {
                $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                $decoded = null;
            }
            if (is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = preg_split('/[\r\n,;]+/', $trimmed) ?: [];
            }
        }

        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $entry) {
            if ($entry === null) {
                continue;
            }
            $normalized = trim((string) $entry);
            if ($normalized === '') {
                continue;
            }
            if (!in_array($normalized, $result, true)) {
                $result[] = $normalized;
            }
        }

        return $result;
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

    if (isset($hardware['monitor_count']) && $hardware['monitor_count'] !== null && $hardware['monitor_count'] !== '') {
        $computer['monitor_count'] = (int) $hardware['monitor_count'];
    }

    if (isset($hardware['monitors'])) {
        $computer['monitors'] = normalize_monitor_payload($hardware['monitors']);
    }

    if (!empty($hardware['collected_at'])) {
        $computer['hardware_collected_at'] = $hardware['collected_at'];
    }

    $publicIp = $normalize($hardware['public_ip'] ?? null);
    if ($publicIp !== null && $publicIp !== 'Nieokreślono') {
        $computer['public_ip'] = $publicIp;
    } elseif (!empty($computer['ip_address'])) {
        $fallbackIp = trim((string) $computer['ip_address']);
        if ($fallbackIp !== '') {
            $computer['public_ip'] = $fallbackIp;
        }
    }

    $localIp = $normalize($hardware['local_ip'] ?? null);
    if ($localIp !== null && $localIp !== 'Nieokreślono') {
        $computer['local_ip'] = $localIp;
    }

    $localIps = [];
    if (!empty($hardware['local_ips_json'])) {
        $localIps = $decodeStringList($hardware['local_ips_json']);
    } elseif (!empty($hardware['local_ip_addresses'])) {
        $localIps = $decodeStringList($hardware['local_ip_addresses']);
    }
    if ($localIps) {
        $computer['local_ip_addresses'] = $localIps;
        if (empty($computer['local_ip'])) {
            $computer['local_ip'] = $localIps[0];
        }
    }

    $currentUser = $normalize($hardware['current_user'] ?? null);
    if ($currentUser !== null && $currentUser !== 'Nieokreślono') {
        $computer['current_user'] = $currentUser;
    }

    $localUsers = [];
    if (!empty($hardware['local_users_json'])) {
        $localUsers = $decodeStringList($hardware['local_users_json']);
    } elseif (!empty($hardware['local_users'])) {
        $localUsers = $decodeStringList($hardware['local_users']);
    }
    if ($localUsers) {
        $computer['local_users'] = $localUsers;
    }

    $localMacs = [];
    if (!empty($hardware['local_mac_addresses_json'])) {
        $localMacs = network_normalize_mac_list($hardware['local_mac_addresses_json']);
    } elseif (!empty($hardware['local_mac_addresses'])) {
        $localMacs = network_normalize_mac_list($hardware['local_mac_addresses']);
    }
    if ($localMacs) {
        $computer['local_mac_addresses'] = $localMacs;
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




function fetch_computers(PDO $pdo): array
{
    $sql = <<<SQL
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
            hw.local_ip,
            hw.local_ips_json,
            hw.public_ip,
            hw.`current_user`,
            hw.local_users_json,
            hw.local_mac_addresses_json,
            hw.collected_at,
            perm.permissions_json AS permissions_json,
            perm.changed_by_ip AS permissions_changed_by_ip,
            perm.updated_at AS permissions_updated_at
        FROM agents a
        LEFT JOIN agent_labels lbl ON lbl.agent_id = a.id
        LEFT JOIN agent_status st ON st.agent_id = a.id
        LEFT JOIN agent_hardware hw ON hw.agent_id = a.id
        LEFT JOIN agent_permission_records perm ON perm.agent_id = a.id
        ORDER BY a.application_id ASC
    SQL;

    try {
        $stmt = $pdo->query($sql);
    } catch (PDOException $exception) {
        if ($exception->getCode() === '42S02') {
            $fallbackSql = <<<SQL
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
                    hw.local_ip,
                    hw.local_ips_json,
                    hw.public_ip,
                    hw.`current_user`,
                    hw.local_users_json,
                    hw.local_mac_addresses_json,
                    hw.collected_at,
                    NULL AS permissions_json,
                    NULL AS permissions_changed_by_ip,
                    NULL AS permissions_updated_at
                FROM agents a
                LEFT JOIN agent_labels lbl ON lbl.agent_id = a.id
                LEFT JOIN agent_status st ON st.agent_id = a.id
                LEFT JOIN agent_hardware hw ON hw.agent_id = a.id
                ORDER BY a.application_id ASC
            SQL;

            $stmt = $pdo->query($fallbackSql);
        } else {
            throw $exception;
        }
    }
    $computers = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $row = normalize_array_keys_lower($row);
        hydrate_location($row);
        hydrate_permissions($row);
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
        $computer['status_summary'] = determine_status($computer, max((int) ($computer['heartbeat_interval_seconds'] ?? 0), 7));

        $isVisible = $computer['permissions']['is_visible'] ?? true;
        $isLockdown = $computer['permissions']['global_lockdown'] ?? false;

        if (!$isVisible || $isLockdown) {
            $computer['status_summary'] = array_merge($computer['status_summary'], [
                'state' => 'suspended',
                'label' => $isLockdown ? 'Zablokowany administracyjnie' : 'Zawieszony',
                'is_stale' => true,
            ]);
        }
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
        /* Labels table missing – ignore. */
    }

    try {
        $hardwareStmt = $pdo->prepare('SELECT cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, agent_is_admin, agent_autostart_enabled, monitor_count, monitors, local_ip, local_ips_json, public_ip, `current_user`, local_users_json, local_mac_addresses_json, collected_at FROM agent_hardware WHERE agent_id = :id LIMIT 1');
        $hardwareStmt->execute([':id' => $agent['id'] ?? 0]);
        if ($hardware = $hardwareStmt->fetch(PDO::FETCH_ASSOC)) {
            apply_hardware_data($agent, normalize_array_keys_lower($hardware));
        }
    } catch (Throwable) {
        /* Hardware table missing – ignore. */
    }

    try {
        $statusStmt = $pdo->prepare('SELECT last_status, last_heartbeat_at, status_changed_at, heartbeat_interval_seconds FROM agent_status WHERE agent_id = :id LIMIT 1');
        $statusStmt->execute([':id' => $agent['id'] ?? 0]);
        if ($status = $statusStmt->fetch(PDO::FETCH_ASSOC)) {
            $agent['status'] = normalize_array_keys_lower($status);
        }
    } catch (Throwable) {
        /* Status table missing – ignore. */
    }

    if (isset($agent['id'])) {
        try {
            $agent['locks'] = locks_fetch_state($pdo, (int) $agent['id']);
        } catch (Throwable) {
            $agent['locks'] = [
                'mouse_locked' => false,
                'keyboard_locked' => false,
                'computer_locked' => false,
                'overlay' => null,
                'reported_at' => null,
            ];
        }
    } else {
        $agent['locks'] = [
            'mouse_locked' => false,
            'keyboard_locked' => false,
            'computer_locked' => false,
            'overlay' => null,
            'reported_at' => null,
        ];
    }

    if (isset($agent['id'])) {
        try {
            $agent['permissions'] = fetch_agent_permissions($pdo, (int) $agent['id']);
        } catch (Throwable) {
            $agent['permissions'] = default_computer_permissions();
        }
    } else {
        $agent['permissions'] = default_computer_permissions();
    }

    try {
        $agent['updates'] = agent_updates_compute_status($pdo, $agent['agent_version'] ?? null);
    } catch (Throwable) {
        $agent['updates'] = [
            'is_latest' => true,
            'requires_attention' => false,
            'latest' => null,
            'recommended' => null,
            'pending' => [],
        ];
    }

    $agent['search_index'] = build_search_index($agent);
    $agent['status_summary'] = determine_status($agent, max((int) ($agent['status']['heartbeat_interval_seconds'] ?? 0), 7));

    try {
        $agent['wake_on_lan'] = compute_wake_on_lan_context($pdo, $agent);
    } catch (Throwable) {
        $agent['wake_on_lan'] = normalize_wake_on_lan_context(null);
    }

    return $agent;
}

function summarize_statuses(array $computers): array
{
    $summary = [
        'total' => count($computers),
        'online' => 0,
        'offline' => 0,
        'unknown' => 0,
        'suspended' => 0,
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

function pdo_execute_ignore_missing_table(PDO $pdo, string $sql, array $params = []): void
{
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    } catch (PDOException $exception) {
        if ($exception->getCode() === '42S02') {
            return;
        }

        throw $exception;
    }
}

function save_custom_display_name(PDO $pdo, string $applicationId, ?string $displayName, bool $force = false): void
{
    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        throw new RuntimeException('Agent not found.');
    }

    if (!$force) {
        $permissions = fetch_agent_permissions($pdo, $agentId);
        ensure_computer_not_locked($permissions);
        if (!$permissions['can_rename']) {
            throw new ComputerPermissionException('Zmiana nazwy tego komputera jest zablokowana.');
        }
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

function delete_computer(PDO $pdo, string $applicationId): void
{
    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        throw new RuntimeException('Agent not found.');
    }

    $pdo->beginTransaction();
    try {
        pdo_execute_ignore_missing_table($pdo, 'DELETE FROM agent_actions WHERE agent_id = :id', [':id' => $agentId]);
        pdo_execute_ignore_missing_table($pdo, 'DELETE FROM agent_logs WHERE agent_id = :id OR application_id = :app', [
            ':id' => $agentId,
            ':app' => $applicationId,
        ]);
        pdo_execute_ignore_missing_table($pdo, 'DELETE FROM agent_status WHERE agent_id = :id', [':id' => $agentId]);
        pdo_execute_ignore_missing_table($pdo, 'DELETE FROM agent_hardware WHERE agent_id = :id', [':id' => $agentId]);
        pdo_execute_ignore_missing_table($pdo, 'DELETE FROM agent_permission_records WHERE agent_id = :id', [':id' => $agentId]);
        pdo_execute_ignore_missing_table($pdo, 'DELETE FROM agent_permissions WHERE agent_id = :id', [':id' => $agentId]);
        pdo_execute_ignore_missing_table($pdo, 'DELETE FROM agent_permission_profiles WHERE agent_id = :id', [':id' => $agentId]);
        pdo_execute_ignore_missing_table($pdo, 'DELETE FROM agent_labels WHERE agent_id = :id', [':id' => $agentId]);

        $stmt = $pdo->prepare('DELETE FROM agents WHERE id = :id');
        $stmt->execute([':id' => $agentId]);

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function queue_remote_action(PDO $pdo, string $applicationId, string $actionType, array $payload = [], ?string $requestedBy = null, bool $force = false): int
{
    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        throw new RuntimeException('Agent not found.');
    }

    if (!$force) {
        $permissions = fetch_agent_permissions($pdo, $agentId);
        ensure_computer_not_locked($permissions);
        $requiredKeys = resolve_action_permission_keys($actionType, $payload);
        if (!$requiredKeys) {
            $requiredKeys = ['can_manage'];
        }

        foreach ($requiredKeys as $key) {
            $flag = $permissions[$key] ?? false;
            if (!$flag) {
                throw new ComputerPermissionException(permission_denied_message($key));
            }
        }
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

function resolve_action_permission_keys(string $actionType, array $payload = []): array
{
    $normalizedType = strtoupper(trim($actionType));
    $required = ['can_manage', 'home_access'];

    switch ($normalizedType) {
        case 'REQUEST_ADMIN_PRIVILEGES':
            $required[] = 'can_request_admin';
            break;
        case 'FILE_LIST':
            $required[] = 'file_manager_access';
            break;
        case 'FILE_DOWNLOAD':
            $required[] = 'file_manager_access';
            $required[] = 'file_manager_download';
            break;
        case 'FILE_UPLOAD':
            $required[] = 'file_manager_access';
            $required[] = 'file_manager_upload';
            break;
        case 'FILE_DELETE':
            $required[] = 'file_manager_access';
            $required[] = 'file_manager_delete';
            break;
        case 'FILE_RENAME':
            $required[] = 'file_manager_access';
            $required[] = 'file_manager_rename';
            break;
        case 'FILE_CREATE_DIRECTORY':
            $required[] = 'file_manager_access';
            $required[] = 'file_manager_create';
            break;
        case 'FILE_SAVE_TEXT':
            $required[] = 'file_manager_access';
            $required[] = 'file_manager_edit_text';
            break;
        case 'FILE_PREVIEW':
            $required[] = 'file_manager_access';
            $kind = strtolower((string) ($payload['viewer_kind'] ?? $payload['kind'] ?? ''));
            if ($kind === 'text' || $kind === 'editor') {
                $required[] = 'file_manager_open_text';
            } elseif (in_array($kind, ['image', 'video', 'audio', 'media'], true)) {
                $required[] = 'file_manager_open_media';
            } else {
                $required[] = 'file_manager_open_text';
            $required[] = 'file_manager_open_media';
            }
            break;
        case 'CONFIGURE_AUTOSTART':
            $required[] = 'can_manage_autostart';
            break;
        case 'APPLY_AGENT_UPDATE':
            break;
        case 'REFRESH_NETWORK_MAP':
            break;
        default:
            break;
    }

    return array_values(array_unique($required));
}

function permission_denied_message(string $key): string
{
    return match ($key) {
        'can_manage' => 'Zarządzanie tym komputerem jest zablokowane przez administratora.',
        'home_access' => 'Dostęp do tego komputera został wyłączony przez administratora.',
        'can_request_admin' => 'Wysyłanie żądań o uprawnienia administratora jest zablokowane.',
        'file_manager_access' => 'Dostęp do menedżera plików jest wyłączony przez administratora.',
        'file_manager_download' => 'Pobieranie plików zostało wyłączone przez administratora.',
        'file_manager_upload' => 'Wysyłanie plików zostało wyłączone przez administratora.',
        'file_manager_delete' => 'Usuwanie plików i katalogów zostało wyłączone przez administratora.',
        'file_manager_rename' => 'Zmiana nazw plików i katalogów została wyłączona przez administratora.',
        'file_manager_create' => 'Tworzenie nowych plików lub katalogów zostało wyłączone przez administratora.',
        'file_manager_edit_text' => 'Edycja plików tekstowych została wyłączona przez administratora.',
        'file_manager_open_text' => 'Otwieranie plików w edytorze tekstowym zostało wyłączone przez administratora.',
        'file_manager_open_media' => 'Odtwarzanie plików multimedialnych zostało wyłączone przez administratora.',
        default => 'Działanie zostało zablokowane przez administratora.',
    };
}

function serialize_agent_update_entry(?array $entry): ?array
{
    if (!$entry || !is_array($entry)) {
        return null;
    }

    $changelog = $entry['changelog_lines'] ?? [];
    if (!is_array($changelog)) {
        $changelog = [];
    }

    $releasedIso = null;
    $releasedLabel = null;
    if (!empty($entry['released_at'])) {
        try {
            $releasedAt = new DateTimeImmutable((string) $entry['released_at'], new DateTimeZone('UTC'));
            $releasedIso = $releasedAt->format(DATE_ATOM);
            $releasedLabel = format_datetime($releasedAt);
        } catch (Throwable) {
            $releasedIso = null;
            $releasedLabel = null;
        }
    }

    $lines = [];
    foreach ($changelog as $line) {
        if (!is_string($line) && !is_numeric($line)) {
            continue;
        }
        $text = trim((string) $line);
        if ($text === '') {
            continue;
        }
        $lines[] = mb_substr($text, 0, 500);
    }

    return [
        'id' => $entry['id'] ?? null,
        'version' => $entry['version'] ?? null,
        'released_at' => $releasedIso,
        'released_label' => $releasedLabel,
        'changelog' => $lines,
        'changelog_lines' => $lines,
    ];
}

function serialize_agent_updates_payload($updates): array
{
    if (!is_array($updates)) {
        return [
            'is_latest' => true,
            'requires_attention' => false,
            'latest' => null,
            'recommended' => null,
            'pending' => [],
        ];
    }

    $normalize = static function ($entry): ?array {
        return serialize_agent_update_entry(is_array($entry) ? $entry : null);
    };

    $pending = [];
    if (!empty($updates['pending']) && is_array($updates['pending'])) {
        foreach ($updates['pending'] as $candidate) {
            $normalized = $normalize($candidate);
            if ($normalized) {
                $pending[] = $normalized;
            }
        }
    }

    return [
        'is_latest' => !empty($updates['is_latest']),
        'requires_attention' => !empty($updates['requires_attention']),
        'latest' => $normalize($updates['latest'] ?? null),
        'recommended' => $normalize($updates['recommended'] ?? null),
        'pending' => $pending,
    ];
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

    $lastHeartbeat = $summary['last_heartbeat'] ?? null;

    return [
        'application_id' => $computer['application_id'] ?? null,
        'display_name' => $displayName,
        'base_name' => $baseName,
        'custom_display_name' => $customName,
        'current_user' => $computer['current_user'] ?? null,
        'category_id' => isset($computer['category_id']) ? (int) $computer['category_id'] : null,
        'category_key' => $computer['category_key'] ?? null,
        'category_name' => $computer['category_name'] ?? null,
        'category_sort_order' => isset($computer['category_sort_order']) ? (int) $computer['category_sort_order'] : null,
        'hostname' => $computer['hostname'] ?? null,
        'agent_version' => $computer['agent_version'] ?? null,
        'updates' => serialize_agent_updates_payload($computer['updates'] ?? null),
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
            'current_user' => $computer['current_user'] ?? null,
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
            'has_gps' => false,
            'sources' => [
                'ip' => $ipLocation,
            ],
        ],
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
        'monitor_count' => isset($computer['monitor_count']) ? (int) $computer['monitor_count'] : null,
        'monitors' => normalize_monitor_payload($computer['monitors'] ?? null),
        'locks' => [
            'mouse_locked' => isset($computer['locks']['mouse_locked']) ? (bool) $computer['locks']['mouse_locked'] : false,
            'keyboard_locked' => isset($computer['locks']['keyboard_locked']) ? (bool) $computer['locks']['keyboard_locked'] : false,
            'computer_locked' => isset($computer['locks']['computer_locked']) ? (bool) $computer['locks']['computer_locked'] : false,
            'overlay' => isset($computer['locks']['overlay']) && is_array($computer['locks']['overlay'])
                ? $computer['locks']['overlay']
                : null,
            'reported_at' => $computer['locks']['reported_at'] ?? null,
        ],
        'permissions' => $computer['permissions'] ?? default_computer_permissions(),
        'wake_on_lan' => normalize_wake_on_lan_context($computer['wake_on_lan'] ?? null),
    ];
}

function normalize_wake_on_lan_context($context): array
{
    if (!is_array($context)) {
        $context = [];
    }

    $target = [];
    if (isset($context['target']) && is_array($context['target'])) {
        $target = $context['target'];
    }

    $normalizeList = static function ($value): array {
        if (is_array($value)) {
            $list = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                $list = [];
            } else {
                try {
                    $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
                    $list = is_array($decoded) ? $decoded : [];
                } catch (Throwable) {
                    $list = [];
                }
            }
        } else {
            $list = [];
        }

        $result = [];
        foreach ($list as $entry) {
            if (is_string($entry) || is_numeric($entry)) {
                $candidate = trim((string) $entry);
                if ($candidate !== '') {
                    $result[] = $candidate;
                }
            }
        }

        return array_values(array_unique($result));
    };

    $sources = [];
    if (!empty($context['sources']) && is_array($context['sources'])) {
        foreach ($context['sources'] as $source) {
            if (!is_array($source)) {
                continue;
            }
            $sources[] = [
                'application_id' => $source['application_id'] ?? null,
                'display_name' => $source['display_name'] ?? null,
                'local_ip' => $source['local_ip'] ?? null,
                'local_ips' => $normalizeList($source['local_ips'] ?? []),
                'status' => [
                    'state' => $source['status']['state'] ?? ($source['state'] ?? 'unknown'),
                ],
            ];
        }
    }

    $sourceCount = isset($context['source_count']) ? (int) $context['source_count'] : count($sources);

    $targetLocalIps = $normalizeList($target['local_ips'] ?? ($context['target_local_ips'] ?? []));
    if (!empty($target['local_ip'])) {
        $targetLocalIps[] = (string) $target['local_ip'];
    } elseif (!empty($context['target_local_ip'])) {
        $targetLocalIps[] = (string) $context['target_local_ip'];
    }
    $targetLocalIps = array_values(array_unique(array_filter($targetLocalIps, static function ($ip) {
        return is_string($ip) && $ip !== '';
    })));

    $macCandidates = [];
    if (isset($target['mac_addresses'])) {
        $macCandidates = $target['mac_addresses'];
    } elseif (isset($context['target_mac_addresses'])) {
        $macCandidates = $context['target_mac_addresses'];
    } elseif (isset($context['mac_addresses'])) {
        $macCandidates = $context['mac_addresses'];
    }
    $targetMacs = network_normalize_mac_list($macCandidates);

    $panelRequested = array_key_exists('panel_source', $context) ? (bool) $context['panel_source'] : null;
    $panelSource = $targetMacs ? ($panelRequested ?? true) : false;

    $agentSourcesAvailable = $sourceCount > 0 && !empty($sources);
    $available = $agentSourcesAvailable || $panelSource;

    return [
        'available' => $available,
        'agent_sources_available' => $agentSourcesAvailable,
        'source_count' => $sourceCount,
        'sources' => $sources,
        'panel_source' => $panelSource,
        'target' => [
            'application_id' => $target['application_id'] ?? null,
            'display_name' => $target['display_name'] ?? null,
            'public_ip' => $target['public_ip'] ?? null,
            'local_ip' => $target['local_ip'] ?? ($context['target_local_ip'] ?? null),
            'local_ips' => $targetLocalIps,
            'mac_addresses' => $targetMacs,
        ],
    ];
}

function compute_wake_on_lan_context(PDO $pdo, array $computer): array
{
    $applicationId = trim((string) ($computer['application_id'] ?? ''));
    $publicIp = trim((string) ($computer['public_ip'] ?? ''));

    $displayName = $computer['custom_display_name'] ?? null;
    $baseName = $computer['computer_name'] ?? $computer['hostname'] ?? ($applicationId ?: 'Komputer');
    $resolvedName = $displayName ? $displayName . ' (' . $baseName . ')' : $baseName;

    $localIps = [];
    if (!empty($computer['local_ip_addresses']) && is_array($computer['local_ip_addresses'])) {
        $localIps = array_map('strval', $computer['local_ip_addresses']);
    } elseif (!empty($computer['local_ips'])) {
        $localIps = array_map('strval', (array) $computer['local_ips']);
    }
    if (!empty($computer['local_ip'])) {
        $localIps[] = (string) $computer['local_ip'];
    }
    $localIps = array_values(array_unique(array_filter($localIps, static function ($ip) {
        return is_string($ip) && $ip !== '';
    })));

    $localMacs = [];
    if (!empty($computer['local_mac_addresses']) && is_array($computer['local_mac_addresses'])) {
        $localMacs = network_normalize_mac_list($computer['local_mac_addresses']);
    } elseif (!empty($computer['mac_addresses'])) {
        $localMacs = network_normalize_mac_list($computer['mac_addresses']);
    }

    $target = [
        'application_id' => $applicationId ?: null,
        'display_name' => $resolvedName,
        'public_ip' => $publicIp ?: null,
        'local_ip' => $computer['local_ip'] ?? null,
        'local_ips' => $localIps,
        'mac_addresses' => $localMacs,
    ];

    if ($applicationId === '' || $publicIp === '') {
        return normalize_wake_on_lan_context([
            'available' => false,
            'source_count' => 0,
            'sources' => [],
            'panel_source' => !empty($localMacs),
            'target' => $target,
        ]);
    }

    try {
        $stmt = $pdo->prepare('SELECT a.application_id, a.computer_name, a.hostname, lbl.display_name AS custom_display_name,
                hw.local_ip, hw.local_ips_json, st.last_status, st.last_heartbeat_at, st.status_changed_at,
                st.heartbeat_interval_seconds
            FROM agents a
            LEFT JOIN agent_labels lbl ON lbl.agent_id = a.id
            LEFT JOIN agent_hardware hw ON hw.agent_id = a.id
            LEFT JOIN agent_status st ON st.agent_id = a.id
            WHERE hw.public_ip = :ip AND a.application_id <> :app');
        $stmt->execute([
            ':ip' => $publicIp,
            ':app' => $applicationId,
        ]);
    } catch (Throwable) {
        return normalize_wake_on_lan_context([
            'available' => false,
            'source_count' => 0,
            'sources' => [],
            'panel_source' => true,
            'target' => $target,
        ]);
    }

    $sources = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!is_array($row)) {
            continue;
        }
        $row = normalize_array_keys_lower($row);
        $sourceAppId = trim((string) ($row['application_id'] ?? ''));
        if ($sourceAppId === '') {
            continue;
        }

        $candidate = [
            'application_id' => $row['application_id'] ?? null,
            'status' => [
                'last_status' => $row['last_status'] ?? null,
                'last_heartbeat_at' => $row['last_heartbeat_at'] ?? null,
                'status_changed_at' => $row['status_changed_at'] ?? null,
            ],
        ];

        $threshold = max((int) ($row['heartbeat_interval_seconds'] ?? 0), 7);
        $statusSummary = determine_status($candidate, $threshold);
        if (($statusSummary['state'] ?? null) !== 'online') {
            continue;
        }

        $sourceDisplay = $row['custom_display_name'] ?? null;
        $sourceBase = $row['computer_name'] ?? $row['hostname'] ?? $row['application_id'] ?? 'Komputer';
        $sourceName = $sourceDisplay ? $sourceDisplay . ' (' . $sourceBase . ')' : $sourceBase;

        $rawLocalIps = [];
        if (!empty($row['local_ips_json'])) {
            $rawLocalIps = $row['local_ips_json'];
        } elseif (!empty($row['local_ip'])) {
            $rawLocalIps = [$row['local_ip']];
        }

        $sources[] = [
            'application_id' => $sourceAppId,
            'display_name' => $sourceName,
            'local_ip' => $row['local_ip'] ?? null,
            'local_ips' => $rawLocalIps,
            'status' => [
                'state' => $statusSummary['state'] ?? 'unknown',
            ],
        ];
    }

    $sourceCount = count($sources);

    return normalize_wake_on_lan_context([
        'available' => $sourceCount > 0 || !empty($localMacs),
        'source_count' => $sourceCount,
        'sources' => $sources,
        'panel_source' => !empty($localMacs),
        'target' => $target,
    ]);
}

function wake_on_lan_calculate_broadcast_addresses(array $ips): array
{
    $broadcasts = ['255.255.255.255'];

    foreach ($ips as $ip) {
        if (!is_string($ip) || $ip === '') {
            continue;
        }
        $trimmed = trim($ip);
        if (!filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            continue;
        }

        $parts = explode('.', $trimmed);
        if (count($parts) !== 4) {
            continue;
        }
        $parts[3] = '255';
        $broadcasts[] = implode('.', $parts);
    }

    return array_values(array_unique(array_filter($broadcasts, static function ($value) {
        return is_string($value) && $value !== '';
    })));
}

function wake_on_lan_send_magic_packet(string $mac, string $address = '255.255.255.255', int $port = 9): bool
{
    $normalized = network_normalize_mac_address($mac);
    if ($normalized === null) {
        return false;
    }

    if (!function_exists('socket_create')) {
        return false;
    }

    $hex = str_replace(':', '', $normalized);
    $binary = @hex2bin($hex);
    if ($binary === false) {
        return false;
    }

    $packet = str_repeat(chr(0xFF), 6) . str_repeat($binary, 16);

    $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if ($socket === false) {
        return false;
    }

    try {
        @socket_set_option($socket, SOL_SOCKET, SO_BROADCAST, 1);
        @socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
        $result = @socket_sendto($socket, $packet, strlen($packet), 0, $address, $port);
        return $result !== false;
    } finally {
        @socket_close($socket);
    }
}

function wake_on_lan_dispatch_from_panel(array $context): bool
{
    $target = $context['target'] ?? [];
    $macs = network_normalize_mac_list($target['mac_addresses'] ?? null);
    if (!$macs) {
        return false;
    }

    $localIps = [];
    if (isset($target['local_ips']) && is_array($target['local_ips'])) {
        $localIps = array_map('strval', $target['local_ips']);
    }
    if (!empty($target['local_ip'])) {
        $localIps[] = (string) $target['local_ip'];
    }
    $localIps = array_values(array_unique(array_filter($localIps, static function ($ip) {
        return is_string($ip) && $ip !== '';
    })));

    $broadcasts = wake_on_lan_calculate_broadcast_addresses($localIps);

    if (!empty($target['public_ip']) && is_string($target['public_ip'])) {
        $publicIp = trim($target['public_ip']);
        if (filter_var($publicIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $broadcasts[] = $publicIp;
        }
    }

    $broadcasts = array_values(array_unique($broadcasts));

    $sent = false;
    foreach ($macs as $mac) {
        $macSent = false;
        foreach ($broadcasts as $address) {
            if (wake_on_lan_send_magic_packet($mac, $address)) {
                $macSent = true;
                $sent = true;
            }
        }

        if (!$macSent) {
            // Try default broadcast if specific ones failed.
            if (wake_on_lan_send_magic_packet($mac)) {
                $sent = true;
            }
        }
    }

    return $sent;
}

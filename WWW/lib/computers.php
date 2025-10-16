<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';

class ComputerPermissionException extends RuntimeException
{
}

function computer_permission_blueprint(): array
{
    return [
        // Widoczność i publikacja
        'is_visible' => true,
        'view_metadata' => true,
        'view_activity' => true,
        'view_logs' => true,
        'view_location' => true,
        'view_screenshots' => true,
        'view_performance' => true,
        'view_security' => true,

        // Zarządzanie systemem
        'can_manage' => true,
        'manage_power' => true,
        'manage_terminal' => true,
        'queue_commands' => true,
        'manage_processes' => false,
        'manage_services' => false,
        'manage_updates' => false,
        'manage_software' => false,

        // Menedżer plików
        'file_manager_access' => true,
        'file_upload' => true,
        'file_download' => true,
        'file_delete' => true,
        'file_rename' => true,
        'file_edit' => true,

        // Komunikacja i wsparcie
        'allow_notifications' => true,
        'allow_user_chat' => true,
        'remote_clipboard' => false,
        'remote_support' => false,
        'remote_chat' => false,

        // Blokady i bezpieczeństwo
        'global_lockdown' => false,

        // Zaawansowane
        'allow_task_scheduling' => false,
        'allow_registry_edit' => false,
        'allow_script_execution' => false,
        'allow_remote_camera' => false,
        'allow_microphone' => false,
        'allow_screen_streaming' => false,

        // Personalizacja
        'can_rename' => true,
    ];
}

function temporarily_disabled_permission_keys(): array
{
    return [
        'remote_clipboard',
        'remote_support',
        'remote_chat',
        'allow_remote_camera',
        'allow_microphone',
        'allow_screen_streaming',
        'allow_task_scheduling',
        'allow_registry_edit',
        'allow_script_execution',
        'manage_processes',
        'manage_services',
        'manage_updates',
        'manage_software',
    ];
}

function core_permission_keys(): array
{
    return [
        'is_visible',
        'view_metadata',
        'view_activity',
        'view_logs',
        'can_manage',
        'manage_power',
        'manage_terminal',
        'queue_commands',
        'file_manager_access',
        'file_upload',
        'file_download',
        'file_delete',
        'file_rename',
        'file_edit',
        'can_rename',
    ];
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
    if (empty($permissions['global_lockdown'])) {
        return $permissions;
    }

    foreach ($permissions as $key => $value) {
        if ($key === 'global_lockdown') {
            continue;
        }

        $permissions[$key] = false;
    }

    $permissions['is_visible'] = false;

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

    $extraPayload = null;
    if ($row !== null) {
        if (array_key_exists('permissions_extra_json', $row)) {
            $extraPayload = $row['permissions_extra_json'];
            unset($computer['permissions_extra_json']);
        } elseif (array_key_exists('permissions_extra', $row)) {
            $extraPayload = $row['permissions_extra'];
            unset($computer['permissions_extra']);
        }
    } else {
        if (array_key_exists('permissions_extra_json', $computer)) {
            $extraPayload = $computer['permissions_extra_json'];
            unset($computer['permissions_extra_json']);
        } elseif (array_key_exists('permissions_extra', $computer)) {
            $extraPayload = $computer['permissions_extra'];
            unset($computer['permissions_extra']);
        }
    }

    if ($extraPayload !== null) {
        try {
            $decoded = json_decode((string) $extraPayload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $decoded = [];
        }

        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                if (array_key_exists($key, $result)) {
                    $result[$key] = normalize_permission_flag($value, $result[$key]);
                }
            }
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
    return array_values(array_diff(array_keys(default_computer_permissions()), core_permission_keys()));
}

function ensure_permission_profiles_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $sql = <<<'SQL'
        CREATE TABLE IF NOT EXISTS agent_permission_profiles (
            agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            flags_json LONGTEXT DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_permission_profiles_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL;

    try {
        $pdo->exec($sql);
    } catch (Throwable) {
        // ignore – table might not be creatable due to permissions; advanced permissions will be skipped
    }

    $ensured = true;
}

function fetch_advanced_permission_map(PDO $pdo, int $agentId): array
{
    try {
        ensure_permission_profiles_table($pdo);
    } catch (Throwable) {
        return [];
    }

    try {
        $stmt = $pdo->prepare('SELECT flags_json FROM agent_permission_profiles WHERE agent_id = :id LIMIT 1');
        $stmt->execute([':id' => $agentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }

    if (!$row) {
        return [];
    }

    try {
        $decoded = json_decode((string)($row['flags_json'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return [];
    }

    return is_array($decoded) ? $decoded : [];
}

function save_advanced_permission_map(PDO $pdo, int $agentId, array $permissions): void
{
    ensure_permission_profiles_table($pdo);

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO agent_permission_profiles (agent_id, flags_json, updated_at)
            VALUES (:id, :flags, NOW())
            ON DUPLICATE KEY UPDATE flags_json = VALUES(flags_json), updated_at = VALUES(updated_at)'
        );

        $stmt->execute([
            ':id' => $agentId,
            ':flags' => json_encode($permissions, JSON_THROW_ON_ERROR),
        ]);
    } catch (Throwable $exception) {
        throw new ComputerPermissionException('Nie udało się zapisać rozszerzonych uprawnień: ' . $exception->getMessage(), 0, $exception);
    }
}

function fetch_agent_permissions(PDO $pdo, int $agentId): array
{
    $defaults = default_computer_permissions();
    $coreKeys = core_permission_keys();
    $advancedKeys = advanced_permission_keys();

    $row = [];

    if ($coreKeys) {
        $columns = implode(', ', $coreKeys);

        try {
            $stmt = $pdo->prepare("SELECT {$columns} FROM agent_permissions WHERE agent_id = :id LIMIT 1");
            $stmt->execute([':id' => $agentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $exception) {
            if ($exception instanceof ComputerPermissionException) {
                throw $exception;
            }

            $row = [];
        }
    }

    $advanced = [];
    if ($advancedKeys) {
        try {
            $advanced = fetch_advanced_permission_map($pdo, $agentId);
        } catch (ComputerPermissionException $exception) {
            throw $exception;
        }
    }

    if (!$row && !$advanced) {
        return $defaults;
    }

    $normalized = [];
    foreach ($defaults as $key => $default) {
        if (in_array($key, $coreKeys, true)) {
            $normalized[$key] = normalize_permission_flag($row[$key] ?? null, $default);
        } else {
            $normalized[$key] = normalize_permission_flag($advanced[$key] ?? null, $default);
        }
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

function save_computer_permissions(PDO $pdo, string $applicationId, array $permissions): void
{
    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        throw new RuntimeException('Agent not found.');
    }

    $defaults = default_computer_permissions();
    $coreKeys = core_permission_keys();
    $advancedKeys = advanced_permission_keys();
    $normalized = [];
    foreach ($defaults as $key => $default) {
        $normalized[$key] = normalize_permission_flag($permissions[$key] ?? null, $default);
    }

    $normalized = apply_lockdown_rules($normalized);

    if ($coreKeys) {
        $columnSql = implode(', ', $coreKeys);
        $placeholderSql = implode(', ', array_map(static fn(string $key): string => ':' . $key, $coreKeys));
        $updateSql = implode(', ', array_map(static fn(string $key): string => $key . ' = VALUES(' . $key . ')', $coreKeys));

        $stmt = $pdo->prepare(
            'INSERT INTO agent_permissions (agent_id, ' . $columnSql . ', updated_at)
            VALUES (:agent_id, ' . $placeholderSql . ', NOW())
            ON DUPLICATE KEY UPDATE ' . $updateSql . ', updated_at = VALUES(updated_at)'
        );

        $params = [':agent_id' => $agentId];
        foreach ($coreKeys as $key) {
            $params[':' . $key] = $normalized[$key] ? 1 : 0;
        }

        $stmt->execute($params);
    }

    if ($advancedKeys) {
        $advancedPayload = [];
        foreach ($advancedKeys as $key) {
            $advancedPayload[$key] = $normalized[$key];
        }

        save_advanced_permission_map($pdo, $agentId, $advancedPayload);
    }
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
    try {
        ensure_permission_profiles_table($pdo);
    } catch (Throwable) {
        // ignore – table może jeszcze nie istnieć
    }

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
            hw.collected_at,
            perm.is_visible AS permissions_is_visible,
            perm.view_metadata AS permissions_view_metadata,
            perm.view_activity AS permissions_view_activity,
            perm.view_logs AS permissions_view_logs,
            perm.can_manage AS permissions_can_manage,
            perm.manage_power AS permissions_manage_power,
            perm.manage_terminal AS permissions_manage_terminal,
            perm.queue_commands AS permissions_queue_commands,
            perm.file_manager_access AS permissions_file_manager_access,
            perm.file_upload AS permissions_file_upload,
            perm.file_download AS permissions_file_download,
            perm.file_delete AS permissions_file_delete,
            perm.file_rename AS permissions_file_rename,
            perm.file_edit AS permissions_file_edit,
            perm.can_rename AS permissions_can_rename,
            prof.flags_json AS permissions_extra_json
        FROM agents a
        LEFT JOIN agent_labels lbl ON lbl.agent_id = a.id
        LEFT JOIN agent_status st ON st.agent_id = a.id
        LEFT JOIN agent_hardware hw ON hw.agent_id = a.id
        LEFT JOIN agent_permissions perm ON perm.agent_id = a.id
        LEFT JOIN agent_permission_profiles prof ON prof.agent_id = a.id
        ORDER BY a.application_id ASC
    SQL;

    try {
        $stmt = $pdo->query($sql);
    } catch (PDOException $exception) {
        if ($exception->getCode() === '42S02') {
            $fallbackSql = str_replace(",\n            prof.flags_json AS permissions_extra_json", '', $sql);
            $fallbackSql = str_replace("\n        LEFT JOIN agent_permission_profiles prof ON prof.agent_id = a.id", '', $fallbackSql);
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
        $computer['status_summary'] = determine_status($computer, (int) ($computer['heartbeat_interval_seconds'] ?? 180));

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
        // labels table missing – ignore
    }

    try {
        $hardwareStmt = $pdo->prepare('SELECT cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, agent_is_admin, agent_autostart_enabled, monitor_count, monitors, collected_at FROM agent_hardware WHERE agent_id = :id LIMIT 1');
        $hardwareStmt->execute([':id' => $agent['id'] ?? 0]);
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

    if (isset($agent['id'])) {
        try {
            $agent['permissions'] = fetch_agent_permissions($pdo, (int) $agent['id']);
        } catch (Throwable) {
            $agent['permissions'] = default_computer_permissions();
        }
    } else {
        $agent['permissions'] = default_computer_permissions();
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
        if (!$permissions['can_manage']) {
            throw new ComputerPermissionException('Zarządzanie tym komputerem jest zablokowane przez administratora.');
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
        'permissions' => $computer['permissions'] ?? default_computer_permissions(),
    ];
}

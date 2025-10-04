<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';

function apply_hardware_data(array &$computer, array $hardware): void
{
    $normalize = static function ($value): ?string {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);
        return $string === '' ? null : $string;
    };

    $cpu = $normalize($hardware['cpu_model'] ?? $hardware['cpu'] ?? null);
    if ($cpu !== null) {
        $computer['cpu_name'] = $cpu;
    }

    $gpu = $normalize($hardware['gpu_model'] ?? $hardware['gpu'] ?? null);
    if ($gpu !== null) {
        $computer['gpu_name'] = $gpu;
    }

    if (isset($hardware['ram_mb']) && $hardware['ram_mb'] !== null && $hardware['ram_mb'] !== '') {
        $computer['ram_mb'] = (float) $hardware['ram_mb'];
    }

    $osName = $normalize($hardware['os_name'] ?? null);
    $osVersion = $normalize($hardware['os_version'] ?? null);
    if ($osName !== null) {
        $computer['os_name'] = $osName;
    }
    if ($osVersion !== null) {
        $computer['os_version'] = $osVersion;
    }
    if ($osName !== null || $osVersion !== null) {
        $computer['os'] = trim(implode(' ', array_filter([$osName, $osVersion], static fn($part) => $part !== null)));
    }

    $agentVersion = $normalize($hardware['agent_version'] ?? null);
    if ($agentVersion !== null) {
        $computer['agent_version'] = $agentVersion;
    }

    if (isset($hardware['collected_at']) && $hardware['collected_at'] !== null) {
        $computer['hardware_collected_at'] = $hardware['collected_at'];
    }
}

function fetch_computers(PDO $pdo): array
{
    $computers = [];

    try {
        $stmt = $pdo->query('SELECT * FROM systeminfo ORDER BY application_id ASC');
    } catch (Throwable $e) {
        try {
            $stmt = $pdo->query('SELECT * FROM systeminfo_computers ORDER BY application_id ASC');
        } catch (Throwable $inner) {
            return [];
        }
    }

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $row = normalize_array_keys_lower($row);
        $id = $row['application_id'] ?? null;
        if (!$id) {
            $id = uniqid('unknown_', true);
        }
        $computers[$id] = $row;
    }

    try {
        $labelsStmt = $pdo->query('SELECT application_id, display_name FROM systeminfo_computer_labels');
        while ($label = $labelsStmt->fetch(PDO::FETCH_ASSOC)) {
            $label = normalize_array_keys_lower($label);
            $id = $label['application_id'] ?? null;
            if (!$id) {
                continue;
            }
            $computers[$id]['custom_display_name'] = trim((string) ($label['display_name'] ?? '')) ?: null;
        }
    } catch (Throwable $e) {
        // tabela z etykietami może nie istnieć
    }

    try {
        $hardwareStmt = $pdo->query('SELECT application_id, cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, collected_at FROM systeminfo_hardware');
        while ($hardware = $hardwareStmt->fetch(PDO::FETCH_ASSOC)) {
            $hardware = normalize_array_keys_lower($hardware);
            $id = $hardware['application_id'] ?? null;
            if (!$id) {
                continue;
            }
            if (!isset($computers[$id])) {
                $computers[$id] = ['application_id' => $id];
            }
            apply_hardware_data($computers[$id], $hardware);
        }
    } catch (Throwable $e) {
        // tabela sprzętowa może nie istnieć
    }

    try {
        $statusStmt = $pdo->query('SELECT application_id, last_status, last_heartbeat_at, status_changed_at FROM systeminfo_status');
        while ($status = $statusStmt->fetch(PDO::FETCH_ASSOC)) {
            $status = normalize_array_keys_lower($status);
            $id = $status['application_id'] ?? null;
            if (!$id) {
                continue;
            }
            $computers[$id]['status'] = $status;
        }
    } catch (Throwable $e) {
        // brak tabeli statusów – kontynuuj z samą listą komputerów
    }

    foreach ($computers as &$computer) {
        $computer['search_index'] = build_search_index($computer);
        $computer['status_summary'] = determine_status($computer);
    }

    usort($computers, static function (array $a, array $b) {
        return strcmp((string)($a['computer_name'] ?? $a['hostname'] ?? $a['application_id']), (string)($b['computer_name'] ?? $b['hostname'] ?? $b['application_id']));
    });

    return $computers;
}

function fetch_computer(PDO $pdo, string $applicationId): ?array
{
    $computer = null;
    try {
        $stmt = $pdo->prepare('SELECT * FROM systeminfo WHERE application_id = :app LIMIT 1');
        $stmt->execute([':app' => $applicationId]);
        if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $computer = normalize_array_keys_lower($row);
        } else {
            $computer = ['application_id' => $applicationId];
        }
    } catch (Throwable $e) {
        $computer = ['application_id' => $applicationId];
    }

    try {
        $labelsStmt = $pdo->prepare('SELECT display_name FROM systeminfo_computer_labels WHERE application_id = :app LIMIT 1');
        $labelsStmt->execute([':app' => $applicationId]);
        if ($label = $labelsStmt->fetch(PDO::FETCH_ASSOC)) {
            $computer['custom_display_name'] = trim((string) ($label['display_name'] ?? '')) ?: null;
        }
    } catch (Throwable $e) {
        // tabela z etykietami może nie istnieć
    }

    try {
        $hardwareStmt = $pdo->prepare('SELECT cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, collected_at FROM systeminfo_hardware WHERE application_id = :app LIMIT 1');
        $hardwareStmt->execute([':app' => $applicationId]);
        if ($hardware = $hardwareStmt->fetch(PDO::FETCH_ASSOC)) {
            apply_hardware_data($computer, normalize_array_keys_lower($hardware));
        }
    } catch (Throwable $e) {
        // tabela sprzętowa może nie istnieć
    }

    try {
        $statusStmt = $pdo->prepare('SELECT application_id, last_status, last_heartbeat_at, status_changed_at FROM systeminfo_status WHERE application_id = :app');
        $statusStmt->execute([':app' => $applicationId]);
        if ($status = $statusStmt->fetch(PDO::FETCH_ASSOC)) {
            $computer['status'] = normalize_array_keys_lower($status);
        }
    } catch (Throwable $e) {
        // status table missing
    }

    $computer['search_index'] = build_search_index($computer);
    $computer['status_summary'] = determine_status($computer);

    return $computer;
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
    $displayName = $displayName !== null ? trim($displayName) : null;

    $pdo->beginTransaction();
    try {
        if ($displayName === null || $displayName === '') {
            $delete = $pdo->prepare('DELETE FROM systeminfo_computer_labels WHERE application_id = :app');
            $delete->execute([':app' => $applicationId]);
        } else {
            $upsert = $pdo->prepare('INSERT INTO systeminfo_computer_labels (application_id, display_name, updated_at)
                VALUES (:app, :name, NOW())
                ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), updated_at = VALUES(updated_at)');
            $upsert->execute([':app' => $applicationId, ':name' => $displayName]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function queue_remote_action(PDO $pdo, string $applicationId, string $actionType, array $payload = [], ?string $requestedBy = null): int
{
    $actionType = strtoupper(trim($actionType));
    $requestedBy = $requestedBy !== null ? trim($requestedBy) : null;

    $stmt = $pdo->prepare('INSERT INTO systeminfo_remote_actions (application_id, action_type, payload, status, requested_by)
        VALUES (:app, :type, :payload, :status, :requested_by)');

    $stmt->execute([
        ':app' => $applicationId,
        ':type' => $actionType,
        ':payload' => $payload ? json_encode($payload, JSON_THROW_ON_ERROR) : null,
        ':status' => 'pending',
        ':requested_by' => $requestedBy,
    ]);

    return (int) $pdo->lastInsertId();
}

function verify_computer_token(PDO $pdo, string $applicationId, string $token): bool
{
    try {
        $stmt = $pdo->prepare('SELECT token FROM systeminfo_computers WHERE application_id = :app LIMIT 1');
        $stmt->execute([':app' => $applicationId]);
    } catch (Throwable $e) {
        return false;
    }

    $stored = $stmt->fetchColumn();

    if ($stored === false) {
        return false;
    }

    return hash_equals((string) $stored, $token);
}

function serialize_computer_payload(array $computer, ?string $preferredTimezone = null): array
{
    $summary = $computer['status_summary'] ?? determine_status($computer);
    $baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer';
    $customName = $computer['custom_display_name'] ?? null;
    $displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

    [$lat, $lng] = explode_loc($computer['loc'] ?? $computer['location'] ?? null);
    if ((!$lat || !$lng) && !empty($computer['latitude']) && !empty($computer['longitude'])) {
        $lat = $lat ?: (string) $computer['latitude'];
        $lng = $lng ?: (string) $computer['longitude'];
    }

    $locationParts = array_filter([
        $computer['city'] ?? null,
        $computer['region'] ?? null,
        $computer['country'] ?? null,
    ]);
    $locationLabel = $locationParts ? implode(', ', $locationParts) : null;

    $lastHeartbeat = $summary['last_heartbeat'] ?? null;
    $statusChangedAt = $summary['status_changed_at'] ?? null;

    return [
        'application_id' => $computer['application_id'] ?? null,
        'display_name' => $displayName,
        'base_name' => $baseName,
        'custom_display_name' => $customName,
        'hostname' => $computer['hostname'] ?? null,
        'status' => [
            'state' => $summary['state'] ?? 'unknown',
            'label' => $summary['label'] ?? 'Brak danych',
            'last_status' => $summary['last_status'] ?? null,
            'last_heartbeat' => $lastHeartbeat instanceof DateTimeImmutable ? $lastHeartbeat->format(DATE_ATOM) : null,
            'last_heartbeat_local' => $lastHeartbeat instanceof DateTimeImmutable ? format_datetime($lastHeartbeat, $preferredTimezone) : null,
            'last_heartbeat_diff' => diff_for_humans($lastHeartbeat),
            'status_changed_at' => $statusChangedAt instanceof DateTimeImmutable ? $statusChangedAt->format(DATE_ATOM) : null,
        ],
        'timezone' => $computer['timezone'] ?? null,
        'location' => [
            'label' => $locationLabel,
            'city' => $computer['city'] ?? null,
            'region' => $computer['region'] ?? null,
            'country' => $computer['country'] ?? null,
            'latitude' => $lat,
            'longitude' => $lng,
            'ip' => $computer['ip'] ?? $computer['ip_address'] ?? $computer['public_ip'] ?? null,
        ],
        'hardware' => [
            'cpu' => $computer['cpu_name'] ?? $computer['cpu'] ?? null,
            'gpu' => $computer['gpu_name'] ?? $computer['gpu'] ?? null,
            'ram_mb' => isset($computer['ram_mb']) ? (float) $computer['ram_mb'] : null,
            'os' => trim(($computer['os_name'] ?? $computer['os'] ?? '') . ' ' . ($computer['os_version'] ?? '')) ?: null,
            'agent_version' => $computer['agent_version'] ?? null,
            'collected_at' => $computer['hardware_collected_at'] ?? null,
        ],
        'search_index' => $computer['search_index'] ?? build_search_index($computer),
        'map_url' => ($lat && $lng) ? 'https://www.google.com/maps?q=' . rawurlencode($lat . ',' . $lng) : null,
    ];
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/utils.php';

function network_map_ensure_tables(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_network_maps (
        agent_id BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY,
        map_json LONGTEXT NULL,
        collected_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_agent_network_map_agent
            FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
    ) ENGINE=InnoDB
      DEFAULT CHARSET=utf8mb4
      COLLATE=utf8mb4_general_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_network_device_labels (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        agent_id BIGINT(20) UNSIGNED NOT NULL,
        device_key VARCHAR(255) NOT NULL,
        custom_name VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_agent_device_label (agent_id, device_key),
        KEY idx_agent_id (agent_id),
        CONSTRAINT fk_agent_network_device_label_agent
            FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
    ) ENGINE=InnoDB
      DEFAULT CHARSET=utf8mb4
      COLLATE=utf8mb4_general_ci');
}

function network_map_save(PDO $pdo, int $agentId, array $map, ?string $collectedAt): void
{
    network_map_ensure_tables($pdo);

    $normalizedCollectedAt = network_map_normalize_datetime($collectedAt ?? ($map['collected_at'] ?? null));
    $sanitized = network_map_sanitize_payload($map);

    $stmt = $pdo->prepare('INSERT INTO agent_network_maps (agent_id, map_json, collected_at)
        VALUES (:id, :map, :collected_at)
        ON DUPLICATE KEY UPDATE map_json = VALUES(map_json), collected_at = VALUES(collected_at), updated_at = CURRENT_TIMESTAMP');
    $stmt->execute([
        ':id' => $agentId,
        ':map' => json_encode($sanitized, JSON_THROW_ON_ERROR),
        ':collected_at' => $normalizedCollectedAt,
    ]);
}

function network_map_fetch(PDO $pdo, int $agentId): ?array
{
    network_map_ensure_tables($pdo);

    $stmt = $pdo->prepare('SELECT map_json, collected_at, updated_at FROM agent_network_maps WHERE agent_id = :id LIMIT 1');
    $stmt->execute([':id' => $agentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$row) {
        return null;
    }

    $map = null;
    try {
        $map = json_decode((string) ($row['map_json'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        $map = null;
    }

    if (!is_array($map)) {
        $map = [];
    }

    if (!isset($map['collected_at']) && isset($row['collected_at'])) {
        $map['collected_at'] = $row['collected_at'];
    }

    $map['updated_at'] = $row['updated_at'] ?? null;

    return $map;
}

function network_map_fetch_labels(PDO $pdo, int $agentId): array
{
    network_map_ensure_tables($pdo);

    $stmt = $pdo->prepare('SELECT device_key, custom_name FROM agent_network_device_labels WHERE agent_id = :id');
    $stmt->execute([':id' => $agentId]);

    $result = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $key = isset($row['device_key']) ? trim((string) $row['device_key']) : '';
        $name = isset($row['custom_name']) ? trim((string) $row['custom_name']) : '';
        if ($key !== '' && $name !== '') {
            $result[$key] = $name;
        }
    }

    return $result;
}

function network_map_upsert_label(PDO $pdo, int $agentId, string $deviceKey, string $customName): void
{
    network_map_ensure_tables($pdo);

    $normalizedKey = network_map_normalize_device_key($deviceKey);
    if ($normalizedKey === '') {
        throw new InvalidArgumentException('Niepoprawny identyfikator urządzenia.');
    }

    $normalizedName = trim(mb_substr($customName, 0, 255));

    if ($normalizedName === '') {
        $delete = $pdo->prepare('DELETE FROM agent_network_device_labels WHERE agent_id = :id AND device_key = :key');
        $delete->execute([
            ':id' => $agentId,
            ':key' => $normalizedKey,
        ]);
        return;
    }

    $stmt = $pdo->prepare('INSERT INTO agent_network_device_labels (agent_id, device_key, custom_name)
        VALUES (:id, :key, :name)
        ON DUPLICATE KEY UPDATE custom_name = VALUES(custom_name), updated_at = CURRENT_TIMESTAMP');
    $stmt->execute([
        ':id' => $agentId,
        ':key' => $normalizedKey,
        ':name' => $normalizedName,
    ]);
}

function network_map_apply_labels(array &$map, array $labels): void
{
    if (!isset($map['devices']) || !is_array($map['devices'])) {
        return;
    }

    foreach ($map['devices'] as &$device) {
        if (!is_array($device)) {
            continue;
        }
        $key = isset($device['device_key']) ? (string) $device['device_key'] : '';
        if ($key === '' || !isset($labels[$key])) {
            continue;
        }
        $device['custom_name'] = $labels[$key];
    }
    unset($device);
}

function network_map_normalize_device_key(string $deviceKey): string
{
    $normalized = trim($deviceKey);
    if ($normalized === '') {
        return '';
    }
    return mb_substr($normalized, 0, 200);
}

function network_map_normalize_datetime($value): string
{
    if ($value instanceof DateTimeInterface) {
        return $value->format('Y-m-d H:i:s');
    }

    if (is_numeric($value)) {
        return gmdate('Y-m-d H:i:s', (int) $value);
    }

    if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed !== '') {
            try {
                $parsed = new DateTimeImmutable($trimmed);
                return $parsed->format('Y-m-d H:i:s');
            } catch (Throwable) {
                return gmdate('Y-m-d H:i:s');
            }
        }
    }

    return gmdate('Y-m-d H:i:s');
}

function network_map_sanitize_payload(array $payload): array
{
    $devices = [];
    $seenKeys = [];
    $deviceItems = isset($payload['devices']) && is_array($payload['devices']) ? $payload['devices'] : [];
    foreach ($deviceItems as $item) {
        if (!is_array($item)) {
            continue;
        }
        $normalized = network_map_normalize_device($item);
        if ($normalized === null) {
            continue;
        }
        $key = $normalized['device_key'];
        if (isset($seenKeys[$key])) {
            continue;
        }
        $seenKeys[$key] = true;
        $devices[] = $normalized;
        if (count($devices) >= 500) {
            break;
        }
    }

    $interfaces = [];
    $ifaceItems = isset($payload['interfaces']) && is_array($payload['interfaces']) ? $payload['interfaces'] : [];
    foreach ($ifaceItems as $iface) {
        if (!is_array($iface)) {
            continue;
        }
        $normalized = network_map_normalize_interface($iface);
        if ($normalized === null) {
            continue;
        }
        $interfaces[] = $normalized;
        if (count($interfaces) >= 100) {
            break;
        }
    }

    $summary = [];
    if (isset($payload['summary']) && is_array($payload['summary'])) {
        $summary = network_map_normalize_summary($payload['summary']);
    }

    return [
        'collected_at' => network_map_normalize_datetime($payload['collected_at'] ?? null),
        'summary' => $summary,
        'interfaces' => $interfaces,
        'devices' => $devices,
    ];
}

function network_map_normalize_interface(array $interface): ?array
{
    $name = network_map_trim_string($interface['name'] ?? $interface['id'] ?? null, 150);
    $display = network_map_trim_string($interface['display_name'] ?? $interface['label'] ?? null, 180);
    $type = network_map_trim_string($interface['type'] ?? null, 80);
    $gateway = network_map_trim_string($interface['gateway'] ?? null, 120);
    $mac = network_map_trim_mac($interface['mac'] ?? null);

    $ipv4 = [];
    $ipv4List = isset($interface['ipv4']) && is_array($interface['ipv4']) ? $interface['ipv4'] : [];
    foreach ($ipv4List as $candidate) {
        $val = network_map_trim_string($candidate, 64);
        if ($val !== '' && !in_array($val, $ipv4, true)) {
            $ipv4[] = $val;
        }
        if (count($ipv4) >= 10) {
            break;
        }
    }

    $ipv6 = [];
    $ipv6List = isset($interface['ipv6']) && is_array($interface['ipv6']) ? $interface['ipv6'] : [];
    foreach ($ipv6List as $candidate) {
        $val = network_map_trim_string($candidate, 80);
        if ($val !== '' && !in_array($val, $ipv6, true)) {
            $ipv6[] = $val;
        }
        if (count($ipv6) >= 10) {
            break;
        }
    }

    if ($name === '' && $display === '' && !$ipv4 && !$ipv6 && $mac === '') {
        return null;
    }

    return [
        'name' => $name !== '' ? $name : ($display !== '' ? $display : null),
        'display_name' => $display,
        'type' => $type !== '' ? $type : null,
        'gateway' => $gateway !== '' ? $gateway : null,
        'mac' => $mac !== '' ? $mac : null,
        'ipv4' => $ipv4,
        'ipv6' => $ipv6,
    ];
}

function network_map_normalize_device(array $device): ?array
{
    $key = network_map_normalize_device_key($device['device_key'] ?? $device['key'] ?? '');
    if ($key === '') {
        return null;
    }

    $name = network_map_trim_string($device['name'] ?? $device['hostname'] ?? null, 180);
    $custom = network_map_trim_string($device['custom_name'] ?? null, 255);
    $ip = network_map_trim_string($device['ip'] ?? $device['address'] ?? null, 80);
    $mac = network_map_trim_mac($device['mac'] ?? null);
    $category = network_map_trim_string($device['category'] ?? null, 120);
    $vendor = network_map_trim_string($device['vendor'] ?? $device['manufacturer'] ?? null, 180);
    $note = network_map_trim_string($device['note'] ?? null, 255);
    $source = network_map_trim_string($device['source'] ?? null, 120);
    $lastSeen = network_map_normalize_datetime($device['last_seen'] ?? null);
    $iface = network_map_trim_string($device['interface'] ?? null, 180);
    $isGateway = isset($device['is_gateway']) ? (bool) $device['is_gateway'] : false;

    return [
        'device_key' => $key,
        'name' => $name !== '' ? $name : null,
        'custom_name' => $custom !== '' ? $custom : null,
        'ip' => $ip !== '' ? $ip : null,
        'mac' => $mac !== '' ? $mac : null,
        'category' => $category !== '' ? $category : null,
        'vendor' => $vendor !== '' ? $vendor : null,
        'note' => $note !== '' ? $note : null,
        'source' => $source !== '' ? $source : null,
        'last_seen' => $lastSeen,
        'interface' => $iface !== '' ? $iface : null,
        'is_gateway' => $isGateway,
    ];
}

function network_map_normalize_summary(array $summary): array
{
    $result = [];
    $intKeys = ['device_count', 'interface_count', 'gateway_count'];
    foreach ($intKeys as $key) {
        if (isset($summary[$key]) && is_numeric($summary[$key])) {
            $result[$key] = (int) $summary[$key];
        }
    }

    $notes = [];
    if (isset($summary['notes']) && is_array($summary['notes'])) {
        foreach ($summary['notes'] as $note) {
            $trimmed = network_map_trim_string($note, 200);
            if ($trimmed !== '') {
                $notes[] = $trimmed;
            }
            if (count($notes) >= 20) {
                break;
            }
        }
    }

    if ($notes) {
        $result['notes'] = $notes;
    }

    return $result;
}

function network_map_trim_string($value, int $maxLength = 255): string
{
    if ($value === null) {
        return '';
    }
    if (!is_scalar($value)) {
        return '';
    }

    $text = trim((string) $value);
    if ($text === '') {
        return '';
    }

    if (function_exists('mb_substr')) {
        $text = mb_substr($text, 0, $maxLength);
    } else {
        $text = substr($text, 0, $maxLength);
    }

    return $text;
}

function network_map_trim_mac($value): string
{
    $text = network_map_trim_string($value, 64);
    if ($text === '') {
        return '';
    }

    $normalized = strtoupper(str_replace(['-', '.'], [':', ':'], $text));
    if (!preg_match('/^[0-9A-F:]{5,}$/', $normalized)) {
        return '';
    }

    return $normalized;
}

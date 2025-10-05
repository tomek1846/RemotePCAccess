<?php
declare(strict_types=1);

use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

function api_json(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function generate_application_id(PDO $pdo): string
{
    do {
        $id = str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
        $stmt = $pdo->prepare('SELECT 1 FROM agents WHERE application_id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $exists = (bool) $stmt->fetchColumn();
    } while ($exists);

    return $id;
}

$raw = file_get_contents('php://input');
if ($raw === false || trim($raw) === '') {
    api_json(['success' => false, 'error' => 'NO_PAYLOAD'], 400);
}

try {
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    api_json([
        'success' => false,
        'error' => 'INVALID_JSON',
        'message' => $exception->getMessage(),
    ], 400);
}

if (!is_array($data)) {
    api_json(['success' => false, 'error' => 'INVALID_PAYLOAD'], 400);
}

$ipinfo = isset($data['ipinfo']) && is_array($data['ipinfo']) ? $data['ipinfo'] : [];
$local = isset($data['local']) && is_array($data['local']) ? $data['local'] : [];

$token = bin2hex(random_bytes(20));
$applicationId = generate_application_id($pdo);

$computerName = trim((string) ($local['computer_name'] ?? '')) ?: null;
$hostname = trim((string) ($ipinfo['hostname'] ?? $local['hostname'] ?? '')) ?: null;
$timezone = trim((string) ($ipinfo['timezone'] ?? $local['timezone'] ?? '')) ?: null;
$ipAddress = trim((string) ($ipinfo['ip'] ?? '')) ?: null;
$countryCode = trim((string) ($ipinfo['country'] ?? '')) ?: null;
$countryName = trim((string) ($ipinfo['country_name'] ?? $ipinfo['country'] ?? '')) ?: null;
$region = trim((string) ($ipinfo['region'] ?? '')) ?: null;
$city = trim((string) ($ipinfo['city'] ?? '')) ?: null;
$loc = trim((string) ($ipinfo['loc'] ?? '')) ?: null;

$latitude = null;
$longitude = null;
if ($loc && str_contains($loc, ',')) {
    [$latRaw, $lngRaw] = array_map('trim', explode(',', $loc));
    $latitude = $latRaw !== '' ? $latRaw : null;
    $longitude = $lngRaw !== '' ? $lngRaw : null;
}

$now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
$collectedAt = isset($local['collected_at']) ? trim((string) $local['collected_at']) : null;

$pdo->beginTransaction();

try {
    $agentStmt = $pdo->prepare('INSERT INTO agents (
        application_id,
        token,
        computer_name,
        hostname,
        display_timezone,
        country_code,
        country_name,
        region,
        city,
        latitude,
        longitude,
        ip_address,
        agent_version,
        last_seen_at,
        created_at,
        updated_at
    ) VALUES (
        :application_id,
        :token,
        :computer_name,
        :hostname,
        :timezone,
        :country_code,
        :country_name,
        :region,
        :city,
        :latitude,
        :longitude,
        :ip_address,
        :agent_version,
        :last_seen_at,
        :created_at,
        :updated_at
    )');

    $agentStmt->execute([
        ':application_id' => $applicationId,
        ':token' => $token,
        ':computer_name' => $computerName,
        ':hostname' => $hostname,
        ':timezone' => $timezone,
        ':country_code' => $countryCode,
        ':country_name' => $countryName,
        ':region' => $region,
        ':city' => $city,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':ip_address' => $ipAddress,
        ':agent_version' => trim((string) ($local['agent_version'] ?? '')) ?: null,
        ':last_seen_at' => $now,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);

    $agentId = (int) $pdo->lastInsertId();

    $metaStmt = $pdo->prepare('INSERT INTO agent_metadata (agent_id, ipinfo_json, local_json, created_at)
        VALUES (:agent_id, :ipinfo, :local, :created_at)');
    $metaStmt->execute([
        ':agent_id' => $agentId,
        ':ipinfo' => $ipinfo ? json_encode($ipinfo, JSON_UNESCAPED_UNICODE) : null,
        ':local' => $local ? json_encode($local, JSON_UNESCAPED_UNICODE) : null,
        ':created_at' => $now,
    ]);

    $hardwareStmt = $pdo->prepare('INSERT INTO agent_hardware (
        agent_id,
        cpu_model,
        gpu_model,
        ram_mb,
        os_name,
        os_version,
        agent_version,
        collected_at,
        updated_at
    ) VALUES (
        :agent_id,
        :cpu,
        :gpu,
        :ram,
        :os_name,
        :os_version,
        :agent_version,
        :collected_at,
        :updated_at
    ) ON DUPLICATE KEY UPDATE
        cpu_model = VALUES(cpu_model),
        gpu_model = VALUES(gpu_model),
        ram_mb = VALUES(ram_mb),
        os_name = VALUES(os_name),
        os_version = VALUES(os_version),
        agent_version = VALUES(agent_version),
        collected_at = COALESCE(VALUES(collected_at), collected_at),
        updated_at = VALUES(updated_at)');

    $hardwareStmt->execute([
        ':agent_id' => $agentId,
        ':cpu' => trim((string) ($local['cpu'] ?? '')) ?: null,
        ':gpu' => trim((string) ($local['gpu'] ?? '')) ?: null,
        ':ram' => isset($local['ram_mb']) ? (int) $local['ram_mb'] : null,
        ':os_name' => trim((string) ($local['os_name'] ?? '')) ?: null,
        ':os_version' => trim((string) ($local['os_version'] ?? '')) ?: null,
        ':agent_version' => trim((string) ($local['agent_version'] ?? '')) ?: null,
        ':collected_at' => $collectedAt ?: null,
        ':updated_at' => $now,
    ]);

    $statusStmt = $pdo->prepare('INSERT INTO agent_status (
        agent_id,
        last_status,
        last_heartbeat_at,
        status_changed_at,
        heartbeat_interval_seconds,
        updated_at
    ) VALUES (
        :agent_id,
        :status,
        :heartbeat,
        :changed,
        :interval,
        :updated_at
    ) ON DUPLICATE KEY UPDATE
        last_status = VALUES(last_status),
        last_heartbeat_at = VALUES(last_heartbeat_at),
        status_changed_at = VALUES(status_changed_at),
        heartbeat_interval_seconds = VALUES(heartbeat_interval_seconds),
        updated_at = VALUES(updated_at)');

    $statusStmt->execute([
        ':agent_id' => $agentId,
        ':status' => 'ONLINE',
        ':heartbeat' => $collectedAt ?: $now,
        ':changed' => $now,
        ':interval' => 30,
        ':updated_at' => $now,
    ]);

    $eventStmt = $pdo->prepare('INSERT INTO agent_events (
        agent_id,
        event_type,
        event_status,
        details,
        created_at
    ) VALUES (
        :agent_id,
        :type,
        :status,
        :details,
        :created_at
    )');

    $eventStmt->execute([
        ':agent_id' => $agentId,
        ':type' => 'REGISTERED',
        ':status' => 'success',
        ':details' => json_encode(['computer_name' => $computerName, 'ip' => $ipAddress], JSON_UNESCAPED_UNICODE),
        ':created_at' => $now,
    ]);

    $pdo->commit();
} catch (Throwable $exception) {
    $pdo->rollBack();
    api_json([
        'success' => false,
        'error' => 'REGISTRATION_FAILED',
        'message' => $exception->getMessage(),
    ], 500);
}

api_json([
    'success' => true,
    'application_id' => $applicationId,
    'token' => $token,
]);
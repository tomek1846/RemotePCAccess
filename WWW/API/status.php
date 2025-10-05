<?php
declare(strict_types=1);

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

function api_json(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function read_body(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') === 0) {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            return [];
        }
    }

    if ($_POST) {
        return $_POST;
    }

    return [];
}

$data = read_body();
$applicationId = isset($data['application_id']) ? trim((string) $data['application_id']) : '';
$token = isset($data['token']) ? trim((string) $data['token']) : '';
$statusRaw = isset($data['status']) ? strtoupper(trim((string) $data['status'])) : '';
$heartbeatAt = isset($data['heartbeat_at']) ? trim((string) $data['heartbeat_at']) : '';
$interval = isset($data['heartbeat_interval']) ? (int) $data['heartbeat_interval'] : null;

if ($applicationId === '' || $token === '' || $statusRaw === '') {
    api_json([
        'success' => false,
        'error' => 'MISSING_PARAMETERS',
    ], 400);
}

$allowedStatuses = ['ONLINE', 'OFFLINE', 'UNKNOWN'];
if (!in_array($statusRaw, $allowedStatuses, true)) {
    api_json([
        'success' => false,
        'error' => 'INVALID_STATUS',
    ], 400);
}

$authStmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
$authStmt->execute([':app' => $applicationId]);
$agent = $authStmt->fetch(PDO::FETCH_ASSOC);

if (!$agent || !hash_equals((string) $agent['token'], $token)) {
    api_json([
        'success' => false,
        'error' => 'INVALID_TOKEN',
    ], 403);
}

$agentId = (int) $agent['id'];
$now = (new DateTimeImmutable('now', new DateTimeZone('UTC')));
if ($heartbeatAt !== '') {
    try {
        $heartbeat = new DateTimeImmutable($heartbeatAt, new DateTimeZone('UTC'));
    } catch (Throwable) {
        $heartbeat = $now;
    }
} else {
    $heartbeat = $now;
}
$heartbeatFormatted = $heartbeat->format('Y-m-d H:i:s');
$nowFormatted = $now->format('Y-m-d H:i:s');

$pdo->beginTransaction();

try {
    $statusStmt = $pdo->prepare('SELECT last_status, status_changed_at FROM agent_status WHERE agent_id = :agent_id LIMIT 1 FOR UPDATE');
    $statusStmt->execute([':agent_id' => $agentId]);
    $current = $statusStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $lastStatus = strtoupper((string) ($current['last_status'] ?? ''));
    $statusChangedAt = $nowFormatted;
    if ($lastStatus === $statusRaw && !empty($current['status_changed_at'])) {
        $statusChangedAt = $current['status_changed_at'];
    }

    $updateStmt = $pdo->prepare('INSERT INTO agent_status (agent_id, last_status, last_heartbeat_at, status_changed_at, heartbeat_interval_seconds, updated_at)
        VALUES (:agent_id, :status, :heartbeat, :changed, :interval, :updated_at)
        ON DUPLICATE KEY UPDATE
            last_status = VALUES(last_status),
            last_heartbeat_at = VALUES(last_heartbeat_at),
            status_changed_at = VALUES(status_changed_at),
            heartbeat_interval_seconds = VALUES(heartbeat_interval_seconds),
            updated_at = VALUES(updated_at)');

    $updateStmt->execute([
        ':agent_id' => $agentId,
        ':status' => $statusRaw,
        ':heartbeat' => $heartbeatFormatted,
        ':changed' => $statusChangedAt,
        ':interval' => $interval !== null && $interval > 0 ? $interval : 30,
        ':updated_at' => $nowFormatted,
    ]);

    $pdo->prepare('UPDATE agents SET last_seen_at = :seen, updated_at = :updated WHERE id = :id')->execute([
        ':seen' => $nowFormatted,
        ':updated' => $nowFormatted,
        ':id' => $agentId,
    ]);

    $pdo->commit();
} catch (Throwable $exception) {
    $pdo->rollBack();
    api_json([
        'success' => false,
        'error' => 'UPDATE_FAILED',
        'message' => $exception->getMessage(),
    ], 500);
}

api_json([
    'success' => true,
    'status' => $statusRaw,
    'heartbeat_at' => $heartbeat->format(DateTimeInterface::ATOM),
]);
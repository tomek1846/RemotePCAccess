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

function read_body(): array
{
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

$data = read_body();
$applicationId = isset($data['application_id']) ? trim((string) $data['application_id']) : '';
$token = isset($data['token']) ? trim((string) $data['token']) : '';
$event = isset($data['event']) && is_array($data['event']) ? $data['event'] : [];
$timestamp = isset($data['timestamp']) ? trim((string) $data['timestamp']) : '';

if ($applicationId === '' || $token === '' || !$event) {
    api_json([
        'success' => false,
        'error' => 'MISSING_PARAMETERS',
    ], 400);
}

$type = strtoupper(trim((string) ($event['type'] ?? '')));
$status = strtolower(trim((string) ($event['status'] ?? '')));
$details = isset($event['details']) ? $event['details'] : null;

if ($type === '' || $status === '') {
    api_json([
        'success' => false,
        'error' => 'INVALID_EVENT',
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

$createdAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
if ($timestamp !== '') {
    try {
        $createdAt = (new DateTimeImmutable($timestamp, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    } catch (Throwable) {
        // ignore malformed timestamp
    }
}

$pdo->prepare('INSERT INTO agent_events (agent_id, event_type, event_status, details, created_at)
    VALUES (:agent_id, :type, :status, :details, :created_at)')->execute([
    ':agent_id' => $agentId,
    ':type' => $type,
    ':status' => $status,
    ':details' => $details !== null ? (is_string($details) ? $details : json_encode($details, JSON_UNESCAPED_UNICODE)) : null,
    ':created_at' => $createdAt,
]);

api_json([
    'success' => true,
]);
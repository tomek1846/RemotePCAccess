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
$kind = isset($data['kind']) ? strtolower(trim((string) $data['kind'])) : '';

if ($applicationId === '' || $token === '' || $kind === '') {
    api_json([
        'success' => false,
        'error' => 'MISSING_PARAMETERS',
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
$now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

if ($kind === 'command') {
    $commandId = isset($data['id']) ? (int) $data['id'] : 0;
    $statusRaw = isset($data['status']) ? strtolower(trim((string) $data['status'])) : '';
    $message = isset($data['message']) ? trim((string) $data['message']) : null;

    if ($commandId <= 0 || $statusRaw === '') {
        api_json([
            'success' => false,
            'error' => 'MISSING_PARAMETERS',
        ], 400);
    }

    $status = match ($statusRaw) {
        'failed', 'error' => 'failed',
        default => 'completed',
    };

    $stmt = $pdo->prepare('UPDATE agent_actions SET status = :status, executed_at = :executed_at, result_message = :message WHERE id = :id AND agent_id = :agent_id');
    $stmt->execute([
        ':status' => $status,
        ':executed_at' => $now,
        ':message' => $message,
        ':id' => $commandId,
        ':agent_id' => $agentId,
    ]);

    if ($stmt->rowCount() === 0) {
        api_json([
            'success' => false,
            'error' => 'NOT_FOUND',
        ], 404);
    }

    $eventStmt = $pdo->prepare('INSERT INTO agent_events (agent_id, event_type, event_status, details, created_at)
        VALUES (:agent_id, :type, :status, :details, :created_at)');
    $eventStmt->execute([
        ':agent_id' => $agentId,
        ':type' => 'COMMAND_' . strtoupper($status),
        ':status' => $status === 'completed' ? 'success' : 'failure',
        ':details' => json_encode([
            'command_id' => $commandId,
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE),
        ':created_at' => $now,
    ]);

    api_json([
        'success' => true,
        'status' => $status,
    ]);
}

if ($kind === 'message') {
    $messageId = isset($data['id']) ? (int) $data['id'] : 0;
    if ($messageId <= 0) {
        api_json([
            'success' => false,
            'error' => 'MISSING_PARAMETERS',
        ], 400);
    }

    $stmt = $pdo->prepare('UPDATE agent_messages SET delivered_at = :delivered_at WHERE id = :id AND agent_id = :agent_id AND delivered_at IS NULL');
    $stmt->execute([
        ':delivered_at' => $now,
        ':id' => $messageId,
        ':agent_id' => $agentId,
    ]);

    if ($stmt->rowCount() === 0) {
        api_json([
            'success' => false,
            'error' => 'NOT_FOUND',
        ], 404);
    }

    api_json([
        'success' => true,
        'status' => 'delivered',
    ]);
}

api_json([
    'success' => false,
    'error' => 'UNSUPPORTED_KIND',
], 400);
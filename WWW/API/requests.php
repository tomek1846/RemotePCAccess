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

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
$token = isset($_GET['token']) ? trim((string) $_GET['token']) : '';

if ($applicationId === '' || $token === '') {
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

$pdo->prepare('UPDATE agents SET last_seen_at = :now WHERE id = :id')->execute([
    ':now' => $now,
    ':id' => $agentId,
]);

$commands = [];
$messages = [];

try {
    $pdo->beginTransaction();

    $commandStmt = $pdo->prepare('SELECT id, action_type, payload, requested_by, requested_at
        FROM agent_actions
        WHERE agent_id = :agent_id AND status = :status
        ORDER BY id ASC FOR UPDATE');
    $commandStmt->execute([
        ':agent_id' => $agentId,
        ':status' => 'pending',
    ]);

    $commandIds = [];
    while ($row = $commandStmt->fetch(PDO::FETCH_ASSOC)) {
        $payload = null;
        if (!empty($row['payload'])) {
            try {
                $decoded = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
                $payload = is_array($decoded) ? $decoded : null;
            } catch (Throwable) {
                $payload = null;
            }
        }

        $commands[] = [
            'id' => (int) $row['id'],
            'type' => strtoupper((string) $row['action_type']),
            'payload' => $payload,
            'requested_by' => $row['requested_by'] ?? null,
            'requested_at' => $row['requested_at'] ?? null,
        ];
        $commandIds[] = (int) $row['id'];
    }

    if ($commandIds) {
        $placeholders = implode(',', array_fill(0, count($commandIds), '?'));
        $update = $pdo->prepare("UPDATE agent_actions SET status = 'in_progress', dispatched_at = ? WHERE id IN ($placeholders)");
        $update->execute(array_merge([$now], $commandIds));
    }

    $messageStmt = $pdo->prepare('SELECT id, message_type, title, body, closable, is_modal, created_at
        FROM agent_messages
        WHERE agent_id = :agent_id AND delivered_at IS NULL
        ORDER BY id ASC FOR UPDATE');
    $messageStmt->execute([':agent_id' => $agentId]);

    while ($row = $messageStmt->fetch(PDO::FETCH_ASSOC)) {
        $messages[] = [
            'id' => (int) $row['id'],
            'type' => strtoupper((string) $row['message_type']),
            'title' => $row['title'] ?? '',
            'body' => $row['body'] ?? '',
            'closable' => (int) ($row['closable'] ?? 1) === 1,
            'modal' => (int) ($row['is_modal'] ?? 0) === 1,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    api_json([
        'success' => false,
        'error' => 'FETCH_FAILED',
        'message' => $exception->getMessage(),
    ], 500);
}

api_json([
    'success' => true,
    'commands' => $commands,
    'messages' => $messages,
    'generated_at' => gmdate('c'),
]);
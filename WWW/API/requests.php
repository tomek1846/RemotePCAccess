<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/agent_updates.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
$token = isset($_GET['token']) ? trim((string) $_GET['token']) : '';

if ($applicationId === '' || $token === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak identyfikatora agenta lub tokenu.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$stmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
$stmt->execute([':app' => $applicationId]);
$agent = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$agent || !hash_equals((string) $agent['token'], $token)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'unauthorized',
    ], JSON_THROW_ON_ERROR);
    return;
}

$agentId = (int) $agent['id'];

$messages = [];
$commands = [];
$updatePayload = null;

try {
    $messagesStmt = $pdo->prepare('SELECT id, message_type, title, body, closable, created_at FROM agent_messages WHERE agent_id = :id AND delivered_at IS NULL ORDER BY id ASC LIMIT 50');
    $messagesStmt->execute([':id' => $agentId]);
    while ($row = $messagesStmt->fetch(PDO::FETCH_ASSOC)) {
        $body = $row['body'] ?? null;
        $payload = null;
        if (is_string($body) && $body !== '') {
            try {
                $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            } catch (Throwable $e) {
                $payload = null;
            }
        }

        $messages[] = [
            'id' => (int) $row['id'],
            'type' => $row['message_type'] ?? 'INFO',
            'title' => $row['title'] ?? '',
            'body' => $payload,
            'closable' => (bool) ($row['closable'] ?? false),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    $commandsStmt = $pdo->prepare('SELECT id, action_type, payload FROM agent_actions WHERE agent_id = :id AND status = :status ORDER BY id ASC LIMIT 50');
    $commandsStmt->execute([
        ':id' => $agentId,
        ':status' => 'pending',
    ]);

    $actionIds = [];
    while ($row = $commandsStmt->fetch(PDO::FETCH_ASSOC)) {
        $payload = null;
        if (isset($row['payload']) && is_string($row['payload']) && $row['payload'] !== '') {
            try {
                $decoded = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            } catch (Throwable) {
                $payload = null;
            }
        }

        $commands[] = [
            'id' => (int) $row['id'],
            'type' => $row['action_type'] ?? 'UNKNOWN',
            'payload' => $payload,
        ];
        $actionIds[] = (int) $row['id'];
    }

    if ($actionIds) {
        $placeholders = [];
        $params = [':status' => 'dispatched'];
        foreach ($actionIds as $index => $id) {
            $placeholder = ':id' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $id;
        }

        $update = $pdo->prepare('UPDATE agent_actions SET status = :status, dispatched_at = NOW() WHERE id IN (' . implode(',', $placeholders) . ')');
        $update->execute($params);
    }

    try {
        $versionStmt = $pdo->prepare('SELECT agent_version FROM agent_hardware WHERE agent_id = :id ORDER BY collected_at DESC LIMIT 1');
        $versionStmt->execute([':id' => $agentId]);
        $versionRow = $versionStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $agentVersion = $versionRow && isset($versionRow['agent_version']) ? trim((string) $versionRow['agent_version']) : null;
    } catch (Throwable $ignored) {
        $agentVersion = null;
    }

    $updatePayload = agent_updates_prepare_agent_payload($pdo, $agentVersion);
    if ($updatePayload) {
        $targetId = isset($updatePayload['target_id']) ? (int) $updatePayload['target_id'] : 0;
        if ($targetId > 0) {
            $updatePayload['download_url'] = remoteaccessor_url('API/download_update.php')
                . '?application_id=' . rawurlencode($applicationId)
                . '&token=' . rawurlencode($token)
                . '&update_id=' . $targetId;
        }
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'fetch_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

echo json_encode([
    'success' => true,
    'messages' => $messages,
    'commands' => $commands,
    'update' => $updatePayload,
], JSON_THROW_ON_ERROR);
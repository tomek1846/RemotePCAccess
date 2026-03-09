<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $payload = json_decode(file_get_contents('php://input') ?: '{}', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_json',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
$token = isset($payload['token']) ? trim((string) $payload['token']) : '';
$kind = isset($payload['kind']) ? strtolower(trim((string) $payload['kind'])) : '';
$id = isset($payload['id']) ? (int) $payload['id'] : 0;
$status = isset($payload['status']) ? strtolower(trim((string) $payload['status'])) : null;
$message = isset($payload['message']) ? trim((string) $payload['message']) : null;

if ($applicationId === '' || $token === '' || $kind === '' || $id <= 0) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych danych potwierdzenia.',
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

try {
    if ($kind === 'message') {
        $update = $pdo->prepare('UPDATE agent_messages SET delivered_at = NOW() WHERE id = :id AND agent_id = :agent_id');
        $update->execute([
            ':id' => $id,
            ':agent_id' => $agentId,
        ]);
    } elseif ($kind === 'command') {
        if ($status === null) {
            $status = 'completed';
        }
        $normalizedStatus = match ($status) {
            'completed', 'success', 'done' => 'completed',
            'failed', 'error' => 'failed',
            default => 'completed',
        };

        $resolvedAt = in_array($normalizedStatus, ['completed', 'failed'], true) ? 'NOW()' : 'NULL';

        $query = 'UPDATE agent_actions SET status = :status, result_message = :message, resolved_at = ' . $resolvedAt;
        if ($normalizedStatus === 'completed') {
            $query .= ', completed_at = NOW()';
        } elseif ($normalizedStatus === 'failed') {
            $query .= ', failed_at = NOW()';
        }
        $query .= ' WHERE id = :id AND agent_id = :agent_id';

        $update = $pdo->prepare($query);
        $update->execute([
            ':status' => $normalizedStatus,
            ':message' => $message !== '' ? $message : null,
            ':id' => $id,
            ':agent_id' => $agentId,
        ]);
    } else {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'unsupported_kind',
        ], JSON_THROW_ON_ERROR);
        return;
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'ack_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

echo json_encode([
    'success' => true,
], JSON_THROW_ON_ERROR);
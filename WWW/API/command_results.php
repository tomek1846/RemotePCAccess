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
} catch (Throwable $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_json',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
$token = isset($payload['token']) ? trim((string) $payload['token']) : '';
$actionId = isset($payload['action_id']) ? (int) $payload['action_id'] : 0;
$result = isset($payload['result']) && is_array($payload['result']) ? $payload['result'] : [];

if ($applicationId === '' || $token === '' || $actionId <= 0 || !$result) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych danych wyniku polecenia.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$exitCode = isset($result['exit_code']) ? (int) $result['exit_code'] : 0;
$output = isset($result['output']) ? (string) $result['output'] : '';
$durationMs = isset($result['duration_ms']) && is_numeric($result['duration_ms'])
    ? (int) $result['duration_ms']
    : null;
$timedOut = !empty($result['timed_out']);

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$agent = null;
try {
    $stmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $agent = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'agent_lookup_failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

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
    $actionStmt = $pdo->prepare('SELECT id, agent_id, payload FROM agent_actions WHERE id = :id LIMIT 1');
    $actionStmt->execute([':id' => $actionId]);
    $action = $actionStmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'action_lookup_failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

if (!$action || (int) $action['agent_id'] !== $agentId) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'action_not_found',
        'message' => 'Nie odnaleziono działania powiązanego z tym agentem.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$actionPayload = [];
if (isset($action['payload']) && is_string($action['payload']) && $action['payload'] !== '') {
    try {
        $decodedPayload = json_decode($action['payload'], true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decodedPayload)) {
            $actionPayload = $decodedPayload;
        }
    } catch (Throwable $exception) {
        $actionPayload = [];
    }
}

$shell = 'powershell';
if (isset($actionPayload['shell'])) {
    $shellValue = strtolower(trim((string) $actionPayload['shell']));
    if ($shellValue === 'cmd' || $shellValue === 'command') {
        $shell = 'cmd';
    }
}

$commandText = isset($actionPayload['command']) ? (string) $actionPayload['command'] : '';

$status = 'COMPLETED';
$actionStatus = 'completed';
$resultMessage = null;
$eventType = 'POWERSHELL_OUTPUT';

if ($timedOut) {
    $status = 'TIMEOUT';
    $eventType = 'POWERSHELL_ERROR';
    $actionStatus = 'failed';
    $resultMessage = 'Polecenie przekroczyło limit czasu.';
} elseif ($exitCode !== 0) {
    $status = 'FAILED';
    $eventType = 'POWERSHELL_ERROR';
    $actionStatus = 'failed';
    $resultMessage = 'Polecenie zakończyło się kodem ' . $exitCode . '.';
}

$eventPayload = [
    'action_id' => $actionId,
    'command' => $commandText,
    'shell' => $shell,
    'output' => $output,
    'exit_code' => $exitCode,
    'duration_ms' => $durationMs,
    'timed_out' => $timedOut,
    'status' => $status,
    'direction' => 'inbound',
];

try {
    $pdo->beginTransaction();

    $insert = $pdo->prepare('INSERT INTO agent_events (agent_id, event_type, event_status, event_details, created_at, payload)'
        . ' VALUES (:agent_id, :type, :status, :details, NOW(), :payload)');
    $insert->execute([
        ':agent_id' => $agentId,
        ':type' => $eventType,
        ':status' => $status,
        ':details' => $output !== '' ? $output : null,
        ':payload' => json_encode($eventPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
    ]);
    $eventId = (int) $pdo->lastInsertId();

    $statusQuery = 'UPDATE agent_actions SET status = :status, result_message = :message,'
        . ' resolved_at = NOW()';
    if ($actionStatus === 'completed') {
        $statusQuery .= ', completed_at = NOW()';
    } else {
        $statusQuery .= ', failed_at = NOW()';
    }
    $statusQuery .= ' WHERE id = :id AND agent_id = :agent_id';

    $statusStmt = $pdo->prepare($statusQuery);
    $statusStmt->execute([
        ':status' => $actionStatus,
        ':message' => $resultMessage,
        ':id' => $actionId,
        ':agent_id' => $agentId,
    ]);

    $updateCommandEvent = $pdo->prepare('UPDATE agent_events SET event_status = :status WHERE agent_id = :agent_id'
        . ' AND event_type = :type AND payload LIKE :pattern');
    $updateCommandEvent->execute([
        ':status' => $status,
        ':agent_id' => $agentId,
        ':type' => 'POWERSHELL_COMMAND',
        ':pattern' => '%"action_id":' . $actionId . '%',
    ]);

    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'store_failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$response = [
    'success' => true,
    'event' => [
        'id' => $eventId,
        'type' => $eventType,
        'status' => $status,
    ],
];

if ($durationMs !== null) {
    $response['event']['duration_ms'] = $durationMs;
}

if ($resultMessage !== null) {
    $response['message'] = $resultMessage;
}

echo json_encode($response, JSON_THROW_ON_ERROR);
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
$event = isset($payload['event']) && is_array($payload['event']) ? $payload['event'] : [];

if ($applicationId === '' || $token === '' || !$event) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych danych zdarzenia.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$eventType = isset($event['type']) ? trim((string) $event['type']) : '';
$eventStatus = isset($event['status']) ? trim((string) $event['status']) : '';
$eventDetails = isset($event['details']) ? trim((string) $event['details']) : null;

if ($eventType === '' || $eventStatus === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_event',
        'message' => 'Niepoprawne dane zdarzenia.',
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
    $insert = $pdo->prepare('INSERT INTO agent_events (agent_id, event_type, event_status, event_details, created_at, payload)
        VALUES (:agent_id, :type, :status, :details, NOW(), :payload)');
    $insert->execute([
        ':agent_id' => $agentId,
        ':type' => $eventType,
        ':status' => $eventStatus,
        ':details' => $eventDetails !== '' ? $eventDetails : null,
        ':payload' => json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'store_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

echo json_encode([
    'success' => true,
], JSON_THROW_ON_ERROR);
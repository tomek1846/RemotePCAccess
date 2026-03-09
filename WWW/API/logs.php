<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/logs.php';

header('Content-Type: application/json; charset=utf-8');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    return;
}

if ($method === 'POST') {
    handle_log_post($pdo);
    return;
}

if ($method === 'GET') {
    handle_log_get($pdo);
    return;
}

http_response_code(405);
echo json_encode([
    'success' => false,
    'error' => 'method_not_allowed',
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

function handle_log_post(PDO $pdo): void
{
    try {
        $payload = json_decode(file_get_contents('php://input') ?: '{}', true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_json',
            'message' => $e->getMessage(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }

    $applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
    $token = isset($payload['token']) ? trim((string) $payload['token']) : '';
    $categoryInput = $payload['category'] ?? ($payload['level'] ?? null);
    $category = remoteaccessor_normalize_log_category(is_string($categoryInput) ? $categoryInput : null);
    $message = isset($payload['message']) ? trim((string) $payload['message']) : '';
    $timestamp = $payload['timestamp'] ?? ($payload['log_timestamp'] ?? null);
    $lastHeartbeatInput = $payload['last_heartbeat_at'] ?? ($payload['lastHeartbeatAt'] ?? null);
    $responseId = isset($payload['response_id']) ? trim((string) $payload['response_id']) : null;

    if ($applicationId === '' || $token === '' || $message === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_payload',
            'message' => 'Brak wymaganych danych logu.',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }

    if ($category === null) {
        $category = 'INFO';
    }

    $agentStmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
    $agentStmt->execute([':app' => $applicationId]);
    $agent = $agentStmt->fetch(PDO::FETCH_ASSOC);

    if (!$agent || !hash_equals((string) $agent['token'], $token)) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'unauthorized',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }

    $context = $payload;
    unset($context['token'], $context['category'], $context['level'], $context['message'], $context['timestamp'], $context['log_timestamp'], $context['last_heartbeat_at'], $context['lastHeartbeatAt']);

    $log = remoteaccessor_store_agent_log($pdo, [
        'agent_id' => (int) $agent['id'],
        'application_id' => $applicationId,
        'category' => $category,
        'message' => $message,
        'response_id' => $responseId !== '' ? $responseId : null,
        'log_timestamp' => $timestamp,
        'last_heartbeat_at' => $lastHeartbeatInput,
        'context' => $context,
    ]);

    if ($log === null) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'store_failed',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }

    echo json_encode([
        'success' => true,
        'log' => $log,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

function handle_log_get(PDO $pdo): void
{
    $filters = [];
    if (isset($_GET['application_id'])) {
        $filters['application_id'] = trim((string) $_GET['application_id']);
    }
    if (isset($_GET['category'])) {
        $filters['categories'] = $_GET['category'];
    }
    if (isset($_GET['categories'])) {
        $filters['categories'] = $_GET['categories'];
    }
    if (isset($_GET['search'])) {
        $filters['search'] = trim((string) $_GET['search']);
    }
    if (isset($_GET['since'])) {
        $filters['since'] = $_GET['since'];
    }
    if (isset($_GET['until'])) {
        $filters['until'] = $_GET['until'];
    }
    if (isset($_GET['limit'])) {
        $filters['limit'] = (int) $_GET['limit'];
    }
    if (isset($_GET['offset'])) {
        $filters['offset'] = (int) $_GET['offset'];
    }
    if (isset($_GET['sort'])) {
        $filters['sort'] = $_GET['sort'];
    }
    if (isset($_GET['action_id'])) {
        $filters['action_id'] = $_GET['action_id'];
    }


    $result = remoteaccessor_fetch_logs($pdo, $filters, true);

    $applied = $result['filters'];
    $categories = array_keys($applied['categories'] ?? []);
    $ids = array_keys($applied['ids'] ?? []);
    $applied['categories'] = $categories;
    $applied['ids'] = $ids;
    if ($applied['since'] instanceof DateTimeImmutable) {
        $applied['since'] = $applied['since']->format(DateTimeInterface::ATOM);
    }
    if ($applied['until'] instanceof DateTimeImmutable) {
        $applied['until'] = $applied['until']->format(DateTimeInterface::ATOM);
    }

    echo json_encode([
        'success' => true,
        'logs' => $result['items'],
        'meta' => [
            'total' => $result['total'],
            'counts' => $result['counts'],
            'state_counts' => $result['state_counts'],
            'latest_log_timestamp' => $result['latest_log_timestamp'],
            'limit' => $applied['limit'],
            'offset' => $applied['offset'],
            'sort' => $applied['sort'],
            'filters' => $applied,
        ],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}
<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';

header('Content-Type: application/json; charset=utf-8');

function json_response(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

function read_body_data(): array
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

try {
    $pdo = systeminfo_pdo();
} catch (Throwable $exception) {
    json_response([
        'success' => false,
        'error' => 'DATABASE_UNAVAILABLE',
        'message' => $exception->getMessage(),
    ], 500);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET' && isset($_GET['operation']) && strtolower((string) $_GET['operation']) === 'ack') {
    $applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
    $token = isset($_GET['token']) ? (string) $_GET['token'] : '';
    $actionId = isset($_GET['action_id']) ? (int) $_GET['action_id'] : 0;
    $statusRaw = isset($_GET['status']) ? strtolower((string) $_GET['status']) : '';
    $message = isset($_GET['message']) ? trim((string) $_GET['message']) : null;

    if ($applicationId === '' || $token === '' || $actionId <= 0) {
        json_response([
            'success' => false,
            'error' => 'MISSING_PARAMETERS',
        ], 400);
    }

    if (!verify_computer_token($pdo, $applicationId, $token)) {
        json_response([
            'success' => false,
            'error' => 'INVALID_TOKEN',
        ], 403);
    }

    $status = match ($statusRaw) {
        'failed', 'error' => 'failed',
        default => 'completed',
    };

    $stmt = $pdo->prepare(
        'UPDATE systeminfo_remote_actions
         SET status = :status, executed_at = NOW(), result_message = :message
         WHERE id = :id AND application_id = :app'
    );
    $stmt->execute([
        ':status' => $status,
        ':message' => $message,
        ':id' => $actionId,
        ':app' => $applicationId,
    ]);

    if ($stmt->rowCount() === 0) {
        json_response([
            'success' => false,
            'error' => 'ACTION_NOT_FOUND',
        ], 404);
    }

    json_response([
        'success' => true,
        'status' => $status,
    ]);
}

if ($method === 'GET') {
    $applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
    $token = isset($_GET['token']) ? (string) $_GET['token'] : '';

    if ($applicationId === '' || $token === '') {
        json_response([
            'success' => false,
            'error' => 'MISSING_PARAMETERS',
        ], 400);
    }

    if (!verify_computer_token($pdo, $applicationId, $token)) {
        json_response([
            'success' => false,
            'error' => 'INVALID_TOKEN',
        ], 403);
    }

    $actions = [];
    $ids = [];

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT id, action_type, payload, requested_by, requested_at
             FROM systeminfo_remote_actions
             WHERE application_id = :app AND status = :status
             ORDER BY id ASC FOR UPDATE'
        );
        $stmt->execute([
            ':app' => $applicationId,
            ':status' => 'pending',
        ]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $payload = null;
            if (!empty($row['payload'])) {
                try {
                    $decoded = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
                    $payload = is_array($decoded) ? $decoded : null;
                } catch (Throwable) {
                    $payload = null;
                }
            }

            $actions[] = [
                'id' => (int) $row['id'],
                'action_type' => strtoupper((string) $row['action_type']),
                'payload' => $payload,
                'requested_by' => $row['requested_by'] ?? null,
                'requested_at' => $row['requested_at'] ?? null,
            ];
            $ids[] = (int) $row['id'];
        }

        if ($ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $update = $pdo->prepare(
                "UPDATE systeminfo_remote_actions
                 SET status = 'in_progress', dispatched_at = NOW()
                 WHERE id IN ($placeholders)"
            );
            $update->execute($ids);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        json_response([
            'success' => false,
            'error' => 'FETCH_FAILED',
            'message' => $exception->getMessage(),
        ], 500);
    }

    json_response([
        'success' => true,
        'actions' => $actions,
    ]);
}

if ($method === 'POST') {
    $data = read_body_data();
    $operation = strtolower(trim((string) ($data['operation'] ?? $data['action'] ?? '')));

    if ($operation === 'ack' || $operation === 'acknowledge') {
        $applicationId = isset($data['application_id']) ? trim((string) $data['application_id']) : '';
        $token = isset($data['token']) ? (string) $data['token'] : '';
        $actionId = isset($data['action_id']) ? (int) $data['action_id'] : 0;
        $statusRaw = isset($data['status']) ? strtolower((string) $data['status']) : '';
        $message = isset($data['message']) ? trim((string) $data['message']) : null;

        if ($applicationId === '' || $token === '' || $actionId <= 0) {
            json_response([
                'success' => false,
                'error' => 'MISSING_PARAMETERS',
            ], 400);
        }

        if (!verify_computer_token($pdo, $applicationId, $token)) {
            json_response([
                'success' => false,
                'error' => 'INVALID_TOKEN',
            ], 403);
        }

        $status = match ($statusRaw) {
            'failed', 'error' => 'failed',
            default => 'completed',
        };

        $stmt = $pdo->prepare(
            'UPDATE systeminfo_remote_actions
             SET status = :status, executed_at = NOW(), result_message = :message
             WHERE id = :id AND application_id = :app'
        );
        $stmt->execute([
            ':status' => $status,
            ':message' => $message,
            ':id' => $actionId,
            ':app' => $applicationId,
        ]);

        if ($stmt->rowCount() === 0) {
            json_response([
                'success' => false,
                'error' => 'ACTION_NOT_FOUND',
            ], 404);
        }

        json_response([
            'success' => true,
            'status' => $status,
        ]);
    }

    if ($operation === 'queue') {
        $applicationId = isset($data['application_id']) ? trim((string) $data['application_id']) : '';
        $actionType = isset($data['action_type']) ? strtoupper(trim((string) $data['action_type'])) : '';
        $requestedBy = isset($data['requested_by']) ? trim((string) $data['requested_by']) : null;
        $payload = $data['payload'] ?? [];

        if ($applicationId === '' || $actionType === '') {
            json_response([
                'success' => false,
                'error' => 'MISSING_PARAMETERS',
            ], 400);
        }

        $allowed = ['RESTART', 'SHUTDOWN'];
        if (!in_array($actionType, $allowed, true)) {
            json_response([
                'success' => false,
                'error' => 'UNSUPPORTED_ACTION',
            ], 400);
        }

        if (!is_array($payload)) {
            $payload = ['value' => $payload];
        }

        try {
            $id = queue_remote_action($pdo, $applicationId, $actionType, $payload, $requestedBy);
        } catch (Throwable $exception) {
            json_response([
                'success' => false,
                'error' => 'QUEUE_FAILED',
                'message' => $exception->getMessage(),
            ], 500);
        }

        json_response([
            'success' => true,
            'action_id' => $id,
        ], 201);
    }

    json_response([
        'success' => false,
        'error' => 'UNSUPPORTED_OPERATION',
    ], 400);
}

json_response([
    'success' => false,
    'error' => 'METHOD_NOT_ALLOWED',
], 405);

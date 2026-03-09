<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

header('Content-Type: application/json; charset=utf-8');

const FILE_MANAGER_EVENT_TYPES = ['FILE_MANAGER_REQUEST', 'FILE_MANAGER_EVENT'];

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

if ($method === 'GET') {
    handle_fetch();
    return;
}

handle_mutation();

function normalize_action(string $value): string
{
    $normalized = strtolower(trim($value));
    return match ($normalized) {
        'list', 'ls', 'listing' => 'list',
        'delete', 'remove', 'rm' => 'delete',
        'rename', 'mv' => 'rename',
        'download', 'get' => 'download',
        'upload', 'put', 'send' => 'upload',
        'preview', 'view', 'open', 'read' => 'preview',
        'create_directory', 'create_dir', 'mkdir', 'new_directory', 'new_folder' => 'create_directory',
        'save_text', 'savefile', 'save_file', 'write_text', 'writefile' => 'save_text',
        default => $normalized,
    };
}

function require_application(PDO $pdo, string $applicationId): array
{
    try {
        $computer = fetch_computer($pdo, $applicationId);
    } catch (Throwable $exception) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'computer_fetch_failed',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    if (!$computer) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'computer_not_found',
            'message' => 'Nie znaleziono komputera.',
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    return $computer;
}

function handle_fetch(): void
{
    $applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
    if ($applicationId === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_payload',
            'message' => 'Brak identyfikatora komputera.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $sinceId = null;
    if (isset($_GET['since_id']) && $_GET['since_id'] !== '') {
        $sinceId = filter_var($_GET['since_id'], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);
        if ($sinceId === false) {
            $sinceId = null;
        }
    }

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

    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'agent_not_found',
            'message' => 'Nie znaleziono agenta.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $placeholders = [];
    $params = [
        ':agent_id' => $agentId,
    ];

    foreach (FILE_MANAGER_EVENT_TYPES as $index => $type) {
        $placeholder = ':type_' . $index;
        $placeholders[] = $placeholder;
        $params[$placeholder] = $type;
    }

    $sql = 'SELECT id, event_type, event_status, event_details, created_at, payload'
        . ' FROM agent_events WHERE agent_id = :agent_id'
        . ' AND event_type IN (' . implode(',', $placeholders) . ')';

    if ($sinceId !== null && $sinceId >= 0) {
        $sql .= ' AND id > :since_id';
        $params[':since_id'] = $sinceId;
    }

    $sql .= ' ORDER BY id ASC LIMIT 200';

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    } catch (Throwable $exception) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'fetch_failed',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $entries = [];
    $lastEventId = $sinceId ?? 0;

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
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

        $entries[] = [
            'id' => (int) $row['id'],
            'type' => $row['event_type'] ?? 'FILE_MANAGER_EVENT',
            'status' => $row['event_status'] ?? null,
            'details' => $row['event_details'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'payload' => $payload,
        ];

        $lastEventId = max($lastEventId, (int) $row['id']);
    }

    echo json_encode([
        'success' => true,
        'entries' => $entries,
        'last_event_id' => $lastEventId,
    ], JSON_THROW_ON_ERROR);
}

function handle_mutation(): void
{
    $rawBody = file_get_contents('php://input');
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    $payload = [];
    if ($contentType && str_contains($contentType, 'application/json')) {
        try {
            $decoded = json_decode($rawBody ?: '{}', true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        } catch (Throwable $exception) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'invalid_json',
                'message' => $exception->getMessage(),
            ], JSON_THROW_ON_ERROR);
            return;
        }
    } elseif ($contentType && str_contains($contentType, 'multipart/form-data')) {
        $payload = $_POST;
    } elseif ($rawBody !== '') {
        parse_str($rawBody, $payload);
    } else {
        $payload = $_POST;
    }

    $applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
    if ($applicationId === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_payload',
            'message' => 'Brak identyfikatora komputera.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $operation = isset($payload['operation']) ? normalize_action((string) $payload['operation']) : '';
    if ($operation === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_operation',
            'message' => 'Nieprawidłowa operacja.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $path = isset($payload['path']) ? trim((string) $payload['path']) : '';

    $actionType = match ($operation) {
        'list' => 'FILE_LIST',
        'delete' => 'FILE_DELETE',
        'rename' => 'FILE_RENAME',
        'download' => 'FILE_DOWNLOAD',
        'upload' => 'FILE_UPLOAD',
        'preview' => 'FILE_PREVIEW',
        'create_directory' => 'FILE_CREATE_DIRECTORY',
        'save_text' => 'FILE_SAVE_TEXT',
        default => null,
    };

    if ($actionType === null) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'unsupported_operation',
            'message' => 'Nieobsługiwana operacja.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $actionPayload = ['path' => $path];
    $viewerKind = null;

        if ($operation === 'preview' && $path === '') {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'invalid_payload',
                'message' => 'Brak ścieżki pliku do podglądu.',
            ], JSON_THROW_ON_ERROR);
            return;
        }

    if ($operation === 'preview') {
        $viewerKind = isset($payload['kind']) ? strtolower(trim((string) $payload['kind'])) : null;
        if ($viewerKind !== null && $viewerKind !== '') {
            $actionPayload['viewer_kind'] = $viewerKind;
        }
    }

    if ($operation === 'rename') {
        $newName = isset($payload['new_name']) ? trim((string) $payload['new_name']) : '';
        if ($newName === '') {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'invalid_payload',
                'message' => 'Brak nowej nazwy pliku.',
            ], JSON_THROW_ON_ERROR);
            return;
        }
        $actionPayload['new_name'] = $newName;
    } elseif ($operation === 'upload') {
        $fileName = null;
        $fileData = null;
        if (!empty($_FILES) && isset($_FILES['file']) && is_array($_FILES['file'])) {
            $file = $_FILES['file'];
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])) {
                $fileName = $file['name'] ?? null;
                $fileData = file_get_contents($file['tmp_name']);
            }
        } elseif (isset($payload['data'])) {
            $fileData = base64_decode((string) $payload['data'], true);
            $fileName = isset($payload['file_name']) ? trim((string) $payload['file_name']) : null;
        }

        if (!$fileName || $fileData === false || $fileData === null) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'invalid_payload',
                'message' => 'Brak danych pliku do wysłania.',
            ], JSON_THROW_ON_ERROR);
            return;
        }

        $actionPayload['file_name'] = $fileName;
        $actionPayload['data'] = base64_encode($fileData);
        $overwrite = isset($payload['overwrite']) ? (string) $payload['overwrite'] : 'false';
        $actionPayload['overwrite'] = in_array(strtolower($overwrite), ['1', 'true', 'yes'], true);
    } elseif ($operation === 'create_directory') {
        $name = isset($payload['name']) ? trim((string) $payload['name']) : '';
        if ($name === '') {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'invalid_payload',
                'message' => 'Brak nazwy katalogu do utworzenia.',
            ], JSON_THROW_ON_ERROR);
            return;
        }
        $actionPayload['name'] = $name;
    } elseif ($operation === 'save_text') {
        if ($path === '') {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'invalid_payload',
                'message' => 'Brak ścieżki pliku do zapisania.',
            ], JSON_THROW_ON_ERROR);
            return;
        }
        $actionPayload['content'] = isset($payload['content']) ? (string) $payload['content'] : '';
    }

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

    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'agent_not_found',
            'message' => 'Nie znaleziono agenta.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $computer = require_application($pdo, $applicationId);
    $status = $computer['status_summary'] ?? determine_status($computer);
    $statusState = strtolower((string) ($status['state'] ?? 'unknown'));
    if ($statusState !== 'online') {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'error' => 'agent_offline',
            'message' => 'Agent jest offline – spróbuj ponownie, gdy komputer będzie online.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    try {
        $pdo->beginTransaction();
        $actionId = queue_remote_action($pdo, $applicationId, $actionType, $actionPayload, 'panel');

        $eventPayload = $actionPayload;
        $eventPayload['kind'] = 'request';
        $eventPayload['operation'] = $operation;
        $eventPayload['status'] = 'queued';
        $eventPayload['action_id'] = $actionId;

        $insert = $pdo->prepare('INSERT INTO agent_events (agent_id, event_type, event_status, event_details, created_at, payload)'
            . ' VALUES (:agent_id, :type, :status, :details, NOW(), :payload)');
        $insert->execute([
            ':agent_id' => $agentId,
            ':type' => 'FILE_MANAGER_REQUEST',
            ':status' => 'QUEUED',
            ':details' => $operation === 'list' ? null : ($path !== '' ? $path : null),
            ':payload' => json_encode($eventPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        $eventId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (ComputerPermissionException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'management_blocked',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
        return;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'queue_failed',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Operacja została wysłana do agenta.',
        'action_id' => $actionId,
        'event_id' => $eventId,
    ], JSON_THROW_ON_ERROR);
}
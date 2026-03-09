<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

const FILE_DOWNLOAD_WAIT_TIMEOUT = 180; /* seconds */
const FILE_DOWNLOAD_POLL_INTERVAL = 0.5; /* seconds */

function respond_with_json(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
$actionId = isset($_GET['action_id']) ? (int) $_GET['action_id'] : 0;

if ($applicationId === '' || $actionId <= 0) {
    respond_with_json(422, [
        'success' => false,
        'error' => 'invalid_parameters',
        'message' => 'Brak wymaganych parametrów pobierania.',
    ]);
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    respond_with_json(503, [
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $exception->getMessage(),
    ]);
}

$agentId = resolve_agent_id($pdo, $applicationId);
if ($agentId === null) {
    respond_with_json(404, [
        'success' => false,
        'error' => 'agent_not_found',
        'message' => 'Nie znaleziono agenta powiązanego z tym komputerem.',
    ]);
}

$deadline = microtime(true) + FILE_DOWNLOAD_WAIT_TIMEOUT;
$lastSeenId = 0;
$initialized = false;
$eventTypes = ['FILE_MANAGER_EVENT'];
$foundResult = null;

while (microtime(true) < $deadline) {
    try {
        if (!$initialized) {
            $placeholders = implode(',', array_fill(0, count($eventTypes), '?'));
            $stmt = $pdo->prepare(
                'SELECT id, payload FROM agent_events WHERE agent_id = ?'
                . " AND event_type IN ($placeholders) ORDER BY id DESC LIMIT 400"
            );
            $params = array_merge([$agentId], $eventTypes);
        } else {
            $placeholders = implode(',', array_fill(0, count($eventTypes), '?'));
            $stmt = $pdo->prepare(
                'SELECT id, payload FROM agent_events WHERE agent_id = ?'
                . " AND event_type IN ($placeholders) AND id > ? ORDER BY id ASC"
            );
            $params = array_merge([$agentId], $eventTypes, [$lastSeenId]);
        }
        $stmt->execute($params);
    } catch (Throwable $exception) {
        respond_with_json(500, [
            'success' => false,
            'error' => 'events_query_failed',
            'message' => $exception->getMessage(),
        ]);
    }

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {
        if (!$initialized) {
            $rows = array_reverse($rows);
        }
        foreach ($rows as $row) {
            $eventId = isset($row['id']) ? (int) $row['id'] : 0;
            if ($eventId > 0) {
                $lastSeenId = max($lastSeenId, $eventId);
            }
            if (empty($row['payload']) || !is_string($row['payload'])) {
                continue;
            }
            try {
                $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                continue;
            }
            if (!is_array($payload)) {
                continue;
            }
            $payloadActionId = isset($payload['action_id']) ? (int) $payload['action_id'] : 0;
            if ($payloadActionId !== $actionId) {
                continue;
            }
            $operation = isset($payload['operation']) ? strtolower((string) $payload['operation']) : '';
            if ($operation !== 'download') {
                continue;
            }
            $foundResult = $payload;
            break 2;
        }
        $initialized = true;
    }

    usleep((int) (FILE_DOWNLOAD_POLL_INTERVAL * 1_000_000));
}

if ($foundResult === null) {
    respond_with_json(504, [
        'success' => false,
        'error' => 'timeout',
        'message' => 'Przekroczono czas oczekiwania na przygotowanie pliku do pobrania.',
    ]);
}

$success = !empty($foundResult['success']) || (isset($foundResult['status'])
    && strtolower((string) $foundResult['status']) === 'completed');
if (!$success) {
    respond_with_json(409, [
        'success' => false,
        'error' => 'download_failed',
        'message' => $foundResult['message'] ?? 'Nie udało się pobrać pliku.',
    ]);
}

$fileName = isset($foundResult['file_name']) && $foundResult['file_name'] !== ''
    ? (string) $foundResult['file_name']
    : 'pobieranie.bin';
$contentType = isset($foundResult['content_type']) && $foundResult['content_type'] !== ''
    ? (string) $foundResult['content_type']
    : 'application/octet-stream';
$base64 = isset($foundResult['file']) ? (string) $foundResult['file'] : '';

if ($base64 === '') {
    respond_with_json(410, [
        'success' => false,
        'error' => 'file_missing',
        'message' => 'Agent nie przesłał danych pliku do pobrania.',
    ]);
}

$data = base64_decode($base64, true);
if ($data === false) {
    respond_with_json(500, [
        'success' => false,
        'error' => 'decode_failed',
        'message' => 'Nie udało się zdekodować danych pliku.',
    ]);
}

$sanitizedName = preg_replace('/[\r\n"\\]/', '_', $fileName);
if ($sanitizedName === '' || $sanitizedName === '_') {
    $sanitizedName = 'pobieranie.bin';
}

header('Content-Type: ' . $contentType);
header('Content-Disposition: attachment; filename="' . $sanitizedName . '"');
header('Content-Length: ' . strlen($data));
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Accel-Buffering: no');

echo $data;
exit;
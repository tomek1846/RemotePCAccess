<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

header('Content-Type: application/json; charset=utf-8');

const SHELL_EVENT_TYPES = ['POWERSHELL_COMMAND', 'POWERSHELL_OUTPUT', 'POWERSHELL_ERROR', 'POWERSHELL_INFO'];
const TERMINAL_HISTORY_HIDDEN_STATUS = 'HIDDEN';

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

$rawBody = file_get_contents('php://input');

$applicationId = '';
$sinceId = null;
$commandInput = null;
$shellInput = null;
$actionInput = '';

if ($method === 'GET') {
    $applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
    if (isset($_GET['since_id']) && $_GET['since_id'] !== '') {
        $sinceId = filter_var($_GET['since_id'], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);
        if ($sinceId === false) {
            $sinceId = null;
        }
    }
} else {
    $data = [];
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if ($contentType && str_contains($contentType, 'application/json')) {
        try {
            $decoded = json_decode($rawBody ?: '[]', true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        } catch (Throwable) {
            $data = [];
        }
    } elseif ($rawBody !== '') {
        parse_str($rawBody, $data);
    } else {
        $data = $_POST;
    }

    $applicationId = isset($data['application_id']) ? trim((string) $data['application_id']) : '';
    $commandInput = isset($data['command']) ? trim((string) $data['command']) : '';
    $shellInput = isset($data['shell']) ? trim((string) $data['shell']) : '';
    $actionInput = isset($data['action']) ? trim((string) $data['action']) : '';
}

if ($applicationId === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak identyfikatora komputera.',
    ], JSON_THROW_ON_ERROR);
    return;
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

$computer = null;
try {
    $computer = fetch_computer($pdo, $applicationId);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'computer_fetch_failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

if (!$computer) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'computer_not_found',
        'message' => 'Nie znaleziono komputera.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$permissions = $computer['permissions'] ?? default_computer_permissions();
if (!empty($permissions['global_lockdown'])) {
    http_response_code(423);
    echo json_encode([
        'success' => false,
        'error' => 'computer_locked',
        'message' => 'Ten komputer jest obecnie całkowicie zablokowany przez administratora.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$canManage = !empty($permissions['can_manage']);
if (!$canManage) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'management_blocked',
        'message' => 'Zarządzanie tym komputerem zostało wyłączone przez administratora.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$agentId = resolve_agent_id($pdo, $applicationId);
if ($agentId === null) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'agent_not_found',
        'message' => 'Nie znaleziono agenta powiązanego z tym komputerem.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$statusSummary = $computer['status_summary'] ?? determine_status($computer);
$statusState = strtolower((string) ($statusSummary['state'] ?? 'unknown'));
$lastHeartbeat = $statusSummary['last_heartbeat'] ?? null;
$lastHeartbeatIso = $lastHeartbeat instanceof DateTimeImmutable
    ? $lastHeartbeat->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)
    : null;
$preferredTimezone = $computer['display_timezone'] ?? $computer['timezone'] ?? null;
$lastHeartbeatLabel = null;
if ($lastHeartbeat instanceof DateTimeImmutable) {
    $lastHeartbeatLabel = format_datetime($lastHeartbeat, $preferredTimezone);
}

$agentIsAdmin = array_key_exists('agent_is_admin', $computer) ? $computer['agent_is_admin'] : null;
if ($statusState !== 'online') {
    $agentIsAdmin = null;
}

$hiddenStatus = TERMINAL_HISTORY_HIDDEN_STATUS;

function hide_terminal_history(PDO $pdo, int $agentId, string $hiddenStatus): array
{
    $normalizedStatus = strtoupper($hiddenStatus);
    $typePlaceholders = [];
    $params = [
        ':agent_id' => $agentId,
        ':hidden_status' => $normalizedStatus,
        ':hidden_status_upper' => $normalizedStatus,
    ];
    foreach (SHELL_EVENT_TYPES as $index => $type) {
        $placeholder = ':type_' . $index;
        $typePlaceholders[] = $placeholder;
        $params[$placeholder] = $type;
    }

    if (!$typePlaceholders) {
        return [
            'cleared' => 0,
            'last_event_id' => 0,
        ];
    }

    $updateSql = 'UPDATE agent_events'
        . ' SET event_status = :hidden_status'
        . ' WHERE agent_id = :agent_id'
        . ' AND event_type IN (' . implode(',', $typePlaceholders) . ')'
        . ' AND (event_status IS NULL OR UPPER(event_status) <> :hidden_status_upper)';

    try {
        $pdo->beginTransaction();

        $update = $pdo->prepare($updateSql);
        foreach ($params as $name => $value) {
            $paramType = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $update->bindValue($name, $value, $paramType);
        }
        $update->execute();
        $clearedRows = $update->rowCount();

        $lastStmt = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM agent_events WHERE agent_id = :agent_id');
        $lastStmt->bindValue(':agent_id', $agentId, PDO::PARAM_INT);
        $lastStmt->execute();
        $lastEventIdValue = (int) $lastStmt->fetchColumn();

        $pdo->commit();

        return [
            'cleared' => $clearedRows,
            'last_event_id' => $lastEventIdValue,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}

if ($method === 'POST' && $actionInput === 'clear_history') {
    try {
        $result = hide_terminal_history($pdo, $agentId, $hiddenStatus);
    } catch (Throwable $exception) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'history_clear_failed',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Historia terminala została wyczyszczona.',
        'cleared' => $result['cleared'],
        'last_event_id' => $result['last_event_id'],
    ], JSON_THROW_ON_ERROR);
    return;
}

if ($method === 'POST') {
    if ($commandInput === null || $commandInput === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_command',
            'message' => 'Podaj polecenie terminala.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $normalizedCommand = strtolower($commandInput);
    if (in_array($normalizedCommand, ['cls', 'clear'], true)) {
        try {
            $result = hide_terminal_history($pdo, $agentId, $hiddenStatus);
        } catch (Throwable $exception) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error' => 'history_clear_failed',
                'message' => $exception->getMessage(),
            ], JSON_THROW_ON_ERROR);
            return;
        }

        echo json_encode([
            'success' => true,
            'message' => 'Historia terminala została wyczyszczona.',
            'cleared' => $result['cleared'],
            'last_event_id' => $result['last_event_id'],
            'cleared_via' => 'command',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    if ($statusState !== 'online') {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'error' => 'agent_offline',
            'message' => 'Agent jest offline. Nie można wykonać polecenia.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $shell = normalize_terminal_shell($shellInput);

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $payload = [
        'command' => $commandInput,
        'shell' => $shell,
        'source' => 'dashboard',
        'queued_at' => $now->format(DATE_ATOM),
    ];

    try {
        $pdo->beginTransaction();
        $actionId = queue_remote_action(
            $pdo,
            $applicationId,
            'RUN_POWERSHELL',
            $payload,
            'panel'
        );

        $eventPayload = $payload;
        $eventPayload['status'] = 'queued';
        $eventPayload['direction'] = 'outbound';
        $eventPayload['action_id'] = $actionId;

        $insertEvent = $pdo->prepare('INSERT INTO agent_events (agent_id, event_type, event_status, event_details, created_at, payload)'
            . ' VALUES (:agent_id, :type, :status, :details, NOW(), :payload)');
        $insertEvent->execute([
            ':agent_id' => $agentId,
            ':type' => 'POWERSHELL_COMMAND',
            ':status' => 'QUEUED',
            ':details' => $commandInput,
            ':payload' => json_encode($eventPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        $eventId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (ComputerPermissionException $exception) {
        $pdo->rollBack();
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'management_blocked',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
        return;
    } catch (Throwable $exception) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'queue_failed',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $entry = [
        'id' => $eventId,
        'kind' => 'command',
        'command' => $commandInput,
        'prompt' => terminal_shell_default_prompt($shell),
        'action_id' => $actionId,
        'status' => 'W kolejce',
        'direction' => 'outbound',
        'shell' => $shell,
        'created_at' => $now->format(DATE_ATOM),
    ];

    echo json_encode([
        'success' => true,
        'message' => 'Polecenie zostało dodane do kolejki.',
        'entry' => $entry,
        'last_event_id' => $eventId,
    ], JSON_THROW_ON_ERROR);
    return;
}

$allowedTypes = SHELL_EVENT_TYPES;
$placeholders = [];
$params = [
    ':agent_id' => $agentId,
    ':hidden_status' => $hiddenStatus,
];
foreach ($allowedTypes as $index => $type) {
    $placeholder = ':type' . $index;
    $placeholders[] = $placeholder;
    $params[$placeholder] = $type;
}

$sql = 'SELECT id, event_type, event_status, event_details, created_at, payload'
    . ' FROM agent_events WHERE agent_id = :agent_id AND event_type IN (' . implode(',', $placeholders) . ')'
    . ' AND (event_status IS NULL OR UPPER(event_status) <> :hidden_status)';

if ($sinceId !== null && $sinceId >= 0) {
    $sql .= ' AND id > :since_id';
    $params[':since_id'] = $sinceId;
}

$sql .= ' ORDER BY id ASC LIMIT 200';

$entries = [];
$lastEventId = $sinceId ?? 0;

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $entry = format_terminal_entry($row);
        if ($entry) {
            $entries[] = $entry;
            if (isset($entry['id']) && is_numeric($entry['id']) && (int) $entry['id'] > $lastEventId) {
                $lastEventId = (int) $entry['id'];
            }
        }
    }
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'events_fetch_failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$displayName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $displayName ? $displayName . ' (' . $baseName . ')' : $baseName;

$generatedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM);

$response = [
    'success' => true,
    'computer' => [
        'display_name' => $displayName,
        'application_id' => $applicationId,
        'status' => [
            'state' => $statusState,
            'label' => (string) ($statusSummary['label'] ?? 'Brak danych'),
            'last_heartbeat' => $lastHeartbeatIso,
            'last_heartbeat_label' => $lastHeartbeatLabel,
        ],
        'agent' => [
            'is_admin' => $agentIsAdmin,
        ],
    ],
    'entries' => $entries,
    'last_event_id' => $lastEventId,
    'generated_at' => $generatedAt,
];

echo json_encode($response, JSON_THROW_ON_ERROR);

function format_terminal_entry(array $row): ?array
{
    $id = isset($row['id']) ? (int) $row['id'] : null;
    if ($id === null) {
        return null;
    }

    $type = strtoupper((string) ($row['event_type'] ?? ''));
    $status = isset($row['event_status']) ? strtoupper((string) $row['event_status']) : null;
    $details = isset($row['event_details']) ? (string) $row['event_details'] : null;
    $payload = [];

    if (isset($row['payload']) && $row['payload'] !== null && $row['payload'] !== '') {
        try {
            $decoded = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        } catch (Throwable) {
            $payload = [];
        }
    }

    $createdAt = isset($row['created_at']) ? parse_datetime((string) $row['created_at']) : null;
    $createdIso = $createdAt ? $createdAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM) : null;

    $entry = [
        'id' => $id,
        'kind' => 'output',
        'direction' => isset($payload['direction']) ? (string) $payload['direction'] : 'inbound',
        'status' => translate_terminal_status($payload['status'] ?? $status),
        'created_at' => $createdIso,
    ];

    if (isset($payload['action_id'])) {
        $entry['action_id'] = (int) $payload['action_id'];
    }

    $shell = normalize_terminal_shell($payload['shell'] ?? null);
    $shellLabel = terminal_shell_label($shell);
    $entry['shell'] = $shell;

    $command = isset($payload['command']) ? (string) $payload['command'] : ($details ?? '');
    $output = isset($payload['output']) ? (string) $payload['output'] : ($payload['message'] ?? $details ?? '');

    switch ($type) {
        case 'POWERSHELL_COMMAND':
            $entry['kind'] = 'command';
            $entry['command'] = $command;
            $entry['prompt'] = isset($payload['prompt'])
                ? (string) $payload['prompt']
                : terminal_shell_default_prompt($shell);
            $entry['direction'] = 'outbound';
            break;
        case 'POWERSHELL_OUTPUT':
            $entry['kind'] = 'output';
            $entry['output'] = $output;
            if (isset($payload['duration_ms']) && is_numeric($payload['duration_ms'])) {
                $durationMs = (int) $payload['duration_ms'];
                $formattedDuration = number_format($durationMs / 1000, 2, ',', ' ');
                $entry['status'] = trim(($entry['status'] ?? '') . ' · ' . $formattedDuration . ' s', ' ·');
            }
            break;
        case 'POWERSHELL_ERROR':
            $entry['kind'] = 'error';
            $entry['output'] = $output !== '' ? $output : 'Wystąpił błąd podczas wykonywania polecenia ' . $shellLabel . '.';
            $entry['direction'] = 'inbound';
            break;
        default:
            $entry['kind'] = 'info';
            $entry['output'] = $output !== '' ? $output : 'Komunikat ' . $shellLabel . '.';
            break;
    }

    if (empty($entry['status'])) {
        unset($entry['status']);
    }

    return $entry;
}

function translate_terminal_status($status): ?string
{
    if ($status === null || $status === '') {
        return null;
    }

    $normalized = strtoupper((string) $status);
    return match ($normalized) {
        'QUEUED' => 'W kolejce',
        'DISPATCHED' => 'Wysłano do agenta',
        'RUNNING' => 'Wykonywanie',
        'SUCCESS', 'SUCCEEDED', 'COMPLETED' => 'Zakończono pomyślnie',
        'FAILED', 'ERROR' => 'Błąd',
        'TIMEOUT' => 'Przekroczono limit czasu',
        default => (string) $status,
    };
}

function normalize_terminal_shell($shell): string
{
    if ($shell === null) {
        return 'powershell';
    }

    $normalized = strtolower(trim((string) $shell));
    if ($normalized === 'cmd' || $normalized === 'command') {
        return 'cmd';
    }

    return 'powershell';
}

function terminal_shell_label(string $shell): string
{
    return $shell === 'cmd' ? 'CMD' : 'PowerShell';
}

function terminal_shell_default_prompt(string $shell): string
{
    return $shell === 'cmd' ? 'C:\\>' : 'PS C:\\>';
}
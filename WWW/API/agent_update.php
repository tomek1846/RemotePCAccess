<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/agent_updates.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

$rawBody = file_get_contents('php://input') ?: '';
$data = [];

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    try {
        $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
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

if ($applicationId === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak identyfikatora agenta.',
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

$agentRow = fetch_agent_row($pdo, $applicationId);
if (!$agentRow) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'agent_not_found',
        'message' => 'Nie znaleziono wskazanego agenta.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$agentId = isset($agentRow['id']) ? (int) $agentRow['id'] : 0;
$agentToken = isset($agentRow['token']) ? trim((string) $agentRow['token']) : '';

try {
    $versionStmt = $pdo->prepare('SELECT agent_version FROM agent_hardware WHERE agent_id = :id ORDER BY collected_at DESC LIMIT 1');
    $versionStmt->execute([':id' => $agentId]);
    $versionRow = $versionStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $agentVersion = $versionRow && isset($versionRow['agent_version'])
        ? trim((string) $versionRow['agent_version'])
        : null;
} catch (Throwable $ignored) {
    $agentVersion = null;
}

try {
    $status = agent_updates_compute_status($pdo, $agentVersion);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'updates_unavailable',
        'message' => 'Nie udało się sprawdzić dostępnych aktualizacji: ' . $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

if (empty($status['latest'])) {
    http_response_code(409);
    echo json_encode([
        'success' => false,
        'error' => 'no_updates',
        'message' => 'Brak dostępnych aktualizacji agenta.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$targetSource = null;
if (!empty($status['recommended']) && is_array($status['recommended'])) {
    $targetSource = $status['recommended'];
}
if (!$targetSource) {
    $targetSource = $status['latest'];
}

$currentIsLatest = !empty($status['is_latest']);
$requiresAttention = !empty($status['requires_attention']);

if ($currentIsLatest && !$requiresAttention) {
    echo json_encode([
        'success' => false,
        'error' => 'already_up_to_date',
        'message' => 'Agent posiada już najnowszą wersję.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$targetId = isset($targetSource['id']) ? (int) $targetSource['id'] : 0;
$targetVersion = isset($targetSource['version']) ? (string) $targetSource['version'] : null;

if ($targetId <= 0 || !$targetVersion) {
    http_response_code(409);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_update',
        'message' => 'Nie udało się ustalić docelowej wersji aktualizacji.',
    ], JSON_THROW_ON_ERROR);
    return;
}

if ($agentToken === '') {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'missing_token',
        'message' => 'Brakuje tokenu dostępowego agenta.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$downloadUrl = remoteaccessor_url('API/download_update.php')
    . '?application_id=' . rawurlencode($applicationId)
    . '&token=' . rawurlencode($agentToken)
    . '&update_id=' . rawurlencode((string) $targetId);

$payload = [
    'source' => 'dashboard',
    'queued_at' => gmdate(DATE_ATOM),
    'update_id' => $targetId,
    'download_url' => $downloadUrl,
    'target_version' => $targetVersion,
];

if (!empty($targetSource['released_at'])) {
    $payload['target_released_at'] = (string) $targetSource['released_at'];
}

if (!empty($targetSource['changelog_lines']) && is_array($targetSource['changelog_lines'])) {
    $payload['target_changelog'] = array_values(array_map('strval', $targetSource['changelog_lines']));
}

try {
    queue_remote_action(
        $pdo,
        $applicationId,
        'APPLY_AGENT_UPDATE',
        $payload,
        'panel'
    );
} catch (ComputerPermissionException $exception) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'management_blocked',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
} catch (Throwable $exception) {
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
    'message' => 'Polecenie aktualizacji zostało wysłane do agenta.',
], JSON_THROW_ON_ERROR);

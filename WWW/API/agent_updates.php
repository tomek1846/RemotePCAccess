<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/agent_updates.php';
require_once __DIR__ . '/../lib/utils.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
        'message' => 'Ta końcówka obsługuje wyłącznie zapytania POST.',
    ]);
    exit;
}

$raw = file_get_contents('php://input');
$payload = [];
if ($raw !== false && trim($raw) !== '') {
    try {
        $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_json',
            'message' => 'Nie udało się przetworzyć danych wejściowych.',
        ]);
        exit;
    }
}

$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
$token = isset($payload['token']) ? trim((string) $payload['token']) : '';
$agentVersion = isset($payload['agent_version']) ? trim((string) $payload['agent_version']) : '';

if ($applicationId === '' || $token === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brakuje identyfikatora lub tokenu agenta.',
    ]);
    exit;
}

try {
    $pdo = remoteaccesor_pdo();
} catch (Throwable $exception) {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => 'Baza danych jest chwilowo niedostępna.',
    ]);
    exit;
}

$stmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
$stmt->execute([':app' => $applicationId]);
$agentRow = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$agentRow || !hash_equals((string) $agentRow['token'], $token)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'unauthorized',
        'message' => 'Nieprawidłowy token agenta.',
    ]);
    exit;
}

$update = agent_updates_current($pdo);

if (!$update) {
    echo json_encode([
        'success' => true,
        'agent' => [
            'version' => $agentVersion,
            'is_outdated' => false,
        ],
        'update_available' => false,
    ]);
    exit;
}

$latestVersion = $update['version'];
$isRecommended = !empty($update['is_recommended']);
$isOutdated = $agentVersion === '' ? true : strcasecmp($agentVersion, $latestVersion) !== 0;
$shouldForceUng = $isOutdated && $isRecommended;

$releaseDateIso = $update['release_date'];
$releaseDateDisplay = agent_updates_prepare_display_release($releaseDateIso, null);
$changelogLines = preg_split('/\r?\n/', trim((string) $update['changelog']));
$changelogLines = array_values(array_filter($changelogLines, static fn($line) => trim((string) $line) !== ''));

$downloadUrl = remoteaccesor_url('API/download_update.php')
    . '?id=' . urlencode((string) $update['id'])
    . '&application_id=' . urlencode($applicationId)
    . '&token=' . urlencode($token);

$response = [
    'success' => true,
    'agent' => [
        'version' => $agentVersion,
        'is_outdated' => $isOutdated,
    ],
    'update_available' => $isOutdated,
    'force_notification' => $shouldForceUng,
    'current' => [
        'id' => (int) $update['id'],
        'version' => $latestVersion,
        'release_date' => $releaseDateIso,
        'release_label' => $releaseDateDisplay,
        'is_recommended' => $isRecommended,
        'download_url' => $downloadUrl,
        'changelog' => $changelogLines,
    ],
];

echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

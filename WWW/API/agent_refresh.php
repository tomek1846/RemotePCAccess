<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

$rawBody = file_get_contents('php://input');
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$data = [];

if (str_contains($contentType, 'application/json')) {
    try {
        $decoded = json_decode($rawBody ?: '[]', true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    } catch (Throwable) {
        /* Fall back to empty array. */
    }
} elseif ($rawBody !== '') {
    parse_str($rawBody, $data);
} else {
    $data = $_POST;
}

$applicationId = isset($data['application_id']) ? trim((string) $data['application_id']) : '';
$kind = isset($data['kind']) ? strtolower(trim((string) $data['kind'])) : '';
$persist = isset($data['persist']) ? filter_var($data['persist'], FILTER_VALIDATE_BOOL) : false;

if ($applicationId === '' || $kind === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych parametrów.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$kindMap = [
    'status' => 'REFRESH_STATUS',
    'location' => 'REFRESH_LOCATION',
    'hardware' => 'REFRESH_HARDWARE',
    'performance' => 'REFRESH_PERFORMANCE',
];

if (!isset($kindMap[$kind])) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'unsupported_kind',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
    queue_remote_action(
        $pdo,
        $applicationId,
        $kindMap[$kind],
        [
            'source' => 'dashboard',
            'requested_at' => gmdate(DATE_ATOM),
            'section' => $kind,
            'persist' => $persist,
        ],
        'panel'
    );

    echo json_encode([
        'success' => true,
    ], JSON_THROW_ON_ERROR);
} catch (ComputerPermissionException $e) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'management_blocked',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
} catch (RuntimeException $e) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'agent_not_found',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'queue_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
}
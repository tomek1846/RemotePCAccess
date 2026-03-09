<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/network_map.php';
require_once __DIR__ . '/../lib/utils.php';

header('Content-Type: application/json; charset=utf-8');

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $applicationId = isset($_POST['application_id']) ? trim((string) $_POST['application_id']) : '';
}

if ($applicationId === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'missing_application_id',
    ], JSON_THROW_ON_ERROR);
    return;
}

$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];
if (!$isAdmin) {
    $allowedSet = array_flip(array_map('strval', $accessibleAgents));
    if (!isset($allowedSet[$applicationId])) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'forbidden',
        ], JSON_THROW_ON_ERROR);
        return;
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

$computer = fetch_computer($pdo, $applicationId);
if (!$computer) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'not_found',
    ], JSON_THROW_ON_ERROR);
    return;
}

if (($computer['permissions']['is_visible'] ?? true) === false) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'suspended',
    ], JSON_THROW_ON_ERROR);
    return;
}

$agentId = resolve_agent_id($pdo, $applicationId);
if ($agentId === null) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'not_found',
    ], JSON_THROW_ON_ERROR);
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = trim((string) ($_POST['csrf'] ?? ''));
    if (!auth_validate_csrf($csrf)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_csrf',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $deviceKey = isset($_POST['device_key']) ? (string) $_POST['device_key'] : '';
    $customName = isset($_POST['custom_name']) ? (string) $_POST['custom_name'] : '';

    try {
        network_map_upsert_label($pdo, $agentId, $deviceKey, $customName);
        $labels = network_map_fetch_labels($pdo, $agentId);
        $map = network_map_fetch($pdo, $agentId);
        if ($map) {
            network_map_apply_labels($map, $labels);
        }
        echo json_encode([
            'success' => true,
            'labels' => $labels,
            'map' => $map,
        ], JSON_THROW_ON_ERROR);
    } catch (InvalidArgumentException $exception) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_payload',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'save_failed',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
    }
    return;
}

$labels = [];
$map = null;
try {
    $labels = network_map_fetch_labels($pdo, $agentId);
    $map = network_map_fetch($pdo, $agentId);
    if ($map) {
        network_map_apply_labels($map, $labels);
    }
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'fetch_failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$status = $computer['status_summary'] ?? determine_status($computer);
$response = [
    'success' => true,
    'computer' => [
        'application_id' => $computer['application_id'] ?? $applicationId,
        'name' => $computer['custom_display_name'] ?? ($computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer'),
        'display_name' => $computer['custom_display_name'] ?? null,
        'base_name' => $computer['computer_name'] ?? $computer['hostname'] ?? null,
        'status' => [
            'state' => $status['state'] ?? 'unknown',
            'label' => $status['label'] ?? 'Brak danych',
        ],
    ],
    'map' => $map,
    'labels' => $labels,
    'generated_at' => gmdate(DATE_ATOM),
];

echo json_encode($response, JSON_THROW_ON_ERROR);

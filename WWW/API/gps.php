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
$locationInput = isset($payload['location']) && is_array($payload['location']) ? $payload['location'] : null;

if ($applicationId === '' || $token === '' || !$locationInput) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych danych GPS.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$timestamp = isset($payload['timestamp']) ? (string) $payload['timestamp'] : null;
$gpsLocation = normalize_incoming_gps_location($locationInput, $timestamp);

if (!$gpsLocation) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'gps_unavailable',
        'message' => 'Nie udało się odczytać współrzędnych GPS.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$moduleName = isset($payload['module_name']) ? trim((string) $payload['module_name']) : '';
if ($moduleName === '' && isset($payload['module'])) {
    $moduleName = trim((string) $payload['module']);
}
if ($moduleName === '' && isset($gpsLocation['module'])) {
    $moduleName = trim((string) $gpsLocation['module']);
}
$moduleName = $moduleName !== '' ? $moduleName : null;

$provider = isset($payload['provider']) ? trim((string) $payload['provider']) : '';
if ($provider === '' && isset($gpsLocation['provider'])) {
    $provider = trim((string) $gpsLocation['provider']);
}
$provider = $provider !== '' ? $provider : null;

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

$latitude = isset($gpsLocation['latitude']) ? (float) $gpsLocation['latitude'] : null;
$longitude = isset($gpsLocation['longitude']) ? (float) $gpsLocation['longitude'] : null;
$accuracy = isset($gpsLocation['accuracy_m']) ? (float) $gpsLocation['accuracy_m'] : null;
$altitude = isset($gpsLocation['altitude_m']) ? (float) $gpsLocation['altitude_m'] : null;
$speed = isset($gpsLocation['speed_mps']) ? (float) $gpsLocation['speed_mps'] : null;
$capturedAt = isset($gpsLocation['captured_at']) ? (string) $gpsLocation['captured_at'] : null;
if ($capturedAt === '') {
    $capturedAt = null;
}
$capturedAt = $capturedAt ?? ($timestamp ?: gmdate('Y-m-d H:i:s'));

$rawPayload = [
    'location' => $locationInput,
    'provider' => $provider,
    'module' => $moduleName,
    'timestamp' => $timestamp,
];
if (isset($payload['raw'])) {
    $rawPayload['raw'] = $payload['raw'];
}

try {
    $rawJson = json_encode($rawPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    $rawJson = null;
}

$pdo->beginTransaction();
try {
    $insertGps = $pdo->prepare('INSERT INTO agent_gps_locations (agent_id, latitude, longitude, accuracy_m, altitude_m, speed_mps, provider, module_name, captured_at, raw_payload, created_at)'
        . ' VALUES (:agent_id, :latitude, :longitude, :accuracy, :altitude, :speed, :provider, :module, :captured_at, :raw_payload, NOW())');
    $insertGps->execute([
        ':agent_id' => $agentId,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':accuracy' => $accuracy,
        ':altitude' => $altitude,
        ':speed' => $speed,
        ':provider' => $provider,
        ':module' => $moduleName,
        ':captured_at' => $capturedAt,
        ':raw_payload' => $rawJson,
    ]);

    try {
        $updateHardware = $pdo->prepare('UPDATE agent_hardware SET gps_module_name = COALESCE(:module_name, gps_module_name), gps_location_json = :location_json, gps_latitude = :latitude, gps_longitude = :longitude, gps_accuracy_m = :accuracy, gps_captured_at = :captured_at, gps_updated_at = :updated_at, updated_at = NOW() WHERE agent_id = :agent_id ORDER BY updated_at DESC LIMIT 1');
        $updateHardware->execute([
            ':module_name' => $moduleName,
            ':location_json' => $rawJson,
            ':latitude' => $latitude,
            ':longitude' => $longitude,
            ':accuracy' => $accuracy,
            ':captured_at' => $capturedAt,
            ':updated_at' => $capturedAt,
            ':agent_id' => $agentId,
        ]);
    } catch (Throwable $e) {
        /* GPS columns missing – ignore. */
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'gps_update_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

echo json_encode([
    'success' => true,
], JSON_THROW_ON_ERROR);
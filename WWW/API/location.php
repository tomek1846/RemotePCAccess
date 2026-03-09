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
$location = isset($payload['location']) && is_array($payload['location']) ? $payload['location'] : [];

if ($applicationId === '' || $token === '' || !$location) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych danych lokalizacyjnych.',
    ], JSON_THROW_ON_ERROR);
    return;
}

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

$ip = trim((string) ($location['ip'] ?? '')) ?: null;
$city = trim((string) ($location['city'] ?? '')) ?: null;
$region = trim((string) ($location['region'] ?? '')) ?: null;
$countryCode = strtoupper(trim((string) ($location['country'] ?? '')));
$countryName = null;
if ($countryCode !== '') {
    if (!empty($location['country_name'])) {
        $countryName = trim((string) $location['country_name']);
    } elseif (function_exists('locale_get_display_region')) {
        $countryName = locale_get_display_region('-' . $countryCode, 'pl_PL');
    }
}

$loc = trim((string) ($location['loc'] ?? ''));
$latitude = null;
$longitude = null;
if ($loc !== '' && str_contains($loc, ',')) {
    [$latRaw, $lngRaw] = array_map('trim', explode(',', $loc, 2));
    $latitude = is_numeric($latRaw) ? (float) $latRaw : null;
    $longitude = is_numeric($lngRaw) ? (float) $lngRaw : null;
}

if ($latitude === null && isset($location['latitude']) && is_numeric($location['latitude'])) {
    $latitude = (float) $location['latitude'];
}
if ($longitude === null && isset($location['longitude']) && is_numeric($location['longitude'])) {
    $longitude = (float) $location['longitude'];
}

$timezone = trim((string) ($location['timezone'] ?? '')) ?: null;

$update = $pdo->prepare('UPDATE agents
    SET ip_address = :ip,
        city = :city,
        region = :region,
        country_code = :country_code,
        country_name = :country_name,
        latitude = :latitude,
        longitude = :longitude,
        display_timezone = :timezone,
        updated_at = NOW()
    WHERE id = :id');

$update->execute([
    ':ip' => $ip,
    ':city' => $city,
    ':region' => $region,
    ':country_code' => $countryCode !== '' ? $countryCode : null,
    ':country_name' => $countryName,
    ':latitude' => $latitude,
    ':longitude' => $longitude,
    ':timezone' => $timezone,
    ':id' => $agent['id'],
]);

echo json_encode([
    'success' => true,
], JSON_THROW_ON_ERROR);
<?php
declare(strict_types=1);

require_once __DIR__ . '/../api_guard.php';
require_once __DIR__ . '/../lib/block_template.php';

$admin = auth_require_admin();

function block_modes_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    try {
        $pdo = remoteaccesor_pdo();
        $devices = block_template_list_device_settings($pdo);
    } catch (Throwable $exception) {
        block_modes_response([
            'success' => false,
            'message' => 'Nie udało się pobrać konfiguracji urządzeń.',
        ], 500);
    }

    $filterId = trim((string) ($_GET['application_id'] ?? ''));
    if ($filterId !== '') {
        $devices = array_values(array_filter($devices, static function (array $device) use ($filterId) {
            return isset($device['application_id']) && strcasecmp((string) $device['application_id'], $filterId) === 0;
        }));
    }

    block_modes_response([
        'success' => true,
        'devices' => $devices,
    ]);
}

if ($method === 'PUT') {
    $raw = file_get_contents('php://input');
    if ($raw === false) {
        block_modes_response([
            'success' => false,
            'message' => 'Nie udało się odczytać danych wejściowych.',
        ], 400);
    }

    try {
        $input = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        block_modes_response([
            'success' => false,
            'message' => 'Przesłany dokument JSON jest niepoprawny.',
        ], 400);
    }

    if (!is_array($input) || empty($input['application_id'])) {
        block_modes_response([
            'success' => false,
            'message' => 'Podaj identyfikator application_id.',
        ], 422);
    }

    $applicationId = trim((string) $input['application_id']);
    $mode = isset($input['mode']) ? (string) $input['mode'] : '';
    $safeHome = isset($input['safe_home']) ? (string) $input['safe_home'] : null;

    try {
        $pdo = remoteaccesor_pdo();
        $updated = block_template_update_device_settings(
            $pdo,
            $applicationId,
            $mode,
            $safeHome,
            isset($admin['id']) ? (int) $admin['id'] : null
        );
    } catch (RuntimeException $exception) {
        block_modes_response([
            'success' => false,
            'message' => $exception->getMessage(),
        ], 404);
    } catch (Throwable $exception) {
        block_modes_response([
            'success' => false,
            'message' => 'Nie udało się zapisać ustawień urządzenia.',
        ], 500);
    }

    block_modes_response([
        'success' => true,
        'device' => $updated,
    ]);
}

header('Allow: GET, PUT');
block_modes_response([
    'success' => false,
    'message' => 'Metoda nie jest obsługiwana.',
], 405);

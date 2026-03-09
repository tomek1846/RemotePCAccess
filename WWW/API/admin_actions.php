<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computer_onboarding.php';
require_once __DIR__ . '/../lib/block_template.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

$raw = file_get_contents('php://input');
$payload = [];

if (!empty($_SERVER['CONTENT_TYPE']) && str_contains($_SERVER['CONTENT_TYPE'], 'application/json')) {
    try {
        $decoded = json_decode($raw ?: '{}', true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    } catch (Throwable) {
        $payload = [];
    }
} else {
    $payload = $_POST;
}

$action = isset($payload['action']) ? trim((string) $payload['action']) : '';
$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
$password = isset($payload['password']) ? trim((string) $payload['password']) : '';
$originalUrl = isset($payload['original_url']) ? trim((string) $payload['original_url']) : '';
$originalHost = isset($payload['original_host']) ? trim((string) $payload['original_host']) : '';
$modeSelection = isset($payload['mode']) ? trim((string) $payload['mode']) : '';
$safeHome = isset($payload['safe_home']) ? trim((string) $payload['safe_home']) : '';

if ($applicationId === '' || $password === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brakuje danych logowania administratora.',
    ], JSON_THROW_ON_ERROR);
    return;
}

if ($action === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_action',
        'message' => 'Nie podano działania administratora.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
    computer_onboarding_ensure_schema($pdo);

    if (!computer_onboarding_verify_password($pdo, $applicationId, $password)) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_password',
            'message' => 'Hasło administratora jest nieprawidłowe.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    if ($action === 'verify') {
        echo json_encode([
            'success' => true,
            'message' => 'Hasło zostało zweryfikowane.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    if ($action === 'allow_once' || $action === 'whitelist') {
        $host = resolve_host_from_payload($originalHost, $originalUrl);
        if ($host === '') {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'missing_host',
                'message' => 'Nie wykryto adresu strony do odblokowania.',
            ], JSON_THROW_ON_ERROR);
            return;
        }

        block_template_add_device_unblocks($pdo, $applicationId, [$host], null);
        echo json_encode([
            'success' => true,
            'message' => $action === 'allow_once'
                ? 'Następna próba otwarcia ' . $host . ' zostanie przepuszczona.'
                : 'Dodano ' . $host . ' do wyjątków tego komputera.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    if ($action === 'change_mode') {
        if ($modeSelection === '') {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'missing_mode',
                'message' => 'Wybierz tryb filtrowania.',
            ], JSON_THROW_ON_ERROR);
            return;
        }

        $catalog = block_template_mode_catalog();
        if (!isset($catalog[$modeSelection]) || $modeSelection === 'Opcje własne') {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'unsupported_mode',
                'message' => 'Wybrany tryb nie jest obsługiwany.',
            ], JSON_THROW_ON_ERROR);
            return;
        }

        $safeHomeTarget = $safeHome !== '' ? $safeHome : null;
        block_template_set_device_mode($pdo, $applicationId, $modeSelection, $safeHomeTarget, null, null);

        echo json_encode([
            'success' => true,
            'message' => 'Zapisano tryb ' . $modeSelection . ' dla urządzenia.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'unknown_action',
        'message' => 'Nieznana akcja administratora.',
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'server_error',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
}

function resolve_host_from_payload(string $originalHost, string $originalUrl): string
{
    if ($originalHost !== '') {
        return $originalHost;
    }
    $parsed = parse_url($originalUrl, PHP_URL_HOST);
    return is_string($parsed) ? $parsed : '';
}

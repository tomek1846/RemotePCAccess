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
$data = [];

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if ($rawBody !== '' && str_contains(strtolower($contentType), 'application/json')) {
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

$operationRaw = isset($data['operation']) ? trim((string) $data['operation']) : '';
$operation = strtolower($operationRaw);
if ($operation === '') {
    $operation = isset($data['mode']) ? 'configure' : 'status';
}
if ($operation === 'check') {
    $operation = 'status';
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

if ($operation === 'configure') {
    $modeRaw = isset($data['mode']) ? trim((string) $data['mode']) : '';
    $modeNormalized = strtolower($modeRaw);
    if ($modeNormalized === 'administrator') {
        $modeNormalized = 'admin';
    }
    if ($modeNormalized === 'off' || $modeNormalized === 'none') {
        $modeNormalized = 'disabled';
    }

    if (!in_array($modeNormalized, ['admin', 'user', 'standard', 'disabled'], true)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_mode',
            'message' => 'Nieobsługiwany tryb autostartu.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    if ($modeNormalized === 'standard') {
        $modeNormalized = 'user';
    }

    $mode = $modeNormalized;

    try {
        queue_remote_action(
            $pdo,
            $applicationId,
            'CONFIGURE_AUTOSTART',
            [
                'mode' => $mode,
                'source' => 'dashboard',
                'requested_at' => gmdate(DATE_ATOM),
            ],
            'panel'
        );

        echo json_encode([
            'success' => true,
            'message' => 'Polecenie konfiguracji autostartu zostało wysłane do agenta.',
        ], JSON_THROW_ON_ERROR);
        return;
    } catch (ComputerPermissionException $exception) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'management_blocked',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
        return;
    } catch (RuntimeException $exception) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'agent_not_found',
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
}

if ($operation !== 'status') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'unsupported_operation',
        'message' => 'Nieobsługiwane polecenie.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    queue_remote_action(
        $pdo,
        $applicationId,
        'REFRESH_STATUS',
        [
            'source' => 'dashboard',
            'requested_at' => gmdate(DATE_ATOM),
            'section' => 'status',
            'reason' => 'autostart-check',
        ],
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
} catch (RuntimeException $exception) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'agent_not_found',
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

try {
    $computer = fetch_computer($pdo, $applicationId);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'fetch_failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

if (!$computer) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'agent_not_found',
        'message' => 'Nie odnaleziono wskazanego agenta.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$autostartEnabled = null;
if (array_key_exists('agent_autostart_enabled', $computer)) {
    $value = $computer['agent_autostart_enabled'];
    if ($value !== null) {
        $autostartEnabled = (bool) $value;
    } else {
        $autostartEnabled = null;
    }
}

$agentIsAdmin = array_key_exists('agent_is_admin', $computer)
    ? ($computer['agent_is_admin'] === null ? null : (bool) $computer['agent_is_admin'])
    : null;

$state = 'unknown';
$label = 'Brak danych o autostarcie.';

if ($autostartEnabled === true && $agentIsAdmin === true) {
    $state = 'admin';
    $label = 'Autostart skonfigurowany (administrator, usługa systemowa). Agent uruchamia się także bez zalogowanego użytkownika.';
} elseif ($autostartEnabled === true) {
    $state = 'user';
    $label = 'Autostart skonfigurowany (konto standardowe). Wymaga zalogowania użytkownika.';
} elseif ($autostartEnabled === false) {
    $state = 'disabled';
    $label = 'Agent nie jest dodany do autostartu.';
}

echo json_encode([
    'success' => true,
    'autostart' => [
        'enabled' => $autostartEnabled,
        'is_admin' => $agentIsAdmin,
        'state' => $state,
        'label' => $label,
    ],
], JSON_THROW_ON_ERROR);

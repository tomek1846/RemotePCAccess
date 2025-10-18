<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api_guard.php';
require_once __DIR__ . '/../../lib/account_profile.php';

header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
try {
    $payload = json_decode($raw ?: '[]', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Nieprawidłowy format danych wejściowych.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$csrf = (string) ($payload['csrf'] ?? '');
if ($csrf === '' || !auth_validate_csrf($csrf)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_csrf',
        'message' => 'Nieprawidłowy token bezpieczeństwa.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
if ($applicationId === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_application_id',
        'message' => 'Podaj identyfikator komputera.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = systeminfo_pdo();
    $accountId = (int) $currentUser['id'];

    $lookup = $pdo->prepare('SELECT aaa.agent_id, a.application_id, a.computer_name, a.hostname FROM account_agent_access aaa JOIN agents a ON a.id = aaa.agent_id WHERE aaa.account_id = :account AND a.application_id = :application LIMIT 1');
    $lookup->execute([
        ':account' => $accountId,
        ':application' => $applicationId,
    ]);
    $agent = $lookup->fetch(PDO::FETCH_ASSOC);
    if (!$agent) {
        throw new AuthException('Nie znaleziono powiązanego komputera.');
    }

    $delete = $pdo->prepare('DELETE FROM account_agent_access WHERE account_id = :account AND agent_id = :agent');
    $delete->execute([
        ':account' => $accountId,
        ':agent' => (int) $agent['agent_id'],
    ]);

    account_profile_record_event($pdo, $accountId, 'computer_detached', [
        'application_id' => $agent['application_id'],
        'computer_name' => $agent['computer_name'],
        'hostname' => $agent['hostname'],
    ]);

    echo json_encode([
        'success' => true,
        'application_id' => $agent['application_id'],
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'detach_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'detach_error',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

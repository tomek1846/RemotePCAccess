<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = systeminfo_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
$generatedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

try {
    if ($applicationId !== '') {
        $computer = fetch_computer($pdo, $applicationId);
        if (!$computer) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'error' => 'not_found',
            ], JSON_THROW_ON_ERROR);
            return;
        }

        $preferredTimezone = $computer['display_timezone'] ?? $computer['timezone'] ?? null;
        $payloadComputer = serialize_computer_payload($computer, $preferredTimezone);

        echo json_encode([
            'success' => true,
            'computer' => $payloadComputer,
            'status' => $payloadComputer['status'] ?? null,
            'generated_at' => $generatedAt->format(DATE_ATOM),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $computers = fetch_computers($pdo);
    $summary = summarize_statuses($computers);
    $serialized = [];
    foreach ($computers as $computer) {
        $preferredTimezone = $computer['display_timezone'] ?? $computer['timezone'] ?? null;
        $serialized[] = serialize_computer_payload($computer, $preferredTimezone);
    }

    echo json_encode([
        'success' => true,
        'summary' => $summary,
        'computers' => $serialized,
        'generated_at' => $generatedAt->format(DATE_ATOM),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'unexpected_error',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
}
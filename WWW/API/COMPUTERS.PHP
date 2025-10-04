<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

header('Content-Type: application/json; charset=utf-8');

function api_json(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = systeminfo_pdo();
} catch (Throwable $exception) {
    api_json([
        'success' => false,
        'error' => 'DATABASE_UNAVAILABLE',
        'message' => $exception->getMessage(),
    ], 500);
}

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';

if ($applicationId !== '') {
    $computer = fetch_computer($pdo, $applicationId);
    if (!$computer) {
        api_json([
            'success' => false,
            'error' => 'NOT_FOUND',
            'message' => 'Computer not found',
        ], 404);
    }

    $summary = $computer['status_summary'] ?? determine_status($computer);
    $timezone = $computer['timezone'] ?? null;

    $response = [
        'success' => true,
        'generated_at' => gmdate('c'),
        'computer' => serialize_computer_payload($computer, $timezone),
        'status' => [
            'state' => $summary['state'] ?? 'unknown',
            'label' => $summary['label'] ?? 'Brak danych',
            'last_status' => $summary['last_status'] ?? null,
            'last_heartbeat' => isset($summary['last_heartbeat']) && $summary['last_heartbeat'] instanceof DateTimeImmutable
                ? $summary['last_heartbeat']->format(DATE_ATOM)
                : null,
            'status_changed_at' => isset($summary['status_changed_at']) && $summary['status_changed_at'] instanceof DateTimeImmutable
                ? $summary['status_changed_at']->format(DATE_ATOM)
                : null,
            'threshold' => $summary['threshold'] ?? 180,
        ],
    ];

    api_json($response);
}

$computers = fetch_computers($pdo);
$summary = summarize_statuses($computers);

$items = [];
foreach ($computers as $computer) {
    $timezone = $computer['timezone'] ?? null;
    $items[] = serialize_computer_payload($computer, $timezone);
}

api_json([
    'success' => true,
    'generated_at' => gmdate('c'),
    'summary' => $summary,
    'computers' => $items,
]);
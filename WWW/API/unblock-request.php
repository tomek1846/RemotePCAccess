<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/block_template.php';

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'Metoda nie jest obsługiwana.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$raw = file_get_contents('php://input');
if ($raw === false) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'Nie udało się odczytać danych wejściowych.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'Przesłany dokument JSON jest niepoprawny.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!is_array($payload)) {
    http_response_code(422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'Oczekiwano obiektu JSON.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$reason = trim((string) ($payload['reason'] ?? ''));
$reasonLength = function_exists('mb_strlen') ? mb_strlen($reason) : strlen($reason);
if ($reasonLength < 8) {
    http_response_code(422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'Opisz dokładniej powód zgłoszenia (co najmniej 8 znaków).',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$applicationId = trim((string) ($payload['application_id'] ?? ''));
$originalUrl = trim((string) ($payload['original_url'] ?? ''));

$record = [
    'application_id' => $applicationId !== '' ? $applicationId : null,
    'original_url' => $originalUrl !== '' ? $originalUrl : null,
    'reason' => $reason,
    'status' => 'pending',
];

try {
    $pdo = remoteaccesor_pdo();
    $requestId = block_template_store_unblock_request($pdo, $record);
} catch (Throwable $exception) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'Nie udało się zapisać zgłoszenia.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success' => true,
    'message' => 'Zgłoszenie zostało wysłane. Administrator skontaktuje się w razie pytań.',
    'request_id' => $requestId,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

<?php
declare(strict_types=1);

require_once __DIR__ . '/../api_guard.php';
require_once __DIR__ . '/../lib/block_template.php';

$admin = auth_require_admin();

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

try {
    $result = block_template_rollback(isset($admin['id']) ? (int) $admin['id'] : null);
    $payload = [
        'success' => true,
        'template' => $result['current'] ?? [],
        'history' => block_template_history_summary($result['history'] ?? []),
    ];
    http_response_code(200);
} catch (RuntimeException $exception) {
    $payload = [
        'success' => false,
        'message' => $exception->getMessage(),
    ];
    http_response_code(409);
} catch (Throwable $exception) {
    $payload = [
        'success' => false,
        'message' => 'Nie udało się przywrócić poprzedniej wersji szablonu.',
    ];
    http_response_code(500);
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

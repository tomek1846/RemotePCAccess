<?php
declare(strict_types=1);

require_once __DIR__ . '/../api_guard.php';
require_once __DIR__ . '/../lib/block_template.php';

$admin = auth_require_admin();

function block_template_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    $state = block_template_storage_load();
    $current = $state['current'] ?? [];
    $history = block_template_history_summary($state['history'] ?? []);

    block_template_json([
        'success' => true,
        'template' => $current,
        'history' => $history,
        'sample' => block_template_default_sample_data(),
    ]);
}

if ($method === 'PUT') {
    $raw = file_get_contents('php://input');
    if ($raw === false) {
        block_template_json([
            'success' => false,
            'message' => 'Nie udało się odczytać danych wejściowych.',
        ], 400);
    }

    try {
        $input = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        block_template_json([
            'success' => false,
            'message' => 'Przesłany dokument JSON jest niepoprawny.',
        ], 400);
    }

    if (!is_array($input)) {
        block_template_json([
            'success' => false,
            'message' => 'Oczekiwano obiektu JSON.',
        ], 422);
    }

    try {
        $result = block_template_save($input, isset($admin['id']) ? (int) $admin['id'] : null);
    } catch (InvalidArgumentException $exception) {
        block_template_json([
            'success' => false,
            'message' => $exception->getMessage(),
        ], 422);
    } catch (Throwable $exception) {
        block_template_json([
            'success' => false,
            'message' => 'Nie udało się zapisać szablonu.',
        ], 500);
    }

    block_template_json([
        'success' => true,
        'template' => $result['current'],
        'history' => block_template_history_summary($result['history'] ?? []),
    ]);
}

header('Allow: GET, PUT');
block_template_json([
    'success' => false,
    'message' => 'Metoda nie jest obsługiwana.',
], 405);

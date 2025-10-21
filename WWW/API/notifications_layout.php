<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/notifications_panel.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($currentUser['id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Brak uprawnień.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$accountId = (int) $currentUser['id'];

function notifications_layout_validate_csrf(): void
{
    $sessionToken = $_SESSION['csrf'] ?? '';
    $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $payloadToken = $_POST['csrf'] ?? '';
    $token = $headerToken !== '' ? $headerToken : $payloadToken;
    if ($token === '' || !hash_equals($sessionToken, $token)) {
        http_response_code(403);
        echo json_encode(['error' => 'Niepoprawny token bezpieczeństwa.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if ($method === 'GET') {
    $layout = notifications_load_user_layout($accountId);
    echo json_encode($layout, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST') {
    notifications_layout_validate_csrf();
    $rawBody = file_get_contents('php://input');
    if ($rawBody === false) {
        http_response_code(400);
        echo json_encode(['error' => 'Nie udało się odczytać żądania.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        http_response_code(400);
        echo json_encode(['error' => 'Nieprawidłowy format danych.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!is_array($payload)) {
        http_response_code(400);
        echo json_encode(['error' => 'Oczekiwano struktury JSON.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        notifications_save_user_layout($accountId, $payload);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(204);
    exit;
}

if ($method === 'DELETE') {
    notifications_layout_validate_csrf();
    notifications_clear_user_layout($accountId);
    http_response_code(204);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Metoda niedozwolona.'], JSON_UNESCAPED_UNICODE);

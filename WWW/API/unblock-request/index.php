<?php

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../../lib/utils.php';
require_once __DIR__ . '/../../lib/block_template.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Origin: *');
    http_response_code(204);
    exit;
}

if ($method !== 'POST') {
    header('Allow: POST, OPTIONS');
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'method_not_allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');

$input = file_get_contents('php://input');
if ($input === false || $input === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'empty_payload'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $data = json_decode($input, true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'invalid_json'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'invalid_payload'], JSON_UNESCAPED_UNICODE);
    exit;
}

$sanitize = static function ($value): ?string {
    if ($value === null) {
        return null;
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_scalar($value)) {
        $string = trim((string) $value);
        return $string === '' ? null : $string;
    }

    return null;
};

$reason = $sanitize($data['reason'] ?? null);
$length = $reason !== null ? (function_exists('mb_strlen') ? mb_strlen($reason) : strlen($reason)) : 0;
if ($reason === null || $length < 5) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'reason_too_short'], JSON_UNESCAPED_UNICODE);
    exit;
}

$payload = [
    'application_id' => $sanitize($data['application_id'] ?? null),
    'original_url' => $sanitize($data['original_url'] ?? null),
    'original_host' => $sanitize($data['original_host'] ?? null),
    'reason' => $reason,
    'user_agent' => $sanitize($_SERVER['HTTP_USER_AGENT'] ?? null),
    'ip' => $sanitize($_SERVER['REMOTE_ADDR'] ?? null),
    'submitted_at' => gmdate('c'),
];

try {
    $pdo = remoteaccesor_pdo();
    $result = block_template_log_unblock_request($pdo, $payload);
    echo json_encode(['success' => true, 'id' => $result['id'] ?? null], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'storage_failed'], JSON_UNESCAPED_UNICODE);
}

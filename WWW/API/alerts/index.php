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
$data = [];
if ($input !== false && $input !== '') {
    try {
        $decoded = json_decode($input, true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    } catch (Throwable $exception) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'invalid_json'], JSON_UNESCAPED_UNICODE);
        exit;
    }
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

$hostValue = $sanitize($data['original_host'] ?? ($data['host'] ?? null));
$payload = [
    'application_id' => $sanitize($data['application_id'] ?? null),
    'mode' => $sanitize($data['mode'] ?? null),
    'original_url' => $sanitize($data['original_url'] ?? null),
    'original_host' => $hostValue,
    'reported_at' => $sanitize($data['ts'] ?? null) ?: gmdate('c'),
    'reason' => $sanitize($data['reason'] ?? null),
    'client_ip' => $sanitize($data['client_ip'] ?? null),
    'user_agent' => $sanitize($_SERVER['HTTP_USER_AGENT'] ?? null),
    'ip' => $sanitize($_SERVER['REMOTE_ADDR'] ?? null),
    'user_name' => $sanitize($data['user_name'] ?? ($data['user'] ?? null)),
    'application_name' => $sanitize($data['application_name'] ?? null),
    'application_path' => $sanitize($data['application_path'] ?? null),
];

try {
    $pdo = remoteaccessor_pdo();
    block_template_log_alert($pdo, $payload);
    echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'storage_failed'], JSON_UNESCAPED_UNICODE);
}

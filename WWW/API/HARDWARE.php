<?php
declare(strict_types=1);

use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

function api_json(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function read_body(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') === 0) {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            return [];
        }
    }

    if ($_POST) {
        return $_POST;
    }

    return [];
}

$data = read_body();
$applicationId = isset($data['application_id']) ? trim((string) $data['application_id']) : '';
$token = isset($data['token']) ? trim((string) $data['token']) : '';

if ($applicationId === '' || $token === '') {
    api_json([
        'success' => false,
        'error' => 'MISSING_PARAMETERS',
    ], 400);
}

$authStmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
$authStmt->execute([':app' => $applicationId]);
$agent = $authStmt->fetch(PDO::FETCH_ASSOC);

if (!$agent || !hash_equals((string) $agent['token'], $token)) {
    api_json([
        'success' => false,
        'error' => 'INVALID_TOKEN',
    ], 403);
}

$agentId = (int) $agent['id'];
$now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
$collectedAt = isset($data['collected_at']) ? trim((string) $data['collected_at']) : null;

$hardwareStmt = $pdo->prepare('INSERT INTO agent_hardware (
    agent_id,
    cpu_model,
    gpu_model,
    ram_mb,
    os_name,
    os_version,
    agent_version,
    collected_at,
    updated_at
) VALUES (
    :agent_id,
    :cpu,
    :gpu,
    :ram,
    :os_name,
    :os_version,
    :agent_version,
    :collected_at,
    :updated_at
) ON DUPLICATE KEY UPDATE
    cpu_model = VALUES(cpu_model),
    gpu_model = VALUES(gpu_model),
    ram_mb = VALUES(ram_mb),
    os_name = VALUES(os_name),
    os_version = VALUES(os_version),
    agent_version = VALUES(agent_version),
    collected_at = COALESCE(VALUES(collected_at), collected_at),
    updated_at = VALUES(updated_at)');

$hardwareStmt->execute([
    ':agent_id' => $agentId,
    ':cpu' => isset($data['cpu']) ? trim((string) $data['cpu']) : (isset($data['cpu_model']) ? trim((string) $data['cpu_model']) : null),
    ':gpu' => isset($data['gpu']) ? trim((string) $data['gpu']) : (isset($data['gpu_model']) ? trim((string) $data['gpu_model']) : null),
    ':ram' => isset($data['ram_mb']) ? (int) $data['ram_mb'] : null,
    ':os_name' => isset($data['os_name']) ? trim((string) $data['os_name']) : null,
    ':os_version' => isset($data['os_version']) ? trim((string) $data['os_version']) : null,
    ':agent_version' => isset($data['agent_version']) ? trim((string) $data['agent_version']) : null,
    ':collected_at' => $collectedAt ?: null,
    ':updated_at' => $now,
]);

if (!empty($data['agent_version'])) {
    $pdo->prepare('UPDATE agents SET agent_version = :version, updated_at = :updated WHERE id = :id')->execute([
        ':version' => trim((string) $data['agent_version']),
        ':updated' => $now,
        ':id' => $agentId,
    ]);
}

api_json([
    'success' => true,
    'updated_at' => gmdate('c'),
]);
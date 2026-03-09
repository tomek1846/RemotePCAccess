<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/block_template.php';

header('Content-Type: application/json; charset=utf-8');

$applicationId = trim((string) ($_GET['application_id'] ?? ''));
if ($applicationId === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'missing_application_id',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
    $config = block_template_get_device_mode($pdo, $applicationId);
} catch (Throwable $exception) {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'error' => 'service_unavailable',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return;
}

if (!$config) {
    $config = [
        'mode' => 'Dostęp do internetu',
        'safe_home' => null,
        'updated_at' => null,
        'custom_mode_name' => null,
        'custom_icon' => null,
        'custom_rules' => block_template_decode_custom_rules(null),
    ];
}

$catalog = block_template_mode_catalog();
$availableModes = [];
foreach ($catalog as $name => $definition) {
    $availableModes[] = [
        'name' => $name,
        'icon' => $definition['icon'] ?? null,
        'description' => $definition['description'] ?? null,
        'note' => $definition['note'] ?? null,
    ];
}

$response = [
    'success' => true,
    'mode' => $config['mode'],
    'safe_home' => $config['safe_home'] ?? null,
    'updated_at' => $config['updated_at'] ?? null,
    'custom_mode_name' => $config['custom_mode_name'] ?? null,
    'custom_icon' => $config['custom_icon'] ?? null,
    'custom_rules' => $config['custom_rules'] ?? block_template_decode_custom_rules(null),
    'available_modes' => $availableModes,
    'available_icons' => block_template_available_icons(),
    'mandatory_whitelist' => block_template_mandatory_whitelist(),
];

echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

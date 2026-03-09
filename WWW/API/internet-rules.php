<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/block_template.php';

header('Content-Type: application/json; charset=utf-8');

$modeParam = trim((string) ($_GET['mode'] ?? ''));
$applicationId = trim((string) ($_GET['application_id'] ?? ''));

try {
    if ($applicationId !== '') {
        $pdo = remoteaccessor_pdo();
        $ruleSet = block_template_device_rule_set($pdo, $applicationId);
    } else {
        $targetMode = $modeParam !== '' && strtolower($modeParam) !== 'global'
            ? $modeParam
            : 'Dostęp do internetu';
        $ruleSet = block_template_prepare_rule_set($targetMode);
    }

    $payload = [
        'success' => true,
        'mode' => $ruleSet['mode'] ?? 'Dostęp do internetu',
        'label' => $ruleSet['label'] ?? ($ruleSet['mode'] ?? 'Dostęp do internetu'),
        'icon' => $ruleSet['icon'] ?? null,
        'blocked' => array_values($ruleSet['blocked'] ?? []),
        'whitelist' => array_values($ruleSet['whitelist'] ?? []),
        'note' => $ruleSet['note'] ?? null,
        'custom_name' => $ruleSet['custom_name'] ?? null,
        'base_mode' => $ruleSet['base_mode'] ?? null,
    ];

    if (isset($ruleSet['safe_home'])) {
        $payload['safe_home'] = $ruleSet['safe_home'];
    }
    if (isset($ruleSet['updated_at'])) {
        $payload['updated_at'] = $ruleSet['updated_at'];
    }

    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'error' => 'service_unavailable',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

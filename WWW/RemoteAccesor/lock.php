<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/block_template.php';

header('Content-Type: text/html; charset=utf-8');
header('X-RemoteAccesor-Blocked: 1');

$pdo = null;
try {
    $pdo = remoteaccesor_pdo();
} catch (Throwable $exception) {
    $pdo = null;
}

$template = [
    'template_html' => block_template_default_html(),
    'theme' => block_template_default_theme(),
];

if ($pdo instanceof PDO) {
    try {
        $template = block_template_get_current($pdo);
    } catch (Throwable $exception) {
        $template = [
            'template_html' => block_template_default_html(),
            'theme' => block_template_default_theme(),
        ];
    }
}

$applicationId = trim((string) ($_GET['application_id'] ?? $_GET['agent'] ?? ''));
$modeParam = trim((string) ($_GET['mode'] ?? ''));
$originalUrl = trim((string) ($_GET['original_url'] ?? ($_GET['url'] ?? '')));
if ($originalUrl === '') {
    $originalUrl = 'https://example.com/';
}

$originalHost = parse_url($originalUrl, PHP_URL_HOST);
if (!is_string($originalHost) || $originalHost === '') {
    $originalHost = $originalUrl;
}

$safeHome = trim((string) ($_GET['safe_home'] ?? ''));
if ($safeHome === '') {
    $safeHome = remoteaccesor_absolute_url('index.php');
}

$mode = $modeParam !== '' ? $modeParam : 'Tryb bezpieczny';

if ($pdo instanceof PDO && $applicationId !== '') {
    try {
        $deviceConfig = block_template_get_device_mode($pdo, $applicationId);
        if ($deviceConfig) {
            $mode = (string) ($deviceConfig['mode'] ?? $mode);
            $safeCandidate = (string) ($deviceConfig['safe_home'] ?? '');
            if ($safeCandidate !== '') {
                $safeHome = $safeCandidate;
            }
        }
    } catch (Throwable $exception) {
        /* Ignore device configuration errors. */
    }
}

$modeLabel = $mode;
if ($modeLabel === '') {
    $modeLabel = 'TRYB NIEZNANY';
} else {
    if (function_exists('mb_strtoupper')) {
        $modeLabel = mb_strtoupper($modeLabel);
    } else {
        $modeLabel = strtoupper($modeLabel);
    }
}

$escape = static function (string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$theme = $template['theme'] ?? block_template_default_theme();

$alertsEndpoint = remoteaccesor_url('API/alerts/');
$unblockEndpoint = remoteaccesor_url('API/unblock-request/');
$navigationEndpoint = remoteaccesor_url('API/navigation/');
$adminUnlockEndpoint = remoteaccesor_url('API/admin_access.php');
$logoUrl = remoteaccesor_asset('img/logo.png');

$context = [
    'mode' => $escape($modeLabel),
    'original_url' => $escape($originalUrl),
    'original_host' => $escape($originalHost),
    'application_id' => $escape($applicationId),
    'safe_home' => $escape($safeHome),
    'alerts_endpoint' => $escape($alertsEndpoint),
    'unblock_endpoint' => $escape($unblockEndpoint),
    'navigation_endpoint' => $escape($navigationEndpoint),
    'admin_unlock_endpoint' => $escape($adminUnlockEndpoint),
    'logo_url' => $escape($logoUrl),
    'theme_primary_color' => $escape((string) ($theme['primary_color'] ?? '#0ea5e9')),
    'theme_primary_color_dark' => $escape((string) ($theme['primary_color_dark'] ?? '#60a5fa')),
    'theme_accent_color' => $escape((string) ($theme['accent_color'] ?? '#ef4444')),
    'theme_border_radius' => $escape((string) ($theme['border_radius'] ?? '28px')),
    'theme_shadow' => $escape((string) ($theme['shadow'] ?? '0 32px 80px rgba(15, 23, 42, 0.25)')),
    'app_version' => $escape(remoteaccesor_app_version()),
    'year' => $escape((string) date('Y')),
];

$templateHtml = (string) ($template['template_html'] ?? block_template_default_html());

echo block_template_render($templateHtml, $context);

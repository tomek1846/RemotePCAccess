<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/block_template.php';

header('Content-Type: text/html; charset=utf-8');
header('X-RemoteAccesor-Blocked: 1');

$mode = trim((string) ($_GET['mode'] ?? ''));
$originalUrl = trim((string) ($_GET['original_url'] ?? ''));
$originalHost = trim((string) ($_GET['original_host'] ?? ''));
$applicationId = trim((string) ($_GET['application_id'] ?? ''));
$safeHome = block_template_sanitize_safe_home($_GET['safe_home'] ?? '');

if ($originalUrl === '') {
    $originalUrl = 'Nieznany adres URL';
}

if ($originalHost === '') {
    $parsedHost = parse_url($originalUrl, PHP_URL_HOST);
    if (is_string($parsedHost) && $parsedHost !== '') {
        $originalHost = $parsedHost;
    } else {
        $originalHost = $originalUrl;
    }
}

$pdo = null;
try {
    $pdo = remoteaccesor_pdo();
} catch (Throwable $exception) {
    $pdo = null;
}

$deviceSettings = null;
if ($pdo instanceof PDO && $applicationId !== '') {
    try {
        $deviceSettings = block_template_get_device_settings($pdo, $applicationId);
    } catch (Throwable $exception) {
        $deviceSettings = null;
    }
}

if (is_array($deviceSettings)) {
    $overrideMode = $deviceSettings['mode'] ?? '';
    $overrideSafeHome = $deviceSettings['safe_home'] ?? '';
    if (is_string($overrideMode) && trim($overrideMode) !== '') {
        $mode = trim($overrideMode);
    }
    if (is_string($overrideSafeHome) && trim($overrideSafeHome) !== '') {
        $safeHome = block_template_sanitize_safe_home($overrideSafeHome);
    }
}

$templateState = block_template_storage_load();
$template = $templateState['current'] ?? [];
$settings = $template['settings'] ?? block_template_default_settings();
if (!is_array($settings)) {
    $settings = block_template_default_settings();
}

if ($mode === '') {
    $mode = $settings['default_mode'] ?? 'Tryb ochrony';
}

if ($safeHome === '' && !empty($settings['default_safe_home'])) {
    $safeHome = block_template_sanitize_safe_home($settings['default_safe_home']);
}

$safeHomeLink = $safeHome !== '' ? $safeHome : '#';

$context = [
    'mode' => $mode,
    'original_url' => $originalUrl,
    'original_host' => $originalHost,
    'application_id' => $applicationId,
    'safe_home' => $safeHome,
    'safe_home_link' => $safeHomeLink,
    'logo_url' => remoteaccesor_asset('img/logo.png'),
    'rendered_at' => gmdate('c'),
    'alerts_endpoint' => remoteaccesor_url('API/alerts.php'),
    'navigation_endpoint' => remoteaccesor_url('API/navigation.php'),
    'unblock_endpoint' => remoteaccesor_url('API/unblock-request.php'),
];

try {
    $rendered = block_template_render_page($template, $context);
    echo $rendered['html'];
    return;
} catch (Throwable $exception) {
    error_log('[block_template] Render failed: ' . $exception->getMessage());
}

$fallbackTemplate = [
    'html' => block_template_default_template(),
    'css' => block_template_default_css(),
    'php' => block_template_default_php(),
    'settings' => block_template_default_settings(),
];

$fallback = block_template_render_page($fallbackTemplate, $context);
echo $fallback['html'];

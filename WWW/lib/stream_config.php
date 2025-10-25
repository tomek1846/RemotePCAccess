<?php
declare(strict_types=1);

if (!defined('REMOTEACCESOR_STREAM_STORAGE_BASE')) {
    define('REMOTEACCESOR_STREAM_STORAGE_BASE', __DIR__ . '/../storage/media-streams');
}

if (!defined('REMOTEACCESOR_STREAM_CONFIG_FILE')) {
    define('REMOTEACCESOR_STREAM_CONFIG_FILE', 'configuration.json');
}

if (!defined('REMOTEACCESOR_STREAM_DEFAULTS')) {
    define('REMOTEACCESOR_STREAM_DEFAULTS', [
        'width' => 1920,
        'height' => 1080,
        'fps' => 60,
        'bitrate' => '6M',
        'segment_duration_ms' => 250,
    ]);
}

if (!defined('REMOTEACCESOR_STREAM_ALLOWED_RESOLUTIONS')) {
    define('REMOTEACCESOR_STREAM_ALLOWED_RESOLUTIONS', [
        '1920x1080' => ['width' => 1920, 'height' => 1080, 'bitrate' => '8M'],
        '1600x900' => ['width' => 1600, 'height' => 900, 'bitrate' => '6M'],
        '1280x720' => ['width' => 1280, 'height' => 720, 'bitrate' => '5M'],
        '1024x576' => ['width' => 1024, 'height' => 576, 'bitrate' => '3.5M'],
        '852x480' => ['width' => 852, 'height' => 480, 'bitrate' => '3M'],
    ]);
}

if (!defined('REMOTEACCESOR_STREAM_ALLOWED_FPS')) {
    define('REMOTEACCESOR_STREAM_ALLOWED_FPS', [24, 30, 45, 60]);
}

function remoteaccesor_stream_configuration_defaults(): array
{
    return REMOTEACCESOR_STREAM_DEFAULTS;
}

function remoteaccesor_stream_allowed_resolutions(): array
{
    return REMOTEACCESOR_STREAM_ALLOWED_RESOLUTIONS;
}

function remoteaccesor_stream_allowed_fps(): array
{
    return REMOTEACCESOR_STREAM_ALLOWED_FPS;
}

function remoteaccesor_stream_sanitize_application_id(string $applicationId): string
{
    $clean = preg_replace('/[^a-zA-Z0-9_.-]+/', '_', $applicationId) ?? '';
    $clean = trim($clean, '._-');
    return $clean !== '' ? $clean : 'agent';
}

function remoteaccesor_stream_storage_dir(string $applicationId): string
{
    return REMOTEACCESOR_STREAM_STORAGE_BASE . '/' . remoteaccesor_stream_sanitize_application_id($applicationId);
}

function remoteaccesor_stream_ensure_storage_dir(string $applicationId): string
{
    $base = REMOTEACCESOR_STREAM_STORAGE_BASE;
    if (!is_dir($base) && !mkdir($base, 0775, true) && !is_dir($base)) {
        throw new RuntimeException('Nie można utworzyć katalogu na strumienie.');
    }
    $dir = remoteaccesor_stream_storage_dir($applicationId);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie można utworzyć katalogu strumienia.');
    }

    return realpath($dir) ?: $dir;
}

function remoteaccesor_stream_configuration_path(string $applicationId): string
{
    return remoteaccesor_stream_storage_dir($applicationId) . '/' . REMOTEACCESOR_STREAM_CONFIG_FILE;
}

function remoteaccesor_stream_load_configuration(string $applicationId): array
{
    $path = remoteaccesor_stream_configuration_path($applicationId);
    if (!is_file($path)) {
        return remoteaccesor_stream_configuration_defaults();
    }

    try {
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            return remoteaccesor_stream_configuration_defaults();
        }
        return array_merge(remoteaccesor_stream_configuration_defaults(), array_intersect_key($data, remoteaccesor_stream_configuration_defaults()));
    } catch (Throwable $exception) {
        error_log('RemoteAccesor: stream_load_configuration failed: ' . $exception->getMessage());
        return remoteaccesor_stream_configuration_defaults();
    }
}

function remoteaccesor_stream_save_configuration(string $applicationId, array $config): void
{
    $dir = remoteaccesor_stream_ensure_storage_dir($applicationId);
    $path = $dir . '/' . REMOTEACCESOR_STREAM_CONFIG_FILE;
    file_put_contents($path, json_encode($config, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
}

function remoteaccesor_stream_detect_resolution_key(array $config): ?string
{
    $width = isset($config['width']) ? (int) $config['width'] : null;
    $height = isset($config['height']) ? (int) $config['height'] : null;
    if (!$width || !$height) {
        return null;
    }

    foreach (remoteaccesor_stream_allowed_resolutions() as $key => $definition) {
        if ((int) $definition['width'] === $width && (int) $definition['height'] === $height) {
            return $key;
        }
    }

    return $width . 'x' . $height;
}

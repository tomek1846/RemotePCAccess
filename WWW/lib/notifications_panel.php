<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';

function notifications_storage_path(string $path = ''): string
{
    $root = __DIR__ . '/../storage/notifications';
    if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
        throw new RuntimeException('Nie udało się przygotować katalogu na powiadomienia.');
    }

    $normalized = trim($path, '/');
    if ($normalized === '') {
        return $root;
    }

    return $root . '/' . $normalized;
}

function notifications_load_user_themes(?int $accountId): array
{
    if (!$accountId) {
        return [];
    }

    $file = notifications_storage_path((string) $accountId . '/themes.json');
    if (!is_file($file)) {
        return [];
    }

    $json = file_get_contents($file);
    if ($json === false || $json === '') {
        return [];
    }

    try {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return [];
    }

    if (!is_array($decoded)) {
        return [];
    }

    $themes = [];
    foreach ($decoded as $theme) {
        if (!is_array($theme) || empty($theme['id']) || empty($theme['name'])) {
            continue;
        }

        $background = isset($theme['background']) ? (string) $theme['background'] : '#101b33';
        $text = isset($theme['text']) ? (string) $theme['text'] : '#f8fafc';
        $accent = isset($theme['accent']) ? (string) $theme['accent'] : '#60a5fa';
        $shape = isset($theme['shape']) ? (string) $theme['shape'] : 'rounded';
        $borderStyle = isset($theme['border_style']) ? (string) $theme['border_style'] : 'none';
        $borderWidth = isset($theme['border_width']) ? (int) $theme['border_width'] : 0;
        $shadow = isset($theme['shadow']) ? (string) $theme['shadow'] : 'medium';
        $gradient = is_array($theme['gradient'] ?? null) ? $theme['gradient'] : [];

        $themes[(string) $theme['id']] = [
            'id' => (string) $theme['id'],
            'name' => (string) $theme['name'],
            'background' => notifications_validate_hex_color($background, '#101b33'),
            'text' => notifications_validate_hex_color($text, '#f8fafc'),
            'accent' => notifications_validate_hex_color($accent, '#60a5fa'),
            'shape' => notifications_validate_shape($shape, 'rounded'),
            'border_style' => notifications_validate_border_style($borderStyle, 'none'),
            'border_width' => max(0, min(8, $borderWidth)),
            'shadow' => notifications_validate_shadow($shadow, 'medium'),
            'gradient' => notifications_normalize_gradient($gradient),
        ];
    }

    return $themes;
}

function notifications_save_user_theme(int $accountId, string $name, array $theme): void
{
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('Nazwa motywu nie może być pusta.');
    }

    $themes = notifications_load_user_themes($accountId);
    $id = $theme['id'] ?? bin2hex(random_bytes(6));

    $themes[$id] = [
        'id' => $id,
        'name' => $name,
        'background' => notifications_validate_hex_color($theme['background'] ?? '#101b33', '#101b33'),
        'text' => notifications_validate_hex_color($theme['text'] ?? '#f8fafc', '#f8fafc'),
        'accent' => notifications_validate_hex_color($theme['accent'] ?? '#60a5fa', '#60a5fa'),
        'shape' => notifications_validate_shape($theme['shape'] ?? 'rounded', 'rounded'),
        'border_style' => notifications_validate_border_style($theme['border_style'] ?? 'none', 'none'),
        'border_width' => max(0, min(8, (int) ($theme['border_width'] ?? 0))),
        'shadow' => notifications_validate_shadow($theme['shadow'] ?? 'medium', 'medium'),
        'gradient' => notifications_normalize_gradient($theme['gradient'] ?? []),
    ];

    $directory = notifications_storage_path((string) $accountId);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie udało się utworzyć katalogu na motywy.');
    }

    $file = $directory . '/themes.json';
    $encoded = json_encode(array_values($themes), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    file_put_contents($file, $encoded, LOCK_EX);
    chmod($file, 0600);
}

function notifications_store_uploaded_image(?int $accountId, array $file): ?array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Nie udało się przesłać obrazu komunikatu.');
    }

    if (($file['size'] ?? 0) > 6 * 1024 * 1024) {
        throw new RuntimeException('Obraz komunikatu jest zbyt duży. Maksymalny rozmiar to 6 MB.');
    }

    $tmpName = $file['tmp_name'] ?? null;
    if (!is_string($tmpName) || $tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Niepoprawny plik obrazu.');
    }

    $info = @getimagesize($tmpName);
    if ($info === false || empty($info['mime'])) {
        throw new RuntimeException('Przesłany plik nie jest prawidłowym obrazem.');
    }

    $extension = match ($info['mime']) {
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        default => throw new RuntimeException('Dozwolone formaty obrazów to PNG, JPG, GIF lub WebP.'),
    };

    $owner = $accountId ?? 0;
    $directory = notifications_storage_path($owner . '/images');
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie udało się przygotować katalogu na obrazy komunikatów.');
    }

    $filename = 'img_' . bin2hex(random_bytes(6)) . '.' . $extension;
    $destination = $directory . '/' . $filename;
    if (!move_uploaded_file($tmpName, $destination)) {
        throw new RuntimeException('Nie udało się zapisać obrazu komunikatu.');
    }
    chmod($destination, 0600);

    $relative = 'storage/notifications/' . $owner . '/images/' . $filename;

    $data = file_get_contents($destination);
    if ($data === false) {
        throw new RuntimeException('Nie udało się odczytać zapisanego obrazu komunikatu.');
    }

    $dataUri = 'data:' . $info['mime'] . ';base64,' . base64_encode($data);

    return [
        'url' => remoteaccessor_absolute_url($relative),
        'data_uri' => $dataUri,
        'mime' => $info['mime'],
        'size' => strlen($data),
    ];
}

function notifications_fetch_remote_image(string $url): ?array
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return null;
    }

    $binary = null;
    if (str_starts_with($trimmed, 'data:')) {
        return ['data_uri' => $trimmed, 'mime' => null, 'size' => strlen($trimmed)];
    }

    if (function_exists('curl_init')) {
        $handle = curl_init($trimmed);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_USERAGENT => 'RemoteAccessorPanel/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $binary = curl_exec($handle);
        if ($binary === false) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new RuntimeException('Nie udało się pobrać obrazu z adresu URL: ' . ($error !== '' ? $error : 'nieznany błąd'));
        }
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Serwer zwrócił kod ' . $status . ' podczas pobierania obrazu.');
        }
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'follow_location' => 1,
                'max_redirects' => 5,
                'timeout' => 15,
                'user_agent' => 'RemoteAccessorPanel/1.0',
            ],
        ]);
        $binary = @file_get_contents($trimmed, false, $context);
        if ($binary === false) {
            throw new RuntimeException('Nie udało się pobrać obrazu z adresu URL.');
        }
        global $http_response_header;
        if (isset($http_response_header[0])) {
            if (preg_match('~HTTP/\d+\.\d+\s+(\d+)~i', (string) $http_response_header[0], $matches)) {
                $status = (int) ($matches[1] ?? 200);
                if ($status < 200 || $status >= 300) {
                    throw new RuntimeException('Serwer zwrócił kod ' . $status . ' podczas pobierania obrazu.');
                }
            }
        }
    }

    if ($binary === null) {
        return null;
    }

    $length = strlen($binary);
    if ($length === 0) {
        throw new RuntimeException('Pobrany obraz jest pusty.');
    }
    if ($length > 6 * 1024 * 1024) {
        throw new RuntimeException('Obraz z adresu URL jest zbyt duży. Maksymalny rozmiar to 6 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->buffer($binary) ?: '';
    $allowed = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
    if ($mime === '' || !in_array($mime, $allowed, true)) {
        throw new RuntimeException('Adres URL nie zwraca obsługiwanego formatu obrazu.');
    }

    return [
        'data_uri' => 'data:' . $mime . ';base64,' . base64_encode($binary),
        'mime' => $mime,
        'size' => $length,
    ];
}

function notifications_parse_custom_theme(array $input, array $defaults = []): array
{
    $background = notifications_validate_hex_color((string) ($input['custom_theme_background'] ?? ($defaults['background'] ?? '#101b33')), $defaults['background'] ?? '#101b33');
    $text = notifications_validate_hex_color((string) ($input['custom_theme_text'] ?? ($defaults['text'] ?? '#f8fafc')), $defaults['text'] ?? '#f8fafc');
    $accent = notifications_validate_hex_color((string) ($input['custom_theme_accent'] ?? ($defaults['accent'] ?? '#60a5fa')), $defaults['accent'] ?? '#60a5fa');

    $shape = notifications_validate_shape((string) ($input['custom_theme_shape'] ?? ($defaults['shape'] ?? 'rounded')), $defaults['shape'] ?? 'rounded');
    $borderStyle = notifications_validate_border_style((string) ($input['custom_theme_border_style'] ?? ($defaults['border_style'] ?? 'none')), $defaults['border_style'] ?? 'none');
    $borderWidth = max(0, min(8, (int) ($input['custom_theme_border_width'] ?? ($defaults['border_width'] ?? 0))));
    $shadow = notifications_validate_shadow((string) ($input['custom_theme_shadow'] ?? ($defaults['shadow'] ?? 'medium')), $defaults['shadow'] ?? 'medium');

    $gradient = notifications_normalize_gradient([
        'type' => $input['custom_theme_gradient_type'] ?? ($defaults['gradient']['type'] ?? 'none'),
        'start' => $input['custom_theme_gradient_start'] ?? ($defaults['gradient']['start'] ?? $background),
        'end' => $input['custom_theme_gradient_end'] ?? ($defaults['gradient']['end'] ?? $accent),
        'angle' => $input['custom_theme_gradient_angle'] ?? ($defaults['gradient']['angle'] ?? 135),
    ]);

    return [
        'background' => $background,
        'text' => $text,
        'accent' => $accent,
        'shape' => $shape,
        'border_style' => $borderStyle,
        'border_width' => $borderWidth,
        'shadow' => $shadow,
        'gradient' => $gradient,
    ];
}

function notifications_validate_hex_color(?string $value, string $fallback): string
{
    $candidate = is_string($value) ? trim($value) : '';
    if ($candidate === '') {
        return $fallback;
    }
    if (!preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $candidate)) {
        return $fallback;
    }
    return strtolower($candidate);
}

function notifications_validate_shape(?string $value, string $fallback): string
{
    $allowedShapes = ['rounded', 'square', 'pill', 'circle'];
    $shape = is_string($value) ? strtolower(trim($value)) : '';
    if (!in_array($shape, $allowedShapes, true)) {
        return in_array($fallback, $allowedShapes, true) ? $fallback : 'rounded';
    }
    return $shape;
}

function notifications_validate_border_style(?string $value, string $fallback): string
{
    $allowedBorders = ['none', 'solid', 'dashed'];
    $style = is_string($value) ? strtolower(trim($value)) : '';
    if (!in_array($style, $allowedBorders, true)) {
        return in_array($fallback, $allowedBorders, true) ? $fallback : 'none';
    }
    return $style;
}

function notifications_validate_shadow(?string $value, string $fallback): string
{
    $allowedShadows = ['none', 'soft', 'medium', 'strong'];
    $shadow = is_string($value) ? strtolower(trim($value)) : '';
    if (!in_array($shadow, $allowedShadows, true)) {
        return in_array($fallback, $allowedShadows, true) ? $fallback : 'medium';
    }
    return $shadow;
}

function notifications_normalize_gradient(array $gradient): array
{
    $type = notifications_validate_gradient_type($gradient['type'] ?? 'none', 'none');
    $start = notifications_validate_hex_color($gradient['start'] ?? '#101b33', '#101b33');
    $end = notifications_validate_hex_color($gradient['end'] ?? '#60a5fa', '#60a5fa');
    $angle = (int) ($gradient['angle'] ?? 135);
    $angle = max(0, min(360, $angle));

    return [
        'type' => $type,
        'start' => $start,
        'end' => $end,
        'angle' => $angle,
    ];
}

function notifications_validate_gradient_type(?string $value, string $fallback): string
{
    $allowed = ['none', 'linear', 'radial'];
    $type = is_string($value) ? strtolower(trim($value)) : '';
    if (!in_array($type, $allowed, true)) {
        return in_array($fallback, $allowed, true) ? $fallback : 'none';
    }
    return $type;
}

function notifications_load_user_layout(?int $accountId): array
{
    if (!$accountId) {
        return [];
    }
    $file = notifications_storage_path((string) $accountId . '/layout.json');
    if (!is_file($file)) {
        return [];
    }
    $json = file_get_contents($file);
    if ($json === false || $json === '') {
        return [];
    }
    try {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return [];
    }
    if (!is_array($decoded)) {
        return [];
    }
    $panels = [];
    if (isset($decoded['panels']) && is_array($decoded['panels'])) {
        foreach ($decoded['panels'] as $key => $panel) {
            if (!is_array($panel)) {
                continue;
            }
            $width = isset($panel['width']) ? (int) $panel['width'] : null;
            $height = isset($panel['height']) ? (int) $panel['height'] : null;
            if ($width !== null) {
                $width = max(240, min(1600, $width));
            }
            if ($height !== null) {
                $height = max(160, min(1200, $height));
            }
            $panels[(string) $key] = array_filter([
                'width' => $width,
                'height' => $height,
            ], static fn($value) => $value !== null);
        }
    }

    return ['panels' => $panels];
}

function notifications_save_user_layout(int $accountId, array $layout): void
{
    $panels = [];
    if (isset($layout['panels']) && is_array($layout['panels'])) {
        foreach ($layout['panels'] as $key => $panel) {
            if (!is_array($panel)) {
                continue;
            }
            $width = isset($panel['width']) ? (int) $panel['width'] : null;
            $height = isset($panel['height']) ? (int) $panel['height'] : null;
            if ($width !== null) {
                $width = max(240, min(1600, $width));
            }
            if ($height !== null) {
                $height = max(160, min(1200, $height));
            }
            $panels[(string) $key] = array_filter([
                'width' => $width,
                'height' => $height,
            ], static fn($value) => $value !== null);
        }
    }

    $directory = notifications_storage_path((string) $accountId);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie udało się przygotować katalogu na układ panelu.');
    }

    $file = $directory . '/layout.json';
    $payload = json_encode(['panels' => $panels], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    file_put_contents($file, $payload, LOCK_EX);
    chmod($file, 0600);
}

function notifications_clear_user_layout(int $accountId): void
{
    $file = notifications_storage_path((string) $accountId . '/layout.json');
    if (is_file($file)) {
        @unlink($file);
    }
}

function notifications_parse_resolution(?string $resolution): array
{
    if (!is_string($resolution) || trim($resolution) === '') {
        return [0, 0];
    }

    if (preg_match('/(\d{3,5})\D+(\d{3,5})/', $resolution, $matches)) {
        return [(int) $matches[1], (int) $matches[2]];
    }

    return [0, 0];
}

function notifications_estimate_grid(?string $resolution): array
{
    [$width, $height] = notifications_parse_resolution($resolution);
    $cols = 7;
    $rows = 5;

    if ($width > 0 && $height > 0) {
        $estimatedCols = (int) round($width / 320);
        $estimatedRows = (int) round($height / 320);
        if ($estimatedCols < 7) {
            $estimatedCols = 7;
        }
        if ($estimatedRows < 5) {
            $estimatedRows = 5;
        }
        if ($estimatedCols % 2 === 0) {
            $estimatedCols++;
        }
        if ($estimatedRows % 2 === 0) {
            $estimatedRows++;
        }
        $cols = min(15, max(7, $estimatedCols));
        $rows = min(11, max(5, $estimatedRows));
    }

    return [$cols, $rows];
}

function notifications_monitor_message_limit(array $monitorLayout): int
{
    $rows = isset($monitorLayout['rows']) ? (int) $monitorLayout['rows'] : 0;
    $cols = isset($monitorLayout['cols']) ? (int) $monitorLayout['cols'] : 0;
    if ($rows <= 0) {
        $rows = 5;
    }
    if ($cols <= 0) {
        $cols = 7;
    }

    $estimated = (int) floor(($rows * $cols) / 4);
    return max(8, min(18, $estimated));
}

function notifications_normalize_monitor_counts(array $rawCounts, array $monitorLayouts, string $defaultMonitorId, int $fallbackCount): array
{
    $normalized = [];
    foreach ($rawCounts as $monitorId => $count) {
        if (!isset($monitorLayouts[$monitorId])) {
            continue;
        }
        $maxPerMonitor = notifications_monitor_message_limit($monitorLayouts[$monitorId]);
        $countInt = (int) $count;
        if ($countInt < 1) {
            continue;
        }
        $normalized[$monitorId] = max(1, min($maxPerMonitor, $countInt));
    }

    if (!$normalized) {
        $fallbackLayout = $monitorLayouts[$defaultMonitorId] ?? ['rows' => 5, 'cols' => 7];
        $normalized[$defaultMonitorId] = max(
            1,
            min(notifications_monitor_message_limit($fallbackLayout), $fallbackCount)
        );
    }

    return $normalized;
}

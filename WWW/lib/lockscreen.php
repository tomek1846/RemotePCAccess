<?php
declare(strict_types=1);

function lockscreen_normalize_hex_color(?string $value, string $default = '#ffffff'): string
{
    $candidate = trim((string) ($value ?? ''));
    if ($candidate === '') {
        return $default;
    }
    $normalized = function_exists('mb_strtolower') ? mb_strtolower($candidate) : strtolower($candidate);
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $normalized)) {
        return $normalized;
    }
    if (preg_match('/^([0-9a-f]{3}|[0-9a-f]{6})$/i', $normalized)) {
        return '#' . $normalized;
    }
    return $default;
}

function lockscreen_limit_length(string $value, int $limit): string
{
    if ($limit <= 0) {
        return '';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $limit);
    }
    return substr($value, 0, $limit);
}

function lockscreen_sanitize_text(?string $value, int $limit = 240): string
{
    $trimmed = trim((string) ($value ?? ''));
    if ($trimmed === '') {
        return '';
    }
    return lockscreen_limit_length($trimmed, $limit);
}

function lockscreen_prepare_lines($values, int $limit = 6): array
{
    $lines = [];
    if (is_array($values)) {
        foreach ($values as $value) {
            if (count($lines) >= $limit) {
                break;
            }
            $line = lockscreen_sanitize_text(is_array($value) ? ($value['value'] ?? '') : $value, 200);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
    } elseif (is_string($values)) {
        $candidates = preg_split('/\r?\n/', $values) ?: [];
        foreach ($candidates as $candidate) {
            if (count($lines) >= $limit) {
                break;
            }
            $line = lockscreen_sanitize_text($candidate, 200);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
    }

    return $lines;
}

function lockscreen_normalize_percentage($value, int $default = 100): int
{
    if ($value === null || $value === '') {
        return $default;
    }

    if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return $default;
        }
        if (is_numeric($trimmed)) {
            $value = $trimmed;
        }
    }

    if (is_numeric($value)) {
        $percentage = (int) round((float) $value);
        if ($percentage < 0) {
            return 0;
        }
        if ($percentage > 100) {
            return 100;
        }
        return $percentage;
    }

    return $default;
}

function lockscreen_normalize_angle($value, int $default = 135): int
{
    if (is_numeric($value)) {
        $angle = (int) round((float) $value);
        $angle %= 360;
        if ($angle < 0) {
            $angle += 360;
        }
        return $angle;
    }
    return $default;
}

function lockscreen_normalize_font_size($value, int $default, int $min, int $max): int
{
    $min = max(1, $min);
    $max = max($min, $max);

    if ($value === null || $value === '') {
        return $default;
    }

    if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return $default;
        }
        if (is_numeric($trimmed)) {
            $value = $trimmed;
        }
    }

    if (is_numeric($value)) {
        $size = (int) round((float) $value);
        if ($size < $min) {
            return $min;
        }
        if ($size > $max) {
            return $max;
        }
        return $size;
    }

    return $default;
}

function lockscreen_handle_uploaded_image(?array $file): array
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        throw new InvalidArgumentException('Brak obrazu.');
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Nie udało się przesłać obrazu.');
    }
    if (($file['size'] ?? 0) > 6 * 1024 * 1024) {
        throw new RuntimeException('Obraz blokady jest zbyt duży. Maksymalny rozmiar to 6 MB.');
    }
    $tmp = $file['tmp_name'] ?? null;
    if (!is_string($tmp) || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Niepoprawny plik obrazu.');
    }
    $info = @getimagesize($tmp);
    if ($info === false || empty($info['mime'])) {
        throw new RuntimeException('Przesłany plik nie jest prawidłowym obrazem.');
    }
    $allowed = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
    if (!in_array($info['mime'], $allowed, true)) {
        throw new RuntimeException('Dozwolone formaty obrazów to PNG, JPG, GIF lub WebP.');
    }
    $data = file_get_contents($tmp);
    if ($data === false) {
        throw new RuntimeException('Nie udało się odczytać obrazu.');
    }
    $dataUri = 'data:' . $info['mime'] . ';base64,' . base64_encode($data);
    return [
        'mode' => 'upload',
        'mime' => $info['mime'],
        'data_uri' => $dataUri,
        'size' => strlen($data),
    ];
}

function lockscreen_normalize_image_config(array $input, array $files, array $defaults = []): ?array
{
    $mode = strtolower(trim((string) ($input['lock_image_mode'] ?? ($defaults['mode'] ?? 'none'))));
    if (!in_array($mode, ['none', 'upload', 'url'], true)) {
        $mode = 'none';
    }

    if ($mode === 'upload') {
        return lockscreen_handle_uploaded_image($files['lock_image_file'] ?? null);
    }

    if ($mode === 'url') {
        $url = trim((string) ($input['lock_image_url'] ?? ''));
        if ($url === '') {
            throw new InvalidArgumentException('Podaj adres URL obrazu.');
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Adres URL obrazu jest nieprawidłowy.');
        }
        if (!preg_match('/^https?:\/\//i', $url)) {
            throw new InvalidArgumentException('Obsługiwane są wyłącznie adresy HTTP(S).');
        }
        return [
            'mode' => 'url',
            'url' => $url,
        ];
    }

    if (!empty($defaults)) {
        return null;
    }

    return null;
}

function lockscreen_build_configuration(array $input, array $files, array $defaults = []): array
{
    $message = lockscreen_sanitize_text($input['lock_message'] ?? ($defaults['message'] ?? 'Komputer został zablokowany przez Administratora'), 240);
    if ($message === '') {
        $message = 'Komputer został zablokowany przez Administratora';
    }

    $linesInput = $input['lock_extra_text'] ?? ($defaults['lines'] ?? []);
    $lines = lockscreen_prepare_lines($linesInput);
    if (!$lines && isset($defaults['lines']) && is_array($defaults['lines'])) {
        $lines = lockscreen_prepare_lines($defaults['lines']);
    }

    $textColor = lockscreen_normalize_hex_color($input['lock_text_color'] ?? ($defaults['text_color'] ?? '#111827'), '#111827');

    $messageFontDefault = isset($defaults['message_font_size']) && is_numeric($defaults['message_font_size'])
        ? (int) $defaults['message_font_size']
        : 42;
    $lineFontDefault = isset($defaults['line_font_size']) && is_numeric($defaults['line_font_size'])
        ? (int) $defaults['line_font_size']
        : 24;
    $messageFontSize = lockscreen_normalize_font_size($input['lock_message_font_size'] ?? $messageFontDefault, $messageFontDefault, 16, 120);
    $lineFontSize = lockscreen_normalize_font_size($input['lock_line_font_size'] ?? $lineFontDefault, $lineFontDefault, 10, 72);

    $backgroundDefaults = is_array($defaults['background'] ?? null) ? $defaults['background'] : [];
    $backgroundMode = strtolower(trim((string) ($input['lock_background_mode'] ?? ($backgroundDefaults['mode'] ?? 'solid'))));
    if (!in_array($backgroundMode, ['solid', 'gradient'], true)) {
        $backgroundMode = 'solid';
    }

    $backgroundColor = lockscreen_normalize_hex_color($input['lock_background_color'] ?? ($backgroundDefaults['color'] ?? '#ffffff'), '#ffffff');

    $backgroundOpacityDefault = lockscreen_normalize_percentage($backgroundDefaults['opacity'] ?? 100, 100);
    if (array_key_exists('lock_background_transparency', $input)) {
        $backgroundTransparency = lockscreen_normalize_percentage(
            $input['lock_background_transparency'],
            100 - $backgroundOpacityDefault
        );
        $backgroundOpacity = 100 - $backgroundTransparency;
    } else {
        $backgroundOpacity = $backgroundOpacityDefault;
    }

    $gradientDefaults = is_array($backgroundDefaults['gradient'] ?? null) ? $backgroundDefaults['gradient'] : [];
    $gradientType = strtolower(trim((string) ($input['lock_gradient_type'] ?? ($gradientDefaults['type'] ?? 'linear'))));
    if (!in_array($gradientType, ['linear', 'radial'], true)) {
        $gradientType = 'linear';
    }
    $gradientStart = lockscreen_normalize_hex_color($input['lock_gradient_start'] ?? ($gradientDefaults['start'] ?? $backgroundColor), $backgroundColor);
    $gradientEnd = lockscreen_normalize_hex_color($input['lock_gradient_end'] ?? ($gradientDefaults['end'] ?? $gradientStart), $gradientStart);
    $gradientAngle = lockscreen_normalize_angle($input['lock_gradient_angle'] ?? ($gradientDefaults['angle'] ?? 135));

    $imageDefaults = is_array($defaults['image'] ?? null) ? $defaults['image'] : [];
    $image = null;
    if (($input['lock_image_mode'] ?? null) !== null) {
        $image = lockscreen_normalize_image_config($input, $files, $imageDefaults);
    } elseif ($imageDefaults) {
        $image = $imageDefaults;
    }

    if ($image && !array_key_exists('lock_background_transparency', $input)) {
        if (!array_key_exists('opacity', $backgroundDefaults)) {
            $backgroundOpacity = 55;
        }
        if (!array_key_exists('color', $backgroundDefaults)) {
            $backgroundColor = '#0f172a';
        }
    }

    $configuration = [
        'version' => 1,
        'message' => $message,
        'lines' => $lines,
        'text_color' => $textColor,
        'message_font_size' => $messageFontSize,
        'line_font_size' => $lineFontSize,
        'background' => [
            'mode' => $backgroundMode,
            'color' => $backgroundColor,
            'opacity' => $backgroundOpacity,
            'gradient' => $backgroundMode === 'gradient' ? [
                'type' => $gradientType,
                'start' => $gradientStart,
                'end' => $gradientEnd,
                'angle' => $gradientAngle,
            ] : null,
        ],
    ];

    if ($image) {
        $configuration['image'] = $image;
    }

    $configuration['generated_at'] = gmdate('c');

    return $configuration;
}

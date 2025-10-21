<?php

declare(strict_types=1);

function notifications_theme_storage_dir(): string
{
    return __DIR__ . '/../storage/notification-themes';
}

function notifications_theme_file(int $accountId): string
{
    $base = notifications_theme_storage_dir();
    if (!is_dir($base) && !mkdir($base, 0700, true) && !is_dir($base)) {
        throw new RuntimeException('Nie udało się utworzyć katalogu motywów.');
    }

    return $base . '/' . $accountId . '.json';
}

/**
 * @return array<int, array{ id: string, name: string, data: array<string, mixed> }>
 */
function notifications_load_themes(int $accountId): array
{
    if ($accountId <= 0) {
        return [];
    }

    $file = notifications_theme_file($accountId);
    if (!is_file($file)) {
        return [];
    }

    try {
        $raw = file_get_contents($file);
        if ($raw === false || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return [];
        }

        $themes = [];
        foreach ($decoded as $theme) {
            if (!is_array($theme)) {
                continue;
            }
            $id = isset($theme['id']) && is_string($theme['id']) ? trim($theme['id']) : '';
            $name = isset($theme['name']) && is_string($theme['name']) ? trim($theme['name']) : '';
            $data = isset($theme['data']) && is_array($theme['data']) ? $theme['data'] : [];
            if ($id === '' || $name === '') {
                continue;
            }
            $themes[] = [
                'id' => $id,
                'name' => $name,
                'data' => $data,
            ];
        }

        return $themes;
    } catch (Throwable) {
        return [];
    }
}

function notifications_save_themes(int $accountId, array $themes): void
{
    if ($accountId <= 0) {
        return;
    }

    $file = notifications_theme_file($accountId);
    $normalized = [];
    foreach ($themes as $theme) {
        if (!is_array($theme)) {
            continue;
        }
        $id = isset($theme['id']) && is_string($theme['id']) ? trim($theme['id']) : '';
        $name = isset($theme['name']) && is_string($theme['name']) ? trim($theme['name']) : '';
        $data = isset($theme['data']) && is_array($theme['data']) ? $theme['data'] : [];
        if ($id === '' || $name === '') {
            continue;
        }
        $normalized[] = [
            'id' => $id,
            'name' => $name,
            'data' => $data,
        ];
    }

    try {
        file_put_contents($file, json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        chmod($file, 0600);
    } catch (Throwable $exception) {
        throw new RuntimeException('Nie udało się zapisać motywów: ' . $exception->getMessage(), 0, $exception);
    }
}

function notifications_register_theme(int $accountId, string $name, array $data): array
{
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('Nazwa motywu nie może być pusta.');
    }

    $themes = notifications_load_themes($accountId);
    $id = bin2hex(random_bytes(8));
    $normalizedData = notifications_normalize_theme_data($data);

    $themes[] = [
        'id' => $id,
        'name' => $name,
        'data' => $normalizedData,
    ];

    notifications_save_themes($accountId, $themes);

    return $themes;
}

function notifications_delete_theme(int $accountId, string $themeId): array
{
    $themeId = trim($themeId);
    if ($themeId === '') {
        return notifications_load_themes($accountId);
    }

    $themes = notifications_load_themes($accountId);
    $filtered = array_values(array_filter($themes, static function (array $theme) use ($themeId): bool {
        return ($theme['id'] ?? '') !== $themeId;
    }));

    notifications_save_themes($accountId, $filtered);

    return $filtered;
}

/**
 * @param array<string, mixed> $data
 * @return array<string, mixed>
 */
function notifications_normalize_theme_data(array $data): array
{
    $defaults = [
        'background' => '#101b33',
        'text' => '#f8fafc',
        'accent' => '#60a5fa',
        'radius' => 18,
        'shape' => 'rounded',
        'shadow' => 'medium',
        'border' => 'none',
    ];

    $normalized = $defaults;
    foreach ($defaults as $key => $fallback) {
        if (!array_key_exists($key, $data)) {
            continue;
        }
        $value = $data[$key];
        if (in_array($key, ['background', 'text', 'accent'], true)) {
            if (is_string($value) && preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value)) {
                $normalized[$key] = strtolower($value);
            }
        } elseif ($key === 'radius') {
            $radius = is_numeric($value) ? (int) $value : $fallback;
            $normalized[$key] = max(0, min(48, $radius));
        } elseif ($key === 'shape') {
            $shape = is_string($value) ? strtolower(trim($value)) : '';
            if (in_array($shape, ['rounded', 'pill', 'square'], true)) {
                $normalized[$key] = $shape;
            }
        } elseif ($key === 'shadow') {
            $shadow = is_string($value) ? strtolower(trim($value)) : '';
            if (in_array($shadow, ['none', 'soft', 'medium', 'deep'], true)) {
                $normalized[$key] = $shadow;
            }
        } elseif ($key === 'border') {
            $border = is_string($value) ? strtolower(trim($value)) : '';
            if (in_array($border, ['none', 'accent', 'glow'], true)) {
                $normalized[$key] = $border;
            }
        }
    }

    return $normalized;
}

/**
 * @param array{background?: string, text?: string, accent?: string, radius?: int, shape?: string, shadow?: string, border?: string} $payload
 */
function notifications_validate_custom_theme(array $payload): array
{
    $normalized = notifications_normalize_theme_data($payload);

    return $normalized;
}

function notifications_store_image(int $accountId, array $file): string
{
    if ($accountId <= 0) {
        throw new InvalidArgumentException('Brakuje identyfikatora użytkownika.');
    }

    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Nie udało się przesłać obrazu powiadomienia.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024) {
        throw new RuntimeException('Plik graficzny musi mieć rozmiar do 5 MB.');
    }

    $tmpName = $file['tmp_name'] ?? null;
    if (!is_string($tmpName) || $tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Niepoprawny plik obrazu.');
    }

    $imageInfo = @getimagesize($tmpName);
    if ($imageInfo === false || empty($imageInfo['mime'])) {
        throw new RuntimeException('Wgraj prawidłowy obraz w formacie PNG, JPG lub WebP.');
    }

    $extension = match ($imageInfo['mime']) {
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        default => throw new RuntimeException('Dozwolone formaty obrazów: PNG, JPG oraz WebP.'),
    };

    $directory = __DIR__ . '/../storage/notification-images/' . $accountId;
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie udało się utworzyć katalogu na obrazy powiadomień.');
    }

    $filename = 'img_' . bin2hex(random_bytes(8)) . '.' . $extension;
    $destination = $directory . '/' . $filename;
    if (!move_uploaded_file($tmpName, $destination)) {
        throw new RuntimeException('Nie udało się zapisać obrazu powiadomienia.');
    }
    chmod($destination, 0600);

    return 'storage/notification-images/' . $accountId . '/' . $filename;
}

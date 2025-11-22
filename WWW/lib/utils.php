<?php
declare(strict_types=1);

function remoteaccesor_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }

    $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
    if (is_string($forwardedProto) && $forwardedProto !== '') {
        $proto = strtolower(trim(explode(',', $forwardedProto)[0]));
        if ($proto === 'https') {
            return true;
        }
    }

    return (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function remoteaccesor_request_origin(): string
{
    $scheme = remoteaccesor_is_https() ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '') {
        $host = 'localhost';
    }

    return $scheme . '://' . $host;
}

function remoteaccesor_relying_party_id(): string
{
    $configured = getenv('REMOTEACCESOR_RP_ID');
    if (is_string($configured) && $configured !== '') {
        return strtolower(trim($configured));
    }

    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '') {
        $host = 'localhost';
    }
    $host = strtolower($host);
    if (strpos($host, ':') !== false) {
        $host = trim(explode(':', $host)[0]);
    }

    return $host !== '' ? $host : 'localhost';
}

function remoteaccesor_base64url_encode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function remoteaccesor_base64url_decode(string $value): string|false
{
    $normalized = strtr($value, '-_', '+/');
    $remainder = strlen($normalized) % 4;
    if ($remainder) {
        $normalized .= str_repeat('=', 4 - $remainder);
    }

    return base64_decode($normalized, true);
}

function remoteaccesor_base_path(): string
{
    static $resolved = null;
    if ($resolved !== null) {
        return $resolved;
    }

    $configured = getenv('REMOTEACCESOR_BASE_PATH');
    if (is_string($configured) && $configured !== '') {
        $normalized = '/' . trim($configured, '/');
        $resolved = $normalized === '//' ? '/' : $normalized;

        return $resolved;
    }

    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $documentRoot = $documentRoot !== '' ? rtrim(str_replace('\\', '/', $documentRoot), '/') : '';
    $webRoot = str_replace('\\', '/', realpath(dirname(__DIR__)) ?: dirname(__DIR__));
    $webRoot = rtrim($webRoot, '/');

    if ($documentRoot !== '' && $webRoot !== '') {
        if (strncmp($webRoot, $documentRoot, strlen($documentRoot)) === 0) {
            $relative = substr($webRoot, strlen($documentRoot));
            if ($relative === false || $relative === '') {
                $resolved = '/';

                return $resolved;
            }

            $resolved = '/' . trim($relative, '/');

            return $resolved;
        }
    }

    $scriptFile = $_SERVER['SCRIPT_FILENAME'] ?? '';
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? ($_SERVER['PHP_SELF'] ?? '');
    if ($scriptFile !== '' && $scriptName !== '') {
        $scriptFileReal = str_replace('\\', '/', realpath($scriptFile) ?: $scriptFile);
        $root = rtrim(str_replace('\\', '/', realpath(dirname(__DIR__)) ?: dirname(__DIR__)), '/');
        if ($root !== '' && strncmp($scriptFileReal, $root . '/', strlen($root) + 1) === 0) {
            $relativePath = substr($scriptFileReal, strlen($root) + 1);
            if ($relativePath !== false) {
                $scriptName = str_replace('\\', '/', $scriptName);
                $position = strrpos($scriptName, $relativePath);
                if ($position !== false) {
                    $base = substr($scriptName, 0, $position);
                    $normalized = '/' . trim($base, '/');
                    $resolved = $normalized === '//' ? '/' : ($normalized === '' ? '/' : $normalized);

                    return $resolved;
                }
            }
        }
    }

    $resolved = '/';

    return $resolved;
}

function remoteaccesor_absolute_url(string $path = ''): string
{
    $raw = is_string($path) ? trim($path) : '';
    if ($raw !== '' && preg_match('~^[a-z][a-z0-9+.-]*://~i', $raw)) {
        return $raw;
    }

    $candidate = remoteaccesor_url($path);
    if ($candidate !== '' && preg_match('~^[a-z][a-z0-9+.-]*://~i', $candidate)) {
        return $candidate;
    }

    $configuredBase = getenv('REMOTEACCESOR_PUBLIC_URL');
    if (is_string($configuredBase) && $configuredBase !== '') {
        $normalizedBase = rtrim($configuredBase, '/');
        if ($candidate === '' || $candidate === '/') {
            return $normalizedBase . '/';
        }

        return $normalizedBase . $candidate;
    }

    $scheme = 'http';
    $forwarded = $_SERVER['HTTP_X_FORWARDED_PROTO']
        ?? $_SERVER['HTTP_X_FORWARDED_SCHEME']
        ?? null;
    if (is_string($forwarded) && $forwarded !== '') {
        $parts = explode(',', $forwarded);
        $proto = strtolower(trim($parts[0]));
        if ($proto === 'https' || $proto === 'http') {
            $scheme = $proto;
        }
    } elseif (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        $scheme = 'https';
    } elseif (!empty($_SERVER['REQUEST_SCHEME'])) {
        $scheme = strtolower((string) $_SERVER['REQUEST_SCHEME']) === 'https' ? 'https' : 'http';
    }

    $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
    if (!is_string($host) || $host === '') {
        return $candidate;
    }

    return $scheme . '://' . $host . $candidate;
}

function remoteaccesor_url(string $path = ''): string
{
    $base = remoteaccesor_base_path();
    $base = $base === '/' ? '' : rtrim($base, '/');

    $trimmed = ltrim($path, '/');
    if ($trimmed === '') {
        return $base === '' ? '/' : $base . '/';
    }

    return ($base === '' ? '/' : $base . '/') . $trimmed;
}

function remoteaccesor_asset(string $path): string
{
    $normalized = ltrim($path, '/');
    $normalized = $normalized === '' ? '' : $normalized;

    return remoteaccesor_url('assets/' . $normalized);
}

function remoteaccesor_app_version(): string
{
    static $version = null;
    if ($version !== null) {
        return $version;
    }

    $candidate = getenv('REMOTEACCESOR_APP_VERSION');
    if (is_string($candidate)) {
        $trimmed = trim($candidate);
        if ($trimmed !== '') {
            $version = $trimmed;

            return $version;
        }
    }

    $versionFile = __DIR__ . '/../storage/VERSION';
    if (is_file($versionFile)) {
        $fileContents = trim((string) @file_get_contents($versionFile));
        if ($fileContents !== '') {
            $version = $fileContents;

            return $version;
        }
    }

    $version = '1.0.0';

    return $version;
}

function normalize_array_keys_lower(array $input): array
{
    $normalized = [];
    foreach ($input as $key => $value) {
        if (is_string($key)) {
            $normalized[strtolower($key)] = $value;
        } else {
            $normalized[$key] = $value;
        }
    }

    return $normalized;
}

function parse_datetime(?string $value): ?DateTimeImmutable
{
    if (!$value) {
        return null;
    }

    $value = trim($value);
    if ($value === '') {
        return null;
    }

    try {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    } catch (Exception $e) {
        return null;
    }
}

function format_datetime(?DateTimeImmutable $dt, ?string $preferredTimezone = null, string $format = 'd.m.Y H:i:s'): ?string
{
    if (!$dt) {
        return null;
    }

    if ($preferredTimezone) {
        try {
            $dt = $dt->setTimezone(new DateTimeZone($preferredTimezone));
        } catch (Exception $e) {
            /* Keep UTC. */
        }
    }

    return $dt->format($format);
}

function diff_for_humans(?DateTimeImmutable $from, ?DateTimeImmutable $to = null): ?string
{
    if (!$from) {
        return null;
    }

    $to = $to ?: new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $diff = $to->diff($from);

    $parts = [];
    if ($diff->d) {
        $parts[] = $diff->d . 'd';
    }
    if ($diff->h) {
        $parts[] = $diff->h . 'h';
    }
    if ($diff->i) {
        $parts[] = $diff->i . 'm';
    }
    if ($diff->d === 0 && $diff->h === 0 && $diff->i === 0) {
        $parts[] = $diff->s . 's';
    }

    if (!$parts) {
        return '0s';
    }

    return implode(' ', array_slice($parts, 0, 3));
}

function format_ram_mb($ramMb): ?string
{
    if ($ramMb === null) {
        return 'Nieokreślono';
    }

    $value = (float) $ramMb;
    if ($value <= 0) {
        return 'Nieokreślono';
    }

    $gb = $value / 1024;
    if ($gb >= 1) {
        $precision = $gb >= 100 ? 0 : 1;
        $formatted = number_format($gb, $precision, ',', ' ');
        return $formatted . ' GB';
    }

    return number_format($value, 0, ',', ' ') . ' MB';
}


function determine_status(array $computer, int $thresholdSeconds = 7): array
{
    $status = normalize_array_keys_lower($computer['status'] ?? []);
    $lastStatus = strtoupper((string)($status['last_status'] ?? ''));
    $lastSocket = parse_datetime($status['last_socket_at'] ?? null);
    $lastHeartbeat = parse_datetime($status['last_heartbeat_at'] ?? null);
    $statusChangedAt = parse_datetime($status['status_changed_at'] ?? null);

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $state = 'unknown';
    $isStale = false;
    $offlineReason = null;

    $lastSignal = $lastSocket ?? $lastHeartbeat;

    if ($lastSignal) {
        $seconds = $now->getTimestamp() - $lastSignal->getTimestamp();
        if ($seconds > $thresholdSeconds) {
            $state = 'offline';
            $isStale = true;
        } else {
            $state = 'online';
        }
    }

    if ($lastStatus === 'OFFLINE') {
        $state = 'offline';
        $offlineReason = 'reported';
    } elseif ($lastStatus === 'ONLINE' && !$isStale) {
        $state = 'online';
    }

    if (!$lastHeartbeat && !$lastStatus) {
        $state = 'unknown';
    }

    if ($state === 'offline' && $offlineReason === null) {
        $offlineReason = $isStale ? ($lastSocket ? 'socket' : 'heartbeat') : 'unknown';
    }

    $label = match ($state) {
        'online' => 'Online',
        'offline' => match ($offlineReason) {
            'reported' => 'Offline',
            'heartbeat' => 'Offline (brak heartbeat)',
            'no_response' => 'Offline (Brak odpowiedzi)',
            default => 'Offline',
        },
        default => 'Brak danych',
    };

    return [
        'state' => $state,
        'label' => $label,
        'last_status' => $lastStatus ?: null,
        'last_socket' => $lastSocket,
        'last_heartbeat' => $lastHeartbeat,
        'status_changed_at' => $statusChangedAt,
        'is_stale' => $isStale,
        'threshold' => $thresholdSeconds,
        'offline_reason' => $offlineReason,
    ];
}

function remoteaccesor_format_offline_reason(?string $reason): string
{
    $normalized = strtolower((string) ($reason ?? ''));

    return match ($normalized) {
        'heartbeat' => 'Brak odpowiedzi agenta',
        'socket' => 'Połączenie websocket utracone',
        'reported' => 'Agent zatrzymał strumień',
        'lockdown' => 'Agent w trybie blokady',
        'shutdown' => 'Agent został wyłączony',
        'manual' => 'Połączenie rozłączone ręcznie',
        'network' => 'Utrata łączności sieciowej',
        default => 'Oczekiwanie na ponowne połączenie',
    };
}

function build_search_index(array $computer): string
{
    $fields = [];
    foreach (['application_id', 'computer_name', 'hostname', 'custom_display_name', 'city', 'region', 'country', 'country_code', 'ip_address', 'public_ip', 'local_ip'] as $key) {
        if (!empty($computer[$key])) {
            $fields[] = (string) $computer[$key];
        }
    }

    if (!empty($computer['local_ip_addresses']) && is_array($computer['local_ip_addresses'])) {
        foreach ($computer['local_ip_addresses'] as $localIp) {
            if (!empty($localIp)) {
                $fields[] = (string) $localIp;
            }
        }
    }

    if (!empty($computer['status']['last_status'])) {
        $fields[] = (string) $computer['status']['last_status'];
    }

    return strtolower(implode(' ', $fields));
}

function explode_loc($loc): array
{
    if ($loc === null || $loc === '') {
        return [null, null];
    }

    if (is_array($loc)) {
        $latitudeCandidates = [];
        $longitudeCandidates = [];

        foreach (['latitude', 'lat', 0] as $key) {
            if (array_key_exists($key, $loc)) {
                $latitudeCandidates[] = $loc[$key];
            }
        }

        foreach (['longitude', 'lng', 'lon', 1] as $key) {
            if (array_key_exists($key, $loc)) {
                $longitudeCandidates[] = $loc[$key];
            }
        }

        $normalize = static function ($value): ?string {
            if ($value === null) {
                return null;
            }

            if (is_string($value)) {
                $string = trim($value);
                return $string === '' ? null : $string;
            }

            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }

            return null;
        };

        $latitude = null;
        foreach ($latitudeCandidates as $candidate) {
            $latitude = $normalize($candidate);
            if ($latitude !== null) {
                break;
            }
        }

        $longitude = null;
        foreach ($longitudeCandidates as $candidate) {
            $longitude = $normalize($candidate);
            if ($longitude !== null) {
                break;
            }
        }

        return [$latitude, $longitude];
    }

    if (!is_string($loc)) {
        $loc = trim((string) $loc);
    } else {
        $loc = trim($loc);
    }

    if ($loc === '') {
        return [null, null];
    }

    $parts = array_map(static function ($part) {
        $part = trim((string) $part);
        return $part === '' ? null : $part;
    }, explode(',', $loc));

    if (count($parts) < 2) {
        return [null, null];
    }

    return [$parts[0], $parts[1]];
}

function approximate_location_from_ip(?string $ip): ?array
{
    if (!$ip || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return null;
    }

    $endpoint = 'https://ipapi.co/' . rawurlencode($ip) . '/json/';
    $context = stream_context_create([
        'http' => [
            'timeout' => 3,
            'method' => 'GET',
            'header' => "User-Agent: RemoteAccesor-Dashboard/1.0\r\nAccept: application/json\r\n",
        ],
    ]);

    try {
        $response = @file_get_contents($endpoint, false, $context);
        if ($response === false) {
            return null;
        }

        $data = json_decode($response, true, 512, JSON_THROW_ON_ERROR);

        $latitude = $data['latitude'] ?? $data['lat'] ?? null;
        $longitude = $data['longitude'] ?? $data['lon'] ?? $data['lng'] ?? null;

        if ($latitude === null || $longitude === null) {
            if (!empty($data['loc']) && str_contains((string) $data['loc'], ',')) {
                [$latitude, $longitude] = array_map('trim', explode(',', (string) $data['loc']));
            }
        }

        if ($latitude === null || $longitude === null) {
            return null;
        }

        $city = $data['city'] ?? null;
        $region = $data['region'] ?? $data['region_name'] ?? null;
        $country = $data['country_name'] ?? $data['country'] ?? null;

        return [
            'latitude' => (string) $latitude,
            'longitude' => (string) $longitude,
            'city' => $city ? (string) $city : null,
            'region' => $region ? (string) $region : null,
            'country' => $country ? (string) $country : null,
            'provider' => $data['asn'] ?? $data['org'] ?? 'ipapi.co',
        ];
    } catch (Throwable) {
        return null;
    }
}

function normalize_numeric_value($value): ?float
{
    if ($value === null) {
        return null;
    }

    if (is_numeric($value)) {
        return (float) $value;
    }

    if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $normalized = preg_replace('/[^0-9.,\-]/', '', $trimmed);
        if ($normalized === null || $normalized === '') {
            return null;
        }

        $normalized = str_replace(',', '.', $normalized);
        if (!is_numeric($normalized)) {
            return null;
        }

        return (float) $normalized;
    }

    return null;
}

function normalize_incoming_gps_location($location, ?string $fallbackTimestamp = null): ?array
{
    if ($location === null) {
        return null;
    }

    if (is_string($location)) {
        $location = trim($location);
        if ($location === '') {
            return null;
        }
        try {
            $decoded = json_decode($location, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $location = $decoded;
            }
        } catch (Throwable) {
            return null;
        }
    }

    if (!is_array($location)) {
        return null;
    }

    $data = normalize_array_keys_lower($location);
    $latitude = normalize_numeric_value($data['latitude'] ?? $data['lat'] ?? null);
    $longitude = normalize_numeric_value($data['longitude'] ?? $data['lon'] ?? $data['lng'] ?? null);

    if ($latitude === null || $longitude === null) {
        return null;
    }

    $accuracy = normalize_numeric_value($data['accuracy'] ?? $data['accuracy_m'] ?? $data['precision'] ?? $data['horizontal_accuracy'] ?? null);
    $altitude = normalize_numeric_value($data['altitude'] ?? $data['alt'] ?? null);
    $speed = normalize_numeric_value($data['speed'] ?? $data['speed_mps'] ?? null);

    $capturedRaw = $data['captured_at']
        ?? $data['timestamp']
        ?? $data['recorded_at']
        ?? $data['time']
        ?? $fallbackTimestamp;

    $capturedAt = null;
    if ($capturedRaw !== null && $capturedRaw !== '') {
        $capturedRaw = (string) $capturedRaw;
        $dt = parse_datetime($capturedRaw);
        if ($dt instanceof DateTimeImmutable) {
            $capturedAt = $dt->format('Y-m-d H:i:s');
        } else {
            $timestamp = strtotime($capturedRaw);
            if ($timestamp !== false) {
                $capturedAt = gmdate('Y-m-d H:i:s', $timestamp);
            }
        }
    }
    if ($capturedAt === null) {
        $capturedAt = $fallbackTimestamp ?: gmdate('Y-m-d H:i:s');
    }

    $provider = isset($data['provider']) ? trim((string) $data['provider']) : '';
    if ($provider === '' && isset($data['source'])) {
        $provider = trim((string) $data['source']);
    }
    $provider = $provider !== '' ? $provider : null;

    $module = isset($data['module']) ? trim((string) $data['module']) : '';
    if ($module === '' && isset($data['module_name'])) {
        $module = trim((string) $data['module_name']);
    }
    if ($module === '' && isset($data['device'])) {
        $module = trim((string) $data['device']);
    }
    if ($module === '' && isset($data['device_name'])) {
        $module = trim((string) $data['device_name']);
    }
    $module = $module !== '' ? $module : null;

    $label = isset($data['label']) ? trim((string) $data['label']) : '';
    $label = $label !== '' ? $label : null;

    $city = isset($data['city']) ? trim((string) $data['city']) : '';
    $city = $city !== '' ? $city : null;

    $region = isset($data['region']) ? trim((string) $data['region']) : '';
    $region = $region !== '' ? $region : null;

    $country = isset($data['country']) ? trim((string) $data['country']) : '';
    if ($country === '' && isset($data['country_name'])) {
        $country = trim((string) $data['country_name']);
    }
    $country = $country !== '' ? $country : null;

    $countryCode = isset($data['country_code']) ? strtoupper(trim((string) $data['country_code'])) : '';
    $countryCode = $countryCode !== '' ? $countryCode : null;

    return array_filter([
        'latitude' => $latitude,
        'longitude' => $longitude,
        'accuracy_m' => $accuracy,
        'altitude_m' => $altitude,
        'speed_mps' => $speed,
        'captured_at' => $capturedAt,
        'provider' => $provider,
        'module' => $module,
        'label' => $label,
        'city' => $city,
        'region' => $region,
        'country' => $country,
        'country_code' => $countryCode,
        'source' => 'gps',
    ], static function ($value) {
        return $value !== null;
    });
}

if (!function_exists('remoteaccesor_is_list')) {
    function remoteaccesor_is_list(array $array): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($array);
        }

        $expectedKey = 0;
        foreach ($array as $key => $_) {
            if ($key !== $expectedKey) {
                return false;
            }
            $expectedKey++;
        }

        return true;
    }
}

function flatten_metadata_array(array $data, string $prefix = ''): array
{
    $items = [];
    foreach ($data as $key => $value) {
        $keyLabel = is_int($key) ? (string) ($key + 1) : (string) $key;
        $label = trim($prefix . ' ' . str_replace(['_', '-'], ' ', $keyLabel));

        if (is_array($value)) {
            if (!remoteaccesor_is_list($value)) {
                $items += flatten_metadata_array($value, $label);
                continue;
            }

            $scalars = [];
            foreach ($value as $index => $entry) {
                if (is_array($entry)) {
                    $items += flatten_metadata_array($entry, $label . ' ' . (string) ($index + 1));
                } elseif ($entry !== null && $entry !== '') {
                    $scalars[] = (string) $entry;
                }
            }

            if ($scalars) {
                $items[$label] = implode(', ', $scalars);
            }
            continue;
        }

        if ($value === null || $value === '') {
            continue;
        }

        $items[$label] = (string) $value;
    }

    return $items;
}

function remoteaccesor_render_error(
    string $title,
    string $message,
    int $statusCode = 500,
    ?Throwable $exception = null,
    ?string $details = null,
    ?string $homeUrlOverride = null,
    ?string $backUrl = null
): never {
    $code = ($statusCode >= 400 && $statusCode <= 599) ? $statusCode : 500;
    $resolvedTitle = trim($title) !== '' ? $title : 'Wystąpił błąd';
    $resolvedMessage = trim($message) !== '' ? $message : 'Wystąpił nieoczekiwany problem. Spróbuj ponownie później.';
    $resolvedDetails = $details ?? ($exception ? $exception->getMessage() : null);
    $homeUrl = $homeUrlOverride ?: 'https://remoteaccesor.tomekf1846.pl/';

    $errorCode = $code;
    $errorTitle = $resolvedTitle;
    $errorMessage = $resolvedMessage;
    $errorDetails = $resolvedDetails;
    $errorBackUrl = $backUrl;

    require __DIR__ . '/../error.php';
    exit;
}
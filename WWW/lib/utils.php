<?php
declare(strict_types=1);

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
            // keep UTC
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


function determine_status(array $computer, int $thresholdSeconds = 180): array
{
    $status = normalize_array_keys_lower($computer['status'] ?? []);
    $lastStatus = strtoupper((string)($status['last_status'] ?? ''));
    $lastHeartbeat = parse_datetime($status['last_heartbeat_at'] ?? null);
    $statusChangedAt = parse_datetime($status['status_changed_at'] ?? null);

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $state = 'unknown';
    $isStale = false;

    if ($lastHeartbeat) {
        $seconds = $now->getTimestamp() - $lastHeartbeat->getTimestamp();
        if ($seconds > $thresholdSeconds) {
            $state = 'offline';
            $isStale = true;
        } else {
            $state = 'online';
        }
    }

    if ($lastStatus === 'OFFLINE') {
        $state = 'offline';
    } elseif ($lastStatus === 'ONLINE' && !$isStale) {
        $state = 'online';
    }

    if (!$lastHeartbeat && !$lastStatus) {
        $state = 'unknown';
    }

    return [
        'state' => $state,
        'label' => match ($state) {
            'online' => 'Online',
            'offline' => $isStale ? 'Offline (brak heartbeat)' : 'Offline',
            default => 'Brak danych',
        },
        'last_status' => $lastStatus ?: null,
        'last_heartbeat' => $lastHeartbeat,
        'status_changed_at' => $statusChangedAt,
        'is_stale' => $isStale,
        'threshold' => $thresholdSeconds,
    ];
}

function build_search_index(array $computer): string
{
    $fields = [];
    foreach (['application_id', 'computer_name', 'hostname', 'custom_display_name', 'city', 'region', 'country', 'country_code'] as $key) {
        if (!empty($computer[$key])) {
            $fields[] = (string) $computer[$key];
        }
    }

    if (!empty($computer['status']['last_status'])) {
        $fields[] = (string) $computer['status']['last_status'];
    }

    return strtolower(implode(' ', $fields));
}

function explode_loc(?string $loc): array
{
    if (!$loc) {
        return [null, null];
    }

    $parts = array_map('trim', explode(',', $loc));
    if (count($parts) !== 2) {
        return [null, null];
    }

    return [$parts[0] !== '' ? $parts[0] : null, $parts[1] !== '' ? $parts[1] : null];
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
            'header' => "User-Agent: Systeminfo-Dashboard/1.0\r\nAccept: application/json\r\n",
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

if (!function_exists('systeminfo_is_list')) {
    function systeminfo_is_list(array $array): bool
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
            if (!systeminfo_is_list($value)) {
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
<?php
declare(strict_types=1);

if (!function_exists('network_normalize_mac_address')) {
    function network_normalize_mac_address($value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            if (array_key_exists('mac', $value)) {
                return network_normalize_mac_address($value['mac']);
            }
            if (array_key_exists('address', $value)) {
                return network_normalize_mac_address($value['address']);
            }
            return null;
        }

        if (is_object($value) && isset($value->mac)) {
            return network_normalize_mac_address($value->mac);
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        $hex = preg_replace('/[^0-9a-fA-F]/', '', $raw);
        if ($hex === null) {
            return null;
        }

        $hex = strtoupper($hex);
        if (strlen($hex) !== 12) {
            return null;
        }

        $pairs = str_split($hex, 2);
        return implode(':', $pairs);
    }
}

if (!function_exists('network_normalize_mac_list')) {
    function network_normalize_mac_list($value): array
    {
        $candidates = [];

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                $candidates = [];
            } elseif ($trimmed[0] === '[' || $trimmed[0] === '{') {
                try {
                    $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
                    $candidates = is_array($decoded) ? $decoded : [];
                } catch (Throwable) {
                    $segments = preg_split('/[\s,;]+/', $trimmed);
                    $candidates = $segments !== false ? $segments : [];
                }
            } else {
                $segments = preg_split('/[\s,;]+/', $trimmed);
                $candidates = $segments !== false ? $segments : [];
            }
        } elseif (is_array($value)) {
            $candidates = $value;
        } elseif (is_object($value)) {
            $candidates = get_object_vars($value);
        } elseif ($value === null) {
            $candidates = [];
        } else {
            $candidates = [(string) $value];
        }

        $normalized = [];
        foreach ($candidates as $candidate) {
            if (is_array($candidate) && array_key_exists('mac', $candidate)) {
                $candidate = $candidate['mac'];
            }
            if ($candidate instanceof stdClass && isset($candidate->mac)) {
                $candidate = $candidate->mac;
            }
            $mac = network_normalize_mac_address($candidate);
            if ($mac !== null && !in_array($mac, $normalized, true)) {
                $normalized[] = $mac;
            }
        }

        return $normalized;
    }
}

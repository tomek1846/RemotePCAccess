<?php
declare(strict_types=1);

/**
 * Screen history helper utilities.
 */

if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }
        return substr($haystack, 0, strlen($needle)) === $needle;
    }
}

function screen_history_sanitized_id(string $applicationId): string
{
    return preg_replace('~[^a-zA-Z0-9_-]+~', '_', $applicationId) ?: 'unknown';
}

function screen_history_metadata_path(string $applicationId): string
{
    return __DIR__ . '/../storage/screen_history/' . screen_history_sanitized_id($applicationId) . '.json';
}

function screen_history_cache_directory(string $applicationId): string
{
    return __DIR__ . '/../storage/screen_history_cache/' . screen_history_sanitized_id($applicationId);
}

function screen_history_archive_root(): string
{
    $default = __DIR__ . '/../RemoteAccessor/StreamArchive';
    $resolved = realpath($default);
    return $resolved !== false ? $resolved : $default;
}

function screen_history_segments_root(): string
{
    $default = __DIR__ . '/../RemoteAccessor/StreamSegments';
    $resolved = realpath($default);
    return $resolved !== false ? $resolved : $default;
}

function screen_history_join_path(string $base, string $relative): string
{
    $relative = str_replace(['\\', '\\'], '/', $relative);
    $parts = array_filter(explode('/', $relative), static function (string $part): bool {
        return $part !== '' && $part !== '.';
    });
    $stack = [];
    foreach ($parts as $part) {
        if ($part === '..') {
            array_pop($stack);
        } else {
            $stack[] = $part;
        }
    }
    return rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $stack);
}

function screen_history_resolve_path(string $path, array $additionalRoots = []): ?string
{
    $trimmed = trim($path);
    if ($trimmed === '') {
        return null;
    }

    $roots = array_merge([
        screen_history_archive_root(),
        screen_history_segments_root(),
        __DIR__ . '/..',
    ], $additionalRoots);

    $candidates = [];

    if (str_starts_with($trimmed, DIRECTORY_SEPARATOR)) {
        $candidates[] = $trimmed;
        $candidates[] = __DIR__ . '/..' . $trimmed;
    } else {
        foreach ($roots as $root) {
            $candidates[] = screen_history_join_path($root, $trimmed);
        }
    }

    foreach ($candidates as $candidate) {
        $real = realpath($candidate);
        if ($real !== false) {
            foreach ($roots as $root) {
                $realRoot = realpath($root) ?: $root;
                if (str_starts_with($real, rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) || $real === rtrim($realRoot, DIRECTORY_SEPARATOR)) {
                    return $real;
                }
            }
        } elseif (is_file($candidate) || is_dir($candidate)) {
            return $candidate;
        }
    }

    return null;
}

function screen_history_parse_datetime(null|int|string $value): ?DateTimeImmutable
{
    if ($value instanceof DateTimeImmutable) {
        return $value;
    }
    if ($value instanceof DateTimeInterface) {
        return DateTimeImmutable::createFromInterface($value);
    }
    if (is_int($value)) {
        try {
            return (new DateTimeImmutable('@' . $value))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }
    if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        try {
            $parsed = new DateTimeImmutable($trimmed);
            return $parsed;
        } catch (Throwable) {
            return null;
        }
    }
    return null;
}

function screen_history_calculate_directory_size(string $directory): int
{
    $total = 0;
    if (!is_dir($directory)) {
        return 0;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $total += $file->getSize();
        }
    }
    return $total;
}

function screen_history_session_identifier(string $sessionId, int $monitorId): string
{
    return $sessionId . '::' . $monitorId;
}

function screen_history_cache_key(string $applicationId, string $sessionId, int $monitorId): string
{
    return sha1($applicationId . '|' . $sessionId . '|' . $monitorId);
}

function screen_history_normalize_entry(array $entry, string $applicationId, ?string $fallbackSession = null): ?array
{
    $monitorId = isset($entry['monitor']) && is_numeric($entry['monitor']) ? (int) $entry['monitor'] : 0;
    $sessionId = isset($entry['id']) && is_string($entry['id']) ? trim($entry['id']) : '';
    if ($sessionId === '') {
        if (isset($entry['session']) && is_string($entry['session'])) {
            $sessionId = trim($entry['session']);
        } elseif ($fallbackSession) {
            $sessionId = $fallbackSession;
        }
    }
    if ($sessionId === '') {
        $sessionId = sprintf('session-%d-%s', $monitorId, substr(sha1(json_encode($entry)), 0, 10));
    }

    $monitorLabel = '';
    foreach (['monitor_label', 'label', 'name'] as $labelKey) {
        if (isset($entry[$labelKey]) && is_string($entry[$labelKey])) {
            $monitorLabel = trim($entry[$labelKey]);
            if ($monitorLabel !== '') {
                break;
            }
        }
    }
    if ($monitorLabel === '') {
        $monitorLabel = 'Ekran ' . $monitorId;
    }

    $startedAt = null;
    foreach (['started_at', 'start', 'from'] as $startKey) {
        if (isset($entry[$startKey])) {
            $startedAt = screen_history_parse_datetime($entry[$startKey]);
            if ($startedAt !== null) {
                break;
            }
        }
    }
    $endedAt = null;
    foreach (['ended_at', 'finished_at', 'end', 'to'] as $endKey) {
        if (isset($entry[$endKey])) {
            $endedAt = screen_history_parse_datetime($entry[$endKey]);
            if ($endedAt !== null) {
                break;
            }
        }
    }
    if ($startedAt && $endedAt && $endedAt < $startedAt) {
        $endedAt = null;
    }

    $durationSeconds = null;
    if (isset($entry['duration_seconds']) && is_numeric($entry['duration_seconds'])) {
        $durationSeconds = max(0, (int) $entry['duration_seconds']);
    } elseif (isset($entry['duration']) && is_numeric($entry['duration'])) {
        $durationSeconds = max(0, (int) $entry['duration']);
    } elseif ($startedAt && $endedAt) {
        $durationSeconds = max(0, (int) ($endedAt->getTimestamp() - $startedAt->getTimestamp()));
    }

    $playlistPath = null;
    $segmentsDirectory = null;
    $relativeCandidates = [];
    foreach (['playlist_path', 'playlist', 'path'] as $playlistKey) {
        if (isset($entry[$playlistKey]) && is_string($entry[$playlistKey])) {
            $relativeCandidates[] = $entry[$playlistKey];
        }
    }
    foreach ($relativeCandidates as $candidate) {
        $resolved = screen_history_resolve_path($candidate);
        if ($resolved && is_file($resolved)) {
            $playlistPath = $resolved;
            break;
        }
    }
    if (!$playlistPath && isset($entry['directory']) && is_string($entry['directory'])) {
        $directoryPath = screen_history_resolve_path($entry['directory']);
        if ($directoryPath) {
            $candidate = rtrim($directoryPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'playlist.m3u8';
            if (is_file($candidate)) {
                $playlistPath = $candidate;
            }
        }
    }
    if (!$playlistPath && isset($entry['segments_path']) && is_string($entry['segments_path'])) {
        $segmentsCandidate = screen_history_resolve_path($entry['segments_path']);
        if ($segmentsCandidate) {
            $candidate = rtrim($segmentsCandidate, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'playlist.m3u8';
            if (is_file($candidate)) {
                $playlistPath = $candidate;
            }
        }
    }

    if ($playlistPath) {
        $segmentsDirectory = dirname($playlistPath);
    }

    $manualSize = null;
    if (isset($entry['size_bytes']) && is_numeric($entry['size_bytes'])) {
        $manualSize = max(0, (int) $entry['size_bytes']);
    }

    $mp4Path = null;
    foreach (['mp4', 'file', 'mp4_path'] as $mp4Key) {
        if (isset($entry[$mp4Key]) && is_string($entry[$mp4Key])) {
            $resolved = screen_history_resolve_path($entry[$mp4Key]);
            if ($resolved && is_file($resolved)) {
                $mp4Path = $resolved;
                break;
            }
        }
    }

    $identifier = screen_history_session_identifier($sessionId, $monitorId);
    $cacheKey = screen_history_cache_key($applicationId, $sessionId, $monitorId);
    $slug = strtolower(preg_replace('~[^a-zA-Z0-9_-]+~', '-', $sessionId) ?: ('session-' . $cacheKey));

    $sizeBytes = $manualSize;
    if ($sizeBytes === null && $segmentsDirectory && is_dir($segmentsDirectory)) {
        $sizeBytes = screen_history_calculate_directory_size($segmentsDirectory);
    }

    return [
        'id' => $sessionId,
        'identifier' => $identifier,
        'monitor' => $monitorId,
        'monitor_label' => $monitorLabel,
        'started_at' => $startedAt,
        'ended_at' => $endedAt,
        'duration_seconds' => $durationSeconds,
        'playlist_path' => $playlistPath,
        'segments_directory' => $segmentsDirectory,
        'mp4_path' => $mp4Path,
        'size_bytes' => $sizeBytes,
        'cache_key' => $cacheKey,
        'slug' => $slug,
        'has_source' => $playlistPath !== null && is_file($playlistPath),
    ];
}

function screen_history_list_sessions(string $applicationId): array
{
    $metadataPath = screen_history_metadata_path($applicationId);
    $sessions = [];

    if (is_file($metadataPath)) {
        $json = file_get_contents($metadataPath);
        if ($json !== false && $json !== '') {
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $entries = $decoded['sessions'] ?? ($decoded['records'] ?? []);
                if (is_array($entries)) {
                    foreach ($entries as $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        $normalized = screen_history_normalize_entry($entry, $applicationId);
                        if ($normalized) {
                            $sessions[] = $normalized;
                        }
                    }
                }
            }
        }
    }

    if (!$sessions) {
        $sanitized = screen_history_sanitized_id($applicationId);
        $agentArchive = rtrim(screen_history_archive_root(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $sanitized;
        if (is_dir($agentArchive)) {
            foreach (glob($agentArchive . '/*', GLOB_ONLYDIR) ?: [] as $sessionDir) {
                $sessionName = basename($sessionDir);
                foreach (glob($sessionDir . '/monitor-*', GLOB_ONLYDIR) ?: [] as $monitorDir) {
                    if (!preg_match('~monitor-(\d+)~', basename($monitorDir), $matches)) {
                        continue;
                    }
                    $monitorId = (int) $matches[1];
                    $playlist = rtrim($monitorDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'playlist.m3u8';
                    if (!is_file($playlist)) {
                        continue;
                    }
                    $entry = [
                        'id' => $sessionName,
                        'monitor' => $monitorId,
                        'monitor_label' => 'Ekran ' . $monitorId,
                        'playlist_path' => $playlist,
                        'segments_path' => $monitorDir,
                        'started_at' => file_exists($monitorDir) ? @filemtime($monitorDir) : null,
                        'ended_at' => file_exists($playlist) ? @filemtime($playlist) : null,
                    ];
                    $normalized = screen_history_normalize_entry($entry, $applicationId, $sessionName);
                    if ($normalized) {
                        $sessions[] = $normalized;
                    }
                }
            }
        }
    }

    usort($sessions, static function (array $a, array $b): int {
        $aStart = $a['started_at'] instanceof DateTimeImmutable ? $a['started_at']->getTimestamp() : 0;
        $bStart = $b['started_at'] instanceof DateTimeImmutable ? $b['started_at']->getTimestamp() : 0;
        if ($aStart === $bStart) {
            return strcmp($b['id'], $a['id']);
        }
        return $bStart <=> $aStart;
    });

    return $sessions;
}

function screen_history_find_session(string $applicationId, string $sessionId, int $monitorId): ?array
{
    $target = screen_history_session_identifier($sessionId, $monitorId);
    foreach (screen_history_list_sessions($applicationId) as $entry) {
        if ($entry['identifier'] === $target) {
            return $entry;
        }
    }
    return null;
}


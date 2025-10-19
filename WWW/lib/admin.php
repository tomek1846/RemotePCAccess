<?php

declare(strict_types=1);

require_once __DIR__ . '/utils.php';

function admin_audit_log_path(): string
{
    return __DIR__ . '/../storage/admin_audit.log';
}

function admin_log_action(string $action, array $context = []): void
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;

    $entry = [
        'time' => gmdate('c'),
        'action' => $action,
        'ip' => $ip,
    ];

    if ($forwarded) {
        $entry['forwarded_for'] = $forwarded;
    }

    if ($context) {
        $entry['context'] = $context;
    }

    $logPath = admin_audit_log_path();
    $directory = dirname($logPath);
    if (!is_dir($directory)) {
        return;
    }

    $payload = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        return;
    }

    @file_put_contents($logPath, $payload . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function admin_format_account_label(array $account): string
{
    $nickname = trim((string) ($account['nickname'] ?? ''));
    $userId = trim((string) ($account['user_id'] ?? ''));
    if ($nickname !== '' && $userId !== '') {
        return $nickname . ' (' . $userId . ')';
    }
    if ($nickname !== '') {
        return $nickname;
    }
    if ($userId !== '') {
        return $userId;
    }

    return 'ID ' . ((int) ($account['id'] ?? 0));
}

function admin_recent_audit_entries(int $limit = 10): array
{
    if ($limit < 1) {
        $limit = 1;
    }

    $path = admin_audit_log_path();
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }

    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines) {
        return [];
    }

    $lines = array_slice($lines, -$limit);
    $entries = [];
    foreach ($lines as $line) {
        try {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            $decoded = null;
        }
        if (is_array($decoded)) {
            $entries[] = $decoded;
        }
    }

    return array_reverse($entries);
}


<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/auth.php';

function account_profile_defaults(): array
{
    return [
        'account_id' => null,
        'first_name' => null,
        'last_name' => null,
        'discord' => null,
        'website' => null,
        'bio' => null,
        'avatar_path' => null,
        'totp_secret' => null,
        'totp_label' => null,
        'totp_enabled_at' => null,
    ];
}

function account_profile_avatar_directory(): string
{
    $path = __DIR__ . '/../storage/avatars';
    if (!is_dir($path)) {
        mkdir($path, 0755, true);
    }

    return realpath($path) ?: $path;
}

function ensure_account_profile_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $sql = <<<'SQL'
        CREATE TABLE IF NOT EXISTS account_profiles (
            account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            first_name VARCHAR(80) DEFAULT NULL,
            last_name VARCHAR(80) DEFAULT NULL,
            discord VARCHAR(80) DEFAULT NULL,
            website VARCHAR(255) DEFAULT NULL,
            bio TEXT DEFAULT NULL,
            avatar_path VARCHAR(255) DEFAULT NULL,
            totp_secret VARCHAR(128) DEFAULT NULL,
            totp_label VARCHAR(160) DEFAULT NULL,
            totp_enabled_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_account_profiles_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL;

    $pdo->exec($sql);
    $ensured = true;
}

function ensure_account_profile_events_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $sql = <<<'SQL'
        CREATE TABLE IF NOT EXISTS account_profile_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            account_id BIGINT UNSIGNED NOT NULL,
            event_type VARCHAR(64) NOT NULL,
            details LONGTEXT DEFAULT NULL,
            ip_address VARCHAR(45) DEFAULT NULL,
            forwarded_for VARCHAR(255) DEFAULT NULL,
            user_agent VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_profile_events_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
            INDEX idx_profile_events_account_created (account_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL;

    $pdo->exec($sql);
    $ensured = true;
}

function account_profile_record_event(PDO $pdo, int $accountId, string $eventType, array $context = []): void
{
    ensure_account_profile_events_table($pdo);

    $details = null;
    if ($context) {
        try {
            $details = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $exception) {
            $details = null;
        }
    }

    $stmt = $pdo->prepare('INSERT INTO account_profile_events (account_id, event_type, details, ip_address, forwarded_for, user_agent) VALUES (:account_id, :event_type, :details, :ip, :forwarded, :agent)');
    $stmt->execute([
        ':account_id' => $accountId,
        ':event_type' => $eventType,
        ':details' => $details,
        ':ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ':forwarded' => substr((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''), 0, 255),
        ':agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
    ]);
}

function account_profile_fetch(PDO $pdo, int $accountId): array
{
    ensure_account_profile_table($pdo);

    $stmt = $pdo->prepare('SELECT account_id, first_name, last_name, discord, website, bio, avatar_path, totp_secret, totp_label, totp_enabled_at FROM account_profiles WHERE account_id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        $defaults = account_profile_defaults();
        $defaults['account_id'] = $accountId;

        return $defaults;
    }

    $profile = account_profile_defaults();
    $profile['account_id'] = $accountId;

    foreach ($profile as $key => $value) {
        if (array_key_exists($key, $row)) {
            $profile[$key] = $row[$key] !== null ? (string) $row[$key] : null;
        }
    }

    return $profile;
}

function account_profile_normalize_string(?string $value, int $maxLength = 255): ?string
{
    if ($value === null) {
        return null;
    }

    $value = trim($value);
    if ($value === '') {
        return null;
    }

    if ($maxLength > 0 && function_exists('mb_strlen') && mb_strlen($value) > $maxLength) {
        $value = mb_substr($value, 0, $maxLength);
    } elseif ($maxLength > 0 && strlen($value) > $maxLength) {
        $value = substr($value, 0, $maxLength);
    }

    return $value;
}

function account_profile_normalize_website(?string $value): ?string
{
    $normalized = account_profile_normalize_string($value, 255);
    if ($normalized === null) {
        return null;
    }

    if (!preg_match('~^[a-z][a-z0-9+\-.]*://~i', $normalized)) {
        $normalized = 'https://' . $normalized;
    }

    if (!filter_var($normalized, FILTER_VALIDATE_URL)) {
        return null;
    }

    return $normalized;
}

function account_profile_upsert(PDO $pdo, int $accountId, array $fields): array
{
    ensure_account_profile_table($pdo);

    $allowed = ['first_name', 'last_name', 'discord', 'website', 'bio', 'avatar_path', 'totp_secret', 'totp_label', 'totp_enabled_at'];
    $payload = [];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $fields)) {
            $payload[$key] = $fields[$key];
        }
    }

    if (!$payload) {
        return account_profile_fetch($pdo, $accountId);
    }

    $columns = array_keys($payload);
    $insertColumns = implode(', ', array_map(static fn(string $column) => $column, $columns));
    $placeholders = implode(', ', array_map(static fn(string $column) => ':' . $column, $columns));
    $updates = implode(', ', array_map(static fn(string $column) => $column . ' = VALUES(' . $column . ')', $columns));

    $sql = sprintf('INSERT INTO account_profiles (account_id, %s) VALUES (:account_id, %s) ON DUPLICATE KEY UPDATE %s', $insertColumns, $placeholders, $updates);

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':account_id', $accountId, PDO::PARAM_INT);
    foreach ($payload as $column => $value) {
        if ($value === null) {
            $stmt->bindValue(':' . $column, null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':' . $column, $value, PDO::PARAM_STR);
        }
    }
    $stmt->execute();

    return account_profile_fetch($pdo, $accountId);
}

function account_profile_remove_avatar(PDO $pdo, int $accountId): void
{
    $profile = account_profile_fetch($pdo, $accountId);
    if (!empty($profile['avatar_path'])) {
        $absolute = __DIR__ . '/../' . ltrim($profile['avatar_path'], '/');
        if (is_file($absolute)) {
            @unlink($absolute);
        }
        account_profile_record_event($pdo, $accountId, 'avatar_removed', [
            'path' => $profile['avatar_path'],
        ]);
    }

    account_profile_upsert($pdo, $accountId, ['avatar_path' => null]);
}

function account_profile_store_avatar(PDO $pdo, int $accountId, array $file): array
{
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Nie udało się przesłać avatara.');
    }

    if (!isset($file['tmp_name']) || !is_file($file['tmp_name'])) {
        throw new RuntimeException('Niepoprawny plik do przesłania.');
    }

    $maxSize = 3 * 1024 * 1024;
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxSize) {
        throw new RuntimeException('Avatar jest zbyt duży. Maksymalny rozmiar to 3 MB.');
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $file['tmp_name']) : null;
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowed = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    $extension = $allowed[$mime] ?? null;
    if ($extension === null) {
        throw new RuntimeException('Dozwolone są tylko pliki PNG, JPG, GIF lub WebP.');
    }

    $directory = account_profile_avatar_directory();
    $filename = sprintf('account_%d_%s.%s', $accountId, bin2hex(random_bytes(8)), $extension);
    $destination = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('Nie udało się zapisać avatara.');
    }

    $relative = 'storage/avatars/' . $filename;
    account_profile_remove_avatar($pdo, $accountId);
    $profile = account_profile_upsert($pdo, $accountId, ['avatar_path' => $relative]);
    account_profile_record_event($pdo, $accountId, 'avatar_updated', [
        'path' => $relative,
        'size' => $size,
        'mime' => $mime,
    ]);

    return $profile;
}

function account_profile_avatar_url(?string $avatarPath): ?string
{
    if (!$avatarPath) {
        return null;
    }

    return systeminfo_url($avatarPath);
}

function account_profile_generate_totp_secret(int $bytes = 20): string
{
    $random = random_bytes($bytes);
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $output = '';
    $buffer = 0;
    $bitsLeft = 0;

    foreach (str_split($random) as $char) {
        $buffer = ($buffer << 8) | ord($char);
        $bitsLeft += 8;
        while ($bitsLeft >= 5) {
            $index = ($buffer >> ($bitsLeft - 5)) & 0x1F;
            $bitsLeft -= 5;
            $output .= $alphabet[$index];
        }
    }

    if ($bitsLeft > 0) {
        $output .= $alphabet[($buffer << (5 - $bitsLeft)) & 0x1F];
    }

    return $output;
}

function account_profile_provisioning_uri(string $secret, string $label, string $issuer = 'RemoteAccesor'): string
{
    $encodedLabel = rawurlencode($label);
    $encodedIssuer = rawurlencode($issuer);

    return sprintf('otpauth://totp/%s?secret=%s&issuer=%s', $encodedLabel, $secret, $encodedIssuer);
}

function account_profile_set_totp(PDO $pdo, int $accountId, string $secret, ?string $label = null): array
{
    $profile = account_profile_upsert($pdo, $accountId, [
        'totp_secret' => $secret,
        'totp_label' => $label,
        'totp_enabled_at' => gmdate('Y-m-d H:i:s'),
    ]);

    account_profile_record_event($pdo, $accountId, 'totp_enabled', [
        'label' => $label,
    ]);

    return $profile;
}

function account_profile_disable_totp(PDO $pdo, int $accountId): array
{
    $profile = account_profile_upsert($pdo, $accountId, [
        'totp_secret' => null,
        'totp_label' => null,
        'totp_enabled_at' => null,
    ]);

    account_profile_record_event($pdo, $accountId, 'totp_disabled');

    return $profile;
}

function account_profile_prepare_label(array $account, array $profile): string
{
    $nickname = trim((string) ($account['nickname'] ?? '')); 
    if ($nickname === '') {
        $nickname = 'Użytkownik';
    }

    $email = trim((string) ($account['email'] ?? ''));
    if ($email !== '') {
        return $nickname . ' (' . $email . ')';
    }

    return $nickname;
}

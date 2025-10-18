<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';

const AUTH_SESSION_COOKIE = 'systeminfo_auth';
const AUTH_SESSION_STORAGE = 'secure_session';
const AUTH_CSRF_KEY = 'auth_csrf';
const AUTH_PENDING_PROFILE_ACCOUNT = 'pending_profile_account';
const AUTH_PENDING_PROFILE_TOKEN = 'pending_profile_token';
const AUTH_PENDING_PROFILE_TOKEN_HASH = 'pending_profile_token_hash';
const AUTH_PENDING_PROFILE_ISSUED_AT = 'pending_profile_issued_at';
const AUTH_RECENT_AUTH_ACCOUNT = 'recent_auth_account';
const AUTH_RECENT_AUTH_TIME = 'recent_auth_time';

class AuthException extends RuntimeException
{
}

require_once __DIR__ . '/webauthn.php';

function auth_session_key_path(): string
{
    $path = __DIR__ . '/../storage/auth_session.key';
    $directory = dirname($path);
    if (!is_dir($directory)) {
        mkdir($directory, 0700, true);
    }

    if (!is_file($path)) {
        $bytes = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        file_put_contents($path, $bytes, LOCK_EX);
        chmod($path, 0600);
    }

    return $path;
}

function auth_secret_key(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }

    $env = getenv('SYSTEMINFO_SESSION_KEY');
    if ($env) {
        $raw = base64_decode($env, true);
        if ($raw !== false && strlen($raw) >= SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            $key = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            return $key;
        }
    }

    $path = auth_session_key_path();
    $bytes = file_get_contents($path);
    if ($bytes === false || strlen($bytes) < SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        $bytes = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        file_put_contents($path, $bytes, LOCK_EX);
    }

    $key = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);

    return $key;
}

function auth_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (!function_exists('sodium_crypto_secretbox')) {
        throw new RuntimeException('Rozszerzenie libsodium jest wymagane do bezpiecznego przechowywania sesji.');
    }

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name(AUTH_SESSION_COOKIE);
    session_start();
}

function auth_encrypt_payload(array $payload): string
{
    $key = auth_secret_key();
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $json = json_encode($payload, JSON_THROW_ON_ERROR);
    $cipher = sodium_crypto_secretbox($json, $nonce, $key);

    return base64_encode($nonce . $cipher);
}

function auth_decrypt_payload(string $payload): ?array
{
    $key = auth_secret_key();
    $decoded = base64_decode($payload, true);
    if ($decoded === false || strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 1) {
        return null;
    }

    $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

    $json = sodium_crypto_secretbox_open($cipher, $nonce, $key);
    if ($json === false) {
        return null;
    }

    try {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return null;
    }

    return is_array($data) ? $data : null;
}

function auth_store_session(array $data): void
{
    auth_start_session();
    $_SESSION[AUTH_SESSION_STORAGE] = auth_encrypt_payload($data);
}

function auth_clear_session(): void
{
    auth_start_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}

function auth_hash_code(string $code): string
{
    return password_hash($code, PASSWORD_ARGON2ID);
}

function auth_verify_code(string $code, string $hash): bool
{
    return password_verify($code, $hash);
}

function auth_generate_access_code(int $length = 16): string
{
    $bytes = random_bytes($length);
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $result = '';
    for ($i = 0; $i < $length; $i++) {
        $index = ord($bytes[$i]) % strlen($alphabet);
        $result .= $alphabet[$index];
    }

    return $result;
}

function auth_session_token_hash(string $token): string
{
    return hash_hmac('sha3-512', $token, auth_secret_key());
}

function auth_profile_token_digest(string $token): string
{
    return hash_hmac('sha3-512', $token, auth_secret_key());
}

function auth_ensure_profile_completion_token(int $accountId, bool $forceRefresh = false): string
{
    auth_start_session();

    $storedAccount = (int) ($_SESSION[AUTH_PENDING_PROFILE_ACCOUNT] ?? 0);
    $existingToken = $_SESSION[AUTH_PENDING_PROFILE_TOKEN] ?? '';

    if (!$forceRefresh && $storedAccount === $accountId && is_string($existingToken) && $existingToken !== '') {
        return $existingToken;
    }

    $token = systeminfo_base64url_encode(random_bytes(32));
    $_SESSION[AUTH_PENDING_PROFILE_ACCOUNT] = $accountId;
    $_SESSION[AUTH_PENDING_PROFILE_TOKEN] = $token;
    $_SESSION[AUTH_PENDING_PROFILE_TOKEN_HASH] = auth_profile_token_digest($token);
    $_SESSION[AUTH_PENDING_PROFILE_ISSUED_AT] = time();

    return $token;
}

function auth_validate_profile_completion_token(?string $token, ?int $expectedAccount = null): bool
{
    auth_start_session();

    $storedAccount = (int) ($_SESSION[AUTH_PENDING_PROFILE_ACCOUNT] ?? 0);
    $storedHash = $_SESSION[AUTH_PENDING_PROFILE_TOKEN_HASH] ?? '';

    if ($expectedAccount !== null && $storedAccount !== $expectedAccount) {
        return false;
    }

    if (!is_string($token) || $token === '') {
        return false;
    }

    if (!is_string($storedHash) || $storedHash === '') {
        return false;
    }

    $calculated = auth_profile_token_digest($token);

    return hash_equals($storedHash, $calculated);
}

function auth_clear_profile_completion(): void
{
    auth_start_session();

    unset(
        $_SESSION[AUTH_PENDING_PROFILE_ACCOUNT],
        $_SESSION[AUTH_PENDING_PROFILE_TOKEN],
        $_SESSION[AUTH_PENDING_PROFILE_TOKEN_HASH],
        $_SESSION[AUTH_PENDING_PROFILE_ISSUED_AT]
    );
}

function auth_mark_reauthentication(int $accountId): void
{
    auth_start_session();
    $_SESSION[AUTH_RECENT_AUTH_ACCOUNT] = $accountId;
    $_SESSION[AUTH_RECENT_AUTH_TIME] = time();
}

function auth_clear_recent_reauthentication(): void
{
    auth_start_session();
    unset($_SESSION[AUTH_RECENT_AUTH_ACCOUNT], $_SESSION[AUTH_RECENT_AUTH_TIME]);
}

function auth_has_recent_reauthentication(int $accountId, int $maxAge = 300): bool
{
    auth_start_session();

    $storedAccount = (int) ($_SESSION[AUTH_RECENT_AUTH_ACCOUNT] ?? 0);
    if ($storedAccount !== $accountId) {
        return false;
    }

    $timestamp = (int) ($_SESSION[AUTH_RECENT_AUTH_TIME] ?? 0);
    if ($timestamp <= 0) {
        return false;
    }

    return (time() - $timestamp) <= $maxAge;
}

function auth_require_recent_reauthentication(int $accountId, int $maxAge = 300): void
{
    if (!auth_has_recent_reauthentication($accountId, $maxAge)) {
        throw new AuthException('Aby wykonać tę operację, potwierdź swoją tożsamość.');
    }
}

function auth_create_session(PDO $pdo, int $accountId): array
{
    $token = bin2hex(random_bytes(32));
    $hash = auth_session_token_hash($token);
    $stmt = $pdo->prepare('INSERT INTO account_sessions (account_id, session_token_hash, user_agent, ip_address)
        VALUES (:account_id, :hash, :user_agent, :ip)');
    $stmt->execute([
        ':account_id' => $accountId,
        ':hash' => $hash,
        ':user_agent' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512),
        ':ip' => substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45),
    ]);
    $sessionId = (int) $pdo->lastInsertId();

    $account = auth_fetch_account_by_id($pdo, $accountId);
    if ($account === null) {
        throw new RuntimeException('Nie udało się pobrać danych konta.');
    }

    auth_store_session([
        'account_id' => $accountId,
        'session_id' => $sessionId,
        'session_token' => $token,
        'nickname' => $account['nickname'] ?? null,
    ]);

    return $account;
}

function auth_fetch_account_by_id(PDO $pdo, int $accountId): ?array
{
    $stmt = $pdo->prepare('SELECT id, nickname, email, password_hash, access_code_hash, is_admin, created_at, updated_at FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$account) {
        return null;
    }

    $account['is_admin'] = (bool) $account['is_admin'];
    $account['email'] = $account['email'] ?: null;
    $account['password_hash'] = $account['password_hash'] ?: null;
    $account['access_code_hash'] = $account['access_code_hash'] ?: null;
    $account['agents'] = auth_fetch_accessible_agents($pdo, $accountId);
    $profile = auth_fetch_account_profile($pdo, $accountId);
    $account['profile'] = $profile;
    $account['full_name'] = $profile['full_name'];
    $account['discord'] = $profile['discord'];
    $account['website'] = $profile['website'];
    $account['bio'] = $profile['bio'];
    $account['avatar_path'] = $profile['avatar_path'];
    $account['avatar_url'] = auth_avatar_public_url($profile['avatar_path']);
    $account['has_password'] = auth_account_has_password($account);

    return $account;
}

function auth_fetch_accessible_agents(PDO $pdo, int $accountId): array
{
    $stmt = $pdo->prepare('SELECT a.application_id FROM account_agent_access aaa JOIN agents a ON a.id = aaa.agent_id WHERE aaa.account_id = :account');
    $stmt->execute([':account' => $accountId]);
    $agents = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($row['application_id'])) {
            $agents[] = (string) $row['application_id'];
        }
    }

    sort($agents);

    return $agents;
}

function auth_ensure_account_profile_schema(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS account_profiles (
        account_id BIGINT UNSIGNED PRIMARY KEY,
        full_name VARCHAR(191) NULL,
        discord VARCHAR(64) NULL,
        website VARCHAR(255) NULL,
        bio TEXT NULL,
        avatar_path VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_account_profiles_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS account_change_logs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL,
        change_type VARCHAR(64) NOT NULL,
        old_value LONGTEXT NULL,
        new_value LONGTEXT NULL,
        ip_address VARCHAR(45) NULL,
        user_agent VARCHAR(512) NULL,
        context_json LONGTEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_account_change_logs_account (account_id),
        INDEX idx_account_change_logs_type (change_type),
        CONSTRAINT fk_account_change_logs_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS account_totp_secrets (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL,
        secret VARCHAR(191) NOT NULL,
        label VARCHAR(191) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        revoked_at DATETIME NULL,
        last_used_at DATETIME NULL,
        UNIQUE KEY uniq_account_totp_secret (account_id, secret),
        INDEX idx_account_totp_account (account_id),
        CONSTRAINT fk_account_totp_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $ensured = true;
}

function auth_account_change_context(): array
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : '';
    $userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? trim((string) $_SERVER['HTTP_USER_AGENT']) : '';

    return [
        'ip' => $ip !== '' ? substr($ip, 0, 45) : null,
        'user_agent' => $userAgent !== '' ? substr($userAgent, 0, 512) : null,
    ];
}

function auth_log_account_change(PDO $pdo, int $accountId, string $type, array $oldValue = [], array $newValue = [], array $context = []): void
{
    auth_ensure_account_profile_schema($pdo);

    $baseContext = auth_account_change_context();
    $context = array_merge($baseContext, $context);

    $oldJson = null;
    if ($oldValue) {
        try {
            $oldJson = json_encode($oldValue, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable) {
            $oldJson = null;
        }
    }

    $newJson = null;
    if ($newValue) {
        try {
            $newJson = json_encode($newValue, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable) {
            $newJson = null;
        }
    }

    $contextJson = null;
    if ($context) {
        try {
            $contextJson = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable) {
            $contextJson = null;
        }
    }

    $stmt = $pdo->prepare('INSERT INTO account_change_logs (account_id, change_type, old_value, new_value, ip_address, user_agent, context_json)
        VALUES (:account_id, :change_type, :old_value, :new_value, :ip, :user_agent, :context_json)');
    $stmt->execute([
        ':account_id' => $accountId,
        ':change_type' => substr($type, 0, 64),
        ':old_value' => $oldJson,
        ':new_value' => $newJson,
        ':ip' => $context['ip'] ?? null,
        ':user_agent' => $context['user_agent'] ?? null,
        ':context_json' => $contextJson,
    ]);
}

function auth_fetch_account_profile(PDO $pdo, int $accountId): array
{
    auth_ensure_account_profile_schema($pdo);

    $stmt = $pdo->prepare('SELECT full_name, discord, website, bio, avatar_path FROM account_profiles WHERE account_id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $profile = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$profile) {
        $insert = $pdo->prepare('INSERT IGNORE INTO account_profiles (account_id) VALUES (:id)');
        $insert->execute([':id' => $accountId]);
        $profile = [
            'full_name' => null,
            'discord' => null,
            'website' => null,
            'bio' => null,
            'avatar_path' => null,
        ];
    }

    return [
        'full_name' => isset($profile['full_name']) ? (trim((string) $profile['full_name']) ?: null) : null,
        'discord' => isset($profile['discord']) ? (trim((string) $profile['discord']) ?: null) : null,
        'website' => isset($profile['website']) ? (trim((string) $profile['website']) ?: null) : null,
        'bio' => isset($profile['bio']) ? (trim((string) $profile['bio']) ?: null) : null,
        'avatar_path' => isset($profile['avatar_path']) ? (trim((string) $profile['avatar_path']) ?: null) : null,
    ];
}

function auth_avatar_storage_directory(): string
{
    $directory = __DIR__ . '/../storage/avatars';
    if (!is_dir($directory)) {
        mkdir($directory, 0775, true);
    }

    return $directory;
}

function auth_avatar_public_url(?string $relativePath): ?string
{
    if ($relativePath === null || $relativePath === '') {
        return null;
    }

    $normalized = ltrim($relativePath, '/');

    return systeminfo_url('storage/' . $normalized);
}

function auth_update_account_profile(PDO $pdo, int $accountId, array $fields): array
{
    $profile = auth_fetch_account_profile($pdo, $accountId);
    $allowed = ['full_name', 'discord', 'website', 'bio'];
    $updates = [];
    $params = [':id' => $accountId];
    $oldValues = [];
    $newValues = [];

    foreach ($allowed as $field) {
        if (!array_key_exists($field, $fields)) {
            continue;
        }

        $value = $fields[$field];
        if ($value !== null && !is_string($value)) {
            $value = (string) $value;
        }

        if (is_string($value)) {
            $value = trim($value);
        }

        switch ($field) {
            case 'full_name':
                $value = $value !== null && $value !== '' ? mb_substr($value, 0, 120, 'UTF-8') : null;
                break;
            case 'discord':
                $value = $value !== null && $value !== '' ? mb_substr($value, 0, 64, 'UTF-8') : null;
                break;
            case 'website':
                if ($value !== null && $value !== '') {
                    if (!preg_match('~^https?://~i', $value)) {
                        $value = 'https://' . $value;
                    }
                    if (!filter_var($value, FILTER_VALIDATE_URL)) {
                        throw new AuthException('Podaj prawidłowy adres strony internetowej.');
                    }
                    $value = mb_substr($value, 0, 255, 'UTF-8');
                } else {
                    $value = null;
                }
                break;
            case 'bio':
                if ($value !== null && $value !== '') {
                    $value = mb_substr($value, 0, 1000, 'UTF-8');
                } else {
                    $value = null;
                }
                break;
        }

        $current = $profile[$field] ?? null;
        if ($current !== $value) {
            $updates[] = sprintf('%s = :%s', $field, $field);
            $params[sprintf(':%s', $field)] = $value;
            $oldValues[$field] = $current;
            $newValues[$field] = $value;
            $profile[$field] = $value;
        }
    }

    if ($updates) {
        $sql = 'UPDATE account_profiles SET ' . implode(', ', $updates) . ', updated_at = NOW() WHERE account_id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        auth_log_account_change($pdo, $accountId, 'profile_update', $oldValues, $newValues);
    }

    return $profile;
}

function auth_current_avatar_path(PDO $pdo, int $accountId): ?string
{
    $profile = auth_fetch_account_profile($pdo, $accountId);

    return $profile['avatar_path'] ?? null;
}

function auth_remove_avatar(PDO $pdo, int $accountId): void
{
    $current = auth_current_avatar_path($pdo, $accountId);
    if ($current) {
        $file = __DIR__ . '/../storage/' . ltrim($current, '/');
        if (is_file($file)) {
            @unlink($file);
        }
    }

    $stmt = $pdo->prepare('UPDATE account_profiles SET avatar_path = NULL WHERE account_id = :id');
    $stmt->execute([':id' => $accountId]);

    auth_log_account_change($pdo, $accountId, 'avatar_removed', ['avatar_path' => $current], ['avatar_path' => null]);
}

function auth_update_avatar(PDO $pdo, int $accountId, array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new AuthException('Nie udało się przesłać avatara. Spróbuj ponownie.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024) {
        throw new AuthException('Plik avatara musi mieć rozmiar do 5 MB.');
    }

    $tmp = $file['tmp_name'] ?? null;
    if (!$tmp || !is_uploaded_file($tmp)) {
        throw new AuthException('Niepoprawny plik avatara.');
    }

    $info = new finfo(FILEINFO_MIME_TYPE);
    $mime = $info->file($tmp) ?: 'application/octet-stream';
    $extension = null;
    switch ($mime) {
        case 'image/png':
            $extension = 'png';
            break;
        case 'image/jpeg':
            $extension = 'jpg';
            break;
        case 'image/webp':
            $extension = 'webp';
            break;
        default:
            throw new AuthException('Dozwolone formaty avatara to PNG, JPG oraz WEBP.');
    }

    $directory = auth_avatar_storage_directory();
    $filename = sprintf('%d_%s.%s', $accountId, bin2hex(random_bytes(8)), $extension);
    $destination = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($tmp, $destination)) {
        throw new AuthException('Nie udało się zapisać avatara.');
    }

    $relative = 'avatars/' . $filename;

    $current = auth_current_avatar_path($pdo, $accountId);
    if ($current) {
        $currentFile = __DIR__ . '/../storage/' . ltrim($current, '/');
        if (is_file($currentFile)) {
            @unlink($currentFile);
        }
    }

    $stmt = $pdo->prepare('UPDATE account_profiles SET avatar_path = :path, updated_at = NOW() WHERE account_id = :id');
    $stmt->execute([
        ':path' => $relative,
        ':id' => $accountId,
    ]);

    auth_log_account_change($pdo, $accountId, 'avatar_updated', ['avatar_path' => $current], ['avatar_path' => $relative]);

    return $relative;
}

function auth_update_email(PDO $pdo, int $accountId, ?string $email): array
{
    $email = $email !== null ? trim($email) : null;
    if ($email === '') {
        $email = null;
    }

    if ($email !== null) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new AuthException('Podaj prawidłowy adres e-mail.');
        }

        if (auth_email_exists($pdo, $email, $accountId)) {
            throw new AuthException('Podany adres e-mail jest już używany.');
        }
    }

    $stmt = $pdo->prepare('SELECT email FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $current = $stmt->fetchColumn();
    $currentEmail = is_string($current) ? ($current ?: null) : null;

    if ($currentEmail === $email) {
        return ['email' => $currentEmail];
    }

    $update = $pdo->prepare('UPDATE accounts SET email = :email WHERE id = :id');
    $update->execute([
        ':email' => $email,
        ':id' => $accountId,
    ]);

    auth_log_account_change($pdo, $accountId, 'email_update', ['email' => $currentEmail], ['email' => $email]);

    return ['email' => $email];
}

function auth_update_password(PDO $pdo, int $accountId, string $password): void
{
    if (mb_strlen($password, 'UTF-8') < 8) {
        throw new AuthException('Hasło musi mieć co najmniej 8 znaków.');
    }

    $hash = password_hash($password, PASSWORD_ARGON2ID);
    if ($hash === false) {
        throw new AuthException('Nie udało się ustawić hasła.');
    }

    $stmt = $pdo->prepare('SELECT password_hash FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $current = $stmt->fetchColumn();
    $hadPassword = is_string($current) && $current !== '';

    $update = $pdo->prepare('UPDATE accounts SET password_hash = :hash WHERE id = :id');
    $update->execute([
        ':hash' => $hash,
        ':id' => $accountId,
    ]);

    auth_log_account_change(
        $pdo,
        $accountId,
        'password_update',
        ['had_password' => $hadPassword],
        ['had_password' => true]
    );
}

function auth_totp_base32_alphabet(): string
{
    return 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
}

function auth_totp_base32_decode(string $value): string
{
    $alphabet = auth_totp_base32_alphabet();
    $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $value));
    $bits = '';
    for ($i = 0, $len = strlen($clean); $i < $len; $i++) {
        $char = $clean[$i];
        $index = strpos($alphabet, $char);
        if ($index === false) {
            continue;
        }
        $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
    }

    $binary = '';
    for ($i = 0, $length = strlen($bits); $i + 8 <= $length; $i += 8) {
        $binary .= chr(bindec(substr($bits, $i, 8)));
    }

    return $binary;
}

function auth_totp_base32_encode(string $bytes): string
{
    $alphabet = auth_totp_base32_alphabet();
    $bits = '';
    $length = strlen($bytes);
    for ($i = 0; $i < $length; $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }

    $chunks = str_split($bits, 5);
    $output = '';
    foreach ($chunks as $chunk) {
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        }
        $output .= $alphabet[bindec($chunk)];
    }

    return $output;
}

function auth_generate_totp_secret(int $bytes = 20): string
{
    return auth_totp_base32_encode(random_bytes($bytes));
}

function auth_totp_generate_code(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6): ?string
{
    $timestamp ??= time();
    $counter = intdiv($timestamp, $period);
    $key = auth_totp_base32_decode($secret);
    if ($key === '') {
        return null;
    }

    $base = 0x100000000;
    $high = (int) intdiv($counter, $base);
    $low = (int) ($counter % $base);
    $binaryCounter = pack('NN', $high, $low);

    $hash = hash_hmac('sha1', $binaryCounter, $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $truncated = ((ord($hash[$offset]) & 0x7f) << 24)
        | ((ord($hash[$offset + 1]) & 0xff) << 16)
        | ((ord($hash[$offset + 2]) & 0xff) << 8)
        | (ord($hash[$offset + 3]) & 0xff);

    $code = $truncated % (10 ** $digits);

    return str_pad((string) $code, $digits, '0', STR_PAD_LEFT);
}

function auth_totp_build_uri(string $secret, string $accountLabel, string $issuer = 'RemoteAccesor'): string
{
    $label = rawurlencode($issuer . ':' . $accountLabel);
    $issuerParam = rawurlencode($issuer);

    return sprintf('otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30', $label, $secret, $issuerParam);
}

function auth_store_totp_secret(PDO $pdo, int $accountId, string $secret, ?string $label = null): array
{
    auth_ensure_account_profile_schema($pdo);

    $stmt = $pdo->prepare('INSERT INTO account_totp_secrets (account_id, secret, label) VALUES (:account_id, :secret, :label)');
    $stmt->execute([
        ':account_id' => $accountId,
        ':secret' => $secret,
        ':label' => $label,
    ]);

    $id = (int) $pdo->lastInsertId();

    auth_log_account_change(
        $pdo,
        $accountId,
        'totp_added',
        [],
        ['totp_id' => $id, 'label' => $label, 'preview' => substr($secret, 0, 4) . '…']
    );

    return ['id' => $id, 'secret' => $secret, 'label' => $label];
}

function auth_fetch_totp_entries(PDO $pdo, int $accountId): array
{
    auth_ensure_account_profile_schema($pdo);

    $stmt = $pdo->prepare('SELECT id, secret, label, created_at, revoked_at FROM account_totp_secrets WHERE account_id = :id ORDER BY created_at DESC');
    $stmt->execute([':id' => $accountId]);

    $entries = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $entries[] = [
            'id' => (int) $row['id'],
            'secret' => (string) $row['secret'],
            'label' => $row['label'] ? (string) $row['label'] : null,
            'created_at' => $row['created_at'] ?? null,
            'revoked_at' => $row['revoked_at'] ?? null,
        ];
    }

    return $entries;
}

function auth_revoke_totp(PDO $pdo, int $accountId, int $entryId): void
{
    auth_ensure_account_profile_schema($pdo);

    $stmt = $pdo->prepare('UPDATE account_totp_secrets SET revoked_at = NOW() WHERE id = :id AND account_id = :account');
    $stmt->execute([
        ':id' => $entryId,
        ':account' => $accountId,
    ]);

    if ($stmt->rowCount() > 0) {
        auth_log_account_change($pdo, $accountId, 'totp_revoked', ['totp_id' => $entryId], ['totp_id' => $entryId]);
    }
}

function auth_remove_agent_access(PDO $pdo, int $accountId, string $applicationId): bool
{
    $applicationId = trim($applicationId);
    if ($applicationId === '') {
        throw new AuthException('Niepoprawny identyfikator komputera.');
    }

    $stmt = $pdo->prepare('SELECT id FROM agents WHERE application_id = :application LIMIT 1');
    $stmt->execute([':application' => $applicationId]);
    $agentId = $stmt->fetchColumn();
    if (!$agentId) {
        throw new AuthException('Nie znaleziono komputera o podanym identyfikatorze.');
    }

    $delete = $pdo->prepare('DELETE FROM account_agent_access WHERE account_id = :account AND agent_id = :agent');
    $delete->execute([
        ':account' => $accountId,
        ':agent' => (int) $agentId,
    ]);

    $removed = $delete->rowCount() > 0;
    if ($removed) {
        auth_log_account_change(
            $pdo,
            $accountId,
            'computer_unlinked',
            ['application_id' => $applicationId],
            ['application_id' => $applicationId]
        );
    }

    return $removed;
}

function auth_security_summary(PDO $pdo, int $accountId): array
{
    $account = auth_fetch_account_by_id($pdo, $accountId);
    $credentials = auth_fetch_webauthn_credentials($pdo, $accountId);

    return [
        'has_password' => auth_account_has_password($account),
        'keys' => $credentials,
    ];
}

function auth_start_account_webauthn_registration(PDO $pdo, int $accountId): array
{
    auth_start_session();
    $options = auth_start_webauthn_registration($pdo);
    $_SESSION['webauthn_register_account'] = $accountId;

    return $options;
}

function auth_finish_account_webauthn_registration(PDO $pdo, array $payload, ?string $label = null): array
{
    auth_start_session();
    $accountId = (int) ($_SESSION['webauthn_register_account'] ?? 0);
    if ($accountId <= 0) {
        throw new AuthException('Brak aktywnego procesu rejestracji klucza bezpieczeństwa.');
    }

    $attestation = auth_finish_webauthn_registration($pdo, $payload);
    unset($_SESSION['webauthn_register_account']);

    $name = $label !== null && $label !== '' ? mb_substr($label, 0, 120, 'UTF-8') : 'Windows Hello';
    auth_store_webauthn_credential($pdo, $accountId, $attestation, $name);

    auth_log_account_change(
        $pdo,
        $accountId,
        'security_key_added',
        [],
        ['name' => $name, 'credentialId' => base64_encode((string) $attestation->credentialId)]
    );

    return auth_fetch_webauthn_credentials($pdo, $accountId);
}

function auth_remove_webauthn_credential(PDO $pdo, int $accountId, int $credentialId): void
{
    $account = auth_fetch_account_by_id($pdo, $accountId);
    $credentials = auth_fetch_webauthn_credentials($pdo, $accountId);
    $remaining = array_filter($credentials, static fn ($credential) => (int) ($credential['id'] ?? 0) !== $credentialId);

    if (!auth_account_has_password($account) && count($remaining) === 0) {
        throw new AuthException('Nie możesz usunąć ostatniego klucza bezpieczeństwa bez ustawionego hasła.');
    }

    $delete = $pdo->prepare('DELETE FROM account_webauthn_credentials WHERE id = :id AND account_id = :account');
    $delete->execute([
        ':id' => $credentialId,
        ':account' => $accountId,
    ]);

    if ($delete->rowCount() === 0) {
        throw new AuthException('Nie znaleziono wskazanego klucza bezpieczeństwa.');
    }

    auth_log_account_change($pdo, $accountId, 'security_key_removed', ['credential_id' => $credentialId], ['credential_id' => $credentialId]);
}

function auth_start_account_webauthn_authentication(PDO $pdo, int $accountId): array
{
    auth_start_session();
    $options = auth_start_webauthn_authentication($pdo, $accountId);
    $_SESSION['webauthn_auth_account'] = $accountId;

    return $options;
}

function auth_finish_account_webauthn_authentication(PDO $pdo, array $payload): void
{
    auth_start_session();
    $accountId = (int) ($_SESSION['webauthn_auth_account'] ?? 0);
    if ($accountId <= 0) {
        throw new AuthException('Brak aktywnego potwierdzenia tożsamości.');
    }

    $challenge = $_SESSION['webauthn_challenge'] ?? null;
    $expectedOrigin = $_SESSION['webauthn_expected_origin'] ?? systeminfo_request_origin();
    $rpId = $_SESSION['webauthn_expected_rp'] ?? systeminfo_relying_party_id();

    if (!$challenge) {
        throw new AuthException('Nie znaleziono danych wyzwania.');
    }

    $credentialId = systeminfo_base64url_decode((string) ($payload['id'] ?? ''));
    if ($credentialId === false) {
        throw new AuthException('Niepoprawne dane klucza bezpieczeństwa.');
    }

    $account = auth_lookup_webauthn_account($pdo, $credentialId);
    if (!$account || (int) ($account['id'] ?? 0) !== $accountId) {
        throw new AuthException('Klucz nie jest powiązany z tym kontem.');
    }

    $clientDataJSON = systeminfo_base64url_decode((string) ($payload['clientDataJSON'] ?? ''));
    $authenticatorData = systeminfo_base64url_decode((string) ($payload['authenticatorData'] ?? ''));
    $signature = systeminfo_base64url_decode((string) ($payload['signature'] ?? ''));
    if ($clientDataJSON === false || $authenticatorData === false || $signature === false) {
        throw new AuthException('Nie udało się zweryfikować odpowiedzi klucza bezpieczeństwa.');
    }

    try {
        $result = systeminfo_webauthn_verify_assertion(
            $rpId,
            $expectedOrigin,
            $challenge,
            $clientDataJSON,
            $authenticatorData,
            $signature,
            (string) $account['credential']['public_key'],
            isset($account['credential']['sign_count']) ? (int) $account['credential']['sign_count'] : null
        );
    } catch (WebAuthnException $exception) {
        throw new AuthException('Weryfikacja klucza nie powiodła się: ' . $exception->getMessage());
    }

    if (isset($account['credential']['id'])) {
        $credentialPrimaryId = (int) $account['credential']['id'];
        auth_update_webauthn_counter($pdo, $credentialPrimaryId, $result['signCount']);

        $transports = auth_encode_webauthn_transports($payload['transports'] ?? null);
        if ($transports !== null) {
            auth_update_webauthn_transports($pdo, $credentialPrimaryId, $transports);
        }
    }

    unset(
        $_SESSION['webauthn_auth_account'],
        $_SESSION['webauthn_challenge'],
        $_SESSION['webauthn_expected_origin'],
        $_SESSION['webauthn_expected_rp']
    );

    auth_mark_reauthentication($accountId);
}

function auth_resolve_session_account(): ?array
{
    auth_start_session();

    static $resolved = false;
    static $account = null;

    if ($resolved) {
        return $account;
    }
    $resolved = true;

    $payload = $_SESSION[AUTH_SESSION_STORAGE] ?? null;
    if (!$payload || !is_string($payload)) {
        return null;
    }

    $data = auth_decrypt_payload($payload);
    if (!$data || empty($data['account_id']) || empty($data['session_id']) || empty($data['session_token'])) {
        return null;
    }

    try {
        $pdo = systeminfo_pdo();
    } catch (Throwable $e) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT s.id, s.session_token_hash, s.is_active, s.account_id, a.nickname, a.is_admin
        FROM account_sessions s JOIN accounts a ON a.id = s.account_id
        WHERE s.id = :id LIMIT 1');
    $stmt->execute([':id' => (int) $data['session_id']]);
    $session = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$session || !$session['is_active']) {
        return null;
    }

    $hash = auth_session_token_hash((string) $data['session_token']);
    if (!hash_equals((string) $session['session_token_hash'], $hash)) {
        return null;
    }

    $account = auth_fetch_account_by_id($pdo, (int) $session['account_id']);
    if (!$account) {
        return null;
    }

    $touch = $pdo->prepare('UPDATE account_sessions SET last_seen_at = NOW() WHERE id = :id');
    $touch->execute([':id' => (int) $session['id']]);

    return $account;
}

function auth_current_user(): ?array
{
    return auth_resolve_session_account();
}

function auth_require_user(): array
{
    $user = auth_current_user();
    if ($user === null) {
        header('Location: ' . systeminfo_url('login.php'));
        exit;
    }

    if (!empty($user['nickname'])) {
        auth_clear_profile_completion();
    }

    return $user;
}

function auth_require_admin(): array
{
    $user = auth_require_user();
    if (empty($user['is_admin'])) {
        http_response_code(403);
        echo 'Dostęp zabroniony.';
        exit;
    }

    return $user;
}

function auth_logout(PDO $pdo): void
{
    auth_start_session();
    $payload = $_SESSION[AUTH_SESSION_STORAGE] ?? null;
    if (is_string($payload)) {
        $data = auth_decrypt_payload($payload);
        if ($data && !empty($data['session_id'])) {
            $stmt = $pdo->prepare('UPDATE account_sessions SET is_active = 0 WHERE id = :id');
            $stmt->execute([':id' => (int) $data['session_id']]);
        }
    }

    auth_clear_session();
}

function auth_login_with_code(PDO $pdo, string $code): array
{
    $stmt = $pdo->query('SELECT id, nickname, access_code_hash, is_admin FROM accounts WHERE access_code_hash IS NOT NULL');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $hash = $row['access_code_hash'];
        if (!$hash) {
            continue;
        }
        if (auth_verify_code($code, (string) $hash)) {
            return auth_create_session($pdo, (int) $row['id']);
        }
    }

    throw new AuthException('Nieprawidłowy kod dostępu.');
}

function auth_generate_csrf(): string
{
    auth_start_session();
    if (empty($_SESSION[AUTH_CSRF_KEY])) {
        $_SESSION[AUTH_CSRF_KEY] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION[AUTH_CSRF_KEY];
}

function auth_validate_csrf(string $token): bool
{
    auth_start_session();
    $stored = $_SESSION[AUTH_CSRF_KEY] ?? '';

    return is_string($stored) && hash_equals($stored, $token);
}

function auth_normalize_webauthn_credential_id($value): ?string
{
    if ($value === null) {
        return null;
    }

    if (is_resource($value)) {
        $value = stream_get_contents($value);
    }

    if (!is_string($value)) {
        return null;
    }

    if ($value === '') {
        return '';
    }

    if (strpbrk($value, "\0") !== false) {
        return $value;
    }

    if (preg_match('/[^A-Za-z0-9+\/=\-_.]/', $value)) {
        return $value;
    }

    $decoded = systeminfo_base64url_decode($value);
    if ($decoded !== false && $decoded !== '') {
        $reencoded = rtrim(systeminfo_base64url_encode($decoded), '=');
        $normalizedInput = rtrim(strtr($value, '+/', '-_'), '=');
        if ($reencoded === $normalizedInput) {
            return $decoded;
        }
    }

    $decoded = base64_decode($value, true);
    if ($decoded !== false && $decoded !== '') {
        $reencoded = rtrim(base64_encode($decoded), '=');
        if ($reencoded === rtrim($value, '=')) {
            return $decoded;
        }
    }

    if (ctype_xdigit($value) && strlen($value) % 2 === 0) {
        $decoded = @hex2bin($value);
        if ($decoded !== false && strtolower(bin2hex($decoded)) === strtolower($value)) {
            return $decoded;
        }
    }

    return $value;
}

function auth_webauthn_credential_id_variants(string $credentialId): array
{
    $variants = [$credentialId];
    $base64Url = systeminfo_base64url_encode($credentialId);
    $base64 = base64_encode($credentialId);
    $hex = bin2hex($credentialId);
    $upperHex = strtoupper($hex);

    foreach ([$base64Url, $base64, $hex, $upperHex] as $candidate) {
        if (!in_array($candidate, $variants, true)) {
            $variants[] = $candidate;
        }
    }

    return $variants;
}

function auth_fetch_webauthn_credentials(PDO $pdo, int $accountId): array
{
    $stmt = $pdo->prepare('SELECT id, credential_id, public_key, sign_count, transports FROM account_webauthn_credentials WHERE account_id = :id');
    $stmt->execute([':id' => $accountId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($rows as &$row) {
        if (isset($row['credential_id'])) {
            $normalized = auth_normalize_webauthn_credential_id($row['credential_id']);
            if (is_string($normalized)) {
                $row['credential_id'] = $normalized;
            }
        }
        if (isset($row['public_key']) && is_resource($row['public_key'])) {
            $row['public_key'] = stream_get_contents($row['public_key']);
        }
    }

    unset($row);

    return $rows;
}

function auth_bind_binary_value(PDO $pdo, \PDOStatement $stmt, string $parameter, string $value): void
{
    static $stringDrivers = null;
    if ($stringDrivers === null) {
        $stringDrivers = ['mysql' => true, 'pgsql' => true, 'sqlsrv' => true];
    }

    $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    if (isset($stringDrivers[$driver])) {
        $stmt->bindValue($parameter, $value, PDO::PARAM_STR);

        return;
    }

    $stmt->bindValue($parameter, $value, PDO::PARAM_LOB);
}

function auth_encode_webauthn_transports($value): ?string
{
    if ($value instanceof stdClass) {
        $value = (array) $value;
    }

    if ($value === null) {
        return null;
    }

    if (is_string($value)) {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $value = [$value];
    }

    if (!is_array($value)) {
        return null;
    }

    $normalized = [];
    foreach ($value as $entry) {
        if (is_array($entry) || is_object($entry)) {
            continue;
        }
        $string = trim((string) $entry);
        if ($string === '') {
            continue;
        }
        $normalized[$string] = true;
    }

    if (!$normalized) {
        return null;
    }

    $values = array_values(array_keys($normalized));

    try {
        return json_encode($values, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        throw new AuthException('Nie udało się zapisać informacji o transporcie klucza bezpieczeństwa.', 0, $exception);
    }
}

function auth_lookup_webauthn_account(PDO $pdo, string $credentialId): ?array
{
    $query = 'SELECT id, account_id, credential_id, public_key, sign_count FROM account_webauthn_credentials WHERE credential_id = :id LIMIT 1';
    $variants = auth_webauthn_credential_id_variants($credentialId);

    foreach ($variants as $index => $value) {
        $stmt = $pdo->prepare($query);
        if ($index === 0) {
            auth_bind_binary_value($pdo, $stmt, ':id', $value);
        } else {
            $stmt->bindValue(':id', $value, PDO::PARAM_STR);
        }
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            continue;
        }

        if (isset($row['credential_id'])) {
            $normalized = auth_normalize_webauthn_credential_id($row['credential_id']);
            if (is_string($normalized)) {
                $row['credential_id'] = $normalized;
            }
        }

        if (isset($row['public_key']) && is_resource($row['public_key'])) {
            $row['public_key'] = stream_get_contents($row['public_key']);
        }

        $account = auth_fetch_account_by_id($pdo, (int) $row['account_id']);
        if (!$account) {
            continue;
        }

        $account['credential'] = $row;

        return $account;
    }

    return null;
}

function auth_store_webauthn_credential(PDO $pdo, int $accountId, \stdClass $data, ?string $name = null): void
{
    $stmt = $pdo->prepare('INSERT INTO account_webauthn_credentials (account_id, credential_id, public_key, sign_count, transports, name)
        VALUES (:account_id, :credential_id, :public_key, :sign_count, :transports, :name)');

    $stmt->bindValue(':account_id', $accountId, PDO::PARAM_INT);
    auth_bind_binary_value($pdo, $stmt, ':credential_id', $data->credentialId);
    auth_bind_binary_value($pdo, $stmt, ':public_key', $data->credentialPublicKey);
    $stmt->bindValue(':sign_count', $data->signatureCounter ?? 0, PDO::PARAM_INT);
    $transports = auth_encode_webauthn_transports($data->transports ?? null);
    if ($transports === null) {
        $stmt->bindValue(':transports', null, PDO::PARAM_NULL);
    } else {
        $stmt->bindValue(':transports', $transports, PDO::PARAM_STR);
    }
    $stmt->bindValue(':name', $name);

    try {
        $stmt->execute();
    } catch (PDOException $exception) {
        if ($exception->getCode() === '22001') {
            throw new AuthException('Identyfikator klucza bezpieczeństwa jest zbyt długi dla aktualnej konfiguracji bazy danych. Zaktualizuj schemat tabeli account_webauthn_credentials.', 0, $exception);
        }

        throw $exception;
    }
}

function auth_update_webauthn_counter(PDO $pdo, int $credentialId, int $signCount): void
{
    $stmt = $pdo->prepare('UPDATE account_webauthn_credentials SET sign_count = :count WHERE id = :id');
    $stmt->execute([
        ':count' => $signCount,
        ':id' => $credentialId,
    ]);
}

function auth_update_webauthn_transports(PDO $pdo, int $credentialId, string $transports): void
{
    $stmt = $pdo->prepare('UPDATE account_webauthn_credentials SET transports = :transports WHERE id = :id');
    $stmt->execute([
        ':transports' => $transports,
        ':id' => $credentialId,
    ]);
}

function auth_create_account(PDO $pdo, ?string $nickname, ?string $email = null, ?string $passwordHash = null): array
{
    $stmt = $pdo->prepare('INSERT INTO accounts (nickname, email, password_hash) VALUES (:nickname, :email, :password_hash)');
    $stmt->execute([
        ':nickname' => $nickname,
        ':email' => $email,
        ':password_hash' => $passwordHash,
    ]);
    $accountId = (int) $pdo->lastInsertId();

    return auth_fetch_account_by_id($pdo, $accountId);
}

function auth_normalize_email(string $email): string
{
    $email = trim($email);
    if ($email === '') {
        return '';
    }

    return mb_strtolower($email, 'UTF-8');
}

function auth_email_exists(PDO $pdo, string $email, int $excludeAccountId = 0): bool
{
    if ($email === '') {
        return false;
    }

    $stmt = $pdo->prepare('SELECT id FROM accounts WHERE LOWER(email) = :email AND id <> :id LIMIT 1');
    $stmt->execute([
        ':email' => mb_strtolower($email, 'UTF-8'),
        ':id' => $excludeAccountId,
    ]);

    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
}

function auth_register_with_password(PDO $pdo, string $email, string $password): array
{
    $normalizedEmail = auth_normalize_email($email);
    if ($normalizedEmail === '' || !filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
        throw new AuthException('Podaj prawidłowy adres e-mail.');
    }

    if (strlen($password) < 8) {
        throw new AuthException('Hasło musi mieć co najmniej 8 znaków.');
    }

    if (auth_email_exists($pdo, $normalizedEmail)) {
        throw new AuthException('Adres e-mail jest już zajęty.');
    }

    $passwordHash = password_hash($password, PASSWORD_ARGON2ID);
    if ($passwordHash === false) {
        throw new RuntimeException('Nie udało się zabezpieczyć hasła.');
    }

    $pdo->beginTransaction();
    try {
        $account = auth_create_account($pdo, null, $normalizedEmail, $passwordHash);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return auth_create_session($pdo, (int) $account['id']);
}

function auth_login_with_password(PDO $pdo, string $identifier, string $password): array
{
    $identifier = trim($identifier);
    if ($identifier === '') {
        throw new AuthException('Wprowadź nick lub adres e-mail.');
    }

    if ($password === '') {
        throw new AuthException('Podaj hasło.');
    }

    $normalized = mb_strtolower($identifier, 'UTF-8');
    $stmt = $pdo->prepare('SELECT id, password_hash FROM accounts WHERE password_hash IS NOT NULL AND (LOWER(email) = :email_identifier OR LOWER(nickname) = :nickname_identifier) LIMIT 1');
    $stmt->execute([
        ':email_identifier' => $normalized,
        ':nickname_identifier' => $normalized,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new AuthException('Nie znaleziono konta o podanych danych.');
    }

    $hash = (string) ($row['password_hash'] ?? '');
    if ($hash === '' || !password_verify($password, $hash)) {
        throw new AuthException('Nieprawidłowy login lub hasło.');
    }

    if (password_needs_rehash($hash, PASSWORD_ARGON2ID)) {
        $newHash = password_hash($password, PASSWORD_ARGON2ID);
        if ($newHash !== false) {
            $update = $pdo->prepare('UPDATE accounts SET password_hash = :hash WHERE id = :id');
            $update->execute([
                ':hash' => $newHash,
                ':id' => (int) $row['id'],
            ]);
        }
    }

    return auth_create_session($pdo, (int) $row['id']);
}

function auth_account_has_password(array $account): bool
{
    return !empty($account['password_hash']);
}

function auth_verify_password(PDO $pdo, int $accountId, string $password): bool
{
    if ($password === '') {
        return false;
    }

    $stmt = $pdo->prepare('SELECT password_hash FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $hash = $stmt->fetchColumn();
    if (!is_string($hash) || $hash === '') {
        return false;
    }

    return password_verify($password, $hash);
}

function auth_set_access_code(PDO $pdo, int $accountId, string $code): void
{
    $hash = auth_hash_code($code);
    $stmt = $pdo->prepare('UPDATE accounts SET access_code_hash = :hash WHERE id = :id');
    $stmt->execute([
        ':hash' => $hash,
        ':id' => $accountId,
    ]);
}

function auth_nickname_exists(PDO $pdo, string $nickname, int $excludeAccountId = 0): bool
{
    $stmt = $pdo->prepare('SELECT id FROM accounts WHERE nickname = :nickname AND id <> :id LIMIT 1');
    $stmt->execute([
        ':nickname' => $nickname,
        ':id' => $excludeAccountId,
    ]);

    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
}

function auth_update_nickname(PDO $pdo, int $accountId, string $nickname): void
{
    if (auth_nickname_exists($pdo, $nickname, $accountId)) {
        throw new AuthException('Wybrany nick jest już zajęty. Wybierz inny.');
    }

    $stmt = $pdo->prepare('UPDATE accounts SET nickname = :nickname WHERE id = :id');
    $stmt->execute([
        ':nickname' => $nickname,
        ':id' => $accountId,
    ]);
}

function auth_grant_agent_access(PDO $pdo, int $accountId, string $token): array
{
    $token = trim($token);
    if ($token === '') {
        throw new InvalidArgumentException('Token nie może być pusty.');
    }

    $stmt = $pdo->prepare('SELECT id, application_id, computer_name, hostname FROM agents WHERE token = :token LIMIT 1');
    $stmt->execute([':token' => $token]);
    $agent = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$agent) {
        throw new AuthException('Nie znaleziono komputera o podanym tokenie.');
    }

    $link = $pdo->prepare('INSERT IGNORE INTO account_agent_access (account_id, agent_id) VALUES (:account_id, :agent_id)');
    $link->execute([
        ':account_id' => $accountId,
        ':agent_id' => $agent['id'],
    ]);

    $granted = $link->rowCount() > 0;

    return [
        'granted' => $granted,
        'agent' => [
            'application_id' => $agent['application_id'],
            'computer_name' => $agent['computer_name'],
            'hostname' => $agent['hostname'],
        ],
    ];
}

function auth_require_user_for_api(): array
{
    $user = auth_current_user();
    if ($user === null) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error' => 'unauthorized',
            'message' => 'Sesja wygasła. Zaloguj się ponownie.',
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    if (!empty($user['nickname'])) {
        auth_clear_profile_completion();
    }

    return $user;
}

function auth_webauthn_context(): array
{
    $rpId = systeminfo_relying_party_id();
    $rpName = 'RemoteAccesor';
    $origin = systeminfo_request_origin();

    return [$rpId, $rpName, $origin];
}

function auth_start_webauthn_registration(PDO $pdo): array
{
    auth_start_session();
    [$rpId, $rpName, $origin] = auth_webauthn_context();
    $challenge = systeminfo_webauthn_generate_challenge();
    $userHandle = systeminfo_webauthn_generate_challenge(32);

    $_SESSION['webauthn_challenge'] = $challenge;
    $_SESSION['webauthn_user_handle'] = $userHandle;
    $_SESSION['webauthn_expected_origin'] = $origin;
    $_SESSION['webauthn_expected_rp'] = $rpId;

    return systeminfo_webauthn_registration_options($rpId, $rpName, $challenge, $userHandle);
}

function auth_finish_webauthn_registration(PDO $pdo, array $data): stdClass
{
    auth_start_session();
    $challenge = $_SESSION['webauthn_challenge'] ?? null;
    $expectedOrigin = $_SESSION['webauthn_expected_origin'] ?? systeminfo_request_origin();
    $rpId = $_SESSION['webauthn_expected_rp'] ?? systeminfo_relying_party_id();
    if (!$challenge) {
        throw new AuthException('Brak aktywnego wyzwania rejestracyjnego.');
    }

    $clientDataJSON = systeminfo_base64url_decode((string) ($data['clientDataJSON'] ?? ''));
    $attestationObject = systeminfo_base64url_decode((string) ($data['attestationObject'] ?? ''));
    if ($clientDataJSON === false || $attestationObject === false) {
        throw new AuthException('Niepoprawne dane zakodowane w base64.');
    }

    try {
        $clientData = json_decode($clientDataJSON, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        throw new AuthException('Niepoprawne dane klienta: ' . $exception->getMessage());
    }

    if (($clientData['type'] ?? '') !== 'webauthn.create') {
        throw new AuthException('Niepoprawny typ danych logowania.');
    }

    if (!hash_equals($challenge, (string) ($clientData['challenge'] ?? ''))) {
        throw new AuthException('Wyzwanie rejestracyjne wygasło.');
    }

    if (!hash_equals($expectedOrigin, (string) ($clientData['origin'] ?? ''))) {
        throw new AuthException('Niepoprawne źródło żądania rejestracji.');
    }

    try {
        $attestation = systeminfo_webauthn_parse_attestation($attestationObject);
    } catch (WebAuthnException $exception) {
        throw new AuthException('Niepoprawne dane poświadczenia: ' . $exception->getMessage());
    }

    if (!hash_equals(hash('sha256', $rpId, true), $attestation['rpIdHash'])) {
        throw new AuthException('Niepoprawny identyfikator RP.');
    }

    if (($attestation['flags'] & 0x01) === 0) {
        throw new AuthException('Użytkownik musi potwierdzić obecność podczas rejestracji.');
    }

    $clientHash = hash('sha256', $clientDataJSON, true);
    try {
        systeminfo_webauthn_validate_attestation($attestation, $clientHash);
    } catch (WebAuthnException $exception) {
        throw new AuthException('Nie udało się zweryfikować rejestracji: ' . $exception->getMessage());
    }

    unset(
        $_SESSION['webauthn_challenge'],
        $_SESSION['webauthn_user_handle'],
        $_SESSION['webauthn_expected_origin'],
        $_SESSION['webauthn_expected_rp']
    );

    return (object) [
        'credentialId' => $attestation['credentialId'],
        'credentialPublicKey' => $attestation['publicKeyPem'],
        'signatureCounter' => $attestation['signCount'],
        'transports' => $data['transports'] ?? null,
    ];
}

function auth_start_webauthn_authentication(PDO $pdo, ?int $accountId = null): array
{
    auth_start_session();
    [$rpId, $rpName, $origin] = auth_webauthn_context();
    $challenge = systeminfo_webauthn_generate_challenge();

    $credentials = [];
    if ($accountId !== null) {
        $credentials = auth_fetch_webauthn_credentials($pdo, $accountId);
        if (!$credentials) {
            throw new AuthException('Konto nie posiada zarejestrowanych kluczy bezpieczeństwa.');
        }
    }

    $_SESSION['webauthn_challenge'] = $challenge;
    $_SESSION['webauthn_expected_origin'] = $origin;
    $_SESSION['webauthn_expected_rp'] = $rpId;

    return systeminfo_webauthn_authentication_options($rpId, $challenge, $credentials);
}

function auth_finish_webauthn_authentication(PDO $pdo, array $payload): array
{
    auth_start_session();
    $challenge = $_SESSION['webauthn_challenge'] ?? null;
    $expectedOrigin = $_SESSION['webauthn_expected_origin'] ?? systeminfo_request_origin();
    $rpId = $_SESSION['webauthn_expected_rp'] ?? systeminfo_relying_party_id();
    if (!$challenge) {
        throw new AuthException('Brak aktywnego wyzwania logowania.');
    }

    $credentialId = systeminfo_base64url_decode((string) ($payload['id'] ?? ''));
    if ($credentialId === false) {
        throw new AuthException('Niepoprawne dane poświadczenia.');
    }

    $account = auth_lookup_webauthn_account($pdo, $credentialId);
    if (!$account) {
        throw new AuthException('Poświadczenie nie jest powiązane z żadnym kontem.');
    }

    $clientDataJSON = systeminfo_base64url_decode((string) ($payload['clientDataJSON'] ?? ''));
    $authenticatorData = systeminfo_base64url_decode((string) ($payload['authenticatorData'] ?? ''));
    $signature = systeminfo_base64url_decode((string) ($payload['signature'] ?? ''));
    if ($clientDataJSON === false || $authenticatorData === false || $signature === false) {
        throw new AuthException('Niepoprawne dane logowania.');
    }

    try {
        $result = systeminfo_webauthn_verify_assertion(
            $rpId,
            $expectedOrigin,
            $challenge,
            $clientDataJSON,
            $authenticatorData,
            $signature,
            (string) $account['credential']['public_key'],
            isset($account['credential']['sign_count']) ? (int) $account['credential']['sign_count'] : null
        );
    } catch (WebAuthnException $exception) {
        throw new AuthException('Weryfikacja logowania nie powiodła się: ' . $exception->getMessage());
    }

    if (isset($account['credential']['id'])) {
        $credentialId = (int) $account['credential']['id'];
        auth_update_webauthn_counter($pdo, $credentialId, $result['signCount']);

        $transports = auth_encode_webauthn_transports($payload['transports'] ?? null);
        if ($transports !== null) {
            auth_update_webauthn_transports($pdo, $credentialId, $transports);
        }
    }

    unset($_SESSION['webauthn_challenge'], $_SESSION['webauthn_expected_origin'], $_SESSION['webauthn_expected_rp']);

    return auth_create_session($pdo, (int) $account['id']);
}

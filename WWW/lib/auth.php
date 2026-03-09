<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/roles.php';
require_once __DIR__ . '/panel_client.php';
require_once __DIR__ . '/panel_info.php';

const AUTH_SESSION_COOKIE = 'remoteaccessor_auth';
const AUTH_SESSION_STORAGE = 'secure_session';
const AUTH_CSRF_KEY = 'auth_csrf';
const AUTH_BLOCK_NOTICE = 'auth_block_notice';
const AUTH_PENDING_PROFILE_ACCOUNT = 'pending_profile_account';
const AUTH_PENDING_PROFILE_TOKEN = 'pending_profile_token';
const AUTH_PENDING_PROFILE_TOKEN_HASH = 'pending_profile_token_hash';
const AUTH_PENDING_PROFILE_ISSUED_AT = 'pending_profile_issued_at';
const AUTH_PENDING_TWO_FACTOR_ACCOUNT = 'pending_two_factor_account';
const AUTH_PENDING_TWO_FACTOR_TOKEN_HASH = 'pending_two_factor_token_hash';
const AUTH_PENDING_TWO_FACTOR_METHOD = 'pending_two_factor_method';
const AUTH_PENDING_TWO_FACTOR_DISPLAY = 'pending_two_factor_display';
const AUTH_PENDING_TWO_FACTOR_ISSUED_AT = 'pending_two_factor_issued_at';
const AUTH_TWO_FACTOR_MAX_AGE = 600;
const AUTH_LOGIN_CODE_TTL = 600;

function auth_secretbox_key_bytes(): int
{
    if (defined('SODIUM_CRYPTO_SECRETBOX_KEYBYTES')) {
        return (int) SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
    }

    return 32;
}

function auth_secretbox_nonce_bytes(): int
{
    if (defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
        return (int) SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    }

    return 24;
}

function auth_can_use_secretbox(): bool
{
    static $available = null;

    if ($available === null) {
        $available = function_exists('sodium_crypto_secretbox')
            && function_exists('sodium_crypto_secretbox_open')
            && auth_secretbox_key_bytes() > 0
            && auth_secretbox_nonce_bytes() > 0;
    }

    return $available;
}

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

    $length = auth_secretbox_key_bytes();

    if (!is_file($path)) {
        $bytes = random_bytes($length);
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

    $env = getenv('REMOTEACCESOR_SESSION_KEY');
    if ($env) {
        $raw = base64_decode($env, true);
        $length = auth_secretbox_key_bytes();
        if ($raw !== false && strlen($raw) >= $length) {
            $key = substr($raw, 0, $length);
            return $key;
        }
    }

    $path = auth_session_key_path();
    $bytes = file_get_contents($path);
    $length = auth_secretbox_key_bytes();
    if ($bytes === false || strlen($bytes) < $length) {
        $bytes = random_bytes($length);
        file_put_contents($path, $bytes, LOCK_EX);
    }

    $key = substr($bytes, 0, $length);

    return $key;
}

function auth_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (!auth_can_use_secretbox()) {
        static $warned = false;
        if (!$warned) {
            error_log('RemoteAccessor: libsodium extension not available, using plain PHP sessions.');
            $warned = true;
        }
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

    auth_panel_handle_header_login();
}

function auth_encrypt_payload(array $payload): string
{
    if (!auth_can_use_secretbox()) {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return base64_encode($json);
    }

    $key = auth_secret_key();
    $nonce = random_bytes(auth_secretbox_nonce_bytes());
    $json = json_encode($payload, JSON_THROW_ON_ERROR);
    $cipher = sodium_crypto_secretbox($json, $nonce, $key);

    return base64_encode($nonce . $cipher);
}

function auth_decrypt_payload($payload): ?array
{
    if (is_array($payload)) {
        return $payload;
    }

    if (!is_string($payload) || $payload === '') {
        return null;
    }

    if (!auth_can_use_secretbox()) {
        $decoded = base64_decode($payload, true);
        if ($decoded === false) {
            $decoded = $payload;
        }

        try {
            $data = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    $key = auth_secret_key();
    $decoded = base64_decode($payload, true);
    $nonceLength = auth_secretbox_nonce_bytes();
    if ($decoded === false || strlen($decoded) < $nonceLength + 1) {
        return null;
    }

    $nonce = substr($decoded, 0, $nonceLength);
    $cipher = substr($decoded, $nonceLength);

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

function auth_panel_handle_header_login(): void
{
    static $handled = false;
    if ($handled) {
        return;
    }
    $handled = true;

    $context = panel_client_context();
    if (($context['type'] ?? 'browser') !== 'panel_app') {
        return;
    }

    $token = $context['token'] ?? null;
    if (!is_string($token) || $token === '') {
        return;
    }

    $existingAccountId = auth_panel_current_session_account_id();
    if ($existingAccountId !== null) {
        panel_client_mark_authenticated($existingAccountId);
        try {
            $pdo = remoteaccessor_pdo();
            panel_info_store($pdo, $existingAccountId, $token, $context);
        } catch (Throwable) {
            // Silent – telemetry storage failures must not break the session.
        }
        return;
    }

    if (!auth_panel_validate_signature($token, $context)) {
        panel_client_set_context($context);
        return;
    }

    try {
        $pdo = remoteaccessor_pdo();
    } catch (Throwable $exception) {
        return;
    }

    $account = auth_panel_fetch_account_by_token($pdo, $token);
    if (!$account) {
        return;
    }

    panel_client_mark_authenticated((int) $account['id']);
    auth_create_session($pdo, (int) $account['id']);
    try {
        panel_info_store($pdo, (int) $account['id'], $token, $context);
    } catch (Throwable) {
        // ignore – telemetry is auxiliary and should not block login.
    }
}

function auth_panel_prepare_login_token(PDO $pdo, array $account): ?string
{
    $context = panel_client_context();
    if (($context['type'] ?? 'browser') !== 'panel_app') {
        return null;
    }

    try {
        return auth_panel_issue_login_token($pdo, $account, $context);
    } catch (Throwable) {
        return null;
    }
}

function auth_panel_issue_login_token(PDO $pdo, array $account, array $context): ?string
{
    $accountId = (int) ($account['id'] ?? 0);
    if ($accountId <= 0) {
        return null;
    }

    require_once __DIR__ . '/installer_auth.php';

    try {
        $stmt = $pdo->prepare('UPDATE installer_login_tokens SET status = 0 WHERE account_id = :account AND method = :method');
        $stmt->execute([
            ':account' => $accountId,
            ':method' => 'panel',
        ]);
    } catch (Throwable) {
        // Ignore cleanup failures – issuing a new token takes precedence.
    }

    try {
        $token = installer_issue_login_token($pdo, $account, 'panel');
    } catch (Throwable) {
        return null;
    }

    $context['token'] = $token;
    $context['token_prefix'] = substr($token, 0, 8);
    $context['account_id'] = $accountId;
    $context['signature_valid'] = true;

    panel_client_set_context($context);
    panel_client_mark_authenticated($accountId);

    try {
        panel_info_store($pdo, $accountId, $token, $context);
    } catch (Throwable) {
        // Telemetry failures should not break authentication.
    }

    header('X-RemoteAccessor-Panel-Token: ' . $token);

    return $token;
}

function auth_panel_current_session_account_id(): ?int
{
    if (!isset($_SESSION[AUTH_SESSION_STORAGE])) {
        return null;
    }

    $payload = auth_decrypt_payload($_SESSION[AUTH_SESSION_STORAGE]);
    if (!is_array($payload) || empty($payload['account_id'])) {
        return null;
    }

    return (int) $payload['account_id'];
}

function auth_panel_validate_signature(string $token, array &$context): bool
{
    $signatureRaw = strtolower((string) ($context['signature'] ?? ''));
    if ($signatureRaw === '') {
        return false;
    }

    $timestamp = (int) ($context['timestamp'] ?? 0);
    if ($timestamp <= 0) {
        return false;
    }

    if (abs(time() - $timestamp) > 300) {
        return false;
    }

    $nonce = (string) ($context['nonce'] ?? '');
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if ($uri === '') {
        $uri = '/';
    }

    $payload = $timestamp . "\n" . $nonce . "\n" . $method . "\n" . $uri;
    $expected = hash_hmac('sha256', $payload, $token);
    $valid = hash_equals($expected, $signatureRaw);

    if ($valid) {
        $context['signature_valid'] = true;
        panel_client_set_context($context);
    }

    return $valid;
}

function auth_panel_fetch_account_by_token(PDO $pdo, string $token): ?array
{
    $stmt = $pdo->prepare('SELECT account_id, status FROM installer_login_tokens WHERE token = :token LIMIT 1');
    $stmt->execute([':token' => $token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    if ((int) ($row['status'] ?? 0) !== 1) {
        return null;
    }

    $accountId = (int) ($row['account_id'] ?? 0);
    if ($accountId <= 0) {
        return null;
    }

    $account = auth_fetch_account_by_id($pdo, $accountId);
    if (!$account) {
        return null;
    }

    if (auth_account_is_blocked($account)) {
        return null;
    }

    return $account;
}

function auth_store_session(array $data): void
{
    auth_start_session();
    if (auth_can_use_secretbox()) {
        $_SESSION[AUTH_SESSION_STORAGE] = auth_encrypt_payload($data);
    } else {
        $_SESSION[AUTH_SESSION_STORAGE] = $data;
    }
}

function auth_refresh_session(PDO $pdo, int $accountId): void
{
    auth_start_session();
    $payload = $_SESSION[AUTH_SESSION_STORAGE] ?? null;

    if (is_array($payload)) {
        $data = $payload;
    } elseif (is_string($payload)) {
        $data = auth_decrypt_payload($payload);
    } else {
        return;
    }

    if (!$data || (int) ($data['account_id'] ?? 0) !== $accountId) {
        return;
    }

    $account = auth_fetch_account_by_id($pdo, $accountId);
    if (!$account) {
        return;
    }

    $data['nickname'] = $account['nickname'] ?? $data['nickname'] ?? null;
    auth_store_session($data);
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

function auth_generate_login_code(): string
{
    return str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
}

function auth_ensure_login_code_schema(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $ensured = true;

    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS account_login_codes (
                account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                code_hash VARCHAR(255) NOT NULL,
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_account_login_codes_expires (expires_at),
                CONSTRAINT fk_account_login_codes_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
    } catch (Throwable $exception) {
        /* Table might already exist or engine not supported. */
    }
}

function auth_cleanup_login_codes(PDO $pdo, ?DateTimeImmutable $now = null): void
{
    auth_ensure_login_code_schema($pdo);
    $now = $now ?: new DateTimeImmutable('now', new DateTimeZone('UTC'));

    try {
        $stmt = $pdo->prepare('DELETE FROM account_login_codes WHERE expires_at <= :now');
        $stmt->execute([':now' => $now->format('Y-m-d H:i:s')]);
    } catch (Throwable $exception) {
        /* Cleanup failures are non-blocking. */
    }
}

function auth_issue_login_code(PDO $pdo, int $accountId): array
{
    auth_ensure_login_code_schema($pdo);
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $expiresAt = $now->modify('+' . AUTH_LOGIN_CODE_TTL . ' seconds');
    $code = auth_generate_login_code();
    $hash = auth_hash_code($code);

    $stmt = $pdo->prepare(<<<'SQL'
        INSERT INTO account_login_codes (account_id, code_hash, expires_at, created_at)
        VALUES (:account_id, :code_hash, :expires_at, :created_at)
        ON DUPLICATE KEY UPDATE
            code_hash = VALUES(code_hash),
            expires_at = VALUES(expires_at),
            created_at = VALUES(created_at)
    SQL);
    $stmt->execute([
        ':account_id' => $accountId,
        ':code_hash' => $hash,
        ':expires_at' => $expiresAt->format('Y-m-d H:i:s'),
        ':created_at' => $now->format('Y-m-d H:i:s'),
    ]);

    return [
        'code' => $code,
        'expires_at' => $expiresAt->format(DateTimeInterface::ATOM),
        'valid_for' => AUTH_LOGIN_CODE_TTL,
    ];
}

function auth_validate_login_code(PDO $pdo, string $code): ?int
{
    auth_cleanup_login_codes($pdo);

    $stmt = $pdo->prepare('SELECT account_id, code_hash, expires_at FROM account_login_codes WHERE expires_at > :now');
    $stmt->execute([':now' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s')]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($row['code_hash']) && auth_verify_code($code, (string) $row['code_hash'])) {
            return (int) $row['account_id'];
        }
    }

    return null;
}

function auth_ensure_user_id_column(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $ensured = true;

    try {
        $pdo->exec("ALTER TABLE accounts ADD COLUMN user_id CHAR(11) NULL AFTER id");
    } catch (Throwable $exception) {
        /* Column probably exists. */
    }

    try {
        $pdo->exec("ALTER TABLE accounts ADD UNIQUE KEY idx_accounts_user_id (user_id)");
    } catch (Throwable $exception) {
        /* Index likely exists. */
    }
}

function auth_ensure_block_columns(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $ensured = true;

    $columns = [
        'ALTER TABLE accounts ADD COLUMN is_blocked TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE accounts ADD COLUMN blocked_at DATETIME NULL',
        'ALTER TABLE accounts ADD COLUMN blocked_until DATETIME NULL',
        'ALTER TABLE accounts ADD COLUMN blocked_reason TEXT NULL',
        'ALTER TABLE accounts ADD COLUMN blocked_by INT NULL',
        'ALTER TABLE accounts ADD COLUMN blocked_type VARCHAR(32) NULL',
        'ALTER TABLE accounts ADD COLUMN blocked_by_public TINYINT(1) NOT NULL DEFAULT 1',
    ];

    foreach ($columns as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Throwable $exception) {
            /* Column probably exists already. */
        }
    }

    try {
        $pdo->exec('ALTER TABLE accounts ADD INDEX idx_accounts_blocked (is_blocked, blocked_until)');
    } catch (Throwable $exception) {
        /* Index likely exists. */
    }
}

function auth_generate_unique_user_id(PDO $pdo): string
{
    auth_ensure_user_id_column($pdo);

    do {
        $candidate = str_pad((string) random_int(0, 99999999999), 11, '0', STR_PAD_LEFT);
        $stmt = $pdo->prepare('SELECT 1 FROM accounts WHERE user_id = :user_id LIMIT 1');
        $stmt->execute([':user_id' => $candidate]);
        $exists = (bool) $stmt->fetchColumn();
    } while ($exists);

    return $candidate;
}

function auth_assign_user_id(PDO $pdo, int $accountId, ?string $current = null): string
{
    auth_ensure_user_id_column($pdo);
    $existing = $current !== null ? trim($current) : '';
    if ($existing !== '') {
        return $existing;
    }

    $userId = auth_generate_unique_user_id($pdo);
    $stmt = $pdo->prepare('UPDATE accounts SET user_id = :user_id WHERE id = :id');
    $stmt->execute([
        ':user_id' => $userId,
        ':id' => $accountId,
    ]);

    return $userId;
}

function auth_session_token_hash(string $token): string
{
    return hash_hmac('sha3-512', $token, auth_secret_key());
}

function auth_normalize_ip(?string $ip): ?string
{
    if ($ip === null) {
        return null;
    }

    $trimmed = trim($ip);
    if ($trimmed === '') {
        return null;
    }

    return substr($trimmed, 0, 45);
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

    $token = remoteaccessor_base64url_encode(random_bytes(32));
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

function auth_create_session(PDO $pdo, int $accountId): array
{
    $token = bin2hex(random_bytes(32));
    $hash = auth_session_token_hash($token);
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512);
    $ipAddress = auth_normalize_ip($_SERVER['REMOTE_ADDR'] ?? null);
    $stmt = $pdo->prepare('INSERT INTO account_sessions (account_id, session_token_hash, user_agent, ip_address)
        VALUES (:account_id, :hash, :user_agent, :ip)');
    $stmt->execute([
        ':account_id' => $accountId,
        ':hash' => $hash,
        ':user_agent' => $userAgent,
        ':ip' => $ipAddress ?? '',
    ]);
    $sessionId = (int) $pdo->lastInsertId();

    if ($ipAddress !== null) {
        $update = $pdo->prepare('UPDATE accounts SET LastloginIP = :last_ip, FristloginIP = COALESCE(FristloginIP, :first_ip) WHERE id = :id');
        $update->execute([
            ':last_ip' => $ipAddress,
            ':first_ip' => $ipAddress,
            ':id' => $accountId,
        ]);
    }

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
    auth_ensure_user_id_column($pdo);
    auth_ensure_block_columns($pdo);

    $stmt = $pdo->prepare('SELECT id, user_id, nickname, email, password_hash, access_code_hash, is_admin, created_at, updated_at,
        two_factor_secret, two_factor_enabled, two_factor_recovery_json, FristloginIP, LastloginIP,
        blocked_at, blocked_until, blocked_reason, blocked_by, blocked_type, blocked_by_public, is_blocked
        FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$account) {
        return null;
    }

    $account['user_id'] = auth_assign_user_id($pdo, $accountId, $account['user_id'] ?? null);
    $account['is_admin'] = (bool) $account['is_admin'];
    $account['email'] = $account['email'] ?: null;
    $account['password_hash'] = $account['password_hash'] ?: null;
    $account['access_code_hash'] = $account['access_code_hash'] ?: null;
    $account['two_factor_secret'] = $account['two_factor_secret'] ?: null;
    $account['two_factor_enabled'] = !empty($account['two_factor_enabled']);
    $account['two_factor_recovery_json'] = $account['two_factor_recovery_json'] ?: null;
    $account['FristloginIP'] = $account['FristloginIP'] ?: null;
    $account['LastloginIP'] = $account['LastloginIP'] ?: null;
    $account['blocked_at'] = $account['blocked_at'] ?: null;
    $account['blocked_until'] = $account['blocked_until'] ?: null;
    $account['blocked_reason'] = $account['blocked_reason'] ?: null;
    $account['blocked_by'] = $account['blocked_by'] ?: null;
    $account['blocked_type'] = $account['blocked_type'] ?: null;
    $account['blocked_by_public'] = array_key_exists('blocked_by_public', $account)
        ? !empty($account['blocked_by_public'])
        : true;
    $account['is_blocked'] = !empty($account['is_blocked']);
    $account['agents'] = auth_fetch_accessible_agents($pdo, $accountId);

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

function auth_account_is_blocked(array $account): bool
{
    if (empty($account['is_blocked'])) {
        return false;
    }

    $blockedUntilRaw = $account['blocked_until'] ?? null;
    if (is_string($blockedUntilRaw) && trim($blockedUntilRaw) !== '') {
        try {
            $blockedUntil = new DateTimeImmutable($blockedUntilRaw, new DateTimeZone('UTC'));
        } catch (Throwable $exception) {
            $blockedUntil = null;
        }

        if ($blockedUntil instanceof DateTimeImmutable) {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            if ($blockedUntil <= $now) {
                return false;
            }
        }
    }

    return true;
}

function auth_guard_not_blocked(array $account): void
{
    if (!auth_account_is_blocked($account)) {
        return;
    }

    $reason = trim((string) ($account['blocked_reason'] ?? ''));
    $message = 'Konto jest zablokowane przez administratora.';
    if ($reason !== '') {
        $message .= ' Powód: ' . $reason;
    }

    throw new AuthException($message);
}

function auth_format_block_datetime(DateTimeImmutable $dateTime, DateTimeZone $targetZone): string
{
    $localized = $dateTime->setTimezone($targetZone);
    $formatted = $localized->format('d.m.Y H:i');
    $abbr = $localized->format('T');

    return trim($formatted . ' ' . $abbr);
}

function auth_format_block_duration(DateInterval $interval): string
{
    $parts = [];
    $totalDays = $interval->days !== false ? (int) $interval->days : 0;
    if ($totalDays > 0) {
        $parts[] = $totalDays . ' dni';
    }

    if ($interval->h > 0) {
        $parts[] = $interval->h . ' godz.';
    }

    if ($interval->i > 0 && count($parts) < 3) {
        $parts[] = $interval->i . ' min';
    }

    if (!$parts && $interval->s > 0) {
        $parts[] = $interval->s . ' s';
    }

    if (!$parts) {
        $parts[] = 'mniej niż minuta';
    }

    return implode(' ', $parts);
}

function auth_block_notice_payload(array $account, ?PDO $pdo = null): array
{
    $blockedTypeRaw = strtolower(trim((string) ($account['blocked_type'] ?? '')));
    $status = $blockedTypeRaw === 'temporary' ? 'temporary' : 'permanent';
    $statusLabel = $status === 'temporary' ? 'Konto tymczasowo zablokowane' : 'Permanentnie zablokowano konto';
    $reason = trim((string) ($account['blocked_reason'] ?? ''));
    $blockedAtRaw = $account['blocked_at'] ?? null;
    $blockedUntilRaw = $account['blocked_until'] ?? null;
    $blockedByPublic = array_key_exists('blocked_by_public', $account)
        ? !empty($account['blocked_by_public'])
        : true;
    $blockedById = $account['blocked_by'] ?? null;

    $timezoneId = date_default_timezone_get();
    try {
        $localTimezone = new DateTimeZone(is_string($timezoneId) && $timezoneId !== '' ? $timezoneId : 'UTC');
    } catch (Throwable $exception) {
        $localTimezone = new DateTimeZone('UTC');
    }
    $utc = new DateTimeZone('UTC');

    $blockedAtDisplay = null;
    $blockedAtIso = null;
    if ($blockedAtRaw) {
        try {
            $blockedAt = new DateTimeImmutable((string) $blockedAtRaw, $utc);
            $blockedAtIso = $blockedAt->format(DateTimeInterface::ATOM);
            $blockedAtDisplay = auth_format_block_datetime($blockedAt, $localTimezone);
        } catch (Throwable $exception) {
            $blockedAtDisplay = null;
            $blockedAtIso = null;
        }
    }

    $blockedUntilDisplay = null;
    $blockedUntilIso = null;
    $blockedUntilRelative = null;
    $durationDisplay = $status === 'temporary' ? 'Czas określony administracyjnie' : 'Bezterminowa';
    $nowUtc = new DateTimeImmutable('now', $utc);
    if ($blockedUntilRaw) {
        try {
            $blockedUntil = new DateTimeImmutable((string) $blockedUntilRaw, $utc);
            $blockedUntilIso = $blockedUntil->format(DateTimeInterface::ATOM);
            $blockedUntilDisplay = auth_format_block_datetime($blockedUntil, $localTimezone);
            if ($blockedUntil > $nowUtc) {
                $diff = $nowUtc->diff($blockedUntil);
                $blockedUntilRelative = auth_format_block_duration($diff);
                $durationDisplay = 'Do ' . $blockedUntilDisplay;
                if ($blockedUntilRelative !== '') {
                    $durationDisplay .= ' (pozostało ' . $blockedUntilRelative . ')';
                }
            } else {
                $durationDisplay = 'Blokada wygasła';
            }
        } catch (Throwable $exception) {
            $blockedUntilDisplay = null;
            $blockedUntilIso = null;
        }
    }

    if ($status === 'permanent') {
        $durationDisplay = 'Bezterminowa';
    }

    $blockedByLabel = null;
    $blockedByHidden = false;
    if ($blockedById) {
        if ($blockedByPublic) {
            try {
                if (!$pdo instanceof PDO) {
                    $pdo = remoteaccessor_pdo();
                }
            } catch (Throwable $exception) {
                $pdo = null;
            }
            if ($pdo instanceof PDO) {
                $stmt = $pdo->prepare('SELECT nickname, user_id FROM accounts WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => (int) $blockedById]);
                if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $nickname = trim((string) ($row['nickname'] ?? ''));
                    $userId = trim((string) ($row['user_id'] ?? ''));
                    if ($nickname !== '') {
                        $blockedByLabel = $nickname;
                        if ($userId !== '') {
                            $blockedByLabel .= ' • #' . $userId;
                        }
                    } elseif ($userId !== '') {
                        $blockedByLabel = '#' . $userId;
                    }
                }
            }
            if ($blockedByLabel === null) {
                $blockedByLabel = 'Administrator #' . (int) $blockedById;
            }
        } else {
            $blockedByHidden = true;
            $blockedByLabel = 'Ukryto (administrator)';
        }
    }

    return [
        'nickname' => $account['nickname'] ?? null,
        'user_id' => $account['user_id'] ?? null,
        'blocked_until' => $blockedUntilRaw ?: null,
        'blocked_until_iso' => $blockedUntilIso,
        'blocked_until_display' => $blockedUntilDisplay,
        'blocked_until_relative' => $blockedUntilRelative,
        'blocked_reason' => $reason !== '' ? $reason : null,
        'blocked_type' => $status,
        'status_label' => $statusLabel,
        'blocked_at' => $blockedAtRaw ?: null,
        'blocked_at_iso' => $blockedAtIso,
        'blocked_at_display' => $blockedAtDisplay,
        'duration_display' => $durationDisplay,
        'blocked_by' => $blockedById ? (int) $blockedById : null,
        'blocked_by_label' => $blockedByLabel,
        'blocked_by_public' => $blockedByPublic,
        'blocked_by_hidden' => $blockedByHidden,
    ];
}

function auth_set_block_notice(?array $notice): void
{
    auth_start_session();
    if ($notice !== null) {
        $_SESSION[AUTH_BLOCK_NOTICE] = $notice;
    } else {
        unset($_SESSION[AUTH_BLOCK_NOTICE]);
    }
}

function auth_get_block_notice(): ?array
{
    auth_start_session();
    $notice = $_SESSION[AUTH_BLOCK_NOTICE] ?? null;

    return is_array($notice) ? $notice : null;
}

function auth_store_block_notice(array $account, ?PDO $pdo = null): void
{
    $notice = auth_block_notice_payload($account, $pdo);
    auth_set_block_notice($notice);
}

function auth_take_block_notice(): ?array
{
    $notice = auth_get_block_notice();
    auth_set_block_notice(null);

    return $notice;
}

function auth_account_requires_two_factor(array $account): bool
{
    $secret = (string) ($account['two_factor_secret'] ?? '');

    return !empty($account['two_factor_enabled']) && $secret !== '';
}

function auth_public_account_summary(array $account): array
{
    return [
        'id' => (int) ($account['id'] ?? 0),
        'nickname' => $account['nickname'] ?? null,
        'email' => $account['email'] ?? null,
        'user_id' => $account['user_id'] ?? null,
        'is_admin' => (bool) ($account['is_admin'] ?? false),
        'is_blocked' => auth_account_is_blocked($account),
    ];
}

function auth_clear_two_factor_challenge(): void
{
    auth_start_session();
    unset(
        $_SESSION[AUTH_PENDING_TWO_FACTOR_ACCOUNT],
        $_SESSION[AUTH_PENDING_TWO_FACTOR_TOKEN_HASH],
        $_SESSION[AUTH_PENDING_TWO_FACTOR_METHOD],
        $_SESSION[AUTH_PENDING_TWO_FACTOR_DISPLAY],
        $_SESSION[AUTH_PENDING_TWO_FACTOR_ISSUED_AT]
    );
}

function auth_begin_two_factor_challenge(array $account, string $method): string
{
    auth_start_session();
    auth_clear_two_factor_challenge();

    $token = remoteaccessor_base64url_encode(random_bytes(32));
    $_SESSION[AUTH_PENDING_TWO_FACTOR_ACCOUNT] = (int) ($account['id'] ?? 0);
    $_SESSION[AUTH_PENDING_TWO_FACTOR_TOKEN_HASH] = hash('sha3-512', $token);
    $_SESSION[AUTH_PENDING_TWO_FACTOR_METHOD] = $method;
    $_SESSION[AUTH_PENDING_TWO_FACTOR_ISSUED_AT] = time();
    $_SESSION[AUTH_PENDING_TWO_FACTOR_DISPLAY] = [
        'nickname' => $account['nickname'] ?? null,
        'email' => $account['email'] ?? null,
        'user_id' => $account['user_id'] ?? null,
    ];

    return $token;
}

function auth_get_two_factor_context(string $token): array
{
    auth_start_session();

    $accountId = (int) ($_SESSION[AUTH_PENDING_TWO_FACTOR_ACCOUNT] ?? 0);
    $storedHash = $_SESSION[AUTH_PENDING_TWO_FACTOR_TOKEN_HASH] ?? '';
    $method = (string) ($_SESSION[AUTH_PENDING_TWO_FACTOR_METHOD] ?? '');
    $issuedAt = (int) ($_SESSION[AUTH_PENDING_TWO_FACTOR_ISSUED_AT] ?? 0);
    $display = $_SESSION[AUTH_PENDING_TWO_FACTOR_DISPLAY] ?? [];

    if ($accountId <= 0 || !is_string($storedHash) || $storedHash === '') {
        throw new AuthException('Brak aktywnej weryfikacji dwuetapowej.');
    }

    if (!is_string($token) || $token === '') {
        throw new AuthException('Nieprawidłowy token weryfikacyjny.');
    }

    $calculated = hash('sha3-512', $token);
    if (!hash_equals($storedHash, $calculated)) {
        throw new AuthException('Token weryfikacyjny jest niepoprawny.');
    }

    if ($issuedAt && (time() - $issuedAt) > AUTH_TWO_FACTOR_MAX_AGE) {
        auth_clear_two_factor_challenge();
        throw new AuthException('Weryfikacja dwuetapowa wygasła. Zaloguj się ponownie.');
    }

    return [
        'account_id' => $accountId,
        'method' => $method,
        'display' => is_array($display) ? $display : [],
    ];
}

function auth_finalize_login_without_two_factor(PDO $pdo, array $account): array
{
    $sessionAccount = auth_create_session($pdo, (int) $account['id']);
    $needsNickname = empty($sessionAccount['nickname']);
    $profileToken = null;
    if ($needsNickname) {
        $profileToken = auth_ensure_profile_completion_token((int) $sessionAccount['id'], true);
    } else {
        auth_clear_profile_completion();
    }

    $panelToken = auth_panel_prepare_login_token($pdo, $sessionAccount);

    return [
        'account' => [
            'id' => (int) $sessionAccount['id'],
            'nickname' => $sessionAccount['nickname'],
            'is_admin' => (bool) ($sessionAccount['is_admin'] ?? false),
        ],
        'pendingProfile' => $needsNickname,
        'profileToken' => $profileToken,
        'twoFactorRequired' => false,
        'panelToken' => $panelToken,
    ];
}

function auth_prepare_login_payload(PDO $pdo, array $account, string $method): array
{
    if (auth_account_requires_two_factor($account)) {
        $token = auth_begin_two_factor_challenge($account, $method);

        return [
            'account' => auth_public_account_summary($account),
            'pendingProfile' => false,
            'profileToken' => null,
            'twoFactorRequired' => true,
            'twoFactorToken' => $token,
            'twoFactorMethods' => ['totp', 'recovery'],
        ];
    }

    auth_clear_two_factor_challenge();

    return auth_finalize_login_without_two_factor($pdo, $account);
}

function auth_attempt_primary_login(PDO $pdo, int $accountId, string $method): array
{
    $account = auth_fetch_account_by_id($pdo, $accountId);
    if (!$account) {
        throw new AuthException('Nie udało się odnaleźć konta użytkownika.');
    }

    return auth_prepare_login_payload($pdo, $account, $method);
}

function auth_verify_two_factor_code(PDO $pdo, array &$account, string $code): ?string
{
    $normalizedDigits = preg_replace('/\D+/', '', $code);
    $secret = (string) ($account['two_factor_secret'] ?? '');
    if ($secret !== '' && $normalizedDigits !== '' && totp_verify_code($secret, $normalizedDigits)) {
        return 'totp';
    }

    $recoveryJson = (string) ($account['two_factor_recovery_json'] ?? '');
    if ($recoveryJson !== '') {
        try {
            $hashes = json_decode($recoveryJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $hashes = [];
        }

        if (is_array($hashes) && $hashes) {
            $normalized = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $code));
            foreach ($hashes as $index => $hash) {
                if (!is_string($hash)) {
                    continue;
                }
                if (password_verify($normalized, $hash)) {
                    unset($hashes[$index]);
                    $hashes = array_values($hashes);
                    try {
                        $stored = $hashes ? json_encode($hashes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
                    } catch (Throwable) {
                        $stored = $hashes ? json_encode($hashes) : null;
                    }
                    $stmt = $pdo->prepare('UPDATE accounts SET two_factor_recovery_json = :codes WHERE id = :id');
                    $stmt->execute([
                        ':codes' => $stored,
                        ':id' => (int) $account['id'],
                    ]);
                    $account['two_factor_recovery_json'] = $stored;

                    return 'recovery';
                }
            }
        }
    }

    return null;
}

function auth_complete_two_factor(PDO $pdo, string $token, string $code): array
{
    $context = auth_get_two_factor_context($token);
    $account = auth_fetch_account_by_id($pdo, (int) $context['account_id']);
    if (!$account) {
        auth_clear_two_factor_challenge();
        throw new AuthException('Konto nie istnieje. Spróbuj zalogować się ponownie.');
    }

    if (!auth_account_requires_two_factor($account)) {
        auth_clear_two_factor_challenge();
        return auth_finalize_login_without_two_factor($pdo, $account);
    }

    $result = auth_verify_two_factor_code($pdo, $account, $code);
    if ($result === null) {
        throw new AuthException('Nieprawidłowy kod weryfikacyjny.');
    }

    auth_clear_two_factor_challenge();

    return auth_finalize_login_without_two_factor($pdo, $account);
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
    if ($payload === null) {
        return null;
    }

    $data = auth_decrypt_payload($payload);
    if (!$data || empty($data['account_id']) || empty($data['session_id']) || empty($data['session_token'])) {
        return null;
    }

    try {
        $pdo = remoteaccessor_pdo();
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

    $notice = null;
    if (auth_account_is_blocked($account)) {
        $notice = auth_block_notice_payload($account, $pdo);
        auth_set_block_notice($notice);
    } else {
        auth_set_block_notice(null);
    }

    $touch = $pdo->prepare('UPDATE account_sessions SET last_seen_at = NOW() WHERE id = :id');
    $touch->execute([':id' => (int) $session['id']]);

    $account['block_notice'] = $notice;

    return $account;
}

function auth_current_user(): ?array
{
    return auth_resolve_session_account();
}

function auth_require_user(): array
{
    $user = auth_current_user();
    auth_start_session();

    if ($user === null) {
        auth_set_block_notice(null);
        header('Location: ' . remoteaccessor_url('login.php'));
        exit;
    }

    $notice = $user['block_notice'] ?? null;
    if ($notice === null && auth_account_is_blocked($user)) {
        try {
            $pdo = remoteaccessor_pdo();
        } catch (Throwable $exception) {
            $pdo = null;
        }
        $notice = auth_block_notice_payload($user, $pdo instanceof PDO ? $pdo : null);
    }

    if ($notice !== null) {
        auth_set_block_notice($notice);
        $user['block_notice'] = $notice;

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
            http_response_code(423);
            if (str_contains($accept, 'application/json')) {
                header('Content-Type: application/json; charset=utf-8');
                try {
                    $payload = json_encode([
                        'success' => false,
                        'error' => 'account_blocked',
                        'message' => $notice['status_label'] ?? 'Konto zostało zablokowane.',
                        'notice' => $notice,
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } catch (Throwable $encodingError) {
                    $payload = json_encode([
                        'success' => false,
                        'error' => 'account_blocked',
                        'message' => 'Konto zostało zablokowane.',
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                echo $payload;
            } else {
                header('Content-Type: text/plain; charset=utf-8');
                echo ($notice['status_label'] ?? 'Konto zostało zablokowane.') . "\n";
                if (!empty($notice['blocked_reason'])) {
                    echo 'Powód: ' . $notice['blocked_reason'] . "\n";
                }
            }
            exit;
        }
    } else {
        auth_set_block_notice(null);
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
        remoteaccessor_render_error(
            'Brak uprawnień',
            'Ta część panelu jest dostępna wyłącznie dla administratorów.',
            403
        );
    }

    return $user;
}

function auth_logout(PDO $pdo): void
{
    auth_start_session();
    $payload = $_SESSION[AUTH_SESSION_STORAGE] ?? null;
    $data = auth_decrypt_payload($payload);
    if ($data && !empty($data['session_id'])) {
        $stmt = $pdo->prepare('UPDATE account_sessions SET is_active = 0 WHERE id = :id');
        $stmt->execute([':id' => (int) $data['session_id']]);
    }

    auth_set_block_notice(null);
    auth_clear_session();
}

function auth_login_with_code(PDO $pdo, string $code): array
{
    $loginCodeAccountId = auth_validate_login_code($pdo, $code);
    if ($loginCodeAccountId !== null) {
        return auth_attempt_primary_login($pdo, $loginCodeAccountId, 'login_code');
    }

    $stmt = $pdo->query('SELECT id, access_code_hash FROM accounts WHERE access_code_hash IS NOT NULL');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $hash = $row['access_code_hash'];
        if (!$hash) {
            continue;
        }
        if (auth_verify_code($code, (string) $hash)) {
            return auth_attempt_primary_login($pdo, (int) $row['id'], 'access_code');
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

    $decoded = remoteaccessor_base64url_decode($value);
    if ($decoded !== false && $decoded !== '') {
        $reencoded = rtrim(remoteaccessor_base64url_encode($decoded), '=');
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
    $base64Url = remoteaccessor_base64url_encode($credentialId);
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
    $stmt = $pdo->prepare('SELECT id, credential_id, public_key, sign_count, transports, name FROM account_webauthn_credentials WHERE account_id = :id');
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
        if (isset($row['name']) && is_resource($row['name'])) {
            $row['name'] = stream_get_contents($row['name']);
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
    $publicKeyPem = remoteaccessor_webauthn_normalize_public_key((string) $data->credentialPublicKey);

    $stmt = $pdo->prepare('INSERT INTO account_webauthn_credentials (account_id, credential_id, public_key, sign_count, transports, name)
        VALUES (:account_id, :credential_id, :public_key, :sign_count, :transports, :name)');

    $stmt->bindValue(':account_id', $accountId, PDO::PARAM_INT);
    auth_bind_binary_value($pdo, $stmt, ':credential_id', $data->credentialId);
    auth_bind_binary_value($pdo, $stmt, ':public_key', $publicKeyPem);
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

function auth_create_account(
    PDO $pdo,
    ?string $nickname,
    ?string $email = null,
    ?string $passwordHash = null,
    ?string $userId = null,
    ?string $firstLoginIp = null,
    ?string $lastLoginIp = null
): array
{
    auth_ensure_user_id_column($pdo);

    $normalizedUserId = is_string($userId) ? trim($userId) : '';
    if ($normalizedUserId !== '') {
        $stmt = $pdo->prepare('SELECT 1 FROM accounts WHERE user_id = :user_id LIMIT 1');
        $stmt->execute([':user_id' => $normalizedUserId]);
        if ($stmt->fetchColumn()) {
            $normalizedUserId = '';
        }
    }

    if ($normalizedUserId === '') {
        $normalizedUserId = auth_generate_unique_user_id($pdo);
    }

    $firstLoginIp = auth_normalize_ip($firstLoginIp);
    if ($lastLoginIp === null) {
        $lastLoginIp = $firstLoginIp;
    }
    $lastLoginIp = auth_normalize_ip($lastLoginIp);

    $stmt = $pdo->prepare('INSERT INTO accounts (user_id, nickname, email, password_hash, FristloginIP, LastloginIP) VALUES (:user_id, :nickname, :email, :password_hash, :first_login_ip, :last_login_ip)');
    $stmt->execute([
        ':user_id' => $normalizedUserId,
        ':nickname' => $nickname,
        ':email' => $email,
        ':password_hash' => $passwordHash,
        ':first_login_ip' => $firstLoginIp,
        ':last_login_ip' => $lastLoginIp,
    ]);
    $accountId = (int) $pdo->lastInsertId();

    try {
        roles_assign_default_roles($pdo, $accountId);
    } catch (Throwable $exception) {
        /* Ignore errors when assigning default roles fails. */
    }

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
    auth_start_session();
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

    auth_ensure_user_id_column($pdo);
    $pendingUserId = $_SESSION['webauthn_pending_user_id'] ?? null;
    if (!is_string($pendingUserId) || trim($pendingUserId) === '') {
        $pendingUserId = null;
    }

    $registrationIp = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null;

    $startedTransaction = false;
    if (!$pdo->inTransaction()) {
        try {
            $startedTransaction = $pdo->beginTransaction();
        } catch (Throwable $e) {
            $startedTransaction = false;
            /* If the driver does not support transactions, fall back to autocommit mode. */
        }
    }

    try {
        $account = auth_create_account($pdo, null, $normalizedEmail, $passwordHash, $pendingUserId, $registrationIp);
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    unset($_SESSION['webauthn_pending_user_id']);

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

    return auth_attempt_primary_login($pdo, (int) $row['id'], 'password');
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

    $notice = $user['block_notice'] ?? null;
    if ($notice === null && auth_account_is_blocked($user)) {
        try {
            $pdo = remoteaccessor_pdo();
        } catch (Throwable $exception) {
            $pdo = null;
        }
        $notice = auth_block_notice_payload($user, $pdo instanceof PDO ? $pdo : null);
    }

    if ($notice !== null) {
        auth_set_block_notice($notice);
        http_response_code(423);
        header('Content-Type: application/json; charset=utf-8');
        try {
            $payload = json_encode([
                'success' => false,
                'error' => 'account_blocked',
                'message' => $notice['status_label'] ?? 'Konto zostało zablokowane.',
                'notice' => $notice,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $encodingError) {
            $payload = json_encode([
                'success' => false,
                'error' => 'account_blocked',
                'message' => 'Konto zostało zablokowane.',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        echo $payload;
        exit;
    }

    if (!empty($user['nickname'])) {
        auth_clear_profile_completion();
    }

    return $user;
}

function auth_webauthn_context(): array
{
    $rpId = remoteaccessor_relying_party_id();
    $rpName = 'RemoteAccessor';
    $origin = remoteaccessor_request_origin();

    return [$rpId, $rpName, $origin];
}

function auth_start_webauthn_registration(PDO $pdo, ?string $requestedDisplayName = null): array
{
    auth_start_session();
    [$rpId, $rpName, $origin] = auth_webauthn_context();
    $challenge = remoteaccessor_webauthn_generate_challenge();
    $userHandle = remoteaccessor_webauthn_generate_challenge(32);

    $currentUser = auth_current_user();
    $userId = null;
    $displayName = null;
    $excludeCredentials = [];

    if ($currentUser) {
        $userId = auth_assign_user_id($pdo, (int) $currentUser['id'], $currentUser['user_id'] ?? null);
        $displayName = $requestedDisplayName !== null && $requestedDisplayName !== '' ? $requestedDisplayName : $userId;
        $excludeCredentials = auth_fetch_webauthn_credentials($pdo, (int) $currentUser['id']);
    } else {
        auth_ensure_user_id_column($pdo);
        $pending = $_SESSION['webauthn_pending_user_id'] ?? null;
        if (!is_string($pending) || trim($pending) === '') {
            $pending = auth_generate_unique_user_id($pdo);
            $_SESSION['webauthn_pending_user_id'] = $pending;
        }
        $userId = $pending;
        $displayName = $requestedDisplayName !== null && $requestedDisplayName !== '' ? $requestedDisplayName : $userId;
    }

    $usernameForRegistration = $userId;
    if ($requestedDisplayName !== null && $requestedDisplayName !== '') {
        $candidate = preg_replace('/\s+/u', ' ', trim($requestedDisplayName));
        if ($candidate !== '') {
            if (function_exists('iconv')) {
                $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $candidate);
                if ($converted !== false) {
                    $candidate = $converted;
                }
            }
            $candidate = preg_replace('/[^A-Za-z0-9 ._-]/', '', $candidate);
            $candidate = trim($candidate);
            if ($candidate !== '') {
                if (strlen($candidate) > 64) {
                    $candidate = substr($candidate, 0, 64);
                }
                $usernameForRegistration = $candidate;
            }
        }
    }

    $_SESSION['webauthn_challenge'] = $challenge;
    $_SESSION['webauthn_user_handle'] = $userHandle;
    $_SESSION['webauthn_expected_origin'] = $origin;
    $_SESSION['webauthn_expected_rp'] = $rpId;
    $_SESSION['webauthn_expected_user_id'] = $userId;

    return remoteaccessor_webauthn_registration_options(
        $rpId,
        $rpName,
        $challenge,
        $userHandle,
        $excludeCredentials,
        [
            'name' => $usernameForRegistration,
            'displayName' => $displayName,
        ]
    );
}

function auth_finish_webauthn_registration(PDO $pdo, array $data): stdClass
{
    auth_start_session();
    $challenge = $_SESSION['webauthn_challenge'] ?? null;
    $expectedOrigin = $_SESSION['webauthn_expected_origin'] ?? remoteaccessor_request_origin();
    $rpId = $_SESSION['webauthn_expected_rp'] ?? remoteaccessor_relying_party_id();
    if (!$challenge) {
        throw new AuthException('Brak aktywnego wyzwania rejestracyjnego.');
    }

    $response = [];
    if (isset($data['response']) && is_array($data['response'])) {
        $response = $data['response'];
    }

    $clientDataBase64 = $data['clientDataJSON'] ?? ($response['clientDataJSON'] ?? '');
    $attestationBase64 = $data['attestationObject'] ?? ($response['attestationObject'] ?? '');

    $clientDataJSON = remoteaccessor_base64url_decode((string) $clientDataBase64);
    $attestationObject = remoteaccessor_base64url_decode((string) $attestationBase64);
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
        $attestation = remoteaccessor_webauthn_parse_attestation($attestationObject);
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
        remoteaccessor_webauthn_validate_attestation($attestation, $clientHash);
    } catch (WebAuthnException $exception) {
        throw new AuthException('Nie udało się zweryfikować rejestracji: ' . $exception->getMessage());
    }

    $expectedUserId = $_SESSION['webauthn_expected_user_id'] ?? null;

    unset(
        $_SESSION['webauthn_challenge'],
        $_SESSION['webauthn_user_handle'],
        $_SESSION['webauthn_expected_origin'],
        $_SESSION['webauthn_expected_rp'],
        $_SESSION['webauthn_expected_user_id']
    );

    return (object) [
        'credentialId' => $attestation['credentialId'],
        'credentialPublicKey' => $attestation['publicKeyPem'],
        'signatureCounter' => $attestation['signCount'],
        'transports' => $data['transports'] ?? ($response['transports'] ?? null),
        'userId' => is_string($expectedUserId) && $expectedUserId !== '' ? $expectedUserId : null,
    ];
}

function auth_start_webauthn_authentication(PDO $pdo, ?int $accountId = null): array
{
    auth_start_session();
    [$rpId, $rpName, $origin] = auth_webauthn_context();
    $challenge = remoteaccessor_webauthn_generate_challenge();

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

    return remoteaccessor_webauthn_authentication_options($rpId, $challenge, $credentials);
}

function auth_finish_webauthn_authentication(PDO $pdo, array $payload): array
{
    auth_start_session();
    $challenge = $_SESSION['webauthn_challenge'] ?? null;
    $expectedOrigin = $_SESSION['webauthn_expected_origin'] ?? remoteaccessor_request_origin();
    $rpId = $_SESSION['webauthn_expected_rp'] ?? remoteaccessor_relying_party_id();
    if (!$challenge) {
        throw new AuthException('Brak aktywnego wyzwania logowania.');
    }

    $credentialId = remoteaccessor_base64url_decode((string) ($payload['id'] ?? ''));
    if ($credentialId === false) {
        throw new AuthException('Niepoprawne dane poświadczenia.');
    }

    $account = auth_lookup_webauthn_account($pdo, $credentialId);
    if (!$account) {
        throw new AuthException('Poświadczenie nie jest powiązane z żadnym kontem.');
    }

    $components = auth_webauthn_extract_assertion_components($payload);

    $clientDataJSON = remoteaccessor_base64url_decode((string) ($components['clientDataJSON'] ?? ''));
    $authenticatorData = remoteaccessor_base64url_decode((string) ($components['authenticatorData'] ?? ''));
    $signature = remoteaccessor_base64url_decode((string) ($components['signature'] ?? ''));
    if ($clientDataJSON === false || $authenticatorData === false || $signature === false) {
        throw new AuthException('Niepoprawne dane logowania.');
    }

    $rawPublicKey = (string) $account['credential']['public_key'];
    if (strpos($rawPublicKey, '-----BEGIN') !== 0 && $rawPublicKey !== '' && isset($rawPublicKey[0]) && $rawPublicKey[0] === "\x30") {
        $rawPublicKey = remoteaccessor_webauthn_format_public_key_pem($rawPublicKey);
    }

    $normalizedKey = remoteaccessor_webauthn_normalize_public_key($rawPublicKey);
    $keyResource = openssl_pkey_get_public($normalizedKey);
    if ($keyResource === false) {
        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }
        $opensslMessage = $errors === [] ? 'unknown error' : implode('; ', $errors);
        error_log('Błąd wczytania klucza publicznego: ' . $opensslMessage);
        throw new AuthException('Weryfikacja logowania nie powiodła się: niepoprawny format klucza publicznego.');
    }

    if (function_exists('openssl_pkey_free')) {
        openssl_pkey_free($keyResource);
    } elseif (function_exists('openssl_free_key')) {
        openssl_free_key($keyResource);
    }

    try {
        $result = remoteaccessor_webauthn_verify_assertion(
            $rpId,
            $expectedOrigin,
            $challenge,
            $clientDataJSON,
            $authenticatorData,
            $signature,
            $normalizedKey,
            isset($account['credential']['sign_count']) ? (int) $account['credential']['sign_count'] : null
        );
    } catch (WebAuthnException $exception) {
        error_log(
            'WebAuthnException: ' . $exception->getMessage()
            . ' | PublicKeyPEM: ' . substr($normalizedKey, 0, 50) . '...'
            . ' | Signature (base64): ' . substr(base64_encode($signature), 0, 50) . '...'
        );
        throw new AuthException('Weryfikacja logowania nie powiodła się: ' . $exception->getMessage());
    }

    if (isset($account['credential']['id'])) {
        $credentialId = (int) $account['credential']['id'];
        auth_update_webauthn_counter($pdo, $credentialId, $result['signCount']);

        $transports = auth_encode_webauthn_transports($components['transports'] ?? null);
        if ($transports !== null) {
            auth_update_webauthn_transports($pdo, $credentialId, $transports);
        }
    }

    unset($_SESSION['webauthn_challenge'], $_SESSION['webauthn_expected_origin'], $_SESSION['webauthn_expected_rp']);

    $fullAccount = auth_fetch_account_by_id($pdo, (int) $account['id']);
    if (!$fullAccount) {
        throw new AuthException('Nie udało się ukończyć logowania. Spróbuj ponownie.');
    }

    return auth_prepare_login_payload($pdo, $fullAccount, 'webauthn');
}

function auth_start_account_assertion(PDO $pdo, int $accountId): array
{
    return auth_start_webauthn_authentication($pdo, $accountId);
}

function auth_finish_account_assertion(PDO $pdo, int $accountId, array $payload): void
{
    auth_start_session();
    $challenge = $_SESSION['webauthn_challenge'] ?? null;
    $expectedOrigin = $_SESSION['webauthn_expected_origin'] ?? remoteaccessor_request_origin();
    $rpId = $_SESSION['webauthn_expected_rp'] ?? remoteaccessor_relying_party_id();
    if (!$challenge) {
        throw new AuthException('Brak aktywnego wyzwania logowania.');
    }

    $credentialId = remoteaccessor_base64url_decode((string) ($payload['id'] ?? ''));
    if ($credentialId === false) {
        throw new AuthException('Niepoprawne dane poświadczenia.');
    }

    $account = auth_lookup_webauthn_account($pdo, $credentialId);
    if (!$account || (int) $account['id'] !== $accountId) {
        throw new AuthException('Poświadczenie nie jest powiązane z bieżącym kontem.');
    }

    $components = auth_webauthn_extract_assertion_components($payload);

    $clientDataJSON = remoteaccessor_base64url_decode((string) ($components['clientDataJSON'] ?? ''));
    $authenticatorData = remoteaccessor_base64url_decode((string) ($components['authenticatorData'] ?? ''));
    $signature = remoteaccessor_base64url_decode((string) ($components['signature'] ?? ''));
    if ($clientDataJSON === false || $authenticatorData === false || $signature === false) {
        throw new AuthException('Niepoprawne dane logowania.');
    }

    $rawPublicKey = (string) $account['credential']['public_key'];
    if (strpos($rawPublicKey, '-----BEGIN') !== 0 && $rawPublicKey !== '' && isset($rawPublicKey[0]) && $rawPublicKey[0] === "\x30") {
        $rawPublicKey = remoteaccessor_webauthn_format_public_key_pem($rawPublicKey);
    }

    $normalizedKey = remoteaccessor_webauthn_normalize_public_key($rawPublicKey);
    $keyResource = openssl_pkey_get_public($normalizedKey);
    if ($keyResource === false) {
        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }
        $opensslMessage = $errors === [] ? 'unknown error' : implode('; ', $errors);
        error_log('Błąd wczytania klucza publicznego: ' . $opensslMessage);
        throw new AuthException('Weryfikacja logowania nie powiodła się: niepoprawny format klucza publicznego.');
    }

    if (function_exists('openssl_pkey_free')) {
        openssl_pkey_free($keyResource);
    } elseif (function_exists('openssl_free_key')) {
        openssl_free_key($keyResource);
    }

    try {
        $result = remoteaccessor_webauthn_verify_assertion(
            $rpId,
            $expectedOrigin,
            $challenge,
            $clientDataJSON,
            $authenticatorData,
            $signature,
            $normalizedKey,
            isset($account['credential']['sign_count']) ? (int) $account['credential']['sign_count'] : null
        );
    } catch (WebAuthnException $exception) {
        error_log(
            'WebAuthnException: ' . $exception->getMessage()
            . ' | PublicKeyPEM: ' . substr($normalizedKey, 0, 50) . '...'
            . ' | Signature (base64): ' . substr(base64_encode($signature), 0, 50) . '...'
        );
        throw new AuthException('Weryfikacja logowania nie powiodła się: ' . $exception->getMessage());
    }

    if (isset($account['credential']['id'])) {
        $credentialIdInt = (int) $account['credential']['id'];
        auth_update_webauthn_counter($pdo, $credentialIdInt, $result['signCount']);

        $transports = auth_encode_webauthn_transports($components['transports'] ?? null);
        if ($transports !== null) {
            auth_update_webauthn_transports($pdo, $credentialIdInt, $transports);
        }
    }

    unset($_SESSION['webauthn_challenge'], $_SESSION['webauthn_expected_origin'], $_SESSION['webauthn_expected_rp']);
}

function auth_webauthn_extract_assertion_components(array $payload): array
{
    $response = [];
    if (isset($payload['response']) && is_array($payload['response'])) {
        $response = $payload['response'];
    }

    $clientDataJSON = $payload['clientDataJSON'] ?? ($response['clientDataJSON'] ?? null);
    $authenticatorData = $payload['authenticatorData'] ?? ($response['authenticatorData'] ?? null);
    $signature = $payload['signature'] ?? ($response['signature'] ?? null);
    $userHandle = $payload['userHandle'] ?? ($response['userHandle'] ?? null);
    $transports = $payload['transports'] ?? ($response['transports'] ?? null);

    return [
        'clientDataJSON' => $clientDataJSON,
        'authenticatorData' => $authenticatorData,
        'signature' => $signature,
        'userHandle' => $userHandle,
        'transports' => $transports,
    ];
}

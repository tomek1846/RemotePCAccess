<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/roles.php';

const ACCOUNT_PROFILE_VERIFIED_AT = 'account_profile_verified_at';
const ACCOUNT_PROFILE_RECOVERY_SESSION = 'account_profile_recovery_codes';

function account_profile_ensure_schema(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $columns = [
        'first_name' => "ALTER TABLE accounts ADD COLUMN first_name VARCHAR(120) NULL AFTER nickname",
        'last_name' => "ALTER TABLE accounts ADD COLUMN last_name VARCHAR(120) NULL AFTER first_name",
        'discord_handle' => "ALTER TABLE accounts ADD COLUMN discord_handle VARCHAR(120) NULL AFTER last_name",
        'website_url' => "ALTER TABLE accounts ADD COLUMN website_url VARCHAR(255) NULL AFTER discord_handle",
        'bio' => "ALTER TABLE accounts ADD COLUMN bio TEXT NULL AFTER website_url",
        'avatar_path' => "ALTER TABLE accounts ADD COLUMN avatar_path VARCHAR(255) NULL AFTER bio",
        'banner_path' => "ALTER TABLE accounts ADD COLUMN banner_path VARCHAR(255) NULL AFTER avatar_path",
        'email_verified_at' => "ALTER TABLE accounts ADD COLUMN email_verified_at DATETIME NULL AFTER email",
        'two_factor_secret' => "ALTER TABLE accounts ADD COLUMN two_factor_secret VARCHAR(128) NULL AFTER avatar_path",
        'two_factor_enabled' => "ALTER TABLE accounts ADD COLUMN two_factor_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER two_factor_secret",
        'two_factor_confirmed_at' => "ALTER TABLE accounts ADD COLUMN two_factor_confirmed_at DATETIME NULL AFTER two_factor_enabled",
        'two_factor_recovery_json' => "ALTER TABLE accounts ADD COLUMN two_factor_recovery_json LONGTEXT NULL AFTER two_factor_confirmed_at",
        'two_factor_last_regenerated_at' => "ALTER TABLE accounts ADD COLUMN two_factor_last_regenerated_at DATETIME NULL AFTER two_factor_recovery_json",
    ];

    foreach ($columns as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Throwable $exception) {
            /* Column probably exists already. */
        }
    }

    try {
        auth_ensure_login_code_schema($pdo);
    } catch (Throwable $exception) {
        /* Ignore schema preparation issues. */
    }

    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS account_audit_logs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                account_id BIGINT UNSIGNED NOT NULL,
                action VARCHAR(64) NOT NULL,
                details_json LONGTEXT NULL,
                ip_address VARCHAR(45) NULL,
                user_agent VARCHAR(512) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_account_audit_logs_account (account_id),
                INDEX idx_account_audit_logs_created (created_at),
                CONSTRAINT fk_account_audit_logs_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
    } catch (Throwable $exception) {
        /* Table might not support foreign keys or charset, ignore errors. */
    }

    try {
        $pdo->exec("ALTER TABLE account_webauthn_credentials ADD COLUMN name VARCHAR(191) NULL AFTER transports");
    } catch (Throwable $exception) {
        /* Column likely exists. */
    }

    $ensured = true;
}

function account_profile_fetch_account(PDO $pdo, int $accountId): ?array
{
    account_profile_ensure_schema($pdo);
    auth_ensure_block_columns($pdo);

    $stmt = $pdo->prepare('SELECT id, user_id, nickname, email, email_verified_at, password_hash, access_code_hash, is_admin, created_at, updated_at,
        first_name, last_name, discord_handle, website_url, bio, avatar_path, banner_path,
        two_factor_secret, two_factor_enabled, two_factor_confirmed_at, two_factor_recovery_json, two_factor_last_regenerated_at,
        blocked_at, blocked_until, blocked_reason, blocked_by, blocked_type, blocked_by_public, is_blocked,
        FristloginIP, LastloginIP
        FROM accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    $row['user_id'] = auth_assign_user_id($pdo, $accountId, $row['user_id'] ?? null);

    $row['is_admin'] = !empty($row['is_admin']);
    $row['email'] = $row['email'] ?: null;
    $row['email_verified_at'] = $row['email_verified_at'] ?: null;
    $row['password_hash'] = $row['password_hash'] ?: null;
    $row['avatar_path'] = $row['avatar_path'] ?: null;
    $row['first_name'] = $row['first_name'] ?: null;
    $row['last_name'] = $row['last_name'] ?: null;
    $row['discord_handle'] = $row['discord_handle'] ?: null;
    $row['website_url'] = $row['website_url'] ?: null;
    $row['bio'] = $row['bio'] ?: null;
    $row['banner_path'] = $row['banner_path'] ?: null;
    $row['two_factor_secret'] = $row['two_factor_secret'] ?: null;
    $row['two_factor_enabled'] = !empty($row['two_factor_enabled']);
    $row['two_factor_confirmed_at'] = $row['two_factor_confirmed_at'] ?: null;
    $row['two_factor_recovery_json'] = $row['two_factor_recovery_json'] ?: null;
    $row['two_factor_last_regenerated_at'] = $row['two_factor_last_regenerated_at'] ?: null;
    $row['blocked_at'] = $row['blocked_at'] ?: null;
    $row['blocked_until'] = $row['blocked_until'] ?: null;
    $row['blocked_reason'] = $row['blocked_reason'] ?: null;
    $row['blocked_by'] = $row['blocked_by'] ?: null;
    $row['blocked_type'] = $row['blocked_type'] ?: null;
    $row['blocked_by_public'] = array_key_exists('blocked_by_public', $row)
        ? !empty($row['blocked_by_public'])
        : true;
    $row['is_blocked'] = !empty($row['is_blocked']);
    $row['FristloginIP'] = $row['FristloginIP'] ?: null;
    $row['LastloginIP'] = $row['LastloginIP'] ?: null;

    if ($row['two_factor_recovery_json']) {
        try {
            $decoded = json_decode($row['two_factor_recovery_json'], true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            $decoded = [];
        }
        $row['two_factor_recovery_codes'] = is_array($decoded) ? $decoded : [];
    } else {
        $row['two_factor_recovery_codes'] = [];
    }

    try {
        roles_ensure_schema($pdo);
        $row['roles'] = roles_fetch_account_roles($pdo, (int) $row['id']);
    } catch (Throwable $exception) {
        $row['roles'] = [];
    }

    return $row;
}

function account_profile_avatar_url(array $account, bool $cacheBust = true): ?string
{
    $path = (string) ($account['avatar_path'] ?? '');
    if ($path === '') {
        return null;
    }

    $fullPath = __DIR__ . '/../storage/' . $path;
    if (!is_file($fullPath)) {
        return null;
    }

    $query = [];
    if (!empty($account['id'])) {
        $query['account_id'] = (int) $account['id'];
    }

    if ($cacheBust) {
        $modifiedAt = @filemtime($fullPath);
        if ($modifiedAt) {
            $query['v'] = (string) $modifiedAt;
        }
    }

    $queryString = $query ? ('?' . http_build_query($query)) : '';

    return remoteaccessor_url('Profile/avatar.php' . $queryString);
}

function account_profile_banner_url(array $account, bool $cacheBust = true): ?string
{
    $path = (string) ($account['banner_path'] ?? '');
    if ($path === '') {
        return null;
    }

    $fullPath = __DIR__ . '/../storage/' . $path;
    if (!is_file($fullPath)) {
        return null;
    }

    $query = [];
    if (!empty($account['id'])) {
        $query['account_id'] = (int) $account['id'];
    }

    if ($cacheBust) {
        $modifiedAt = @filemtime($fullPath);
        if ($modifiedAt) {
            $query['v'] = (string) $modifiedAt;
        }
    }

    $queryString = $query ? ('?' . http_build_query($query)) : '';

    return remoteaccessor_url('Profile/banner.php' . $queryString);
}

function account_profile_normalize_monitors($monitors): array
{
    if (is_string($monitors)) {
        try {
            $decoded = json_decode($monitors, true, 512, JSON_THROW_ON_ERROR);
            $monitors = is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            $monitors = [];
        }
    }

    if (!is_array($monitors)) {
        return [];
    }

    $normalized = [];
    foreach ($monitors as $monitor) {
        if (is_array($monitor)) {
            $label = trim((string) ($monitor['label'] ?? $monitor['name'] ?? ''));
            if ($label === '') {
                continue;
            }

            $entry = ['label' => $label];
            if (!empty($monitor['resolution'])) {
                $entry['resolution'] = trim((string) $monitor['resolution']);
            }
            if (!empty($monitor['size'])) {
                $entry['size'] = trim((string) $monitor['size']);
            }

            $normalized[] = $entry;
            continue;
        }

        if (is_string($monitor)) {
            $label = trim($monitor);
            if ($label !== '') {
                $normalized[] = ['label' => $label];
            }
        }
    }

    return $normalized;
}

function account_profile_fetch_computers(PDO $pdo, int $accountId): array
{
    $sql = <<<SQL
        SELECT
            a.id,
            a.application_id,
            a.computer_name,
            a.hostname,
            a.created_at,
            hw.cpu_model,
            hw.ram_mb,
            hw.monitor_count,
            hw.monitors
        FROM account_agent_access aaa
        JOIN agents a ON a.id = aaa.agent_id
        LEFT JOIN agent_hardware hw ON hw.agent_id = a.id
        WHERE aaa.account_id = :account
        ORDER BY a.computer_name, a.application_id
    SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':account' => $accountId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($rows as &$row) {
        $row['application_id'] = (string) ($row['application_id'] ?? '');
        $row['computer_name'] = $row['computer_name'] ?: null;
        $row['hostname'] = $row['hostname'] ?: null;
        $row['cpu_model'] = $row['cpu_model'] ?: null;
        $row['created_at'] = $row['created_at'] ?: null;

        if (isset($row['ram_mb']) && $row['ram_mb'] !== null && $row['ram_mb'] !== '') {
            $row['ram_mb'] = (float) $row['ram_mb'];
        } else {
            $row['ram_mb'] = null;
        }

        if (isset($row['monitor_count']) && $row['monitor_count'] !== null && $row['monitor_count'] !== '') {
            $row['monitor_count'] = (int) $row['monitor_count'];
        } else {
            $row['monitor_count'] = null;
        }

        $row['monitors'] = account_profile_normalize_monitors($row['monitors'] ?? []);
        if ($row['monitor_count'] === null && $row['monitors']) {
            $row['monitor_count'] = count($row['monitors']);
        }
    }
    unset($row);

    return $rows;
}

function account_profile_webauthn_credentials(PDO $pdo, int $accountId): array
{
    account_profile_ensure_schema($pdo);

    $stmt = $pdo->prepare('SELECT id, name, sign_count, transports, created_at FROM account_webauthn_credentials WHERE account_id = :id ORDER BY id ASC');
    $stmt->execute([':id' => $accountId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['sign_count'] = isset($row['sign_count']) ? (int) $row['sign_count'] : null;
        $row['name'] = $row['name'] ?: null;
        $row['created_at'] = $row['created_at'] ?: null;
        if (!empty($row['transports'])) {
            $decoded = json_decode($row['transports'], true);
            $row['transports'] = is_array($decoded) ? $decoded : [];
        } else {
            $row['transports'] = [];
        }
    }
    unset($row);

    return $rows;
}

function account_profile_log(PDO $pdo, int $accountId, string $action, array $details = []): void
{
    account_profile_ensure_schema($pdo);

    $payload = null;
    if ($details) {
        try {
            $payload = json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $exception) {
            $payload = null;
        }
    }

    $stmt = $pdo->prepare('INSERT INTO account_audit_logs (account_id, action, details_json, ip_address, user_agent) VALUES (:account_id, :action, :details, :ip, :agent)');
    $stmt->execute([
        ':account_id' => $accountId,
        ':action' => substr($action, 0, 64),
        ':details' => $payload,
        ':ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ':agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512),
    ]);
}

function account_profile_mark_verified(): void
{
    auth_start_session();
    $_SESSION[ACCOUNT_PROFILE_VERIFIED_AT] = time();
}

function account_profile_clear_verification(): void
{
    auth_start_session();
    unset($_SESSION[ACCOUNT_PROFILE_VERIFIED_AT]);
}

function account_profile_verification_remaining(int $maxAge = 600): int
{
    auth_start_session();
    $value = $_SESSION[ACCOUNT_PROFILE_VERIFIED_AT] ?? null;
    if (!is_int($value)) {
        return 0;
    }

    $elapsed = time() - $value;
    if ($elapsed >= $maxAge) {
        return 0;
    }

    return $maxAge - $elapsed;
}

function account_profile_recently_verified(int $maxAge = 600): bool
{
    return account_profile_verification_remaining($maxAge) > 0;
}

function account_profile_verify_password(PDO $pdo, array $account, string $password): bool
{
    $hash = (string) ($account['password_hash'] ?? '');
    if ($hash === '') {
        return false;
    }

    if (!password_verify($password, $hash)) {
        return false;
    }

    if (password_needs_rehash($hash, PASSWORD_ARGON2ID)) {
        $newHash = password_hash($password, PASSWORD_ARGON2ID);
        if ($newHash !== false) {
            $update = $pdo->prepare('UPDATE accounts SET password_hash = :hash WHERE id = :id');
            $update->execute([
                ':hash' => $newHash,
                ':id' => (int) $account['id'],
            ]);
        }
    }

    account_profile_mark_verified();

    return true;
}

function account_profile_require_verification(PDO $pdo, array $account, ?string $passwordInput = null, int $maxAge = 600): void
{
    $passwordInput = $passwordInput !== null ? trim($passwordInput) : '';
    if ($passwordInput !== '') {
        if (!account_profile_verify_password($pdo, $account, $passwordInput)) {
            throw new AuthException('Nieprawidłowe hasło. Spróbuj ponownie.');
        }
        return;
    }

    if (account_profile_recently_verified($maxAge)) {
        return;
    }

    throw new AuthException('Potwierdź swoją tożsamość hasłem lub PassKey Login.');
}

function account_profile_store_recovery_codes(array $codes): string
{
    if (!$codes) {
        return '';
    }

    $hashes = [];
    foreach ($codes as $code) {
        $hashes[] = password_hash($code, PASSWORD_DEFAULT);
    }

    return json_encode($hashes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function account_profile_validate_website(?string $url): ?string
{
    if ($url === null) {
        return null;
    }

    $url = trim($url);
    if ($url === '') {
        return null;
    }

    if (!preg_match('~^https?://~i', $url)) {
        $url = 'https://' . $url;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        throw new AuthException('Podaj prawidłowy adres strony internetowej.');
    }

    return $url;
}

function account_profile_normalize_discord(?string $value): ?string
{
    if ($value === null) {
        return null;
    }

    $value = trim($value);
    if ($value === '') {
        return null;
    }

    if (strlen($value) > 120) {
        throw new AuthException('Nazwa Discord jest zbyt długa.');
    }

    return $value;
}

function account_profile_save_avatar(PDO $pdo, array $account, array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new AuthException('Nie udało się przesłać pliku.');
    }

    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new AuthException('Plik avatara jest zbyt duży. Maksymalny rozmiar to 5 MB.');
    }

    $tmpName = $file['tmp_name'] ?? null;
    if (!is_string($tmpName) || $tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new AuthException('Niepoprawny plik avatara.');
    }

    $imageInfo = @getimagesize($tmpName);
    if ($imageInfo === false || empty($imageInfo['mime'])) {
        throw new AuthException('Przesłany plik nie jest prawidłowym obrazem.');
    }

    $mime = $imageInfo['mime'];
    $extension = match ($mime) {
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        default => throw new AuthException('Dozwolone formaty avatara to PNG, JPG lub WebP.'),
    };

    $directory = __DIR__ . '/../storage/avatars/' . (int) $account['id'];
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new AuthException('Nie udało się utworzyć katalogu na avatary.');
    }

    $filename = 'avatar_' . bin2hex(random_bytes(6)) . '.' . $extension;
    $destination = $directory . '/' . $filename;
    if (!move_uploaded_file($tmpName, $destination)) {
        throw new AuthException('Nie udało się zapisać avatara.');
    }
    chmod($destination, 0600);

    $relative = 'avatars/' . (int) $account['id'] . '/' . $filename;

    $stmt = $pdo->prepare('UPDATE accounts SET avatar_path = :path WHERE id = :id');
    $stmt->execute([
        ':path' => $relative,
        ':id' => (int) $account['id'],
    ]);

    account_profile_log($pdo, (int) $account['id'], 'avatar.updated', [
        'file' => $relative,
        'mime' => $mime,
        'size' => (int) $file['size'],
    ]);

    return $relative;
}

function account_profile_save_banner(PDO $pdo, array $account, array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new AuthException('Nie udało się przesłać pliku baneru.');
    }

    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new AuthException('Plik baneru jest zbyt duży. Maksymalny rozmiar to 5 MB.');
    }

    $tmpName = $file['tmp_name'] ?? null;
    if (!is_string($tmpName) || $tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new AuthException('Niepoprawny plik baneru.');
    }

    $imageInfo = @getimagesize($tmpName);
    if ($imageInfo === false || empty($imageInfo['mime'])) {
        throw new AuthException('Przesłany plik nie jest prawidłowym obrazem.');
    }

    $width = (int) ($imageInfo[0] ?? 0);
    $height = (int) ($imageInfo[1] ?? 0);
    if ($width < 600 || $height < 200) {
        throw new AuthException('Baner musi mieć co najmniej 600×200 pikseli.');
    }
    if ($width > 5000 || $height > 3000) {
        throw new AuthException('Baner ma zbyt duże wymiary. Maksymalnie 5000×3000 pikseli.');
    }

    $mime = $imageInfo['mime'];
    $extension = match ($mime) {
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        default => throw new AuthException('Dozwolone formaty baneru to PNG, JPG lub WebP.'),
    };

    $directory = __DIR__ . '/../storage/banners/' . (int) $account['id'];
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new AuthException('Nie udało się utworzyć katalogu na banery.');
    }

    $filename = 'banner_' . bin2hex(random_bytes(6)) . '.' . $extension;
    $destination = $directory . '/' . $filename;
    if (!move_uploaded_file($tmpName, $destination)) {
        throw new AuthException('Nie udało się zapisać baneru.');
    }
    chmod($destination, 0600);

    $relative = 'banners/' . (int) $account['id'] . '/' . $filename;
    $destinationReal = realpath($destination) ?: $destination;

    $stmt = $pdo->prepare('UPDATE accounts SET banner_path = :path WHERE id = :id');
    $stmt->execute([
        ':path' => $relative,
        ':id' => (int) $account['id'],
    ]);

    if (!empty($account['banner_path'])) {
        $previous = __DIR__ . '/../storage/' . $account['banner_path'];
        if (is_file($previous)) {
            $previousReal = realpath($previous) ?: $previous;
            if ($previousReal !== $destinationReal) {
                @unlink($previous);
            }
        }
    }

    account_profile_log($pdo, (int) $account['id'], 'banner.updated', [
        'file' => $relative,
        'mime' => $mime,
        'size' => (int) $file['size'],
        'width' => $width,
        'height' => $height,
    ]);

    return $relative;
}

function account_profile_remove_banner(PDO $pdo, array $account): void
{
    $path = $account['banner_path'] ?? null;
    if ($path) {
        $full = __DIR__ . '/../storage/' . $path;
        if (is_file($full)) {
            @unlink($full);
        }
    }

    $stmt = $pdo->prepare('UPDATE accounts SET banner_path = NULL WHERE id = :id');
    $stmt->execute([':id' => (int) $account['id']]);

    account_profile_log($pdo, (int) $account['id'], 'banner.removed');
}

function account_profile_remove_avatar(PDO $pdo, array $account): void
{
    $path = $account['avatar_path'] ?? null;
    if ($path) {
        $full = __DIR__ . '/../storage/' . $path;
        if (is_file($full)) {
            @unlink($full);
        }
    }

    $stmt = $pdo->prepare('UPDATE accounts SET avatar_path = NULL WHERE id = :id');
    $stmt->execute([':id' => (int) $account['id']]);

    account_profile_log($pdo, (int) $account['id'], 'avatar.removed');
}

function account_profile_revoke_agent(PDO $pdo, int $accountId, string $applicationId): bool
{
    $applicationId = trim($applicationId);
    if ($applicationId === '') {
        return false;
    }

    $stmt = $pdo->prepare('SELECT id FROM agents WHERE application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $agentId = $stmt->fetchColumn();
    if (!$agentId) {
        return false;
    }

    $delete = $pdo->prepare('DELETE FROM account_agent_access WHERE account_id = :account AND agent_id = :agent');
    $delete->execute([
        ':account' => $accountId,
        ':agent' => (int) $agentId,
    ]);

    return $delete->rowCount() > 0;
}

function account_profile_has_password(array $account): bool
{
    return !empty($account['password_hash']);
}

function account_profile_has_webauthn(PDO $pdo, int $accountId): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM account_webauthn_credentials WHERE account_id = :id');
    $stmt->execute([':id' => $accountId]);

    return (int) $stmt->fetchColumn() > 0;
}

function account_profile_set_password(PDO $pdo, int $accountId, string $password): void
{
    if (strlen($password) < 8) {
        throw new AuthException('Hasło musi mieć co najmniej 8 znaków.');
    }

    $hash = password_hash($password, PASSWORD_ARGON2ID);
    if ($hash === false) {
        throw new AuthException('Nie udało się zapisać hasła.');
    }

    $stmt = $pdo->prepare('UPDATE accounts SET password_hash = :hash WHERE id = :id');
    $stmt->execute([
        ':hash' => $hash,
        ':id' => $accountId,
    ]);
}

function account_profile_disable_password(PDO $pdo, int $accountId): void
{
    $stmt = $pdo->prepare('UPDATE accounts SET password_hash = NULL WHERE id = :id');
    $stmt->execute([':id' => $accountId]);
}

function account_profile_cancel_totp(PDO $pdo, int $accountId): void
{
    $stmt = $pdo->prepare('UPDATE accounts SET two_factor_secret = NULL, two_factor_enabled = 0, two_factor_confirmed_at = NULL, two_factor_recovery_json = NULL, two_factor_last_regenerated_at = NULL WHERE id = :id');
    $stmt->execute([':id' => $accountId]);
}

function account_profile_store_recovery_session(array $codes, ?DateTimeInterface $generatedAt = null): void
{
    auth_start_session();

    $normalizedCodes = array_values(array_filter($codes, static fn ($code) => is_string($code) && $code !== ''));

    $_SESSION[ACCOUNT_PROFILE_RECOVERY_SESSION] = [
        'codes' => $normalizedCodes,
        'generated_at' => $generatedAt ? $generatedAt->format(DateTimeInterface::ATOM) : null,
    ];
}

function account_profile_take_recovery_session(): array
{
    auth_start_session();
    $sessionValue = $_SESSION[ACCOUNT_PROFILE_RECOVERY_SESSION] ?? null;
    unset($_SESSION[ACCOUNT_PROFILE_RECOVERY_SESSION]);

    $payload = [
        'codes' => [],
        'generated_at' => null,
    ];

    if (is_array($sessionValue)) {
        if (array_key_exists('codes', $sessionValue)) {
            $payload['codes'] = is_array($sessionValue['codes']) ? $sessionValue['codes'] : [];
            $timestamp = $sessionValue['generated_at'] ?? null;
        } else {
            $payload['codes'] = $sessionValue;
            $timestamp = null;
        }

        $payload['codes'] = array_values(array_filter($payload['codes'], static fn ($code) => is_string($code) && $code !== ''));

        if (is_string($timestamp) && $timestamp !== '') {
            try {
                $payload['generated_at'] = new DateTimeImmutable($timestamp);
            } catch (Throwable $exception) {
                $payload['generated_at'] = null;
            }
        }
    }

    return $payload;
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/utils.php';

const INSTALLER_TOKEN_TABLE = 'installer_login_tokens';
const INSTALLER_TOKEN_EXPIRY_SECONDS = 86400;

function installer_ensure_token_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $ensured = true;

    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS installer_login_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    username VARCHAR(255) NOT NULL,
    token VARCHAR(128) NOT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    has_two_factor TINYINT(1) NOT NULL DEFAULT 0,
    status TINYINT(1) NOT NULL DEFAULT 1,
    method VARCHAR(32) NOT NULL DEFAULT 'code',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY idx_installer_login_tokens_token (token),
    KEY idx_installer_login_tokens_account_id (account_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
SQL;

    try {
        $pdo->exec($sql);
    } catch (Throwable $exception) {
        // Table probably exists already.
    }
}

function installer_generate_login_token(): string
{
    return 'APP-LOGIN-' . strtoupper(bin2hex(random_bytes(16)));
}

function installer_resolve_username(array $account): string
{
    $nickname = trim((string) ($account['nickname'] ?? ''));
    if ($nickname !== '') {
        return str_replace(["\r", "\n"], ' ', $nickname);
    }

    $userId = trim((string) ($account['user_id'] ?? ''));
    if ($userId !== '') {
        return str_replace(["\r", "\n"], ' ', $userId);
    }

    $email = trim((string) ($account['email'] ?? ''));
    if ($email !== '') {
        return str_replace(["\r", "\n"], ' ', $email);
    }

    $id = (int) ($account['id'] ?? 0);

    return $id > 0 ? 'user-' . $id : 'installer-user';
}

function installer_issue_login_token(PDO $pdo, array $account, string $method): string
{
    installer_ensure_token_table($pdo);

    $token = installer_generate_login_token();
    $username = installer_resolve_username($account);
    $ipAddress = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : null;
    if ($ipAddress === '') {
        $ipAddress = null;
    }

    $hasTwoFactor = auth_account_requires_two_factor($account);

    $stmt = $pdo->prepare('INSERT INTO installer_login_tokens (account_id, username, token, ip_address, has_two_factor, status, method)
        VALUES (:account_id, :username, :token, :ip_address, :has_two_factor, 1, :method)');
    $stmt->execute([
        ':account_id' => (int) ($account['id'] ?? 0),
        ':username' => mb_substr($username, 0, 255),
        ':token' => $token,
        ':ip_address' => $ipAddress,
        ':has_two_factor' => $hasTwoFactor ? 1 : 0,
        ':method' => mb_substr($method, 0, 32),
    ]);

    return $token;
}

function installer_generate_two_factor_challenge(array $account): string
{
    $accountId = (int) ($account['id'] ?? 0);
    if ($accountId <= 0) {
        throw new AuthException('Nieprawidłowe konto użytkownika.');
    }

    $expires = time() + INSTALLER_TOKEN_EXPIRY_SECONDS;
    $nonce = bin2hex(random_bytes(16));
    $payload = $accountId . ':' . $expires . ':' . $nonce;
    $mac = hash_hmac('sha3-256', $payload, auth_secret_key());

    return remoteaccessor_base64url_encode($payload . ':' . $mac);
}

function installer_validate_two_factor_challenge(string $token): int
{
    $decoded = remoteaccessor_base64url_decode($token);
    if ($decoded === false || $decoded === '') {
        throw new AuthException('Token weryfikacyjny jest nieprawidłowy.');
    }

    $parts = explode(':', $decoded);
    if (count($parts) !== 4) {
        throw new AuthException('Token weryfikacyjny jest nieprawidłowy.');
    }

    [$accountIdRaw, $expiresRaw, $nonce, $mac] = $parts;
    if (!ctype_digit($accountIdRaw) || !ctype_digit($expiresRaw)) {
        throw new AuthException('Token weryfikacyjny jest nieprawidłowy.');
    }

    $payload = $accountIdRaw . ':' . $expiresRaw . ':' . $nonce;
    $expected = hash_hmac('sha3-256', $payload, auth_secret_key());
    if (!hash_equals($expected, $mac)) {
        throw new AuthException('Token weryfikacyjny jest nieprawidłowy.');
    }

    if ((int) $expiresRaw < time()) {
        throw new AuthException('Token weryfikacyjny wygasł.');
    }

    return (int) $accountIdRaw;
}

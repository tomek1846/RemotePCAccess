<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

const DASHBOARD_PREFERENCES_TABLE = 'account_dashboard_preferences';
const DASHBOARD_VIEW_MODE_KEY = 'view_mode';
const DASHBOARD_VIEW_MODES = ['list', 'preview'];

/**
 * Ensures that the dashboard preferences table exists.
 */
function dashboard_preferences_ensure_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $tableName = DASHBOARD_PREFERENCES_TABLE;
    $sql = sprintf(
        'CREATE TABLE IF NOT EXISTS `%s` (
            account_id BIGINT UNSIGNED NOT NULL,
            preference_key VARCHAR(100) NOT NULL,
            preference_value VARCHAR(255) NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (account_id, preference_key),
            KEY idx_dashboard_preferences_account (account_id),
            CONSTRAINT fk_dashboard_preferences_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        $tableName
    );

    $pdo->exec($sql);
    $ensured = true;
}

/**
 * Normalizes the preference key.
 */
function dashboard_preferences_normalize_key(string $key): string
{
    $normalized = trim($key);
    if ($normalized === '') {
        throw new InvalidArgumentException('Brak klucza preferencji.');
    }

    return strtolower($normalized);
}

/**
 * Persists a preference value for the given account.
 */
function dashboard_preferences_set(PDO $pdo, int $accountId, string $key, ?string $value): void
{
    if ($accountId <= 0) {
        throw new InvalidArgumentException('Nieprawidłowy identyfikator konta.');
    }

    $normalizedKey = dashboard_preferences_normalize_key($key);

    dashboard_preferences_ensure_table($pdo);

    $stmt = $pdo->prepare(sprintf(
        'INSERT INTO `%s` (account_id, preference_key, preference_value, updated_at)
            VALUES (:account, :key, :value, NOW())
            ON DUPLICATE KEY UPDATE preference_value = VALUES(preference_value), updated_at = NOW()',
        DASHBOARD_PREFERENCES_TABLE
    ));

    $stmt->execute([
        ':account' => $accountId,
        ':key' => $normalizedKey,
        ':value' => $value,
    ]);
}

/**
 * Reads a stored preference value for the given account.
 */
function dashboard_preferences_get(PDO $pdo, int $accountId, string $key, ?string $default = null): ?string
{
    if ($accountId <= 0) {
        return $default;
    }

    $normalizedKey = dashboard_preferences_normalize_key($key);
    dashboard_preferences_ensure_table($pdo);

    $stmt = $pdo->prepare(sprintf(
        'SELECT preference_value FROM `%s` WHERE account_id = :account AND preference_key = :key LIMIT 1',
        DASHBOARD_PREFERENCES_TABLE
    ));

    $stmt->execute([
        ':account' => $accountId,
        ':key' => $normalizedKey,
    ]);

    $value = $stmt->fetchColumn();
    if ($value === false || $value === null) {
        return $default;
    }

    return (string) $value;
}

/**
 * Returns the persisted dashboard view mode for the account.
 */
function dashboard_preferences_get_view_mode(PDO $pdo, int $accountId): string
{
    $stored = dashboard_preferences_get($pdo, $accountId, DASHBOARD_VIEW_MODE_KEY, 'list');
    $normalized = strtolower((string) $stored);

    return in_array($normalized, DASHBOARD_VIEW_MODES, true) ? $normalized : 'list';
}

/**
 * Stores the dashboard view mode for the account and returns the normalized value.
 */
function dashboard_preferences_set_view_mode(PDO $pdo, int $accountId, string $mode): string
{
    $normalized = strtolower(trim($mode));
    if (!in_array($normalized, DASHBOARD_VIEW_MODES, true)) {
        throw new InvalidArgumentException('Nieprawidłowy tryb widoku.');
    }

    dashboard_preferences_set($pdo, $accountId, DASHBOARD_VIEW_MODE_KEY, $normalized);

    return $normalized;
}

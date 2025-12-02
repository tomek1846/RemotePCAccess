<?php

declare(strict_types=1);

require_once __DIR__ . '/utils.php';

function computer_onboarding_add_column(PDO $pdo, string $definition): void
{
    try {
        $pdo->exec('ALTER TABLE computer_onboarding ADD COLUMN ' . $definition);
    } catch (Throwable $exception) {
        $code = $exception instanceof PDOException ? $exception->getCode() : null;
        $message = $exception->getMessage();
        if ($code !== '42S21' && !str_contains((string) $message, 'Duplicate column')) {
            throw $exception;
        }
    }
}

function computer_onboarding_ensure_schema(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS computer_onboarding (
            application_id VARCHAR(191) NOT NULL PRIMARY KEY,
            emergency_password_hash VARCHAR(255) NOT NULL,
            mode VARCHAR(32) NOT NULL,
            computer_name VARCHAR(191) DEFAULT NULL,
            category VARCHAR(191) DEFAULT NULL,
            icon_link VARCHAR(512) DEFAULT NULL,
            icon_path VARCHAR(512) DEFAULT NULL,
            configured_by BIGINT UNSIGNED DEFAULT NULL,
            configured_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_onboarding_account FOREIGN KEY (configured_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }

        $pdo->exec('CREATE TABLE IF NOT EXISTS computer_onboarding (
            application_id VARCHAR(191) NOT NULL PRIMARY KEY,
            emergency_password_hash VARCHAR(255) NOT NULL,
            mode VARCHAR(32) NOT NULL,
            computer_name VARCHAR(191) DEFAULT NULL,
            category VARCHAR(191) DEFAULT NULL,
            icon_link VARCHAR(512) DEFAULT NULL,
            icon_path VARCHAR(512) DEFAULT NULL,
            configured_by BIGINT UNSIGNED DEFAULT NULL,
            configured_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_onboarding_account FOREIGN KEY (configured_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    computer_onboarding_add_column($pdo, 'category VARCHAR(191) DEFAULT NULL');
    computer_onboarding_add_column($pdo, 'icon_link VARCHAR(512) DEFAULT NULL');
    computer_onboarding_add_column($pdo, 'icon_path VARCHAR(512) DEFAULT NULL');
    computer_onboarding_add_column($pdo, 'configured_by BIGINT UNSIGNED DEFAULT NULL');

    $ensured = true;
}

function computer_onboarding_is_configured(PDO $pdo, string $applicationId): bool
{
    computer_onboarding_ensure_schema($pdo);

    $stmt = $pdo->prepare('SELECT 1 FROM computer_onboarding WHERE application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);

    return (bool) $stmt->fetchColumn();
}

function computer_onboarding_fetch(PDO $pdo, string $applicationId): ?array
{
    computer_onboarding_ensure_schema($pdo);

    $stmt = $pdo->prepare('SELECT * FROM computer_onboarding WHERE application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    return $row ? normalize_array_keys_lower($row) : null;
}

function computer_onboarding_store(
    PDO $pdo,
    string $applicationId,
    string $password,
    string $mode,
    ?string $computerName,
    ?string $category,
    ?string $iconLink,
    ?string $iconPath,
    ?int $accountId
): void {
    computer_onboarding_ensure_schema($pdo);

    $normalizedMode = strtolower(trim($mode));
    if (!in_array($normalizedMode, ['cichy', 'normalny'], true)) {
        $normalizedMode = 'normalny';
    }

    $password = trim($password);
    if ($password === '') {
        throw new InvalidArgumentException('Wymagane jest hasło awaryjne.');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($hash === false) {
        throw new RuntimeException('Nie udało się zhashować hasła.');
    }

    $stmt = $pdo->prepare('INSERT INTO computer_onboarding
        (application_id, emergency_password_hash, mode, computer_name, category, icon_link, icon_path, configured_by, configured_at)
        VALUES (:app, :hash, :mode, :name, :category, :icon_link, :icon_path, :by, NOW())');

    $stmt->execute([
        ':app' => $applicationId,
        ':hash' => $hash,
        ':mode' => $normalizedMode,
        ':name' => $computerName !== '' ? $computerName : null,
        ':category' => $category !== '' ? $category : null,
        ':icon_link' => $iconLink !== '' ? $iconLink : null,
        ':icon_path' => $iconPath !== '' ? $iconPath : null,
        ':by' => $accountId,
    ]);
}

function computer_onboarding_verify_password(PDO $pdo, string $applicationId, string $password): bool
{
    $record = computer_onboarding_fetch($pdo, $applicationId);
    if (!$record) {
        return false;
    }

    $hash = $record['emergency_password_hash'] ?? '';
    if (!is_string($hash) || $hash === '') {
        return false;
    }

    return password_verify($password, $hash);
}

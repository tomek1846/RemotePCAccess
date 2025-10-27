<?php

declare(strict_types=1);

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';

function agent_updates_storage_dir(): string
{
    return __DIR__ . '/../storage/agent_updates';
}

function ensure_agent_updates_storage(): void
{
    $directory = agent_updates_storage_dir();
    if (!is_dir($directory)) {
        @mkdir($directory, 0775, true);
    }
}

function ensure_agent_updates_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $sql = <<<'SQL'
        CREATE TABLE IF NOT EXISTS agent_updates (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            version VARCHAR(190) NOT NULL,
            release_date DATETIME NOT NULL,
            changelog LONGTEXT NOT NULL,
            file_path VARCHAR(255) NOT NULL,
            file_name VARCHAR(255) DEFAULT NULL,
            file_size BIGINT UNSIGNED DEFAULT NULL,
            is_current TINYINT(1) NOT NULL DEFAULT 0,
            is_recommended TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_agent_updates_version (version)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL;

    $pdo->exec($sql);
    $ensured = true;
}

function agent_updates_fetch_all(PDO $pdo): array
{
    ensure_agent_updates_table($pdo);
    $stmt = $pdo->query('SELECT * FROM agent_updates ORDER BY release_date DESC, id DESC');
    $records = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($records as &$record) {
        $record = agent_updates_normalize_row($record);
    }

    return $records;
}

function agent_updates_current(PDO $pdo): ?array
{
    ensure_agent_updates_table($pdo);
    $stmt = $pdo->query('SELECT * FROM agent_updates WHERE is_current = 1 ORDER BY release_date DESC, id DESC LIMIT 1');
    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    if (!$row) {
        $stmt = $pdo->query('SELECT * FROM agent_updates ORDER BY release_date DESC, id DESC LIMIT 1');
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    }
    if (!$row) {
        return null;
    }

    return agent_updates_normalize_row($row);
}

function agent_updates_normalize_row(array $row): array
{
    $row['id'] = (int) ($row['id'] ?? 0);
    $row['version'] = (string) ($row['version'] ?? '');
    $row['release_date'] = (string) ($row['release_date'] ?? '');
    $row['changelog'] = (string) ($row['changelog'] ?? '');
    $row['file_path'] = (string) ($row['file_path'] ?? '');
    $row['file_name'] = $row['file_name'] !== null ? (string) $row['file_name'] : null;
    $row['file_size'] = isset($row['file_size']) ? (int) $row['file_size'] : null;
    $row['is_current'] = !empty($row['is_current']);
    $row['is_recommended'] = !empty($row['is_recommended']);
    $row['created_at'] = (string) ($row['created_at'] ?? '');
    $row['updated_at'] = (string) ($row['updated_at'] ?? '');

    return $row;
}

function agent_updates_set_current(PDO $pdo, int $id): void
{
    ensure_agent_updates_table($pdo);
    $pdo->beginTransaction();
    try {
        $reset = $pdo->prepare('UPDATE agent_updates SET is_current = 0 WHERE is_current = 1');
        $reset->execute();
        $set = $pdo->prepare('UPDATE agent_updates SET is_current = 1, updated_at = NOW() WHERE id = :id');
        $set->execute([':id' => $id]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function agent_updates_set_recommended(PDO $pdo, int $id, bool $recommended): void
{
    ensure_agent_updates_table($pdo);
    $stmt = $pdo->prepare('UPDATE agent_updates SET is_recommended = :recommended, updated_at = NOW() WHERE id = :id');
    $stmt->execute([
        ':recommended' => $recommended ? 1 : 0,
        ':id' => $id,
    ]);
}

function agent_updates_delete(PDO $pdo, int $id): void
{
    ensure_agent_updates_table($pdo);
    $stmt = $pdo->prepare('SELECT file_path FROM agent_updates WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $filePath = (string) $row['file_path'];
        if ($filePath !== '' && is_file($filePath)) {
            @unlink($filePath);
        }
    }
    $delete = $pdo->prepare('DELETE FROM agent_updates WHERE id = :id');
    $delete->execute([':id' => $id]);
}

function agent_updates_create(PDO $pdo,
    string $version,
    DateTimeInterface $releaseDate,
    string $changelog,
    string $storedPath,
    ?string $originalName,
    ?int $fileSize,
    bool $isRecommended
): array {
    ensure_agent_updates_table($pdo);

    $pdo->beginTransaction();
    try {
        $reset = $pdo->prepare('UPDATE agent_updates SET is_current = 0 WHERE is_current = 1');
        $reset->execute();

        $insert = $pdo->prepare(
            'INSERT INTO agent_updates (version, release_date, changelog, file_path, file_name, file_size, is_current, is_recommended, created_at, updated_at) '
            . 'VALUES (:version, :release_date, :changelog, :file_path, :file_name, :file_size, 1, :is_recommended, NOW(), NOW())'
        );
        $insert->execute([
            ':version' => $version,
            ':release_date' => $releaseDate->format('Y-m-d H:i:s'),
            ':changelog' => $changelog,
            ':file_path' => $storedPath,
            ':file_name' => $originalName,
            ':file_size' => $fileSize,
            ':is_recommended' => $isRecommended ? 1 : 0,
        ]);

        $id = (int) $pdo->lastInsertId();
        $pdo->commit();

        $stmt = $pdo->prepare('SELECT * FROM agent_updates WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return agent_updates_normalize_row($row);
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function agent_updates_find(PDO $pdo, int $id): ?array
{
    ensure_agent_updates_table($pdo);
    $stmt = $pdo->prepare('SELECT * FROM agent_updates WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    return agent_updates_normalize_row($row);
}

function agent_updates_prepare_display_release(string $releaseDate, ?string $timezone = null): string
{
    if ($releaseDate === '') {
        return 'Brak danych';
    }
    try {
        $dt = new DateTimeImmutable($releaseDate, new DateTimeZone('UTC'));
    } catch (Throwable $exception) {
        try {
            $dt = new DateTimeImmutable($releaseDate);
        } catch (Throwable $ignored) {
            return $releaseDate;
        }
    }
    if ($timezone) {
        try {
            $tz = new DateTimeZone($timezone);
            $dt = $dt->setTimezone($tz);
        } catch (Throwable $exception) {
            // ignore timezone errors
        }
    }
    return $dt->format('d.m.Y H:i');
}

function agent_updates_relative_url(array $update): ?string
{
    $path = $update['file_path'] ?? '';
    if ($path === '') {
        return null;
    }
    $storageDir = realpath(agent_updates_storage_dir());
    $absolute = realpath($path) ?: $path;
    if ($storageDir && strpos($absolute, $storageDir) === 0) {
        $relative = substr($absolute, strlen($storageDir));
        $relative = ltrim(str_replace("\\", '/', $relative), '/');
        return $relative;
    }
    return null;
}

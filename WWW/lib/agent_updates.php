<?php

declare(strict_types=1);

function agent_updates_storage_dir(): string
{
    return __DIR__ . '/../storage/agent_updates';
}

function agent_updates_storage_relative(string $basename): string
{
    return 'agent_updates/' . ltrim($basename, '/');
}

function agent_updates_storage_path(?string $relativePath): ?string
{
    if ($relativePath === null || $relativePath === '') {
        return null;
    }

    $relative = str_replace(['\\', '..'], ['/', ''], $relativePath);
    $base = agent_updates_storage_dir();
    return rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
}

function agent_updates_ensure_schema(PDO $pdo): void
{
    static $initialized = false;

    if ($initialized) {
        return;
    }

    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $sql = <<<SQL
            CREATE TABLE IF NOT EXISTS agent_updates (
                id INT AUTO_INCREMENT PRIMARY KEY,
                version VARCHAR(191) NOT NULL,
                changelog LONGTEXT NULL,
                archive_path VARCHAR(255) NULL,
                released_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                is_recommended TINYINT(1) NOT NULL DEFAULT 0,
                is_current TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
        SQL;
    } else {
        $sql = <<<SQL
            CREATE TABLE IF NOT EXISTS agent_updates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                version TEXT NOT NULL,
                changelog TEXT NULL,
                archive_path TEXT NULL,
                released_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                is_recommended INTEGER NOT NULL DEFAULT 0,
                is_current INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        SQL;
    }

    $pdo->exec($sql);
    $initialized = true;
}

function agent_updates_split_changelog(?string $text): array
{
    if ($text === null || trim($text) === '') {
        return [];
    }

    $lines = preg_split('/\r?\n/', $text) ?: [];
    $result = [];
    foreach ($lines as $line) {
        $normalized = trim($line);
        if ($normalized !== '') {
            $result[] = mb_substr($normalized, 0, 500);
        }
    }

    return $result;
}

function agent_updates_normalize_row(array $row): array
{
    $row['id'] = isset($row['id']) ? (int) $row['id'] : null;
    $row['version'] = trim((string) ($row['version'] ?? '')) ?: null;
    $row['changelog'] = $row['changelog'] ?? null;
    $row['changelog_lines'] = agent_updates_split_changelog($row['changelog']);
    $row['archive_path'] = $row['archive_path'] ?? null;
    $row['released_at'] = $row['released_at'] ?? null;
    $row['is_recommended'] = !empty($row['is_recommended']);
    $row['is_current'] = !empty($row['is_current']);
    $row['created_at'] = $row['created_at'] ?? null;
    $row['updated_at'] = $row['updated_at'] ?? null;

    return $row;
}

function agent_updates_store_archive(array $file, string $version): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Nie udało się przesłać archiwum aktualizacji.');
    }

    if (!is_uploaded_file($file['tmp_name'] ?? '')) {
        throw new RuntimeException('Przesłany plik aktualizacji jest nieprawidłowy.');
    }

    $originalName = (string) ($file['name'] ?? '');
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if ($extension !== 'zip') {
        throw new RuntimeException('Archiwum aktualizacji musi mieć format ZIP.');
    }

    $sanitizedVersion = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $version) ?: 'update';
    $unique = bin2hex(random_bytes(6));
    $filename = sprintf('%s-%s.zip', $sanitizedVersion, $unique);

    $directory = agent_updates_storage_dir();
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie udało się utworzyć katalogu na aktualizacje.');
    }

    $destination = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('Nie udało się zapisać pliku aktualizacji.');
    }

    return agent_updates_storage_relative($filename);
}

function agent_updates_create(PDO $pdo, string $version, string $changelog, bool $recommended, array $file): array
{
    agent_updates_ensure_schema($pdo);

    $normalizedVersion = trim($version);
    if ($normalizedVersion === '') {
        throw new RuntimeException('Podaj numer wersji aktualizacji.');
    }

    $archiveRelative = agent_updates_store_archive($file, $normalizedVersion);
    $releasedAt = gmdate('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO agent_updates (version, changelog, archive_path, released_at, is_recommended, is_current, created_at, updated_at)
            VALUES (:version, :changelog, :archive_path, :released_at, :recommended, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)');
        $stmt->execute([
            ':version' => $normalizedVersion,
            ':changelog' => $changelog !== '' ? $changelog : null,
            ':archive_path' => $archiveRelative,
            ':released_at' => $releasedAt,
            ':recommended' => $recommended ? 1 : 0,
        ]);
        $id = (int) $pdo->lastInsertId();

        if ($recommended) {
            $pdo->prepare('UPDATE agent_updates SET is_recommended = CASE WHEN id = :id THEN 1 ELSE 0 END, updated_at = CURRENT_TIMESTAMP')->execute([':id' => $id]);
        }

        $pdo->commit();

        $fetch = $pdo->prepare('SELECT * FROM agent_updates WHERE id = :id LIMIT 1');
        $fetch->execute([':id' => $id]);
        $row = $fetch->fetch(PDO::FETCH_ASSOC) ?: [];
        return agent_updates_normalize_row($row);
    } catch (Throwable $exception) {
        $pdo->rollBack();
        $path = agent_updates_storage_path($archiveRelative);
        if ($path && is_file($path)) {
            @unlink($path);
        }
        throw $exception;
    }
}

function agent_updates_find(PDO $pdo, int $id): ?array
{
    agent_updates_ensure_schema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM agent_updates WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    return agent_updates_normalize_row($row);
}

function agent_updates_fetch_all(PDO $pdo): array
{
    agent_updates_ensure_schema($pdo);
    $stmt = $pdo->query('SELECT * FROM agent_updates ORDER BY released_at DESC, id DESC');
    $rows = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = agent_updates_normalize_row($row);
    }

    return $rows;
}

function agent_updates_mark_current(PDO $pdo, int $id): void
{
    agent_updates_ensure_schema($pdo);
    $pdo->beginTransaction();
    try {
        $pdo->exec('UPDATE agent_updates SET is_current = 0, updated_at = CURRENT_TIMESTAMP');
        $stmt = $pdo->prepare('UPDATE agent_updates SET is_current = 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function agent_updates_set_recommended(PDO $pdo, int $id, bool $recommended): void
{
    agent_updates_ensure_schema($pdo);
    $pdo->beginTransaction();
    try {
        if ($recommended) {
            $pdo->exec('UPDATE agent_updates SET is_recommended = 0, updated_at = CURRENT_TIMESTAMP');
        }
        $stmt = $pdo->prepare('UPDATE agent_updates SET is_recommended = :recommended, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmt->execute([
            ':recommended' => $recommended ? 1 : 0,
            ':id' => $id,
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function agent_updates_delete(PDO $pdo, int $id): void
{
    agent_updates_ensure_schema($pdo);
    $row = agent_updates_find($pdo, $id);
    if (!$row) {
        return;
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('DELETE FROM agent_updates WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    $path = agent_updates_storage_path($row['archive_path'] ?? null);
    if ($path && is_file($path)) {
        @unlink($path);
    }
}

function agent_updates_get_current(PDO $pdo): ?array
{
    agent_updates_ensure_schema($pdo);
    $stmt = $pdo->query('SELECT * FROM agent_updates WHERE is_current = 1 ORDER BY released_at DESC, id DESC LIMIT 1');
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? agent_updates_normalize_row($row) : null;
}

function agent_updates_get_latest(PDO $pdo): ?array
{
    agent_updates_ensure_schema($pdo);
    $stmt = $pdo->query('SELECT * FROM agent_updates ORDER BY released_at DESC, id DESC LIMIT 1');
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? agent_updates_normalize_row($row) : null;
}

function agent_updates_get_recommended(PDO $pdo): ?array
{
    agent_updates_ensure_schema($pdo);
    $stmt = $pdo->query('SELECT * FROM agent_updates WHERE is_recommended = 1 ORDER BY released_at DESC, id DESC LIMIT 1');
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? agent_updates_normalize_row($row) : null;
}

function agent_updates_compare_version(?string $left, ?string $right): bool
{
    if ($left === null || $right === null) {
        return false;
    }

    return strcmp(mb_strtolower(trim($left)), mb_strtolower(trim($right))) === 0;
}

function agent_updates_collect_pending(PDO $pdo, ?string $agentVersion): array
{
    $all = agent_updates_fetch_all($pdo);
    if ($agentVersion === null || $agentVersion === '') {
        return $all;
    }

    $pending = [];
    foreach ($all as $update) {
        if (!agent_updates_compare_version($agentVersion, $update['version'])) {
            $pending[] = $update;
        }
    }

    return $pending;
}

function agent_updates_compute_status(PDO $pdo, ?string $agentVersion): array
{
    $latest = agent_updates_get_current($pdo) ?? agent_updates_get_latest($pdo);
    $recommended = agent_updates_get_recommended($pdo);
    $pending = agent_updates_collect_pending($pdo, $agentVersion);

    $isLatest = $latest ? agent_updates_compare_version($agentVersion, $latest['version'] ?? null) : false;
    $requiresAttention = !$isLatest && $latest !== null;

    if ($recommended && $agentVersion !== null) {
        $requiresAttention = $requiresAttention || !agent_updates_compare_version($agentVersion, $recommended['version'] ?? null);
    }

    $payload = [
        'agent_version' => $agentVersion,
        'latest' => $latest,
        'recommended' => $recommended,
        'pending' => $pending,
        'is_latest' => $isLatest,
        'requires_attention' => $requiresAttention,
    ];

    return $payload;
}

function agent_updates_normalize_entry_for_agent(?array $entry): ?array
{
    if (!$entry || !is_array($entry)) {
        return null;
    }

    $releasedIso = null;
    if (!empty($entry['released_at'])) {
        try {
            $releasedDate = new DateTimeImmutable((string) $entry['released_at'], new DateTimeZone('UTC'));
            $releasedIso = $releasedDate->format(DATE_ATOM);
        } catch (Throwable) {
            $releasedIso = null;
        }
    }

    return [
        'id' => $entry['id'] ?? null,
        'version' => $entry['version'] ?? null,
        'released_at' => $releasedIso,
        'changelog' => $entry['changelog_lines'] ?? [],
    ];
}

function agent_updates_prepare_agent_payload(PDO $pdo, ?string $agentVersion): ?array
{
    $status = agent_updates_compute_status($pdo, $agentVersion);
    if (!$status['latest']) {
        return null;
    }

    $latest = agent_updates_normalize_entry_for_agent($status['latest']);
    $recommended = agent_updates_normalize_entry_for_agent($status['recommended'] ?? null);
    $targetSource = $status['recommended'] ?: $status['latest'];
    $target = agent_updates_normalize_entry_for_agent($targetSource);

    $requiresAttention = !empty($status['requires_attention']);
    $forceNotification = $status['recommended']
        && !agent_updates_compare_version($agentVersion, $status['recommended']['version'] ?? null);

    return [
        'agent_version' => $agentVersion,
        'latest_version' => $latest['version'] ?? null,
        'latest_id' => $latest['id'] ?? null,
        'latest_released_at' => $latest['released_at'] ?? null,
        'latest_changelog' => $latest['changelog'] ?? [],
        'recommended_version' => $recommended['version'] ?? null,
        'recommended_id' => $recommended['id'] ?? null,
        'recommended_released_at' => $recommended['released_at'] ?? null,
        'recommended_changelog' => $recommended['changelog'] ?? [],
        'requires_attention' => $requiresAttention,
        'force_notification' => (bool) $forceNotification,
        'target_version' => $target['version'] ?? null,
        'target_id' => $target['id'] ?? null,
        'target_released_at' => $target['released_at'] ?? null,
        'target_changelog' => $target['changelog'] ?? [],
    ];
}


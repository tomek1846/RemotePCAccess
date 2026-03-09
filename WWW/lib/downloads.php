<?php

declare(strict_types=1);

/**
 * Utility functions for managing downloadable builds and recording downloads.
 */

function download_assets_directory(): string
{
    return __DIR__ . '/../Download/assets';
}

function download_catalog_build_id(string $relativePath): string
{
    return hash('sha256', $relativePath);
}

function download_catalog_component_from_name(string $filename): string
{
    $normalized = strtolower($filename);
    if (str_contains($normalized, 'panel')) {
        return 'panel';
    }
    if (str_contains($normalized, 'full') || str_contains($normalized, 'installer')) {
        return 'full';
    }

    return 'agent';
}

function download_catalog_version_from_name(string $filename): ?string
{
    if (preg_match('/(\d+\.\d+\.\d+(?:[\w.-]+)?)/', $filename, $matches)) {
        return $matches[1];
    }

    return null;
}

function download_catalog_scan(?string $directory = null): array
{
    $directory = $directory ?? download_assets_directory();
    if (!is_dir($directory)) {
        return [];
    }

    $extensions = ['msi', 'jar', 'exe'];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );

    $entries = [];
    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }

        $extension = strtolower($file->getExtension());
        if (!in_array($extension, $extensions, true)) {
            continue;
        }

        $relativePath = ltrim(str_replace($directory, '', $file->getPathname()), '/\\');
        $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);
        $entries[] = [
            'id' => download_catalog_build_id($relativePath),
            'file_name' => $file->getFilename(),
            'relative_path' => $relativePath,
            'installer_type' => $extension,
            'component' => download_catalog_component_from_name($file->getFilename()),
            'version' => download_catalog_version_from_name($file->getFilename()),
            'size' => $file->getSize(),
            'modified' => (new DateTimeImmutable('@' . $file->getMTime()))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format(DateTimeInterface::ATOM),
        ];
    }

    usort($entries, static function (array $a, array $b): int {
        if ($a['component'] === $b['component']) {
            if ($a['version'] && $b['version']) {
                return strcmp($b['version'], $a['version']);
            }

            return strcmp($a['file_name'], $b['file_name']);
        }

        return strcmp($a['component'], $b['component']);
    });

    return $entries;
}

function download_catalog_find_by_id(array $entries, string $id): ?array
{
    foreach ($entries as $entry) {
        if (($entry['id'] ?? '') === $id) {
            return $entry;
        }
    }

    return null;
}

function download_records_ensure_schema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS download_records (
        id INT AUTO_INCREMENT PRIMARY KEY,
        account_id INT NOT NULL,
        user_identifier VARCHAR(191) DEFAULT NULL,
        application_id VARCHAR(191) DEFAULT NULL,
        component VARCHAR(32) NOT NULL,
        installer_type VARCHAR(16) NOT NULL,
        version VARCHAR(64) DEFAULT NULL,
        file_name VARCHAR(255) NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        metadata_json LONGTEXT DEFAULT NULL,
        downloaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_download_account (account_id),
        INDEX idx_download_application (application_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

function download_records_log(PDO $pdo, array $payload): void
{
    download_records_ensure_schema($pdo);
    $stmt = $pdo->prepare('INSERT INTO download_records (account_id, user_identifier, application_id, component, installer_type, version, file_name, file_path, metadata_json) VALUES (:account_id, :user_identifier, :application_id, :component, :installer_type, :version, :file_name, :file_path, :metadata_json)');
    $stmt->execute([
        ':account_id' => (int) ($payload['account_id'] ?? 0),
        ':user_identifier' => $payload['user_identifier'] ?? null,
        ':application_id' => $payload['application_id'] ?? null,
        ':component' => $payload['component'] ?? null,
        ':installer_type' => $payload['installer_type'] ?? null,
        ':version' => $payload['version'] ?? null,
        ':file_name' => $payload['file_name'] ?? null,
        ':file_path' => $payload['file_path'] ?? null,
        ':metadata_json' => isset($payload['metadata_json'])
            ? json_encode($payload['metadata_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null,
    ]);
}

function download_sanitize_application_id(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }

    $trimmed = trim($raw);
    if ($trimmed === '') {
        return null;
    }

    $normalized = preg_replace('/[^a-zA-Z0-9_-]/', '', $trimmed);
    $normalized = $normalized === null ? '' : $normalized;

    return $normalized === '' ? null : $normalized;
}

function download_embed_metadata(string $sourcePath, array $entry, array $metadata): string
{
    $temporary = tempnam(sys_get_temp_dir(), 'remoteaccessor-download-');
    if ($temporary === false) {
        throw new RuntimeException('Nie udało się przygotować pliku do pobrania.');
    }

    if (!copy($sourcePath, $temporary)) {
        throw new RuntimeException('Nie udało się zbudować pliku do pobrania.');
    }

    $metadataJson = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($metadataJson === false) {
        $metadataJson = '{}';
    }

    $installerType = strtolower((string) ($entry['installer_type'] ?? ''));
    if ($installerType === 'jar' && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($temporary) === true) {
            $zip->addFromString('META-INF/remoteaccessor-download.json', $metadataJson);
            $zip->close();

            return $temporary;
        }
    }

    $marker = "\n--REMOTEACCESOR-DOWNLOAD--\n" . $metadataJson . "\n--REMOTEACCESOR-END--\n";
    file_put_contents($temporary, $marker, FILE_APPEND);

    return $temporary;
}


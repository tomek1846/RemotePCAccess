<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/downloads.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo 'Metoda niedozwolona';

    return;
}

$token = (string) ($_POST['csrf'] ?? '');
if (!auth_validate_csrf($token)) {
    remoteaccessor_render_error(
        'Nieprawidłowe żądanie',
        'Weryfikacja CSRF nie powiodła się. Odśwież stronę i spróbuj ponownie.',
        400,
        null,
        null,
        null,
        remoteaccessor_url('Download/index.php')
    );
}

$pdo = remoteaccessor_pdo();
$builds = download_catalog_scan();
$buildId = trim((string) ($_POST['build_id'] ?? ''));
$requestedComponent = trim((string) ($_POST['component'] ?? 'agent'));
$requestedInstaller = strtolower(trim((string) ($_POST['installer_type'] ?? '')));

if ($buildId === '') {
    remoteaccessor_render_error(
        'Brak pliku',
        'Wybierz plik do pobrania.',
        400,
        null,
        null,
        null,
        remoteaccessor_url('Download/index.php')
    );
}

$entry = download_catalog_find_by_id($builds, $buildId);
if (!$entry) {
    remoteaccessor_render_error(
        'Plik niedostępny',
        'Wybrany instalator nie istnieje lub został usunięty.',
        404,
        null,
        null,
        null,
        remoteaccessor_url('Download/index.php')
    );
}

if ($requestedComponent !== '' && $entry['component'] !== $requestedComponent) {
    remoteaccessor_render_error(
        'Niezgodny rodzaj instalatora',
        'Wybrany plik nie pasuje do wskazanego typu instalacji.',
        400,
        null,
        null,
        null,
        remoteaccessor_url('Download/index.php')
    );
}

if ($requestedInstaller !== '' && strtolower((string) $entry['installer_type']) !== $requestedInstaller) {
    remoteaccessor_render_error(
        'Niezgodny format',
        'Wybrany plik nie pasuje do wskazanego formatu.',
        400,
        null,
        null,
        null,
        remoteaccessor_url('Download/index.php')
    );
}

$absolutePath = download_assets_directory() . '/' . $entry['relative_path'];
if (!is_file($absolutePath)) {
    remoteaccessor_render_error(
        'Plik niedostępny',
        'Wybrany instalator został usunięty z zasobów.',
        404,
        null,
        null,
        null,
        remoteaccessor_url('Download/index.php')
    );
}

$appId = download_sanitize_application_id($_POST['app_id'] ?? null);
$downloadedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

$metadata = [
    'downloaded_at' => $downloadedAt->format(DateTimeInterface::ATOM),
    'account_id' => isset($currentUser['id']) ? (int) $currentUser['id'] : null,
    'user_id' => $currentUser['user_id'] ?? null,
    'application_id' => $appId,
    'component' => $entry['component'],
    'installer_type' => $entry['installer_type'],
    'version' => $entry['version'] ?? null,
    'file' => $entry['file_name'],
];

$servedPath = $absolutePath;
$needsMetadata = $entry['component'] === 'agent' && in_array(strtolower((string) $entry['installer_type']), ['jar', 'exe'], true);
if ($needsMetadata) {
    $servedPath = download_embed_metadata($absolutePath, $entry, $metadata);
    $metadata['embedded'] = true;
}

download_records_log($pdo, [
    'account_id' => (int) ($currentUser['id'] ?? 0),
    'user_identifier' => $currentUser['user_id'] ?? null,
    'application_id' => $appId,
    'component' => $entry['component'],
    'installer_type' => $entry['installer_type'],
    'version' => $entry['version'] ?? null,
    'file_name' => $entry['file_name'],
    'file_path' => $entry['relative_path'],
    'metadata_json' => $metadata,
]);

$downloadName = basename($entry['file_name']);
$downloadNameHeader = str_replace('"', '', $downloadName);
$downloadSize = @filesize($servedPath);

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $downloadNameHeader . '"');
if (is_int($downloadSize)) {
    header('Content-Length: ' . $downloadSize);
}

readfile($servedPath);
if ($servedPath !== $absolutePath) {
    @unlink($servedPath);
}

exit;

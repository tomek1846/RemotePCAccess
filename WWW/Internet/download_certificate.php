<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/tls_certificates.php';

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Brakuje wymaganego identyfikatora komputera (application_id).';
    exit;
}

$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];
if (!$isAdmin) {
    $allowedSet = array_flip(array_map('strval', $accessibleAgents));
    if (!isset($allowedSet[$applicationId])) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Nie masz uprawnień do pobrania certyfikatu dla tego komputera.';
        exit;
    }
}

try {
    $pdo = remoteaccesor_pdo();
} catch (Throwable $exception) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Nie udało się połączyć z bazą danych: ' . $exception->getMessage();
    exit;
}

try {
    $record = tls_certificate_fetch_by_application($pdo, $applicationId);
} catch (Throwable $exception) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Nie udało się pobrać certyfikatu TLS: ' . $exception->getMessage();
    exit;
}

if (!$record || empty($record['certificate_pem'])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Certyfikat nie został jeszcze przesłany przez agenta.';
    exit;
}

$certificatePem = (string) $record['certificate_pem'];
$sanitizedId = preg_replace('/[^A-Za-z0-9_-]+/', '-', $applicationId);
if ($sanitizedId === null || $sanitizedId === '') {
    $sanitizedId = 'RemoteAccesor';
}
$filename = 'RemoteAccesor-Root-CA-' . $sanitizedId . '.pem';
$filename = preg_replace('/[\r\n"\\]/', '_', $filename);

header('Content-Type: application/x-x509-ca-cert');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

if ($certificatePem !== '') {
    header('Content-Length: ' . strlen($certificatePem));
}

echo $certificatePem;
exit;

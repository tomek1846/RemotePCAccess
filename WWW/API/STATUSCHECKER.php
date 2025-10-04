<?php
declare(strict_types=1);

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

/**
 * @return PDO
 */
function resolvePdo(): PDO
{
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        return $GLOBALS['pdo'];
    }

    foreach (['getPdo', 'getPDO', 'getDbConnection', 'db'] as $factory) {
        if (function_exists($factory)) {
            $pdo = $factory();
            if ($pdo instanceof PDO) {
                return $pdo;
            }
        }
    }

    throw new RuntimeException('Nie można uzyskać połączenia z bazą danych. Upewnij się, że db.php udostępnia instancję PDO.');
}

function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $pdo = resolvePdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
    respond(500, ['error' => 'DB_CONNECTION_FAILED', 'message' => $e->getMessage()]);
}

$applicationId = isset($_GET['applicationid']) ? trim((string) $_GET['applicationid']) : '';
if ($applicationId === '') {
    $applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
}

if ($applicationId === '') {
    respond(400, ['error' => 'MISSING_APPLICATION_ID', 'message' => 'Parametr applicationid jest wymagany.']);
}

$thresholdSeconds = isset($_GET['threshold']) ? (int) $_GET['threshold'] : 120;
if ($thresholdSeconds < 30) {
    $thresholdSeconds = 30;
}

$stmt = $pdo->prepare('SELECT application_id, last_status, last_heartbeat_at, status_changed_at FROM systeminfo_status WHERE application_id = :app');
$stmt->execute([':app' => $applicationId]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    respond(404, ['error' => 'NOT_FOUND', 'message' => 'Brak danych o podanej aplikacji.']);
}

$utc = new DateTimeZone('UTC');
$localTz = new DateTimeZone('Europe/Warsaw');
$now = new DateTimeImmutable('now', $utc);

$lastHeartbeatAt = new DateTimeImmutable($row['last_heartbeat_at'], $utc);
$statusChangedAt = new DateTimeImmutable($row['status_changed_at'], $utc);

$isOnline = ($row['last_status'] === 'ONLINE')
    && (($now->getTimestamp() - $lastHeartbeatAt->getTimestamp()) <= $thresholdSeconds);

$status = $isOnline ? 'online' : 'offline';
$lastOnline = $lastHeartbeatAt->setTimezone($localTz)->format('d-m-Y H:i:s');

$response = [
    'application_id' => $applicationId,
    'status' => $status,
    'last_online' => $lastOnline,
    'last_heartbeat_utc' => $lastHeartbeatAt->format(DateTimeInterface::ATOM),
    'status_changed_at_utc' => $statusChangedAt->format(DateTimeInterface::ATOM),
    'threshold_seconds' => $thresholdSeconds,
];

if (!$isOnline) {
    $response['offline_since'] = $statusChangedAt->setTimezone($localTz)->format('d-m-Y H:i:s');
}

respond(200, $response);
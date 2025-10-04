<?php
declare(strict_types=1);

use DateTimeImmutable;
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

$raw = file_get_contents('php://input');
if ($raw === false || trim($raw) === '') {
    respond(400, ['error' => 'EMPTY_BODY', 'message' => 'Brak danych wejściowych.']);
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    respond(400, ['error' => 'INVALID_JSON', 'message' => 'Niepoprawny format JSON.']);
}

$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
$token = isset($payload['token']) ? trim((string) $payload['token']) : '';
$status = strtoupper((string)($payload['status'] ?? 'ONLINE'));
$timestamp = $payload['timestamp'] ?? null;

if ($applicationId === '' || $token === '') {
    respond(400, ['error' => 'MISSING_FIELDS', 'message' => 'Wymagane jest application_id oraz token.']);
}

if (!in_array($status, ['ONLINE', 'OFFLINE'], true)) {
    respond(400, ['error' => 'INVALID_STATUS', 'message' => 'Status musi być równy ONLINE lub OFFLINE.']);
}

$utc = new DateTimeZone('UTC');
try {
    if ($timestamp) {
        $seenAt = (new DateTimeImmutable((string) $timestamp))->setTimezone($utc);
    } else {
        $seenAt = new DateTimeImmutable('now', $utc);
    }
} catch (Exception $e) {
    respond(400, ['error' => 'INVALID_TIMESTAMP', 'message' => 'Niepoprawny format timestamp.']);
}

$now = new DateTimeImmutable('now', $utc);
$seenValue = $seenAt->format('Y-m-d H:i:s');
$changeValue = $seenValue;
$nowValue = $now->format('Y-m-d H:i:s');

try {
    $pdo->beginTransaction();

    $selectStmt = $pdo->prepare('SELECT token, last_status, last_heartbeat_at, status_changed_at FROM systeminfo_status WHERE application_id = :app');
    $selectStmt->execute([':app' => $applicationId]);
    $existing = $selectStmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        if (!hash_equals($existing['token'], $token)) {
            $pdo->rollBack();
            respond(403, ['error' => 'INVALID_TOKEN', 'message' => 'Podany token nie jest zgodny z zapisanym.']);
        }

        $lastHeartbeat = $existing['last_heartbeat_at'];
        $previousStatus = $existing['last_status'];
        if ($status === 'ONLINE') {
            $lastHeartbeat = $seenValue;
        } elseif (!$lastHeartbeat) {
            $lastHeartbeat = $seenValue;
        }

        $statusChangedAt = $existing['status_changed_at'];
        if ($previousStatus !== $status) {
            $statusChangedAt = $changeValue;
        }

        $updateStmt = $pdo->prepare('UPDATE systeminfo_status SET last_status = :status, last_heartbeat_at = :heartbeat, status_changed_at = :changed, updated_at = :updated WHERE application_id = :app');
        $updateStmt->execute([
            ':status' => $status,
            ':heartbeat' => $lastHeartbeat,
            ':changed' => $statusChangedAt,
            ':updated' => $nowValue,
            ':app' => $applicationId,
        ]);
    } else {
        $insertStmt = $pdo->prepare('INSERT INTO systeminfo_status (application_id, token, last_status, last_heartbeat_at, status_changed_at, created_at, updated_at) VALUES (:app, :token, :status, :heartbeat, :changed, :created, :updated)');
        $insertStmt->execute([
            ':app' => $applicationId,
            ':token' => $token,
            ':status' => $status,
            ':heartbeat' => $seenValue,
            ':changed' => $changeValue,
            ':created' => $nowValue,
            ':updated' => $nowValue,
        ]);
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    respond(500, ['error' => 'DB_ERROR', 'message' => $e->getMessage()]);
}

respond(200, [
    'status' => 'OK',
    'application_id' => $applicationId,
    'stored_status' => $status,
    'heartbeat_saved_at' => $seenValue,
]);
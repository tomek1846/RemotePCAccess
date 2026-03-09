<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/locks.php';

if (!function_exists('locks_normalize_flag')) {
    function locks_normalize_flag($value): ?bool
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return ((int) $value) !== 0;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            $normalized = function_exists('mb_strtolower') ? mb_strtolower($trimmed) : strtolower($trimmed);
            if (in_array($normalized, ['1', 'true', 'yes', 'tak', 'on', 'locked', 'enabled'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'nie', 'off', 'unlocked', 'disabled'], true)) {
                return false;
            }
        }
        return null;
    }
}

if (!function_exists('status_sanitize_user')) {
    function status_sanitize_user($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $candidate = trim($value);
        } elseif (is_scalar($value)) {
            $candidate = trim((string) $value);
        } else {
            return null;
        }

        if ($candidate === '') {
            return null;
        }

        $lower = function_exists('mb_strtolower') ? mb_strtolower($candidate) : strtolower($candidate);
        if (in_array($lower, ['unknown', 'nieznany', 'nieokreślono', 'n/a', 'none'], true)) {
            return null;
        }

        if (function_exists('mb_substr')) {
            return mb_substr($candidate, 0, 190);
        }

        return substr($candidate, 0, 190);
    }
}

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $payload = json_decode(file_get_contents('php://input') ?: '{}', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_json',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
$token = isset($payload['token']) ? trim((string) $payload['token']) : '';
$status = isset($payload['status']) ? strtoupper(trim((string) $payload['status'])) : '';
$heartbeatInterval = isset($payload['heartbeat_interval']) && is_numeric($payload['heartbeat_interval'])
    ? (int) $payload['heartbeat_interval']
    : null;
$timestampRaw = isset($payload['timestamp']) ? (string) $payload['timestamp'] : null;
$heartbeatRaw = isset($payload['heartbeat_at']) ? (string) $payload['heartbeat_at'] : $timestampRaw;

if ($applicationId === '' || $token === '' || $status === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Brak wymaganych danych statusu.',
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$stmt = $pdo->prepare('SELECT id, token FROM agents WHERE application_id = :app LIMIT 1');
$stmt->execute([':app' => $applicationId]);
$agent = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$agent || !hash_equals((string) $agent['token'], $token)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'unauthorized',
    ], JSON_THROW_ON_ERROR);
    return;
}

$agentId = (int) $agent['id'];

$parseTimestamp = static function (?string $value): string {
    if ($value === null || trim($value) === '') {
        return gmdate('Y-m-d H:i:s');
    }

    try {
        $dt = new DateTimeImmutable($value, new DateTimeZone('UTC'));
    } catch (Throwable $e) {
        $dt = false;
    }

    if ($dt === false) {
        $timestamp = strtotime($value);
        if ($timestamp !== false) {
            $dt = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));
        }
    }

    if ($dt instanceof DateTimeImmutable) {
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    return gmdate('Y-m-d H:i:s');
};

$heartbeatAt = $parseTimestamp($heartbeatRaw);
$statusTimestamp = $parseTimestamp($timestampRaw ?? $heartbeatRaw);

$pdo->beginTransaction();
try {
    $existingStmt = $pdo->prepare('SELECT last_status, status_changed_at FROM agent_status WHERE agent_id = :id LIMIT 1');
    $existingStmt->execute([':id' => $agentId]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $statusChangedAt = $statusTimestamp;
    if ($existing && isset($existing['last_status']) && strtoupper((string) $existing['last_status']) === $status) {
        $statusChangedAt = $existing['status_changed_at'] ?? $statusTimestamp;
    }

    if ($existing) {
        $update = $pdo->prepare('UPDATE agent_status
            SET last_status = :status,
                last_heartbeat_at = :heartbeat_at,
                status_changed_at = :status_changed_at,
                heartbeat_interval_seconds = :interval,
                updated_at = NOW()
            WHERE agent_id = :id');
        $update->execute([
            ':status' => $status,
            ':heartbeat_at' => $heartbeatAt,
            ':status_changed_at' => $statusChangedAt,
            ':interval' => $heartbeatInterval,
            ':id' => $agentId,
        ]);
    } else {
        $insert = $pdo->prepare('INSERT INTO agent_status (agent_id, last_status, last_heartbeat_at, status_changed_at, heartbeat_interval_seconds, created_at, updated_at)
            VALUES (:id, :status, :heartbeat_at, :status_changed_at, :interval, NOW(), NOW())');
        $insert->execute([
            ':id' => $agentId,
            ':status' => $status,
            ':heartbeat_at' => $heartbeatAt,
            ':status_changed_at' => $statusChangedAt,
            ':interval' => $heartbeatInterval,
        ]);
    }

    $updateAgent = $pdo->prepare('UPDATE agents SET last_seen_at = :seen_at, updated_at = NOW() WHERE id = :id');
    $updateAgent->execute([
        ':seen_at' => $heartbeatAt,
        ':id' => $agentId,
    ]);

    $adminProvided = array_key_exists('agent_is_admin', $payload);
    $autostartKey = null;
    if (array_key_exists('agent_autostart_enabled', $payload)) {
        $autostartKey = 'agent_autostart_enabled';
    } elseif (array_key_exists('agent_autostart', $payload)) {
        $autostartKey = 'agent_autostart';
    }

    $updates = [];
    $params = [':id' => $agentId];

    if ($adminProvided) {
        $adminValue = filter_var($payload['agent_is_admin'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $updates[] = 'agent_is_admin = :agent_is_admin';
        $params[':agent_is_admin'] = $adminValue === null ? null : ($adminValue ? 1 : 0);
    }

    if ($autostartKey !== null) {
        $autostartValue = filter_var($payload[$autostartKey], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $updates[] = 'agent_autostart_enabled = :agent_autostart_enabled';
        $params[':agent_autostart_enabled'] = $autostartValue === null ? null : ($autostartValue ? 1 : 0);
    }

    if (array_key_exists('current_user', $payload)) {
        $currentUserValue = status_sanitize_user($payload['current_user']);
        $updates[] = '`current_user` = :current_user';
        $params[':current_user'] = $currentUserValue;
    }

    $updates = array_filter($updates, fn($v) => is_string($v) && trim($v) !== '');

    if ($updates) {
        $sql = 'UPDATE agent_hardware SET ' . implode(', ', $updates) . ', updated_at = NOW() WHERE agent_id = :id';
        $updateFlags = $pdo->prepare($sql);
        $updateFlags->execute($params);
    }

    $lockState = [];
    $overlayPayload = null;
    if (isset($payload['locks']) && is_array($payload['locks'])) {
        $locks = $payload['locks'];
        if (array_key_exists('mouse', $locks)) {
            $mouseBlock = $locks['mouse'];
            if (is_array($mouseBlock) && array_key_exists('locked', $mouseBlock)) {
                $lockState['mouse_locked'] = locks_normalize_flag($mouseBlock['locked']);
            } else {
                $lockState['mouse_locked'] = locks_normalize_flag($mouseBlock);
            }
        }
        if (array_key_exists('keyboard', $locks)) {
            $keyboardBlock = $locks['keyboard'];
            if (is_array($keyboardBlock) && array_key_exists('locked', $keyboardBlock)) {
                $lockState['keyboard_locked'] = locks_normalize_flag($keyboardBlock['locked']);
            } else {
                $lockState['keyboard_locked'] = locks_normalize_flag($keyboardBlock);
            }
        }
        if (array_key_exists('computer', $locks)) {
            $computerLock = $locks['computer'];
            if (is_array($computerLock)) {
                if (array_key_exists('locked', $computerLock)) {
                    $lockState['computer_locked'] = locks_normalize_flag($computerLock['locked']);
                }
                if (isset($computerLock['overlay']) && is_array($computerLock['overlay'])) {
                    $overlayPayload = $computerLock['overlay'];
                }
            } else {
                $lockState['computer_locked'] = locks_normalize_flag($computerLock);
            }
        }
    } else {
        foreach (['mouse_locked', 'keyboard_locked', 'computer_locked'] as $key) {
            if (array_key_exists($key, $payload)) {
                $lockState[$key] = locks_normalize_flag($payload[$key]);
            }
        }
    }

    $lockState = array_filter($lockState, static fn($value) => $value !== null);
    if ($lockState || $overlayPayload !== null) {
        locks_save_state($pdo, $agentId, $lockState, $overlayPayload, $statusTimestamp);
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'update_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

echo json_encode([
    'success' => true,
], JSON_THROW_ON_ERROR);

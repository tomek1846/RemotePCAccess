<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';

function locks_ensure_table(PDO $pdo): void
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS agent_lock_states (
            agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            mouse_locked TINYINT(1) DEFAULT 0,
            keyboard_locked TINYINT(1) DEFAULT 0,
            computer_locked TINYINT(1) DEFAULT 0,
            computer_overlay LONGTEXT NULL,
            reported_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        // Fallback for databases without ON UPDATE support.
        $pdo->exec('CREATE TABLE IF NOT EXISTS agent_lock_states (
            agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            mouse_locked TINYINT(1) DEFAULT 0,
            keyboard_locked TINYINT(1) DEFAULT 0,
            computer_locked TINYINT(1) DEFAULT 0,
            computer_overlay LONGTEXT NULL,
            reported_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
}

function locks_fetch_state(PDO $pdo, int $agentId): array
{
    locks_ensure_table($pdo);

    $stmt = $pdo->prepare('SELECT mouse_locked, keyboard_locked, computer_locked, computer_overlay, reported_at FROM agent_lock_states WHERE agent_id = :id LIMIT 1');
    $stmt->execute([':id' => $agentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $state = [
        'mouse_locked' => false,
        'keyboard_locked' => false,
        'computer_locked' => false,
        'overlay' => null,
        'reported_at' => null,
    ];

    if ($row) {
        $state['mouse_locked'] = ((int) ($row['mouse_locked'] ?? 0)) === 1;
        $state['keyboard_locked'] = ((int) ($row['keyboard_locked'] ?? 0)) === 1;
        $state['computer_locked'] = ((int) ($row['computer_locked'] ?? 0)) === 1;
        $state['reported_at'] = isset($row['reported_at']) ? (string) $row['reported_at'] : null;

        $overlay = $row['computer_overlay'] ?? null;
        if (is_string($overlay) && $overlay !== '') {
            try {
                $decoded = json_decode($overlay, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $state['overlay'] = $decoded;
                }
            } catch (Throwable) {
                $state['overlay'] = null;
            }
        }
    }

    return $state;
}

function locks_save_state(PDO $pdo, int $agentId, array $state, ?array $overlay = null, ?string $reportedAt = null): void
{
    locks_ensure_table($pdo);

    $mouse = null;
    if (array_key_exists('mouse_locked', $state)) {
        $mouseFlag = filter_var($state['mouse_locked'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $mouse = $mouseFlag === null ? null : ($mouseFlag ? 1 : 0);
    }

    $keyboard = null;
    if (array_key_exists('keyboard_locked', $state)) {
        $keyboardFlag = filter_var($state['keyboard_locked'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $keyboard = $keyboardFlag === null ? null : ($keyboardFlag ? 1 : 0);
    }

    $computer = null;
    if (array_key_exists('computer_locked', $state)) {
        $computerFlag = filter_var($state['computer_locked'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $computer = $computerFlag === null ? null : ($computerFlag ? 1 : 0);
    }

    $existingStmt = $pdo->prepare('SELECT agent_id FROM agent_lock_states WHERE agent_id = :id LIMIT 1');
    $existingStmt->execute([':id' => $agentId]);
    $exists = (bool) $existingStmt->fetch(PDO::FETCH_ASSOC);

    $overlayJson = null;
    if ($overlay !== null) {
        try {
            $overlayJson = json_encode($overlay, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable) {
            $overlayJson = null;
        }
    }

    $reported = $reportedAt ?: gmdate('Y-m-d H:i:s');

    if ($exists) {
        $updates = [];
        $params = [':id' => $agentId];
        if ($mouse !== null) {
            $updates[] = 'mouse_locked = :mouse';
            $params[':mouse'] = $mouse;
        }
        if ($keyboard !== null) {
            $updates[] = 'keyboard_locked = :keyboard';
            $params[':keyboard'] = $keyboard;
        }
        if ($computer !== null) {
            $updates[] = 'computer_locked = :computer';
            $params[':computer'] = $computer;
        }
        if ($overlayJson !== null) {
            $updates[] = 'computer_overlay = :overlay';
            $params[':overlay'] = $overlayJson;
        }
        if ($reportedAt !== null) {
            $updates[] = 'reported_at = :reported';
            $params[':reported'] = $reported;
        }
        if (!$updates) {
            return;
        }
        $sql = 'UPDATE agent_lock_states SET ' . implode(', ', $updates) . ', updated_at = NOW() WHERE agent_id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    } else {
        $stmt = $pdo->prepare('INSERT INTO agent_lock_states (agent_id, mouse_locked, keyboard_locked, computer_locked, computer_overlay, reported_at, created_at, updated_at) VALUES (:id, :mouse, :keyboard, :computer, :overlay, :reported, NOW(), NOW())');
        $stmt->execute([
            ':id' => $agentId,
            ':mouse' => $mouse ?? 0,
            ':keyboard' => $keyboard ?? 0,
            ':computer' => $computer ?? 0,
            ':overlay' => $overlayJson,
            ':reported' => $reported,
        ]);
    }
}

function locks_save_overlay(PDO $pdo, int $agentId, array $overlay): void
{
    locks_save_state($pdo, $agentId, [], $overlay, null);
}

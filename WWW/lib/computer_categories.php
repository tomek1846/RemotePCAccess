<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/computers.php';

const ACCOUNT_CATEGORY_KEY_PREFIX = 'cat:';
const ACCOUNT_CATEGORY_UNCATEGORIZED_KEY = 'uncategorized';

function account_categories_ensure_tables(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS account_computer_categories (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            account_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(191) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY idx_account_category_name (account_id, name),
            KEY idx_account_category_sort (account_id, sort_order, id),
            CONSTRAINT fk_account_category_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS account_computer_category_assignments (
            account_id BIGINT UNSIGNED NOT NULL,
            agent_id BIGINT UNSIGNED NOT NULL,
            category_id BIGINT UNSIGNED NOT NULL,
            assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (account_id, agent_id),
            KEY idx_account_category_assign_category (account_id, category_id),
            CONSTRAINT fk_account_category_assign_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
            CONSTRAINT fk_account_category_assign_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE,
            CONSTRAINT fk_account_category_assign_category FOREIGN KEY (category_id) REFERENCES account_computer_categories(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS account_computer_category_states (
            account_id BIGINT UNSIGNED NOT NULL,
            category_key VARCHAR(191) NOT NULL,
            is_expanded TINYINT(1) NOT NULL DEFAULT 1,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (account_id, category_key),
            KEY idx_account_category_states_account (account_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);

    $ensured = true;
}

function account_categories_key(int $categoryId): string
{
    return ACCOUNT_CATEGORY_KEY_PREFIX . $categoryId;
}

function account_categories_uncategorized_key(): string
{
    return ACCOUNT_CATEGORY_UNCATEGORIZED_KEY;
}

function account_categories_normalize_name(string $name): string
{
    $normalized = trim($name);
    if ($normalized === '') {
        return '';
    }

    if (function_exists('mb_substr')) {
        $normalized = mb_substr($normalized, 0, 180);
    } else {
        $normalized = substr($normalized, 0, 180);
    }

    return $normalized;
}

function account_categories_fetch_all(PDO $pdo, int $accountId): array
{
    account_categories_ensure_tables($pdo);

    $stmt = $pdo->prepare('SELECT id, name, sort_order FROM account_computer_categories WHERE account_id = :account ORDER BY sort_order ASC, name ASC');
    $stmt->execute([':account' => $accountId]);

    $categories = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }

        $categories[] = [
            'id' => $id,
            'name' => (string) ($row['name'] ?? ''),
            'sort_order' => (int) ($row['sort_order'] ?? 0),
            'key' => account_categories_key($id),
        ];
    }

    return $categories;
}

function account_categories_find(PDO $pdo, int $accountId, int $categoryId): ?array
{
    account_categories_ensure_tables($pdo);

    $stmt = $pdo->prepare('SELECT id, name, sort_order FROM account_computer_categories WHERE account_id = :account AND id = :id LIMIT 1');
    $stmt->execute([
        ':account' => $accountId,
        ':id' => $categoryId,
    ]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0) {
        return null;
    }

    return [
        'id' => $id,
        'name' => (string) ($row['name'] ?? ''),
        'sort_order' => (int) ($row['sort_order'] ?? 0),
        'key' => account_categories_key($id),
    ];
}

function account_categories_create(PDO $pdo, int $accountId, string $name): array
{
    account_categories_ensure_tables($pdo);

    $normalized = account_categories_normalize_name($name);
    if ($normalized === '') {
        throw new InvalidArgumentException('Podaj nazwę kategorii.');
    }

    $stmt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM account_computer_categories WHERE account_id = :account');
    $stmt->execute([':account' => $accountId]);
    $nextSort = ((int) $stmt->fetchColumn()) + 1;

    try {
        $insert = $pdo->prepare('INSERT INTO account_computer_categories (account_id, name, sort_order, created_at, updated_at) VALUES (:account, :name, :sort_order, NOW(), NOW())');
        $insert->execute([
            ':account' => $accountId,
            ':name' => $normalized,
            ':sort_order' => $nextSort,
        ]);
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000') {
            throw new RuntimeException('Kategoria o takiej nazwie już istnieje.');
        }

        throw $exception;
    }

    $categoryId = (int) $pdo->lastInsertId();

    return [
        'id' => $categoryId,
        'name' => $normalized,
        'sort_order' => $nextSort,
        'key' => account_categories_key($categoryId),
    ];
}

function account_categories_update(PDO $pdo, int $accountId, int $categoryId, string $name): array
{
    account_categories_ensure_tables($pdo);

    $normalized = account_categories_normalize_name($name);
    if ($normalized === '') {
        throw new InvalidArgumentException('Podaj nazwę kategorii.');
    }

    try {
        $update = $pdo->prepare('UPDATE account_computer_categories SET name = :name, updated_at = NOW() WHERE account_id = :account AND id = :id LIMIT 1');
        $update->execute([
            ':account' => $accountId,
            ':id' => $categoryId,
            ':name' => $normalized,
        ]);
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000') {
            throw new RuntimeException('Kategoria o takiej nazwie już istnieje.');
        }

        throw $exception;
    }

    $category = account_categories_find($pdo, $accountId, $categoryId);
    if ($category === null) {
        throw new RuntimeException('Nie znaleziono kategorii.');
    }

    $category['name'] = $normalized;

    return $category;
}

function account_categories_delete(PDO $pdo, int $accountId, int $categoryId): array
{
    account_categories_ensure_tables($pdo);

    if ($categoryId <= 0) {
        throw new InvalidArgumentException('Wybierz kategorię.');
    }

    $category = account_categories_find($pdo, $accountId, $categoryId);
    if ($category === null) {
        throw new RuntimeException('Nie znaleziono kategorii.');
    }

    $categoryKey = (string) ($category['key'] ?? account_categories_key($categoryId));

    $pdo->beginTransaction();

    try {
        $deleteAssignments = $pdo->prepare('DELETE FROM account_computer_category_assignments WHERE account_id = :account AND category_id = :category');
        $deleteAssignments->execute([
            ':account' => $accountId,
            ':category' => $categoryId,
        ]);

        $deleteStates = $pdo->prepare('DELETE FROM account_computer_category_states WHERE account_id = :account AND category_key = :key');
        $deleteStates->execute([
            ':account' => $accountId,
            ':key' => $categoryKey,
        ]);

        $deleteCategory = $pdo->prepare('DELETE FROM account_computer_categories WHERE account_id = :account AND id = :id LIMIT 1');
        $deleteCategory->execute([
            ':account' => $accountId,
            ':id' => $categoryId,
        ]);

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    return $category;
}

function account_categories_fetch_assignments(PDO $pdo, int $accountId): array
{
    account_categories_ensure_tables($pdo);

    $stmt = $pdo->prepare('SELECT agent_id, category_id FROM account_computer_category_assignments WHERE account_id = :account');
    $stmt->execute([':account' => $accountId]);

    $assignments = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $agentId = (int) ($row['agent_id'] ?? 0);
        $categoryId = (int) ($row['category_id'] ?? 0);
        if ($agentId > 0 && $categoryId > 0) {
            $assignments[$agentId] = $categoryId;
        }
    }

    return $assignments;
}

function account_categories_assign(PDO $pdo, int $accountId, int $agentId, ?int $categoryId): void
{
    account_categories_ensure_tables($pdo);

    if ($categoryId !== null) {
        $category = account_categories_find($pdo, $accountId, $categoryId);
        if ($category === null) {
            throw new RuntimeException('Wybrana kategoria nie istnieje.');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO account_computer_category_assignments (account_id, agent_id, category_id, assigned_at)
             VALUES (:account, :agent, :category, NOW())
             ON DUPLICATE KEY UPDATE category_id = VALUES(category_id), assigned_at = NOW()'
        );
        $stmt->execute([
            ':account' => $accountId,
            ':agent' => $agentId,
            ':category' => $categoryId,
        ]);

        return;
    }

    $delete = $pdo->prepare('DELETE FROM account_computer_category_assignments WHERE account_id = :account AND agent_id = :agent');
    $delete->execute([
        ':account' => $accountId,
        ':agent' => $agentId,
    ]);
}

function account_categories_fetch_states(PDO $pdo, int $accountId): array
{
    account_categories_ensure_tables($pdo);

    $stmt = $pdo->prepare('SELECT category_key, is_expanded FROM account_computer_category_states WHERE account_id = :account');
    $stmt->execute([':account' => $accountId]);

    $states = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $key = (string) ($row['category_key'] ?? '');
        if ($key === '') {
            continue;
        }

        $states[$key] = ((int) ($row['is_expanded'] ?? 0)) === 1;
    }

    return $states;
}

function account_categories_set_state(PDO $pdo, int $accountId, string $key, bool $expanded): void
{
    account_categories_ensure_tables($pdo);

    $normalizedKey = trim($key);
    if ($normalizedKey === '') {
        throw new InvalidArgumentException('Nieprawidłowa sekcja kategorii.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO account_computer_category_states (account_id, category_key, is_expanded, updated_at)
         VALUES (:account, :key, :expanded, NOW())
         ON DUPLICATE KEY UPDATE is_expanded = VALUES(is_expanded), updated_at = NOW()'
    );
    $stmt->execute([
        ':account' => $accountId,
        ':key' => $normalizedKey,
        ':expanded' => $expanded ? 1 : 0,
    ]);
}

function account_categories_load(PDO $pdo, int $accountId): array
{
    $categories = account_categories_fetch_all($pdo, $accountId);
    $map = [];
    $states = account_categories_fetch_states($pdo, $accountId);
    $uncategorizedKey = account_categories_uncategorized_key();
    if (!array_key_exists($uncategorizedKey, $states)) {
        $states[$uncategorizedKey] = true;
    }
    foreach ($categories as &$category) {
        $key = (string) ($category['key'] ?? '');
        $category['expanded'] = $key !== '' ? ($states[$key] ?? true) : true;
        $map[(int) $category['id']] = $category;
    }
    unset($category);

    return [
        'items' => $categories,
        'map' => $map,
        'assignments' => account_categories_fetch_assignments($pdo, $accountId),
        'states' => $states,
    ];
}

function account_categories_assign_computers(array &$computers, array $categoryData): void
{
    $assignments = $categoryData['assignments'] ?? [];
    $map = $categoryData['map'] ?? [];
    $uncategorizedKey = account_categories_uncategorized_key();

    foreach ($computers as &$computer) {
        $agentId = isset($computer['id']) ? (int) $computer['id'] : 0;
        $categoryId = $agentId > 0 && isset($assignments[$agentId]) ? (int) $assignments[$agentId] : null;

        if ($categoryId !== null && isset($map[$categoryId])) {
            $category = $map[$categoryId];
            $computer['category_id'] = $category['id'];
            $computer['category_name'] = $category['name'];
            $computer['category_key'] = $category['key'];
            $computer['category_sort_order'] = $category['sort_order'] ?? 0;
        } else {
            $computer['category_id'] = null;
            $computer['category_name'] = null;
            $computer['category_key'] = $uncategorizedKey;
            $computer['category_sort_order'] = null;
        }
    }
    unset($computer);
}

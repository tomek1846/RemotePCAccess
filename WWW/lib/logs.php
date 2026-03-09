<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/computers.php';

/**
 * Return list of supported log categories.
 */
function remoteaccessor_log_categories(): array
{
    return ['ERROR', 'WARNING', 'INFO', 'TASK'];
}

/**
 * Ensure the agent_logs table exists.
 */
function remoteaccessor_ensure_logs_schema(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $preferredCollation = remoteaccessor_logs_preferred_collation($pdo);
    $safeCollation = remoteaccessor_logs_safe_collation($preferredCollation);
    $charset = remoteaccessor_logs_collation_charset($pdo, $safeCollation) ?? 'utf8mb4';
    if (!preg_match('/^[0-9A-Za-z_]+$/', $charset)) {
        $charset = 'utf8mb4';
    }

    $sql = <<<SQL
        CREATE TABLE IF NOT EXISTS agent_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            agent_id BIGINT UNSIGNED NULL,
            application_id VARCHAR(32) NOT NULL,
            category VARCHAR(16) NOT NULL,
            message LONGTEXT NOT NULL,
            response_id VARCHAR(191) NULL,
            last_heartbeat_at DATETIME NULL,
            log_timestamp DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            context_json LONGTEXT NULL,
            KEY idx_agent_logs_application (application_id),
            KEY idx_agent_logs_category (category),
            KEY idx_agent_logs_timestamp (log_timestamp),
            KEY idx_agent_logs_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$safeCollation}
    SQL;

    $pdo->exec($sql);

    $currentCollation = remoteaccessor_logs_table_collation($pdo, 'agent_logs');
    if ($currentCollation && strcasecmp($currentCollation, $safeCollation) !== 0) {
        try {
            $pdo->exec(sprintf(
                'ALTER TABLE agent_logs CONVERT TO CHARACTER SET %s COLLATE %s',
                $charset,
                $safeCollation
            ));
        } catch (Throwable $e) {
        }
    }
    $ensured = true;
}

function remoteaccessor_logs_safe_collation(?string $collation): string
{
    if ($collation && preg_match('/^[0-9A-Za-z_]+$/', $collation)) {
        return $collation;
    }

    return 'utf8mb4_unicode_ci';
}

function remoteaccessor_logs_collation_charset(PDO $pdo, string $collation): ?string
{
    static $cache = [];

    $collationKey = strtolower($collation);
    if (array_key_exists($collationKey, $cache)) {
        return $cache[$collationKey];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT CHARACTER_SET_NAME FROM information_schema.COLLATIONS WHERE COLLATION_NAME = :collation LIMIT 1'
        );
        $stmt->execute([':collation' => $collation]);
        $charset = $stmt->fetchColumn();
        if (is_string($charset) && $charset !== '') {
            $cache[$collationKey] = $charset;
            return $charset;
        }
    } catch (Throwable $e) {
        /* Fall back to parsing below. */
    }

    $parts = explode('_', $collation);
    $charset = $parts[0] ?? 'utf8mb4';
    $cache[$collationKey] = $charset;

    return $charset;
}

function remoteaccessor_logs_table_collation(PDO $pdo, string $table): ?string
{
    static $cache = [];

    $tableKey = strtolower($table);
    if (array_key_exists($tableKey, $cache)) {
        return $cache[$tableKey];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1'
        );
        $stmt->execute([':table' => $table]);
        $collation = $stmt->fetchColumn();
        if (is_string($collation) && $collation !== '') {
            $cache[$tableKey] = $collation;
            return $collation;
        }
    } catch (Throwable $e) {
        /* Ignore lookup failures. */
    }

    $cache[$tableKey] = null;

    return null;
}

function remoteaccessor_logs_column_collation(PDO $pdo, string $table, string $column): ?string
{
    static $cache = [];

    $key = strtolower($table . '.' . $column);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column LIMIT 1'
        );
        $stmt->execute([
            ':table' => $table,
            ':column' => $column,
        ]);
        $collation = $stmt->fetchColumn();
        if (is_string($collation) && $collation !== '') {
            $cache[$key] = $collation;
            return $collation;
        }
    } catch (Throwable $e) {
        /* Ignore lookup failures. */
    }

    $cache[$key] = null;

    return null;
}

function remoteaccessor_logs_preferred_collation(PDO $pdo): string
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    foreach ([
        ['agents', 'application_id'],
        ['agent_logs', 'application_id'],
    ] as [$table, $column]) {
        $collation = remoteaccessor_logs_column_collation($pdo, $table, $column);
        if ($collation) {
            return $cache = $collation;
        }
    }

    $tableCollation = remoteaccessor_logs_table_collation($pdo, 'agents');
    if ($tableCollation) {
        return $cache = $tableCollation;
    }

    return $cache = 'utf8mb4_unicode_ci';
}

function remoteaccessor_logs_table_exists(PDO $pdo, string $table): bool
{
    static $cache = [];
    $table = strtolower($table);
    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name LIMIT 1'
        );
        $stmt->execute([':name' => $table]);
        $cache[$table] = (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        $cache[$table] = false;
    }

    return $cache[$table];
}

function remoteaccessor_normalize_log_category(?string $category): ?string
{
    if ($category === null) {
        return null;
    }

    $normalized = strtoupper(trim($category));
    return in_array($normalized, remoteaccessor_log_categories(), true) ? $normalized : null;
}

function remoteaccessor_parse_log_datetime($value): ?DateTimeImmutable
{
    if ($value instanceof DateTimeImmutable) {
        return $value;
    }

    if ($value instanceof DateTimeInterface) {
        return DateTimeImmutable::createFromInterface($value);
    }

    if (!is_string($value)) {
        return null;
    }

    $value = trim($value);
    if ($value === '') {
        return null;
    }

    try {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    } catch (Exception $e) {
        return null;
    }
}

function remoteaccessor_log_datetime_for_db(?DateTimeImmutable $dt): ?string
{
    return $dt ? $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null;
}

function remoteaccessor_log_datetime_iso(?DateTimeImmutable $dt): ?string
{
    return $dt ? $dt->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM) : null;
}

function remoteaccessor_log_priority(string $category, string $state): string
{
    $category = strtoupper($category);
    $state = strtolower($state);
    return match ($category) {
        'ERROR' => $state === 'offline' ? 'critical' : 'high',
        'WARNING' => $state === 'offline' ? 'high' : 'medium',
        'TASK' => 'medium',
        default => 'low',
    };
}

function remoteaccessor_log_insight(string $category, string $state, ?int $ageSeconds): string
{
    $category = strtoupper($category);
    $state = strtolower($state);

    if ($category === 'ERROR') {
        if ($state === 'offline') {
            return 'Krytyczny błąd oraz agent offline – natychmiast sprawdź połączenie i stan urządzenia.';
        }
        if ($ageSeconds !== null && $ageSeconds < 300) {
            return 'Świeży błąd – zalecana natychmiastowa diagnostyka.';
        }
        return 'Błąd wymaga analizy logów i weryfikacji ostatnich zmian na komputerze.';
    }

    if ($category === 'WARNING') {
        return 'Ostrzeżenie – monitoruj sytuację i przygotuj działania zapobiegawcze.';
    }

    if ($category === 'TASK') {
        return 'Informacja o zadaniu – obserwuj postęp i upewnij się, że agent pozostaje online.';
    }

    return 'Informacja diagnostyczna – użyj do monitorowania aktywności agenta.';
}

function remoteaccessor_prepare_log_filters(PDO $pdo, array $filters): array
{
    $normalized = [
        'application_id' => isset($filters['application_id']) && $filters['application_id'] !== ''
            ? trim((string) $filters['application_id'])
            : null,
        'categories' => [],
        'search' => isset($filters['search']) ? trim((string) $filters['search']) : null,
        'since' => null,
        'until' => null,
        'ids' => [],
        'sort' => isset($filters['sort']) ? strtolower(trim((string) $filters['sort'])) : 'newest',
        'action_id' => null,
        'limit' => isset($filters['limit']) ? (int) $filters['limit'] : 100,
        'offset' => isset($filters['offset']) ? (int) $filters['offset'] : 0,
    ];

    if (!empty($filters['categories'])) {
        $source = is_array($filters['categories']) ? $filters['categories'] : explode(',', (string) $filters['categories']);
        foreach ($source as $item) {
            $cat = remoteaccessor_normalize_log_category(is_string($item) ? $item : (string) $item);
            if ($cat) {
                $normalized['categories'][$cat] = true;
            }
        }
    }

    if (!empty($filters['ids'])) {
        $ids = is_array($filters['ids']) ? $filters['ids'] : explode(',', (string) $filters['ids']);
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $normalized['ids'][$id] = true;
            }
        }
    }

    if (array_key_exists('action_id', $filters)) {
        $actionRaw = is_array($filters['action_id']) ? reset($filters['action_id']) : $filters['action_id'];
        $actionRaw = trim((string) $actionRaw);
        if ($actionRaw !== '' && ctype_digit($actionRaw)) {
            $normalized['action_id'] = (int) $actionRaw;
            if ($normalized['action_id'] <= 0) {
                $normalized['action_id'] = null;
            }
        }
    }

    if (!empty($filters['since'])) {
        $since = remoteaccessor_parse_log_datetime($filters['since']);
        if ($since) {
            $normalized['since'] = $since;
        }
    }

    if (!empty($filters['until'])) {
        $until = remoteaccessor_parse_log_datetime($filters['until']);
        if ($until) {
            $normalized['until'] = $until;
        }
    }

    if ($normalized['limit'] <= 0) {
        $normalized['limit'] = 100;
    }
    $normalized['limit'] = min($normalized['limit'], 500);
    if ($normalized['offset'] < 0) {
        $normalized['offset'] = 0;
    }

    $capabilities = [
        'labels' => remoteaccessor_logs_table_exists($pdo, 'agent_labels'),
        'status' => remoteaccessor_logs_table_exists($pdo, 'agent_status'),
    ];

    $applicationCollation = remoteaccessor_logs_safe_collation(remoteaccessor_logs_preferred_collation($pdo));
    $collateExpr = ' COLLATE ' . $applicationCollation;

    $joins = ['LEFT JOIN agents a ON a.application_id' . $collateExpr . ' = l.application_id' . $collateExpr];
    $select = [
        'l.id',
        'l.agent_id',
        'l.application_id',
        'l.category',
        'l.message',
        'l.response_id',
        'l.last_heartbeat_at',
        'l.log_timestamp',
        'l.created_at',
        'l.context_json',
        'a.computer_name',
        'a.hostname',
        'a.display_timezone',
    ];

    if ($capabilities['labels']) {
        $joins[] = 'LEFT JOIN (
            SELECT agent_id, MAX(display_name) AS display_name
            FROM agent_labels
            GROUP BY agent_id
        ) lbl ON lbl.agent_id = a.id';
        $select[] = 'lbl.display_name AS custom_display_name';
    } else {
        $select[] = 'NULL AS custom_display_name';
    }

    if ($capabilities['status']) {
        $joins[] = 'LEFT JOIN agent_status st ON st.agent_id = a.id';
        $select[] = 'st.last_status AS status_last_status';
        $select[] = 'st.last_heartbeat_at AS status_last_heartbeat_at';
        $select[] = 'st.status_changed_at AS status_status_changed_at';
        $select[] = 'st.heartbeat_interval_seconds AS status_heartbeat_interval_seconds';
    } else {
        $select[] = 'NULL AS status_last_status';
        $select[] = 'NULL AS status_last_heartbeat_at';
        $select[] = 'NULL AS status_status_changed_at';
        $select[] = 'NULL AS status_heartbeat_interval_seconds';
    }

    $conditions = [];
    $params = [];

    if ($normalized['application_id']) {
        $conditions[] = 'l.application_id = :application_id';
        $params[':application_id'] = $normalized['application_id'];
    }

    if ($normalized['categories']) {
        $placeholders = [];
        $i = 0;
        foreach (array_keys($normalized['categories']) as $category) {
            $placeholder = ':cat' . $i++;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $category;
        }
        if ($placeholders) {
            $conditions[] = 'l.category IN (' . implode(',', $placeholders) . ')';
        }
    }

    if ($normalized['ids']) {
        $placeholders = [];
        $i = 0;
        foreach (array_keys($normalized['ids']) as $id) {
            $placeholder = ':log_id' . $i++;
            $placeholders[] = $placeholder;
            $params[$placeholder] = (int) $id;
        }
        if ($placeholders) {
            $conditions[] = 'l.id IN (' . implode(',', $placeholders) . ')';
        }
    }

    if ($normalized['action_id']) {
        $conditions[] = '(l.response_id = :action_id_response
            OR (l.context_json IS NOT NULL AND (l.context_json LIKE :action_id_like_numeric
                OR l.context_json LIKE :action_id_like_string
                OR l.context_json LIKE :action_id_like_camel
                OR l.context_json LIKE :action_id_like_camel_string)))';
        $params[':action_id_response'] = (string) $normalized['action_id'];
        $params[':action_id_like_numeric'] = '%"action_id":' . $normalized['action_id'] . '%';
        $params[':action_id_like_string'] = '%"action_id":"' . $normalized['action_id'] . '"%';
        $params[':action_id_like_camel'] = '%"actionId":' . $normalized['action_id'] . '%';
        $params[':action_id_like_camel_string'] = '%"actionId":"' . $normalized['action_id'] . '"%';
    }

    if ($normalized['search']) {
        $searchColumns = [
            'l.message',
            'l.response_id',
            'l.application_id',
            'a.computer_name',
            'a.hostname',
        ];
        if ($capabilities['labels']) {
            $searchColumns[] = 'lbl.display_name';
        }
        $likeParts = array_map(static fn(string $column) => $column . ' LIKE :search', $searchColumns);
        $conditions[] = '(' . implode(' OR ', $likeParts) . ')';
        $params[':search'] = '%' . $normalized['search'] . '%';
    }

    if ($normalized['since']) {
        $conditions[] = 'l.log_timestamp >= :since';
        $params[':since'] = remoteaccessor_log_datetime_for_db($normalized['since']);
    }

    if ($normalized['until']) {
        $conditions[] = 'l.log_timestamp <= :until';
        $params[':until'] = remoteaccessor_log_datetime_for_db($normalized['until']);
    }

    $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

    $order = match ($normalized['sort']) {
        'oldest' => 'ORDER BY l.log_timestamp ASC, l.id ASC',
        'severity' => "ORDER BY FIELD(l.category, 'ERROR','WARNING','TASK','INFO'), l.log_timestamp DESC",
        default => 'ORDER BY l.log_timestamp DESC, l.id DESC',
    };

    return [
        'filters' => $normalized,
        'select' => implode(', ', $select),
        'joins' => implode(' ', $joins),
        'where' => $where,
        'order' => $order,
        'params' => $params,
        'capabilities' => $capabilities,
    ];
}

function remoteaccessor_execute_log_query(PDO $pdo, array $parts, bool $withLimit = true): array
{
    remoteaccessor_ensure_logs_schema($pdo);

    $sql = 'SELECT ' . $parts['select'] . ' FROM agent_logs l ' . $parts['joins'] . ' ' . $parts['where'] . ' ' . $parts['order'];
    if ($withLimit) {
        $sql .= ' LIMIT :limit OFFSET :offset';
    }

    $stmt = $pdo->prepare($sql);

    foreach ($parts['params'] as $key => $value) {
        if (is_int($value)) {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        } else {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
    }

    if ($withLimit) {
        $stmt->bindValue(':limit', $parts['filters']['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $parts['filters']['offset'], PDO::PARAM_INT);
    }

    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $items = [];
    foreach ($rows as $row) {
        $items[] = remoteaccessor_normalize_log_row($row);
    }

    return $items;
}

function remoteaccessor_normalize_log_row(array $row): array
{
    $logTimestamp = remoteaccessor_parse_log_datetime($row['log_timestamp'] ?? null)
        ?: remoteaccessor_parse_log_datetime($row['created_at'] ?? null);
    $createdAt = remoteaccessor_parse_log_datetime($row['created_at'] ?? null);
    $lastHeartbeat = remoteaccessor_parse_log_datetime($row['last_heartbeat_at'] ?? null);
    $displayTimezone = $row['display_timezone'] ?? null;

    $statusSummaryRaw = [
        'status' => [
            'last_status' => $row['status_last_status'] ?? null,
            'last_heartbeat_at' => $row['status_last_heartbeat_at'] ?? null,
            'status_changed_at' => $row['status_status_changed_at'] ?? null,
        ],
    ];
    if (isset($row['status_heartbeat_interval_seconds'])) {
        $statusSummaryRaw['status']['heartbeat_interval_seconds'] = $row['status_heartbeat_interval_seconds'];
    }
    $threshold = max((int) ($row['status_heartbeat_interval_seconds'] ?? 0), 7);
    $statusSummary = determine_status($statusSummaryRaw, $threshold);
    $statusSummary['last_status'] = $statusSummary['last_status'] ?? ($row['status_last_status'] ?? null);

    $lastHeartbeatSummary = $statusSummary['last_heartbeat'] ?? null;
    $statusChangedSummary = $statusSummary['status_changed_at'] ?? null;

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $ageSeconds = $logTimestamp ? max(0, $now->getTimestamp() - $logTimestamp->getTimestamp()) : null;
    $ageLabel = $logTimestamp ? diff_for_humans($logTimestamp, $now) : null;

    $context = [];
    if (!empty($row['context_json'])) {
        try {
            $decoded = json_decode($row['context_json'], true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                unset($decoded['token']);
                $context = $decoded;
            }
        } catch (Throwable $e) {
            $context = [];
        }
    }

    $agentName = $row['custom_display_name'] ?? null;
    if (!$agentName || trim((string) $agentName) === '') {
        $agentName = $row['computer_name'] ?? $row['hostname'] ?? $row['application_id'] ?? 'Agent';
    }

    $state = $statusSummary['state'] ?? 'unknown';
    $priority = remoteaccessor_log_priority((string) ($row['category'] ?? 'INFO'), (string) $state);
    $insight = remoteaccessor_log_insight((string) ($row['category'] ?? 'INFO'), (string) $state, $ageSeconds);

    return [
        'id' => isset($row['id']) ? (int) $row['id'] : null,
        'application_id' => $row['application_id'] ?? null,
        'agent_id' => isset($row['agent_id']) ? (int) $row['agent_id'] : null,
        'category' => $row['category'] ?? 'INFO',
        'message' => $row['message'] ?? '',
        'response_id' => $row['response_id'] ?? null,
        'last_heartbeat_at' => remoteaccessor_log_datetime_iso($lastHeartbeat),
        'log_timestamp' => remoteaccessor_log_datetime_iso($logTimestamp),
        'log_timestamp_label' => $logTimestamp ? format_datetime($logTimestamp, $displayTimezone) : null,
        'log_timestamp_ago' => $ageLabel,
        'created_at' => remoteaccessor_log_datetime_iso($createdAt),
        'created_at_label' => $createdAt ? format_datetime($createdAt, $displayTimezone) : null,
        'age_seconds' => $ageSeconds,
        'agent' => [
            'display_name' => $agentName,
            'computer_name' => $row['computer_name'] ?? null,
            'hostname' => $row['hostname'] ?? null,
            'timezone' => $displayTimezone,
        ],
        'status_summary' => [
            'state' => $state,
            'label' => $statusSummary['label'] ?? null,
            'is_stale' => $statusSummary['is_stale'] ?? false,
            'last_status' => $statusSummary['last_status'] ?? null,
            'last_heartbeat' => $lastHeartbeatSummary instanceof DateTimeImmutable
                ? remoteaccessor_log_datetime_iso($lastHeartbeatSummary)
                : null,
            'last_heartbeat_label' => $lastHeartbeatSummary instanceof DateTimeImmutable
                ? format_datetime($lastHeartbeatSummary, $displayTimezone)
                : null,
            'last_heartbeat_ago' => $lastHeartbeatSummary instanceof DateTimeImmutable
                ? diff_for_humans($lastHeartbeatSummary)
                : null,
            'status_changed_at' => $statusChangedSummary instanceof DateTimeImmutable
                ? remoteaccessor_log_datetime_iso($statusChangedSummary)
                : null,
            'status_changed_label' => $statusChangedSummary instanceof DateTimeImmutable
                ? format_datetime($statusChangedSummary, $displayTimezone)
                : null,
            'threshold' => $statusSummary['threshold'] ?? $threshold,
        ],
        'context' => $context,
        'priority' => $priority,
        'insight' => $insight,
    ];
}

function remoteaccessor_fetch_logs(PDO $pdo, array $filters = [], bool $withSummary = true): array
{
    $parts = remoteaccessor_prepare_log_filters($pdo, $filters);
    $items = remoteaccessor_execute_log_query($pdo, $parts, true);

    if (!$withSummary) {
        return [
            'items' => $items,
            'filters' => $parts['filters'],
        ];
    }

    $countParts = $parts;
    $countSql = 'SELECT COUNT(DISTINCT l.id) FROM agent_logs l ' . $countParts['joins'] . ' ' . $countParts['where'];
    $countStmt = $pdo->prepare($countSql);
    foreach ($countParts['params'] as $key => $value) {
        if (is_int($value)) {
            $countStmt->bindValue($key, $value, PDO::PARAM_INT);
        } else {
            $countStmt->bindValue($key, $value, PDO::PARAM_STR);
        }
    }
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $counts = array_fill_keys(remoteaccessor_log_categories(), 0);
    $countsSql = 'SELECT l.category, COUNT(DISTINCT l.id) AS total FROM agent_logs l '
        . $countParts['joins'] . ' ' . $countParts['where'] . ' GROUP BY l.category';
    $countsStmt = $pdo->prepare($countsSql);
    foreach ($countParts['params'] as $key => $value) {
        if (is_int($value)) {
            $countsStmt->bindValue($key, $value, PDO::PARAM_INT);
        } else {
            $countsStmt->bindValue($key, $value, PDO::PARAM_STR);
        }
    }
    $countsStmt->execute();
    while ($row = $countsStmt->fetch(PDO::FETCH_ASSOC)) {
        $category = $row['category'] ?? '';
        if (isset($counts[$category])) {
            $counts[$category] = (int) $row['total'];
        }
    }

    $stateCounts = [
        'online' => 0,
        'offline' => 0,
        'unknown' => 0,
    ];
    foreach ($items as $item) {
        $state = $item['status_summary']['state'] ?? 'unknown';
        if (!isset($stateCounts[$state])) {
            $stateCounts[$state] = 0;
        }
        $stateCounts[$state]++;
    }

    $latestTimestamp = null;
    if ($items) {
        $latestTimestamp = $items[0]['log_timestamp'] ?? null;
    }

    return [
        'items' => $items,
        'total' => $total,
        'counts' => $counts,
        'state_counts' => $stateCounts,
        'latest_log_timestamp' => $latestTimestamp,
        'filters' => $parts['filters'],
    ];
}

function remoteaccessor_store_agent_log(PDO $pdo, array $data): ?array
{
    remoteaccessor_ensure_logs_schema($pdo);

    $agentId = $data['agent_id'] ?? null;
    $applicationId = trim((string) ($data['application_id'] ?? ''));
    $category = remoteaccessor_normalize_log_category($data['category'] ?? null) ?? 'INFO';
    $message = trim((string) ($data['message'] ?? ''));
    if ($message === '') {
        $message = '[empty]';
    }
    $logTimestamp = remoteaccessor_parse_log_datetime($data['log_timestamp'] ?? null) ?: new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $lastHeartbeat = remoteaccessor_parse_log_datetime($data['last_heartbeat_at'] ?? null);
    $responseId = isset($data['response_id']) && $data['response_id'] !== '' ? trim((string) $data['response_id']) : null;
    $context = $data['context'] ?? null;

    $contextJson = null;
    if ($context !== null) {
        if (is_array($context)) {
            unset($context['token']);
            try {
                $contextJson = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (Throwable $e) {
                $contextJson = null;
            }
        } elseif (is_string($context)) {
            $contextJson = $context;
        }
    }

    $insert = $pdo->prepare(
        'INSERT INTO agent_logs (agent_id, application_id, category, message, response_id, last_heartbeat_at, log_timestamp, context_json)
         VALUES (:agent_id, :application_id, :category, :message, :response_id, :last_heartbeat_at, :log_timestamp, :context_json)'
    );
    $insert->execute([
        ':agent_id' => $agentId,
        ':application_id' => $applicationId,
        ':category' => $category,
        ':message' => $message,
        ':response_id' => $responseId,
        ':last_heartbeat_at' => remoteaccessor_log_datetime_for_db($lastHeartbeat),
        ':log_timestamp' => remoteaccessor_log_datetime_for_db($logTimestamp) ?? date('Y-m-d H:i:s'),
        ':context_json' => $contextJson,
    ]);

    $id = (int) $pdo->lastInsertId();
    if ($id <= 0) {
        return null;
    }

    $result = remoteaccessor_fetch_logs($pdo, ['ids' => [$id], 'limit' => 1], false);
    return $result['items'][0] ?? null;
}
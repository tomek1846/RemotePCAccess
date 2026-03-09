<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/admin.php';

function block_template_mandatory_whitelist(): array
{
    return [
        'tomekf1846.pl',
        '*.tomekf1846.pl',
        'tomekf1846.com.pl',
        '*.tomekf1846.com.pl',
    ];
}

function block_template_is_protected_block_target(string $pattern): bool
{
    $normalized = strtolower(trim($pattern));
    if ($normalized === '') {
        return false;
    }

    $protected = ['tomekf1846.pl', 'tomekf1846.com.pl'];
    foreach ($protected as $domain) {
        if ($normalized === $domain) {
            return true;
        }

        if (str_starts_with($normalized, '*.') && substr($normalized, 2) === $domain) {
            return true;
        }

        if (str_ends_with($normalized, '.' . $domain)) {
            return true;
        }

        if (str_contains($normalized, $domain)) {
            return true;
        }
    }

    return false;
}

function block_template_available_icons(): array
{
    return [
        '🟥' => 'czerwony',
        '🟧' => 'pomarańczowy',
        '🟨' => 'żółty',
        '🟩' => 'zielony',
        '🟦' => 'niebieski',
        '🟪' => 'fioletowy',
        '⬛' => 'czarny',
        '⬜' => 'biały',
        '🟫' => 'brązowy',
    ];
}

function block_template_mode_catalog(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $educationDomains = [
        'chat.openai.com',
        'api.openai.com',
        'platform.openai.com',
        'gemini.google.com',
        'bard.google.com',
        'claude.ai',
        'poe.com',
        'character.ai',
        'copilot.microsoft.com',
        'github.com',
        'copilot.github.com',
        'meta.ai',
    ];

    $adultDomains = [
        'pornhub.com',
        'www.pornhub.com',
        'xvideos.com',
        'xnxx.com',
        'redtube.com',
        'onlyfans.com',
        'chaturbate.com',
        'youjizz.com',
        'youporn.com',
        'xhamster.com',
        'spankbang.com',
        'manyvids.com',
    ];

    $strictSafety = array_merge($adultDomains, [
        'discord.com',
        'ptb.discord.com',
        'canary.discord.com',
        'discordapp.com',
        'instagram.com',
        'www.instagram.com',
        'tiktok.com',
        'www.tiktok.com',
        'reddit.com',
        'www.reddit.com',
        'twitter.com',
        'x.com',
        'facebook.com',
        'www.facebook.com',
        'messenger.com',
        'snapchat.com',
        'telegram.org',
    ]);

    $catalog = [
        'Dostęp do internetu' => [
            'icon' => '🟩',
            'description' => 'Pełny dostęp do wszystkich stron internetowych.',
            'blocked_domains' => [],
            'blocked_wildcards' => [],
            'blocked_regex' => [],
            'whitelist' => [],
            'note' => 'Brak dodatkowych ograniczeń filtrowania.',
        ],
        'Tryb edukacyjny' => [
            'icon' => '🟦',
            'description' => 'Ogranicza dostęp do narzędzi AI i czatów generatywnych.',
            'blocked_domains' => array_values(array_unique($educationDomains)),
            'blocked_wildcards' => [],
            'blocked_regex' => [],
            'whitelist' => [],
            'note' => 'Zablokowane popularne serwisy AI i platformy pobierania treści.',
        ],
        'Bezpieczny internet' => [
            'icon' => '🟧',
            'description' => 'Blokuje najpopularniejsze serwisy dla dorosłych.',
            'blocked_domains' => array_values(array_unique($adultDomains)),
            'blocked_wildcards' => [],
            'blocked_regex' => [],
            'whitelist' => [],
            'note' => 'Tryb ochronny eliminujący treści nieodpowiednie.',
        ],
        'Bezpieczny internet+' => [
            'icon' => '🟥',
            'description' => 'Rygorystyczne blokady dodatkowo ograniczające portale społecznościowe.',
            'blocked_domains' => array_values(array_unique($strictSafety)),
            'blocked_wildcards' => [],
            'blocked_regex' => [],
            'whitelist' => [],
            'note' => 'Najbardziej restrykcyjny tryb ochronny obejmujący portale społecznościowe.',
        ],
        'Bezpieczny Tryb edukacyjny' => [
            'icon' => '🟨',
            'description' => 'Połączenie blokad edukacyjnych i filtrowania treści.',
            'blocked_domains' => array_values(array_unique(array_merge($educationDomains, $adultDomains))),
            'blocked_wildcards' => [],
            'blocked_regex' => [],
            'whitelist' => [],
            'note' => 'Łączy ograniczenia edukacyjne z filtrowaniem treści dla dorosłych.',
        ],
        'Bezpieczny+ Tryb edukacyjny' => [
            'icon' => '🟪',
            'description' => 'Najbardziej wymagający tryb edukacyjny z pełną ochroną.',
            'blocked_domains' => array_values(array_unique(array_merge($educationDomains, $strictSafety))),
            'blocked_wildcards' => [],
            'blocked_regex' => [],
            'whitelist' => [],
            'note' => 'Łączy blokady edukacyjne z bardzo restrykcyjną ochroną.',
        ],
        'Brak internetu' => [
            'icon' => '⬛',
            'description' => 'Całkowicie blokuje internet poza stronami systemowymi.',
            'blocked_domains' => [],
            'blocked_wildcards' => ['*'],
            'blocked_regex' => [],
            'whitelist' => block_template_mandatory_whitelist(),
            'note' => 'Dostęp ograniczony do witryn systemowych RemoteAccessor.',
        ],
    ];

    $cached = $catalog;

    return $cached;
}

function block_template_mode_definition(string $mode): array
{
    $catalog = block_template_mode_catalog();
    if (isset($catalog[$mode])) {
        $definition = $catalog[$mode];
        $definition['label'] = $mode;

        return $definition;
    }

    $fallback = $catalog['Dostęp do internetu'];
    $fallback['label'] = 'Dostęp do internetu';

    return $fallback;
}

function block_template_normalize_host_list(array $hosts): array
{
    $normalized = [];
    foreach ($hosts as $host) {
        if (!is_scalar($host)) {
            continue;
        }
        $value = trim((string) $host);
        if ($value === '') {
            continue;
        }
        $value = preg_replace('~^https?://~i', '', $value);
        if ($value === null) {
            $value = (string) $host;
        }
        $value = strtolower(trim($value));
        $value = trim($value, "/\t\r\n ");
        if ($value === '') {
            continue;
        }
        if (!isset($normalized[$value])) {
            $normalized[$value] = true;
        }
    }

    return array_keys($normalized);
}

function block_template_classify_block_entry(string $host): array
{
    $type = str_contains($host, '*') ? 'wildcard' : 'domain';

    return [
        'type' => $type,
        'pattern' => $host,
    ];
}

function block_template_decode_custom_rules(?string $json): array
{
    $defaults = [
        'base_mode' => 'Dostęp do internetu',
        'blocked' => [],
        'allowed' => [],
        'unblocked' => [],
    ];

    if ($json === null || $json === '') {
        return $defaults;
    }

    try {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        return $defaults;
    }

    if (!is_array($decoded)) {
        return $defaults;
    }

    $base = isset($decoded['base_mode']) ? (string) $decoded['base_mode'] : 'Dostęp do internetu';

    return [
        'base_mode' => $base !== '' ? $base : 'Dostęp do internetu',
        'blocked' => block_template_normalize_host_list($decoded['blocked'] ?? []),
        'allowed' => block_template_normalize_host_list($decoded['allowed'] ?? []),
        'unblocked' => block_template_normalize_host_list($decoded['unblocked'] ?? []),
    ];
}

function block_template_encode_custom_rules(array $rules): string
{
    $normalized = [
        'base_mode' => isset($rules['base_mode']) && is_string($rules['base_mode'])
            ? trim($rules['base_mode'])
            : 'Dostęp do internetu',
        'blocked' => block_template_normalize_host_list($rules['blocked'] ?? []),
        'allowed' => block_template_normalize_host_list($rules['allowed'] ?? []),
        'unblocked' => block_template_normalize_host_list($rules['unblocked'] ?? []),
    ];

    return json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function block_template_list_device_blocks(PDO $pdo, string $applicationId): array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('SELECT id, block_type, pattern, created_at FROM lock_device_blocks WHERE application_id = :app ORDER BY created_at DESC, id DESC');
    $stmt->execute([':app' => $applicationId]);

    $entries = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $entries[] = [
            'id' => isset($row['id']) ? (int) $row['id'] : null,
            'type' => isset($row['block_type']) ? (string) $row['block_type'] : 'domain',
            'pattern' => isset($row['pattern']) ? (string) $row['pattern'] : '',
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    return $entries;
}

function block_template_add_device_blocks(PDO $pdo, string $applicationId, array $hosts, ?int $accountId = null): array
{
    block_template_ensure_tables($pdo);
    $normalized = block_template_normalize_host_list($hosts);
    if (!$normalized) {
        return [];
    }

    $stmt = $pdo->prepare('INSERT INTO lock_device_blocks (application_id, block_type, pattern) VALUES (:app, :type, :pattern)');
    $added = [];

    foreach ($normalized as $host) {
        if (block_template_is_protected_block_target($host)) {
            throw new InvalidArgumentException('Nie można zablokować stron systemowych RemoteAccessor.');
        }

        $classification = block_template_classify_block_entry($host);
        try {
            $stmt->execute([
                ':app' => $applicationId,
                ':type' => $classification['type'],
                ':pattern' => $classification['pattern'],
            ]);
        } catch (Throwable $exception) {
            if (!($exception instanceof PDOException) || $exception->getCode() !== '23000') {
                throw $exception;
            }
            continue;
        }

        $added[] = [
            'id' => (int) $pdo->lastInsertId(),
            'type' => $classification['type'],
            'pattern' => $classification['pattern'],
        ];
    }

    if ($added) {
        admin_log_action('lock_template.device_block_added', [
            'application_id' => $applicationId,
            'count' => count($added),
            'account_id' => $accountId,
        ]);
    }

    return $added;
}

function block_template_remove_device_block(PDO $pdo, string $applicationId, int $blockId, ?int $accountId = null): bool
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('DELETE FROM lock_device_blocks WHERE id = :id AND application_id = :app');
    $stmt->execute([
        ':id' => $blockId,
        ':app' => $applicationId,
    ]);

    if ($stmt->rowCount() > 0) {
        admin_log_action('lock_template.device_block_removed', [
            'application_id' => $applicationId,
            'block_id' => $blockId,
            'account_id' => $accountId,
        ]);

        return true;
    }

    return false;
}

function block_template_list_device_unblocks(PDO $pdo, string $applicationId): array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('SELECT id, entry_type, pattern, created_at FROM lock_device_unblocks WHERE application_id = :app ORDER BY created_at DESC, id DESC');
    $stmt->execute([':app' => $applicationId]);

    $entries = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $entries[] = [
            'id' => isset($row['id']) ? (int) $row['id'] : null,
            'type' => isset($row['entry_type']) ? (string) $row['entry_type'] : 'domain',
            'pattern' => isset($row['pattern']) ? (string) $row['pattern'] : '',
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    return $entries;
}

function block_template_add_device_unblocks(PDO $pdo, string $applicationId, array $hosts, ?int $accountId = null): array
{
    block_template_ensure_tables($pdo);
    $normalized = block_template_normalize_host_list($hosts);
    if (!$normalized) {
        return [];
    }

    $stmt = $pdo->prepare('INSERT INTO lock_device_unblocks (application_id, entry_type, pattern) VALUES (:app, :type, :pattern)');
    $added = [];

    foreach ($normalized as $host) {
        $classification = block_template_classify_block_entry($host);
        try {
            $stmt->execute([
                ':app' => $applicationId,
                ':type' => $classification['type'],
                ':pattern' => $classification['pattern'],
            ]);
        } catch (Throwable $exception) {
            if (!($exception instanceof PDOException) || $exception->getCode() !== '23000') {
                throw $exception;
            }
            continue;
        }

        $added[] = [
            'id' => (int) $pdo->lastInsertId(),
            'type' => $classification['type'],
            'pattern' => $classification['pattern'],
        ];
    }

    if ($added) {
        admin_log_action('lock_template.device_unblock_added', [
            'application_id' => $applicationId,
            'count' => count($added),
            'account_id' => $accountId,
        ]);
    }

    return $added;
}

function block_template_remove_device_unblock(PDO $pdo, string $applicationId, int $entryId, ?int $accountId = null): bool
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('DELETE FROM lock_device_unblocks WHERE id = :id AND application_id = :app');
    $stmt->execute([
        ':id' => $entryId,
        ':app' => $applicationId,
    ]);

    if ($stmt->rowCount() > 0) {
        admin_log_action('lock_template.device_unblock_removed', [
            'application_id' => $applicationId,
            'entry_id' => $entryId,
            'account_id' => $accountId,
        ]);

        return true;
    }

    return false;
}

function block_template_safe_add_column(PDO $pdo, string $table, string $definition): void
{
    try {
        $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $definition);
    } catch (Throwable $exception) {
        $code = $exception instanceof PDOException ? $exception->getCode() : null;
        $message = $exception->getMessage();
        if ($code !== '42S21' && !str_contains((string) $message, 'Duplicate column')) {
            throw $exception;
        }
    }
}

function block_template_ensure_tables(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_device_modes (
            application_id VARCHAR(191) NOT NULL PRIMARY KEY,
            mode VARCHAR(191) NOT NULL,
            safe_home VARCHAR(1024) DEFAULT NULL,
            updated_by BIGINT UNSIGNED DEFAULT NULL,
            custom_mode_name VARCHAR(191) DEFAULT NULL,
            custom_icon VARCHAR(8) DEFAULT NULL,
            custom_rules_json LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_device_modes_account FOREIGN KEY (updated_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_device_modes (
            application_id VARCHAR(191) NOT NULL PRIMARY KEY,
            mode VARCHAR(191) NOT NULL,
            safe_home VARCHAR(1024) DEFAULT NULL,
            updated_by BIGINT UNSIGNED DEFAULT NULL,
            custom_mode_name VARCHAR(191) DEFAULT NULL,
            custom_icon VARCHAR(8) DEFAULT NULL,
            custom_rules_json LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_device_modes_account FOREIGN KEY (updated_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    try {
        $pdo->exec('ALTER TABLE lock_device_modes ADD COLUMN custom_mode_name VARCHAR(191) DEFAULT NULL');
    } catch (Throwable $exception) {
        /* Column already exists. */
    }

    try {
        $pdo->exec('ALTER TABLE lock_device_modes ADD COLUMN custom_icon VARCHAR(8) DEFAULT NULL');
    } catch (Throwable $exception) {
        /* Column already exists. */
    }

    try {
        $pdo->exec('ALTER TABLE lock_device_modes ADD COLUMN custom_rules_json LONGTEXT DEFAULT NULL');
    } catch (Throwable $exception) {
        /* Column already exists. */
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_alerts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            mode VARCHAR(191) DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            original_host VARCHAR(255) DEFAULT NULL,
            user_name VARCHAR(191) DEFAULT NULL,
            application_name VARCHAR(191) DEFAULT NULL,
            application_path LONGTEXT DEFAULT NULL,
            payload_json LONGTEXT DEFAULT NULL,
            reported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_alerts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            mode VARCHAR(191) DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            original_host VARCHAR(255) DEFAULT NULL,
            user_name VARCHAR(191) DEFAULT NULL,
            application_name VARCHAR(191) DEFAULT NULL,
            application_path LONGTEXT DEFAULT NULL,
            payload_json LONGTEXT DEFAULT NULL,
            reported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    block_template_safe_add_column($pdo, 'lock_alerts', 'user_name VARCHAR(191) DEFAULT NULL');
    block_template_safe_add_column($pdo, 'lock_alerts', 'application_name VARCHAR(191) DEFAULT NULL');
    block_template_safe_add_column($pdo, 'lock_alerts', 'application_path LONGTEXT DEFAULT NULL');

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_navigation_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            destination LONGTEXT DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            user_name VARCHAR(191) DEFAULT NULL,
            application_name VARCHAR(191) DEFAULT NULL,
            application_path LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_navigation_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            destination LONGTEXT DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            user_name VARCHAR(191) DEFAULT NULL,
            application_name VARCHAR(191) DEFAULT NULL,
            application_path LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    block_template_safe_add_column($pdo, 'lock_navigation_events', 'user_name VARCHAR(191) DEFAULT NULL');
    block_template_safe_add_column($pdo, 'lock_navigation_events', 'application_name VARCHAR(191) DEFAULT NULL');
    block_template_safe_add_column($pdo, 'lock_navigation_events', 'application_path LONGTEXT DEFAULT NULL');

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_device_blocks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) NOT NULL,
            block_type VARCHAR(32) NOT NULL DEFAULT "domain",
            pattern VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_device_block (application_id, block_type, pattern)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_device_blocks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) NOT NULL,
            block_type VARCHAR(32) NOT NULL DEFAULT "domain",
            pattern VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_device_block (application_id, block_type, pattern)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_device_unblocks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) NOT NULL,
            entry_type VARCHAR(32) NOT NULL DEFAULT "domain",
            pattern VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_device_unblock (application_id, entry_type, pattern)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_device_unblocks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) NOT NULL,
            entry_type VARCHAR(32) NOT NULL DEFAULT "domain",
            pattern VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_device_unblock (application_id, entry_type, pattern)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    $ensured = true;
}

function block_template_get_device_mode(PDO $pdo, string $applicationId): ?array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('SELECT application_id, mode, safe_home, updated_at FROM lock_device_modes WHERE application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$row) {
        return null;
    }

    return [
        'application_id' => (string) $row['application_id'],
        'mode' => (string) $row['mode'],
        'safe_home' => $row['safe_home'] ?? null,
        'updated_at' => $row['updated_at'] ?? null,
        'custom_mode_name' => isset($row['custom_mode_name']) && $row['custom_mode_name'] !== null
            ? (string) $row['custom_mode_name']
            : null,
        'custom_icon' => isset($row['custom_icon']) && $row['custom_icon'] !== null
            ? (string) $row['custom_icon']
            : null,
        'custom_rules' => block_template_decode_custom_rules($row['custom_rules_json'] ?? null),
    ];
}

function block_template_list_device_modes(PDO $pdo, array $applicationIds): array
{
    block_template_ensure_tables($pdo);
    if (!$applicationIds) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($applicationIds), '?'));
    $stmt = $pdo->prepare('SELECT application_id, mode, safe_home, updated_at FROM lock_device_modes WHERE application_id IN (' . $placeholders . ')');
    foreach ($applicationIds as $index => $value) {
        $stmt->bindValue($index + 1, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $result = [];
    foreach ($rows as $row) {
        $result[$row['application_id']] = [
            'mode' => (string) $row['mode'],
            'safe_home' => $row['safe_home'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'custom_mode_name' => isset($row['custom_mode_name']) && $row['custom_mode_name'] !== null
                ? (string) $row['custom_mode_name']
                : null,
            'custom_icon' => isset($row['custom_icon']) && $row['custom_icon'] !== null
                ? (string) $row['custom_icon']
                : null,
            'custom_rules' => block_template_decode_custom_rules($row['custom_rules_json'] ?? null),
        ];
    }

    return $result;
}

function block_template_set_device_mode(PDO $pdo, string $applicationId, string $mode, ?string $safeHome, ?int $accountId, ?array $customConfig = null): void
{
    block_template_ensure_tables($pdo);
    $normalizedMode = trim($mode);
    if ($normalizedMode === '') {
        throw new InvalidArgumentException('Tryb musi zostać podany.');
    }
    $normalizedSafe = trim((string) ($safeHome ?? ''));
    if ($normalizedSafe === '') {
        $normalizedSafe = null;
    } elseif (!filter_var($normalizedSafe, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('Adres docelowy jest nieprawidłowy.');
    }

    $customName = null;
    $customIcon = null;
    $customRulesJson = null;

    if ($customConfig !== null && $normalizedMode === 'Opcje własne') {
        $customNameCandidate = isset($customConfig['name']) && is_string($customConfig['name'])
            ? trim($customConfig['name'])
            : '';
        if ($customNameCandidate === '') {
            throw new InvalidArgumentException('Własny tryb wymaga nazwy.');
        }

        $iconCandidate = isset($customConfig['icon']) && is_string($customConfig['icon'])
            ? trim($customConfig['icon'])
            : '';
        $availableIcons = block_template_available_icons();
        if ($iconCandidate === '' || !array_key_exists($iconCandidate, $availableIcons)) {
            $iconCandidate = '⬜';
        }

        $baseModeCandidate = isset($customConfig['base_mode']) && is_string($customConfig['base_mode'])
            ? trim($customConfig['base_mode'])
            : 'Dostęp do internetu';
        if ($baseModeCandidate === '') {
            $baseModeCandidate = 'Dostęp do internetu';
        }

        $customRules = [
            'base_mode' => $baseModeCandidate,
            'blocked' => block_template_normalize_host_list($customConfig['blocked'] ?? []),
            'allowed' => block_template_normalize_host_list($customConfig['allowed'] ?? []),
            'unblocked' => block_template_normalize_host_list($customConfig['unblocked'] ?? []),
        ];

        $customName = $customNameCandidate;
        $customIcon = $iconCandidate;
        $customRulesJson = block_template_encode_custom_rules($customRules);
    } elseif ($normalizedMode === 'Opcje własne') {
        throw new InvalidArgumentException('Konfiguracja własnego trybu jest wymagana.');
    }

    if ($normalizedMode !== 'Opcje własne') {
        $customRulesJson = null;
        $customName = null;
        $customIcon = null;
    }

    $existing = block_template_get_device_mode($pdo, $applicationId);
    if ($existing) {
        $stmt = $pdo->prepare('UPDATE lock_device_modes SET mode = :mode, safe_home = :home, updated_by = :account WHERE application_id = :app');
        $stmt->execute([
            ':mode' => $normalizedMode,
            ':home' => $normalizedSafe,
            ':account' => $accountId,
            ':app' => $applicationId,
        ]);
        $updateCustom = $pdo->prepare('UPDATE lock_device_modes SET custom_mode_name = :name, custom_icon = :icon, custom_rules_json = :rules WHERE application_id = :app');
        $updateCustom->execute([
            ':name' => $customName,
            ':icon' => $customIcon,
            ':rules' => $customRulesJson,
            ':app' => $applicationId,
        ]);
    } else {
        $stmt = $pdo->prepare('INSERT INTO lock_device_modes (application_id, mode, safe_home, updated_by, custom_mode_name, custom_icon, custom_rules_json) VALUES (:app, :mode, :home, :account, :name, :icon, :rules)');
        $stmt->execute([
            ':app' => $applicationId,
            ':mode' => $normalizedMode,
            ':home' => $normalizedSafe,
            ':account' => $accountId,
            ':name' => $customName,
            ':icon' => $customIcon,
            ':rules' => $customRulesJson,
        ]);
    }

    admin_log_action('lock_template.device_mode_updated', [
        'application_id' => $applicationId,
        'mode' => $normalizedMode,
        'account_id' => $accountId,
    ]);
}

function block_template_prepare_rule_set(string $mode, ?array $custom = null): array
{
    $definition = block_template_mode_definition($mode);
    $baseLabel = $definition['label'] ?? $mode;
    $icon = $definition['icon'] ?? null;

    $blockedDomains = block_template_normalize_host_list($definition['blocked_domains'] ?? []);
    $blockedWildcards = block_template_normalize_host_list($definition['blocked_wildcards'] ?? []);
    $blockedRegex = block_template_normalize_host_list($definition['blocked_regex'] ?? []);
    $whitelist = block_template_normalize_host_list($definition['whitelist'] ?? []);
    $note = (string) ($definition['note'] ?? '');
    $customName = null;
    $baseModeForCustom = 'Dostęp do internetu';

    if ($mode === 'Opcje własne' && $custom !== null) {
        $baseModeForCustom = isset($custom['base_mode']) && is_string($custom['base_mode'])
            ? trim($custom['base_mode'])
            : 'Dostęp do internetu';
        if ($baseModeForCustom === '') {
            $baseModeForCustom = 'Dostęp do internetu';
        }

        $baseDefinition = block_template_mode_definition($baseModeForCustom);
        $blockedDomains = block_template_normalize_host_list($baseDefinition['blocked_domains'] ?? []);
        $blockedWildcards = block_template_normalize_host_list($baseDefinition['blocked_wildcards'] ?? []);
        $blockedRegex = block_template_normalize_host_list($baseDefinition['blocked_regex'] ?? []);
        $whitelist = block_template_normalize_host_list($baseDefinition['whitelist'] ?? []);
        $note = (string) ($baseDefinition['note'] ?? '');

        $customBlocked = block_template_normalize_host_list($custom['blocked'] ?? []);
        if ($customBlocked) {
            $blockedDomains = array_values(array_unique(array_merge($blockedDomains, $customBlocked)));
        }

        $customAllowed = block_template_normalize_host_list($custom['allowed'] ?? []);
        if ($customAllowed) {
            $whitelist = array_values(array_unique(array_merge($whitelist, $customAllowed)));
        }

        $customRemove = block_template_normalize_host_list($custom['unblocked'] ?? []);
        if ($customRemove) {
            $blockedDomains = array_values(array_filter($blockedDomains, static function (string $domain) use ($customRemove): bool {
                return !in_array($domain, $customRemove, true);
            }));
            $blockedWildcards = array_values(array_filter($blockedWildcards, static function (string $pattern) use ($customRemove): bool {
                return !in_array($pattern, $customRemove, true);
            }));
            $blockedRegex = array_values(array_filter($blockedRegex, static function (string $pattern) use ($customRemove): bool {
                return !in_array($pattern, $customRemove, true);
            }));
        }

        if (!empty($custom['name']) && is_string($custom['name'])) {
            $customName = trim($custom['name']);
        }

        if (!empty($custom['icon']) && is_string($custom['icon'])) {
            $iconCandidate = trim($custom['icon']);
            if ($iconCandidate !== '') {
                $icon = $iconCandidate;
            }
        }

        $whitelist = array_values(array_unique(array_merge($whitelist, block_template_mandatory_whitelist())));
        if ($customName) {
            $note = 'Tryb niestandardowy: ' . $customName;
        }
    } elseif ($mode === 'Brak internetu') {
        $whitelist = array_values(array_unique(array_merge($whitelist, block_template_mandatory_whitelist())));
    }

    $blocked = [];
    foreach ($blockedDomains as $domain) {
        $blocked[] = ['type' => 'domain', 'pattern' => $domain];
    }
    foreach ($blockedWildcards as $pattern) {
        $blocked[] = ['type' => 'wildcard', 'pattern' => $pattern];
    }
    foreach ($blockedRegex as $pattern) {
        $blocked[] = ['type' => 'url_regex', 'pattern' => $pattern];
    }

    return [
        'mode' => $mode,
        'label' => $baseLabel,
        'icon' => $icon,
        'blocked' => $blocked,
        'whitelist' => array_values(array_unique($whitelist)),
        'note' => $note,
        'custom_name' => $customName,
        'base_mode' => $baseModeForCustom,
    ];
}

function block_template_merge_quick_blocks(array $ruleSet, array $quickBlocks): array
{
    $ruleSet['quick_blocks'] = [];
    $existingKeys = [];

    foreach ($ruleSet['blocked'] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $type = isset($entry['type']) ? (string) $entry['type'] : 'domain';
        $pattern = isset($entry['pattern']) ? strtolower((string) $entry['pattern']) : '';
        if ($pattern !== '') {
            $existingKeys[$type . '|' . $pattern] = true;
        }
    }

    foreach ($quickBlocks as $block) {
        if (!is_array($block) || !isset($block['pattern'])) {
            continue;
        }
        $pattern = (string) $block['pattern'];
        if ($pattern === '') {
            continue;
        }
        $type = isset($block['type']) && in_array($block['type'], ['domain', 'wildcard', 'url_regex'], true)
            ? (string) $block['type']
            : 'domain';

        $ruleSet['quick_blocks'][] = [
            'id' => isset($block['id']) ? (int) $block['id'] : null,
            'type' => $type,
            'pattern' => $pattern,
            'created_at' => $block['created_at'] ?? null,
        ];

        $key = $type . '|' . strtolower($pattern);
        if (!isset($existingKeys[$key])) {
            $entry = [
                'type' => $type,
                'pattern' => $pattern,
                'source' => 'device',
            ];
            if (isset($block['id'])) {
                $entry['id'] = (int) $block['id'];
            }
            $ruleSet['blocked'][] = $entry;
            $existingKeys[$key] = true;
        }
    }

    return $ruleSet;
}

function block_template_apply_device_unblocks(array $ruleSet, array $unblocks): array
{
    $ruleSet['quick_unblocks'] = [];
    $blocked = $ruleSet['blocked'] ?? [];
    $whitelist = $ruleSet['whitelist'] ?? [];
    $whitelistLookup = [];

    foreach ($whitelist as $entry) {
        if (!is_scalar($entry)) {
            continue;
        }
        $key = strtolower((string) $entry);
        if ($key !== '') {
            $whitelistLookup[$key] = true;
        }
    }

    foreach ($unblocks as $entry) {
        if (!is_array($entry) || !isset($entry['pattern'])) {
            continue;
        }
        $pattern = (string) $entry['pattern'];
        if ($pattern === '') {
            continue;
        }
        $type = isset($entry['type']) && in_array($entry['type'], ['domain', 'wildcard'], true)
            ? (string) $entry['type']
            : 'domain';

        $ruleSet['quick_unblocks'][] = [
            'id' => isset($entry['id']) ? (int) $entry['id'] : null,
            'type' => $type,
            'pattern' => $pattern,
            'created_at' => $entry['created_at'] ?? null,
        ];

        $patternLower = strtolower($pattern);
        $blocked = array_values(array_filter($blocked, static function ($blockedEntry) use ($patternLower, $type): bool {
            if (!is_array($blockedEntry)) {
                return true;
            }
            $blockedPattern = strtolower((string) ($blockedEntry['pattern'] ?? ''));
            if ($blockedPattern === $patternLower) {
                return false;
            }
            if ($type === 'domain' && ($blockedEntry['type'] ?? '') === 'wildcard') {
                $suffix = substr($blockedPattern, 1);
                if ($suffix !== false && str_starts_with($blockedPattern, '*.') && str_ends_with($patternLower, $suffix)) {
                    return false;
                }
            }

            return true;
        }));

        if (!isset($whitelistLookup[$patternLower])) {
            $whitelist[] = $pattern;
            $whitelistLookup[$patternLower] = true;
        }
    }

    $ruleSet['blocked'] = $blocked;
    $ruleSet['whitelist'] = array_values(array_unique(array_filter($whitelist, 'is_scalar')));

    return $ruleSet;
}

function block_template_device_rule_set(PDO $pdo, string $applicationId): array
{
    block_template_ensure_tables($pdo);
    $config = block_template_get_device_mode($pdo, $applicationId);
    $quickBlocks = block_template_list_device_blocks($pdo, $applicationId);
    $quickUnblocks = block_template_list_device_unblocks($pdo, $applicationId);
    if (!$config) {
        $default = block_template_prepare_rule_set('Dostęp do internetu');
        $default['mode'] = 'Dostęp do internetu';
        $default['label'] = 'Dostęp do internetu';
        $default['icon'] = block_template_mode_definition('Dostęp do internetu')['icon'] ?? null;
        $default['safe_home'] = null;
        $default['updated_at'] = null;

        $merged = block_template_merge_quick_blocks($default, $quickBlocks);

        return block_template_apply_device_unblocks($merged, $quickUnblocks);
    }

    $customPayload = null;
    if (($config['mode'] ?? '') === 'Opcje własne') {
        $customPayload = $config['custom_rules'] ?? [];
        if ($customPayload === null) {
            $customPayload = [];
        }
        $customPayload['name'] = $config['custom_mode_name'] ?? null;
        $customPayload['icon'] = $config['custom_icon'] ?? null;
    }

    $ruleSet = block_template_prepare_rule_set((string) $config['mode'], $customPayload);
    $ruleSet['safe_home'] = $config['safe_home'] ?? null;
    $ruleSet['updated_at'] = $config['updated_at'] ?? null;

    $ruleSet = block_template_merge_quick_blocks($ruleSet, $quickBlocks);

    return block_template_apply_device_unblocks($ruleSet, $quickUnblocks);
}

function block_template_fetch_navigation_history(PDO $pdo, string $applicationId, array $filters = []): array
{
    block_template_ensure_tables($pdo);
    $limit = isset($filters['limit']) ? (int) $filters['limit'] : 200;
    if ($limit < 1) {
        $limit = 200;
    }
    $limit = min($limit, 500);
    $search = isset($filters['search']) ? trim((string) $filters['search']) : '';

    $sql = 'SELECT destination, original_url, user_name, application_name, application_path, created_at FROM lock_navigation_events WHERE application_id = :app';
    if ($search !== '') {
        $sql .= ' AND (destination LIKE :term_destination OR original_url LIKE :term_original OR user_name LIKE :term_user'
            . ' OR application_name LIKE :term_app_name OR application_path LIKE :term_app_path)';
    }
    $sql .= ' ORDER BY id DESC LIMIT :limit';

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':app', $applicationId, PDO::PARAM_STR);
    if ($search !== '') {
        $term = '%' . $search . '%';
        $stmt->bindValue(':term_destination', $term, PDO::PARAM_STR);
        $stmt->bindValue(':term_original', $term, PDO::PARAM_STR);
        $stmt->bindValue(':term_user', $term, PDO::PARAM_STR);
        $stmt->bindValue(':term_app_name', $term, PDO::PARAM_STR);
        $stmt->bindValue(':term_app_path', $term, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $entries = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $entries[] = [
            'destination' => $row['destination'] ?? null,
            'original_url' => $row['original_url'] ?? null,
            'user_name' => $row['user_name'] ?? null,
            'application_name' => $row['application_name'] ?? null,
            'application_path' => $row['application_path'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    return $entries;
}

function block_template_fetch_block_alerts(PDO $pdo, string $applicationId, array $filters = []): array
{
    block_template_ensure_tables($pdo);
    $limit = isset($filters['limit']) ? (int) $filters['limit'] : 200;
    if ($limit < 1) {
        $limit = 200;
    }
    $limit = min($limit, 500);
    $search = isset($filters['search']) ? trim((string) $filters['search']) : '';

    $sql = 'SELECT original_url, original_host, mode, user_name, application_name, application_path, payload_json, reported_at FROM lock_alerts WHERE application_id = :app';
    if ($search !== '') {
        $sql .= ' AND (original_url LIKE :term_url OR original_host LIKE :term_host OR user_name LIKE :term_user'
            . ' OR application_name LIKE :term_app_name OR application_path LIKE :term_app_path)';
    }
    $sql .= ' ORDER BY id DESC LIMIT :limit';

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':app', $applicationId, PDO::PARAM_STR);
    if ($search !== '') {
        $term = '%' . $search . '%';
        $stmt->bindValue(':term_url', $term, PDO::PARAM_STR);
        $stmt->bindValue(':term_host', $term, PDO::PARAM_STR);
        $stmt->bindValue(':term_user', $term, PDO::PARAM_STR);
        $stmt->bindValue(':term_app_name', $term, PDO::PARAM_STR);
        $stmt->bindValue(':term_app_path', $term, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $entries = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $payload = null;
        $payloadJson = $row['payload_json'] ?? null;
        if (is_string($payloadJson) && $payloadJson !== '') {
            try {
                $decoded = json_decode($payloadJson, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            } catch (Throwable $exception) {
                $payload = null;
            }
        }

        $entries[] = [
            'original_url' => $row['original_url'] ?? null,
            'original_host' => $row['original_host'] ?? null,
            'mode' => $row['mode'] ?? null,
            'reported_at' => $row['reported_at'] ?? null,
            'payload' => $payload,
            'reason' => isset($payload['reason']) ? (string) $payload['reason'] : null,
            'client_ip' => isset($payload['client_ip']) ? (string) $payload['client_ip'] : null,
            'user_name' => isset($row['user_name']) && $row['user_name'] !== null
                ? (string) $row['user_name']
                : (isset($payload['user_name'])
                    ? (string) $payload['user_name']
                    : (isset($payload['user']) ? (string) $payload['user'] : null)),
            'application_name' => isset($row['application_name']) && $row['application_name'] !== null
                ? (string) $row['application_name']
                : (isset($payload['application_name']) ? (string) $payload['application_name'] : null),
            'application_path' => isset($row['application_path']) && $row['application_path'] !== null
                ? (string) $row['application_path']
                : (isset($payload['application_path']) ? (string) $payload['application_path'] : null),
        ];
    }

    return $entries;
}

function block_template_log_alert(PDO $pdo, array $payload): void
{
    block_template_ensure_tables($pdo);
    $host = isset($payload['original_host']) ? (string) $payload['original_host'] : null;
    if ($host === null && isset($payload['host'])) {
        $host = (string) $payload['host'];
    }
    $stmt = $pdo->prepare('INSERT INTO lock_alerts (application_id, mode, original_url, original_host, user_name, application_name, application_path, payload_json) VALUES (:app, :mode, :url, :host, :user_name, :app_name, :app_path, :payload)');
    $stmt->execute([
        ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
        ':mode' => isset($payload['mode']) ? (string) $payload['mode'] : null,
        ':url' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
        ':host' => $host,
        ':user_name' => isset($payload['user_name'])
            ? (string) $payload['user_name']
            : (isset($payload['user']) ? (string) $payload['user'] : null),
        ':app_name' => isset($payload['application_name']) ? (string) $payload['application_name'] : null,
        ':app_path' => isset($payload['application_path']) ? (string) $payload['application_path'] : null,
        ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
}

function block_template_log_navigation(PDO $pdo, array $payload): void
{
    block_template_ensure_tables($pdo);
    $created = null;
    if (!empty($payload['clicked_at'])) {
        try {
            $timestamp = new DateTimeImmutable((string) $payload['clicked_at']);
            $created = $timestamp->format('Y-m-d H:i:s');
        } catch (Throwable $exception) {
            $created = null;
        }
    }

    if ($created !== null) {
        $stmt = $pdo->prepare('INSERT INTO lock_navigation_events (application_id, destination, original_url, user_name, application_name, application_path, created_at) VALUES (:app, :destination, :original, :user_name, :app_name, :app_path, :created)');
        $stmt->execute([
            ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
            ':destination' => isset($payload['destination']) ? (string) $payload['destination'] : null,
            ':original' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
            ':user_name' => isset($payload['user_name'])
                ? (string) $payload['user_name']
                : (isset($payload['user']) ? (string) $payload['user'] : null),
            ':app_name' => isset($payload['application_name']) ? (string) $payload['application_name'] : null,
            ':app_path' => isset($payload['application_path']) ? (string) $payload['application_path'] : null,
            ':created' => $created,
        ]);
    } else {
        $stmt = $pdo->prepare('INSERT INTO lock_navigation_events (application_id, destination, original_url, user_name, application_name, application_path) VALUES (:app, :destination, :original, :user_name, :app_name, :app_path)');
        $stmt->execute([
            ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
            ':destination' => isset($payload['destination']) ? (string) $payload['destination'] : null,
            ':original' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
            ':user_name' => isset($payload['user_name'])
                ? (string) $payload['user_name']
                : (isset($payload['user']) ? (string) $payload['user'] : null),
            ':app_name' => isset($payload['application_name']) ? (string) $payload['application_name'] : null,
            ':app_path' => isset($payload['application_path']) ? (string) $payload['application_path'] : null,
        ]);
    }
}

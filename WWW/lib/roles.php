<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';

function roles_permission_definitions(): array
{
    static $definitions = null;

    if ($definitions !== null) {
        return $definitions;
    }

    $definitions = [
        'global_lockdown' => [
            'group' => 'Blokady dostępu',
            'label' => 'Całkowita blokada dostępu',
            'description' => 'Wyłącza wszystkie moduły i pokazuje komunikat o blokadzie.',
            'status_note' => 'Komputer pozostaje widoczny na liście, ale użytkownik zobaczy komunikat o blokadzie.',
            'quick_actions_exempt' => true,
        ],
        'is_visible' => [
            'group' => 'Blokady dostępu',
            'label' => 'Wyświetlany w panelu użytkownika',
            'description' => 'Ukryj komputer na liście głównej.',
            'quick_actions_exempt' => true,
        ],
        'home_access' => [
            'group' => 'Strona główna',
            'label' => 'Dostęp do strony głównej komputera',
            'description' => 'Pozwala otwierać kartę szczegółów komputera.',
        ],
        'can_manage_autostart' => [
            'group' => 'Strona główna',
            'label' => 'Sterowanie autostartem',
            'description' => 'Pozwala zarządzać autostartem agenta.',
            'requires' => ['home_access'],
            'visibility_key' => 'home_autostart_visible',
            'visibility_mode' => 'tri',
        ],
        'can_request_admin' => [
            'group' => 'Strona główna',
            'label' => 'Wymuszanie trybu administratora',
            'description' => 'Pozwala uruchomić agenta z uprawnieniami administratora.',
            'requires' => ['home_access'],
            'visibility_key' => 'home_admin_request_visible',
            'visibility_mode' => 'tri',
        ],
        'can_manage' => [
            'group' => 'Strona główna',
            'label' => 'Panel zarządzania',
            'description' => 'Udostępnia sekcję z poleceniami zdalnymi.',
            'requires' => ['home_access'],
            'visibility_key' => 'home_manage_panel_visible',
            'visibility_mode' => 'tri',
        ],
        'can_rename' => [
            'group' => 'Strona główna',
            'label' => 'Zmiana nazwy komputera',
            'description' => 'Pozwala zmienić nazwę widoczną w panelu.',
            'requires' => ['home_access'],
            'visibility_key' => 'home_rename_visible',
            'visibility_mode' => 'tri',
        ],
        'home_media_zone' => [
            'group' => 'Strona główna',
            'label' => 'Strefa multimediów',
            'description' => 'Udostępnia widżet multimediów i podgląd wideo.',
            'requires' => ['home_access'],
        ],
        'home_agent_info' => [
            'group' => 'Strona główna',
            'label' => 'Informacje o agencie',
            'description' => 'Pokazuje szczegóły techniczne agenta.',
            'requires' => ['home_access'],
            'visibility_key' => 'home_agent_info_visible',
            'visibility_mode' => 'tri',
        ],
        'home_credentials' => [
            'group' => 'Strona główna',
            'label' => 'Dane uwierzytelniające',
            'description' => 'Umożliwia podgląd tokenu i identyfikatora agenta.',
            'requires' => ['home_access'],
            'visibility_key' => 'home_credentials_visible',
            'visibility_mode' => 'tri',
        ],
        'home_metadata' => [
            'group' => 'Strona główna',
            'label' => 'Metadane',
            'description' => 'Pokazuje dodatkowe metadane agenta.',
            'requires' => ['home_access'],
            'visibility_key' => 'home_metadata_visible',
            'visibility_mode' => 'tri',
        ],
        'file_manager_access' => [
            'group' => 'Menedżer plików',
            'label' => 'Dostęp do menedżera plików',
            'description' => 'Pozwala otworzyć menedżera plików.',
        ],
        'file_manager_rename' => [
            'group' => 'Menedżer plików',
            'label' => 'Zmiana nazw',
            'description' => 'Pozwala zmieniać nazwy plików i katalogów.',
            'requires' => ['file_manager_access'],
        ],
        'file_manager_delete' => [
            'group' => 'Menedżer plików',
            'label' => 'Usuwanie plików',
            'description' => 'Pozwala usuwać pliki i katalogi.',
            'requires' => ['file_manager_access'],
        ],
        'file_manager_upload' => [
            'group' => 'Menedżer plików',
            'label' => 'Wysyłanie plików',
            'description' => 'Umożliwia wysyłanie plików na komputer.',
            'requires' => ['file_manager_access'],
        ],
        'file_manager_create' => [
            'group' => 'Menedżer plików',
            'label' => 'Tworzenie nowych elementów',
            'description' => 'Pozwala tworzyć katalogi oraz pliki tekstowe.',
            'requires' => ['file_manager_access'],
        ],
        'file_manager_download' => [
            'group' => 'Menedżer plików',
            'label' => 'Pobieranie plików',
            'description' => 'Pozwala pobierać pliki z komputera.',
            'requires' => ['file_manager_access'],
        ],
        'file_manager_edit_text' => [
            'group' => 'Menedżer plików',
            'label' => 'Edycja tekstu',
            'description' => 'Pozwala edytować pliki tekstowe w przeglądarce.',
            'requires' => ['file_manager_access', 'file_manager_open_text'],
        ],
        'file_manager_open_text' => [
            'group' => 'Menedżer plików',
            'label' => 'Podgląd tekstu',
            'description' => 'Pozwala otwierać pliki w edytorze tekstowym.',
            'requires' => ['file_manager_access'],
        ],
        'file_manager_open_media' => [
            'group' => 'Menedżer plików',
            'label' => 'Podgląd multimediów',
            'description' => 'Umożliwia podgląd plików multimedialnych.',
            'requires' => ['file_manager_access'],
        ],
        'home_manage_panel_visible' => [
            'group' => 'Ukryte elementy',
            'label' => 'Widoczność panelu zarządzania',
            'description' => 'Steruje widocznością panelu zarządzania.',
            'hidden' => true,
            'quick_actions_exempt' => true,
        ],
        'home_autostart_visible' => [
            'group' => 'Ukryte elementy',
            'label' => 'Widoczność autostartu',
            'description' => 'Kontroluje widoczność sekcji autostartu.',
            'hidden' => true,
            'quick_actions_exempt' => true,
        ],
        'home_admin_request_visible' => [
            'group' => 'Ukryte elementy',
            'label' => 'Widoczność wymuszenia administratora',
            'description' => 'Steruje widocznością opcji wymuszania administratora.',
            'hidden' => true,
            'quick_actions_exempt' => true,
        ],
        'home_rename_visible' => [
            'group' => 'Ukryte elementy',
            'label' => 'Widoczność zmiany nazwy',
            'description' => 'Pozwala ukryć zmianę nazwy komputera.',
            'hidden' => true,
            'quick_actions_exempt' => true,
        ],
        'home_agent_info_visible' => [
            'group' => 'Ukryte elementy',
            'label' => 'Widoczność informacji o agencie',
            'description' => 'Kontroluje widoczność sekcji z informacjami.',
            'hidden' => true,
            'quick_actions_exempt' => true,
        ],
        'home_credentials_visible' => [
            'group' => 'Ukryte elementy',
            'label' => 'Widoczność danych uwierzytelniających',
            'description' => 'Steruje widocznością identyfikatora i tokenu.',
            'hidden' => true,
            'quick_actions_exempt' => true,
        ],
        'home_metadata_visible' => [
            'group' => 'Ukryte elementy',
            'label' => 'Widoczność metadanych',
            'description' => 'Pozwala ukryć sekcję metadanych.',
            'hidden' => true,
            'quick_actions_exempt' => true,
        ],
    ];

    return $definitions;
}

function roles_permission_keys(): array
{
    return array_keys(roles_permission_definitions());
}

function roles_sanitize_color(string $color): string
{
    $normalized = trim($color);
    if (preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $normalized) !== 1) {
        return '#38bdf8';
    }

    return strtolower($normalized);
}

function roles_color_value(array $config, string $fallback = '#38bdf8'): string
{
    $type = $config['type'] ?? 'static';
    $colors = $config['colors'] ?? [];
    $sanitized = [];
    foreach ($colors as $color) {
        $sanitized[] = roles_sanitize_color((string) $color);
    }

    if ($type === 'none') {
        return 'transparent';
    }

    if ($type === 'static') {
        return $sanitized[0] ?? $fallback;
    }

    if (!$sanitized) {
        $sanitized[] = $fallback;
    }

    if ($type === 'gradient-2' || $type === 'gradient-3') {
        return 'linear-gradient(135deg, ' . implode(', ', $sanitized) . ')';
    }

    return $fallback;
}

function roles_glow_value(array $config): string
{
    $type = $config['type'] ?? 'none';
    if ($type === 'none') {
        return 'none';
    }

    $colors = $config['colors'] ?? [];
    $sanitized = [];
    foreach ($colors as $color) {
        $sanitized[] = roles_sanitize_color((string) $color);
    }

    if (!$sanitized) {
        return 'none';
    }

    $shadows = [];
    foreach ($sanitized as $index => $color) {
        $distance = 6 + ($index * 6);
        $shadows[] = '0 0 ' . $distance . 'px ' . $color;
    }

    return implode(', ', $shadows);
}

function roles_border_radius(string $type): string
{
    switch ($type) {
        case 'pill':
            return '999px';
        case 'square':
            return '0.8rem';
        default:
            return '0.9rem';
    }
}

function roles_badge_tokens(array $config): array
{
    $border = $config['border'] ?? [];
    $borderType = $border['type'] ?? 'none';
    $borderBackground = $border['background'] ?? ['type' => 'none'];

    return [
        'background' => roles_color_value($config['color'] ?? []),
        'border_background' => $borderType === 'none'
            ? 'transparent'
            : roles_color_value($borderBackground, '#38bdf8'),
        'border_size' => $borderType === 'none' ? '0' : '0.18rem',
        'radius' => roles_border_radius($borderType),
        'glow' => roles_glow_value($config['glow'] ?? []),
    ];
}

function roles_badge_css_variables(array $tokens): array
{
    return [
        '--role-background' => $tokens['background'] ?? '#38bdf8',
        '--role-border-background' => $tokens['border_background'] ?? 'transparent',
        '--role-border-size' => $tokens['border_size'] ?? '0',
        '--role-radius' => $tokens['radius'] ?? '0.9rem',
        '--role-glow' => $tokens['glow'] ?? 'none',
    ];
}

function roles_style_attribute(array $tokens): string
{
    $variables = roles_badge_css_variables($tokens);
    $fragments = [];
    foreach ($variables as $name => $value) {
        $fragments[] = $name . ': ' . $value . ';';
    }

    return implode(' ', $fragments);
}

function roles_badge_data_attributes(array $tokens): array
{
    return [
        'data-role-style-background' => $tokens['background'] ?? '',
        'data-role-style-border-background' => $tokens['border_background'] ?? '',
        'data-role-style-border-size' => $tokens['border_size'] ?? '',
        'data-role-style-radius' => $tokens['radius'] ?? '',
        'data-role-style-glow' => $tokens['glow'] ?? '',
    ];
}

function roles_badge_data_attribute_string(array $tokens): string
{
    $attributes = roles_badge_data_attributes($tokens);
    $parts = [];
    foreach ($attributes as $name => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $parts[] = $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES) . '"';
    }

    return $parts ? ' ' . implode(' ', $parts) : '';
}

function roles_encode_json(array $value): string
{
    return json_encode(array_values($value), JSON_UNESCAPED_SLASHES);
}

function roles_default_badge_config(?string $roleName = null): array
{
    $defaults = [
        'color' => [
            'type' => 'static',
            'colors' => ['#38bdf8'],
        ],
        'border' => [
            'type' => 'none',
            'background' => ['type' => 'none'],
        ],
        'glow' => [
            'type' => 'none',
            'colors' => [],
        ],
    ];

    if ($roleName === 'user') {
        return [
            'color' => [
                'type' => 'static',
                'colors' => ['#4b5563'],
            ],
            'border' => [
                'type' => 'none',
                'background' => ['type' => 'none'],
            ],
            'glow' => [
                'type' => 'none',
                'colors' => [],
            ],
        ];
    }

    if ($roleName === 'owner') {
        return [
            'color' => [
                'type' => 'gradient-2',
                'colors' => ['#f97316', '#facc15'],
            ],
            'border' => [
                'type' => 'pill',
                'background' => [
                    'type' => 'gradient-2',
                    'colors' => ['#fb7185', '#f59e0b'],
                ],
            ],
            'glow' => [
                'type' => 'gradient-2',
                'colors' => ['#fca5a5', '#fef08a'],
            ],
        ];
    }

    return $defaults;
}

function roles_normalize_badge_config(array $config, ?string $roleName = null): array
{
    $defaults = roles_default_badge_config($roleName);
    $result = $defaults;

    if (!empty($config['color']) && is_array($config['color'])) {
        $result['color']['type'] = $config['color']['type'] ?? $result['color']['type'];
        $result['color']['colors'] = [];
        foreach ($config['color']['colors'] ?? [] as $entry) {
            $result['color']['colors'][] = roles_sanitize_color((string) $entry);
        }
        if (!$result['color']['colors']) {
            $result['color']['colors'] = $defaults['color']['colors'];
        }
    }

    if (!empty($config['border']) && is_array($config['border'])) {
        $borderType = $config['border']['type'] ?? $result['border']['type'];
        if (!in_array($borderType, ['none', 'pill', 'square'], true)) {
            $borderType = $result['border']['type'];
        }
        $result['border']['type'] = $borderType;

        if (!empty($config['border']['background']) && is_array($config['border']['background'])) {
            $background = $config['border']['background'];
            $result['border']['background']['type'] = $background['type'] ?? $result['border']['background']['type'];
            $result['border']['background']['colors'] = [];
            foreach ($background['colors'] ?? [] as $entry) {
                $result['border']['background']['colors'][] = roles_sanitize_color((string) $entry);
            }
            if (!$result['border']['background']['colors']) {
                $result['border']['background']['colors'] = $defaults['border']['background']['colors'];
            }
        }
    }

    if (!empty($config['glow']) && is_array($config['glow'])) {
        $result['glow']['type'] = $config['glow']['type'] ?? $result['glow']['type'];
        $result['glow']['colors'] = [];
        foreach ($config['glow']['colors'] ?? [] as $entry) {
            $result['glow']['colors'][] = roles_sanitize_color((string) $entry);
        }
        if (!$result['glow']['colors']) {
            $result['glow']['colors'] = $defaults['glow']['colors'];
        }
    }

    return $result;
}

function roles_decode_badge_config($payload, ?string $roleName = null): array
{
    if (is_array($payload)) {
        return roles_normalize_badge_config($payload, $roleName);
    }

    if (is_string($payload) && $payload !== '') {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return roles_normalize_badge_config($decoded, $roleName);
            }
        } catch (Throwable $exception) {
            /* ignore */
        }
    }

    return roles_default_badge_config($roleName);
}

function roles_encode_badge_config(array $config): string
{
    return json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function roles_ensure_schema(PDO $pdo): void
{
    static $ensured = false;

    if ($ensured) {
        return;
    }

    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS roles (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(64) NOT NULL UNIQUE,
                display_name VARCHAR(120) NOT NULL,
                description TEXT NULL,
                is_default TINYINT(1) NOT NULL DEFAULT 0,
                display_in_profile TINYINT(1) NOT NULL DEFAULT 0,
                badge_json LONGTEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_roles_display_name (display_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
    } catch (Throwable $exception) {
        /* ignore */
    }

    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS account_roles (
                account_id BIGINT UNSIGNED NOT NULL,
                role_id BIGINT UNSIGNED NOT NULL,
                assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (account_id, role_id),
                INDEX idx_account_roles_role (role_id),
                CONSTRAINT fk_account_roles_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
                CONSTRAINT fk_account_roles_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
    } catch (Throwable $exception) {
        try {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS account_roles (
                    account_id BIGINT UNSIGNED NOT NULL,
                    role_id BIGINT UNSIGNED NOT NULL,
                    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (account_id, role_id),
                    INDEX idx_account_roles_role (role_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        } catch (Throwable $ignored) {
            /* ignore */
        }
    }

    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS role_permissions (
                role_id BIGINT UNSIGNED NOT NULL,
                permission_key VARCHAR(191) NOT NULL,
                default_value TINYINT(1) NULL,
                enforce_value TINYINT(1) NULL,
                PRIMARY KEY (role_id, permission_key),
                INDEX idx_role_permissions_key (permission_key),
                CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
    } catch (Throwable $exception) {
        try {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS role_permissions (
                    role_id BIGINT UNSIGNED NOT NULL,
                    permission_key VARCHAR(191) NOT NULL,
                    default_value TINYINT(1) NULL,
                    enforce_value TINYINT(1) NULL,
                    PRIMARY KEY (role_id, permission_key),
                    INDEX idx_role_permissions_key (permission_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        } catch (Throwable $ignored) {
            /* ignore */
        }
    }

    roles_ensure_default_roles($pdo);
    $ensured = true;
}

function roles_ensure_default_roles(PDO $pdo): void
{
    $defaults = [
        'user' => [
            'display_name' => 'Użytkownik',
            'description' => 'Domyślna rola przypisana do każdego konta.',
            'is_default' => true,
            'display_in_profile' => true,
        ],
        'owner' => [
            'display_name' => 'Właściciel',
            'description' => 'Rola właściciela systemu RemoteAccessor.',
            'is_default' => false,
            'display_in_profile' => true,
        ],
    ];

    foreach ($defaults as $name => $data) {
        $stmt = $pdo->prepare('SELECT id FROM roles WHERE name = :name LIMIT 1');
        $stmt->execute([':name' => $name]);
        $roleId = $stmt->fetchColumn();
        $badge = roles_default_badge_config($name);
        $badgeJson = roles_encode_badge_config($badge);

        if ($roleId) {
            $update = $pdo->prepare('UPDATE roles SET display_name = :display_name, description = :description, is_default = :is_default, display_in_profile = :display_in_profile, badge_json = :badge WHERE id = :id');
            $update->execute([
                ':display_name' => $data['display_name'],
                ':description' => $data['description'],
                ':is_default' => $data['is_default'] ? 1 : 0,
                ':display_in_profile' => $data['display_in_profile'] ? 1 : 0,
                ':badge' => $badgeJson,
                ':id' => $roleId,
            ]);
        } else {
            $insert = $pdo->prepare('INSERT INTO roles (name, display_name, description, is_default, display_in_profile, badge_json) VALUES (:name, :display_name, :description, :is_default, :display_in_profile, :badge)');
            $insert->execute([
                ':name' => $name,
                ':display_name' => $data['display_name'],
                ':description' => $data['description'],
                ':is_default' => $data['is_default'] ? 1 : 0,
                ':display_in_profile' => $data['display_in_profile'] ? 1 : 0,
                ':badge' => $badgeJson,
            ]);
        }
    }

    roles_assign_default_role_to_all_accounts($pdo);
}

function roles_assign_default_role_to_all_accounts(PDO $pdo): void
{
    $stmt = $pdo->query('SELECT id FROM roles WHERE is_default = 1');
    $defaultRoleIds = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
    if (!$defaultRoleIds) {
        return;
    }

    foreach ($defaultRoleIds as $roleId) {
        $roleId = (int) $roleId;
        $sql = 'INSERT INTO account_roles (account_id, role_id, assigned_at)
            SELECT a.id, :role_id, NOW()
            FROM accounts a
            LEFT JOIN account_roles ar ON ar.account_id = a.id AND ar.role_id = :role_id
            WHERE ar.account_id IS NULL';
        try {
            $insert = $pdo->prepare($sql);
            $insert->execute([':role_id' => $roleId]);
        } catch (Throwable $exception) {
            try {
                $fallback = $pdo->prepare('INSERT INTO account_roles (account_id, role_id, assigned_at)
                    SELECT a.id, :role_id, CURRENT_TIMESTAMP
                    FROM accounts a
                    LEFT JOIN account_roles ar ON ar.account_id = a.id AND ar.role_id = :role_id
                    WHERE ar.account_id IS NULL');
                $fallback->execute([':role_id' => $roleId]);
            } catch (Throwable $ignored) {
                /* ignore */
            }
        }
    }
}

function roles_assign_default_roles(PDO $pdo, int $accountId): void
{
    $stmt = $pdo->query('SELECT id FROM roles WHERE is_default = 1');
    $roleIds = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
    if (!$roleIds) {
        return;
    }

    $insert = $pdo->prepare('INSERT IGNORE INTO account_roles (account_id, role_id, assigned_at) VALUES (:account_id, :role_id, NOW())');
    foreach ($roleIds as $roleId) {
        $insert->execute([
            ':account_id' => $accountId,
            ':role_id' => (int) $roleId,
        ]);
    }
}

function roles_fetch_all(PDO $pdo): array
{
    roles_ensure_schema($pdo);

    $sql = 'SELECT r.id, r.name, r.display_name, r.description, r.is_default, r.display_in_profile, r.badge_json, r.created_at, r.updated_at,
            COUNT(ar.account_id) AS member_count
        FROM roles r
        LEFT JOIN account_roles ar ON ar.role_id = r.id
        GROUP BY r.id
        ORDER BY r.display_name ASC';

    $stmt = $pdo->query($sql);
    $roles = [];
    $ids = [];

    if ($stmt) {
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $id = (int) ($row['id'] ?? 0);
            $ids[] = $id;
            $config = roles_decode_badge_config($row['badge_json'] ?? null, $row['name'] ?? null);
            $tokens = roles_badge_tokens($config);
            $roles[$id] = [
                'id' => $id,
                'name' => (string) ($row['name'] ?? ''),
                'display_name' => (string) ($row['display_name'] ?? ''),
                'description' => $row['description'] ?: null,
                'is_default' => !empty($row['is_default']),
                'display_in_profile' => !empty($row['display_in_profile']),
                'badge_config' => $config,
                'badge_tokens' => $tokens,
                'badge_style' => roles_style_attribute($tokens),
                'badge_data_attributes' => roles_badge_data_attributes($tokens),
                'member_count' => (int) ($row['member_count'] ?? 0),
                'created_at' => parse_datetime($row['created_at'] ?? null),
                'updated_at' => parse_datetime($row['updated_at'] ?? null),
                'permissions' => [
                    'default' => [],
                    'existing' => [],
                ],
            ];
        }
    }

    if ($ids) {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $permissionStmt = $pdo->prepare('SELECT role_id, permission_key, default_value, enforce_value FROM role_permissions WHERE role_id IN (' . $placeholders . ')');
        foreach ($ids as $index => $roleId) {
            $permissionStmt->bindValue($index + 1, $roleId, PDO::PARAM_INT);
        }
        $permissionStmt->execute();
        while ($row = $permissionStmt->fetch(PDO::FETCH_ASSOC)) {
            $roleId = (int) ($row['role_id'] ?? 0);
            if (!isset($roles[$roleId])) {
                continue;
            }
            $key = (string) ($row['permission_key'] ?? '');
            if ($key === '') {
                continue;
            }
            $defaultValue = $row['default_value'];
            if ($defaultValue !== null) {
                $roles[$roleId]['permissions']['default'][$key] = !empty($defaultValue);
            }
            $enforceValue = array_key_exists('enforce_value', $row) ? $row['enforce_value'] : null;
            if ($enforceValue !== null) {
                $roles[$roleId]['permissions']['existing'][$key] = (bool) $enforceValue;
            }
        }
    }

    return array_values($roles);
}

function roles_fetch_role(PDO $pdo, int $roleId): ?array
{
    $roles = roles_fetch_all($pdo);
    foreach ($roles as $role) {
        if ((int) $role['id'] === $roleId) {
            return $role;
        }
    }

    return null;
}

function roles_fetch_account_roles(PDO $pdo, int $accountId): array
{
    roles_ensure_schema($pdo);

    $stmt = $pdo->prepare('SELECT r.id, r.name, r.display_name, r.description, r.is_default, r.display_in_profile, r.badge_json, ar.assigned_at
        FROM account_roles ar
        JOIN roles r ON r.id = ar.role_id
        WHERE ar.account_id = :account
        ORDER BY r.display_name ASC');
    $stmt->execute([':account' => $accountId]);

    $roles = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $config = roles_decode_badge_config($row['badge_json'] ?? null, $row['name'] ?? null);
        $tokens = roles_badge_tokens($config);
        $roles[] = [
            'id' => (int) ($row['id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'display_name' => (string) ($row['display_name'] ?? ''),
            'description' => $row['description'] ?: null,
            'is_default' => !empty($row['is_default']),
            'display_in_profile' => !empty($row['display_in_profile']),
            'badge_config' => $config,
            'badge_tokens' => $tokens,
            'badge_style' => roles_style_attribute($tokens),
            'badge_data_attributes' => roles_badge_data_attributes($tokens),
            'assigned_at' => parse_datetime($row['assigned_at'] ?? null),
        ];
    }

    return $roles;
}

function roles_save_permissions(PDO $pdo, int $roleId, array $permissions): void
{
    $pdo->prepare('DELETE FROM role_permissions WHERE role_id = :role')->execute([':role' => $roleId]);

    if (!$permissions) {
        return;
    }

    $insert = $pdo->prepare('INSERT INTO role_permissions (role_id, permission_key, default_value, enforce_value) VALUES (:role, :key, :default_value, :enforce_value)');
    foreach ($permissions as $key => $values) {
        $insert->execute([
            ':role' => $roleId,
            ':key' => $key,
            ':default_value' => $values['default'],
            ':enforce_value' => $values['enforce'],
        ]);
    }
}

function roles_validate_name(string $name): string
{
    $normalized = strtolower(trim($name));
    if ($normalized === '') {
        throw new InvalidArgumentException('Podaj systemową nazwę roli.');
    }
    if (!preg_match('/^[a-z0-9-]{3,64}$/', $normalized)) {
        throw new InvalidArgumentException('Nazwa roli może zawierać małe litery, cyfry oraz myślniki (3-64 znaki).');
    }

    return $normalized;
}

function roles_create_role(PDO $pdo, array $data): array
{
    roles_ensure_schema($pdo);

    $name = roles_validate_name($data['name'] ?? '');
    $displayName = trim((string) ($data['display_name'] ?? ''));
    if ($displayName === '') {
        throw new InvalidArgumentException('Podaj wyświetlaną nazwę roli.');
    }
    if (function_exists('mb_strlen')) {
        $length = mb_strlen($displayName);
    } else {
        $length = strlen($displayName);
    }
    if ($length < 3 || $length > 120) {
        throw new InvalidArgumentException('Wyświetlana nazwa musi mieć od 3 do 120 znaków.');
    }

    $description = trim((string) ($data['description'] ?? ''));
    $displayInProfile = !empty($data['display_in_profile']);
    $badgeConfig = roles_normalize_badge_config($data['badge'] ?? [], $name);

    $stmt = $pdo->prepare('SELECT id FROM roles WHERE name = :name LIMIT 1');
    $stmt->execute([':name' => $name]);
    if ($stmt->fetchColumn()) {
        throw new InvalidArgumentException('Rola o podanej nazwie już istnieje.');
    }

    $insert = $pdo->prepare('INSERT INTO roles (name, display_name, description, is_default, display_in_profile, badge_json) VALUES (:name, :display_name, :description, :is_default, :display_in_profile, :badge)');
    $insert->execute([
        ':name' => $name,
        ':display_name' => $displayName,
        ':description' => $description !== '' ? $description : null,
        ':is_default' => !empty($data['is_default']) ? 1 : 0,
        ':display_in_profile' => $displayInProfile ? 1 : 0,
        ':badge' => roles_encode_badge_config($badgeConfig),
    ]);

    $roleId = (int) $pdo->lastInsertId();

    $permissionPayload = [];
    foreach (roles_permission_keys() as $permissionKey) {
        $default = $data['permissions']['default'][$permissionKey] ?? null;
        $enforce = $data['permissions']['existing'][$permissionKey] ?? null;
        if ($default === null && $enforce === null) {
            continue;
        }
        $permissionPayload[$permissionKey] = [
            'default' => $default,
            'enforce' => $enforce,
        ];
    }
    if ($permissionPayload) {
        roles_save_permissions($pdo, $roleId, $permissionPayload);
    }

    return roles_fetch_role($pdo, $roleId) ?? [];
}

function roles_update_role(PDO $pdo, int $roleId, array $data): void
{
    roles_ensure_schema($pdo);

    $role = roles_fetch_role($pdo, $roleId);
    if (!$role) {
        throw new InvalidArgumentException('Nie znaleziono wybranej roli.');
    }

    $displayName = trim((string) ($data['display_name'] ?? ''));
    if ($displayName === '') {
        throw new InvalidArgumentException('Podaj wyświetlaną nazwę roli.');
    }
    if (function_exists('mb_strlen')) {
        $length = mb_strlen($displayName);
    } else {
        $length = strlen($displayName);
    }
    if ($length < 3 || $length > 120) {
        throw new InvalidArgumentException('Wyświetlana nazwa musi mieć od 3 do 120 znaków.');
    }

    $description = trim((string) ($data['description'] ?? ''));
    $displayInProfile = !empty($data['display_in_profile']);
    $badgeConfig = roles_normalize_badge_config($data['badge'] ?? [], $role['name']);

    $update = $pdo->prepare('UPDATE roles SET display_name = :display_name, description = :description, display_in_profile = :display_in_profile, badge_json = :badge WHERE id = :id');
    $update->execute([
        ':display_name' => $displayName,
        ':description' => $description !== '' ? $description : null,
        ':display_in_profile' => $displayInProfile ? 1 : 0,
        ':badge' => roles_encode_badge_config($badgeConfig),
        ':id' => $roleId,
    ]);

    $permissionPayload = [];
    foreach (roles_permission_keys() as $permissionKey) {
        $default = $data['permissions']['default'][$permissionKey] ?? null;
        $enforce = $data['permissions']['existing'][$permissionKey] ?? null;
        if ($default === null && $enforce === null) {
            continue;
        }
        $permissionPayload[$permissionKey] = [
            'default' => $default,
            'enforce' => $enforce,
        ];
    }
    roles_save_permissions($pdo, $roleId, $permissionPayload);
}

function roles_delete_role(PDO $pdo, int $roleId): void
{
    roles_ensure_schema($pdo);

    $role = roles_fetch_role($pdo, $roleId);
    if (!$role) {
        throw new InvalidArgumentException('Nie znaleziono roli.');
    }
    if (!empty($role['is_default'])) {
        throw new InvalidArgumentException('Nie można usunąć roli domyślnej.');
    }

    $stmt = $pdo->prepare('DELETE FROM roles WHERE id = :id');
    $stmt->execute([':id' => $roleId]);
}

function roles_set_account_roles(PDO $pdo, int $accountId, array $roleIds): void
{
    roles_ensure_schema($pdo);

    $normalized = [];
    foreach ($roleIds as $roleId) {
        $normalized[(int) $roleId] = true;
    }
    $roleIds = array_keys($normalized);

    $pdo->prepare('DELETE FROM account_roles WHERE account_id = :account')->execute([':account' => $accountId]);

    if (!$roleIds) {
        return;
    }

    $insert = $pdo->prepare('INSERT IGNORE INTO account_roles (account_id, role_id, assigned_at) VALUES (:account, :role, NOW())');
    foreach ($roleIds as $roleId) {
        $insert->execute([
            ':account' => $accountId,
            ':role' => $roleId,
        ]);
    }
}

function roles_permissions_summary(array $role): array
{
    $definitions = roles_permission_definitions();
    $summary = [
        'default' => [],
        'existing' => [],
    ];

    foreach (($role['permissions']['default'] ?? []) as $key => $value) {
        if (empty($value) || empty($definitions[$key])) {
            continue;
        }
        $summary['default'][$key] = $definitions[$key]['label'];
    }

    foreach (($role['permissions']['existing'] ?? []) as $key => $value) {
        if (!array_key_exists($key, $definitions)) {
            continue;
        }
        $summary['existing'][$key] = [
            'label' => $definitions[$key]['label'],
            'value' => $value === null ? null : (bool) $value,
        ];
    }

    return $summary;
}


<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/computers.php';

const BLOCK_TEMPLATE_STORAGE_FILE = __DIR__ . '/../storage/block_template_history.json';
const BLOCK_TEMPLATE_HISTORY_LIMIT = 10;

function block_template_storage_path(): string
{
    return BLOCK_TEMPLATE_STORAGE_FILE;
}

function block_template_default_template_path(): string
{
    return __DIR__ . '/../RemoteAccesor/block_template_default.html';
}

function block_template_default_css_path(): string
{
    return __DIR__ . '/../RemoteAccesor/block_template_theme.css';
}

function block_template_default_php(): string
{
    return <<<'PHP'
/**
 * Ten blok kodu PHP jest opcjonalny.
 * Funkcja otrzymuje w tablicy $context aktualne dane strony blokady
 * (m.in. mode, original_url, safe_home, rendered_at). Zwróć tablicę,
 * aby dodać lub nadpisać placeholdery w szablonie HTML/CSS.
 */
return [];
PHP;
}

function block_template_default_settings(): array
{
    return [
        'primary_color' => '#0ea5e9',
        'border_radius' => '24',
        'default_safe_home' => '/',
        'mode_palette' => [
            'bezpieczny-internet+' => '#ef4444',
            'bezpieczny-internet-plus' => '#ef4444',
            'bezpieczny-plus' => '#ef4444',
            'edukacyjny' => '#f97316',
        ],
    ];
}

function block_template_default_template(): string
{
    $path = block_template_default_template_path();
    $contents = @file_get_contents($path);
    if ($contents !== false && $contents !== '') {
        return $contents;
    }

    return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>RemoteAccesor</title></head><body>Szablon niedostępny.</body></html>';
}

function block_template_default_css(): string
{
    $path = block_template_default_css_path();
    $contents = @file_get_contents($path);
    if ($contents !== false && $contents !== '') {
        return $contents;
    }

    return <<<'CSS'
:root {
    --lock-primary: {{primary_color}};
    --lock-border-radius: {{border_radius}}px;
    --lock-mode-color: {{mode_color}};
}

.mode-badge {
    color: var(--lock-mode-color);
}

.lock-card,
.lock-button,
.lock-modal__dialog {
    border-radius: var(--lock-border-radius);
}

.lock-button {
    background: var(--lock-primary);
    border-color: var(--lock-primary);
}

.lock-button:focus-visible {
    box-shadow: 0 0 0 4px rgba(14, 165, 233, 0.2);
}
CSS;
}

function block_template_storage_bootstrap(): array
{
    $path = block_template_storage_path();
    $directory = dirname($path);
    if (!is_dir($directory)) {
        @mkdir($directory, 0775, true);
    }

    if (!is_file($path)) {
        $initial = [
            'current' => [
                'version' => 1,
                'html' => block_template_default_template(),
                'css' => block_template_default_css(),
                'php' => block_template_default_php(),
                'settings' => block_template_default_settings(),
                'updated_at' => gmdate('c'),
                'updated_by' => null,
            ],
            'history' => [],
        ];
        block_template_storage_save($initial);

        return $initial;
    }

    try {
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            throw new RuntimeException('Missing template payload.');
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Template payload is not an array.');
        }
        if (!isset($decoded['current']) || !is_array($decoded['current'])) {
            $decoded['current'] = [
                'version' => 1,
                'html' => block_template_default_template(),
                'css' => block_template_default_css(),
                'php' => block_template_default_php(),
                'settings' => block_template_default_settings(),
                'updated_at' => gmdate('c'),
                'updated_by' => null,
            ];
        }
        if (!isset($decoded['history']) || !is_array($decoded['history'])) {
            $decoded['history'] = [];
        }

        return $decoded;
    } catch (Throwable $exception) {
        error_log('[block_template] Failed to read storage: ' . $exception->getMessage());
        $fallback = [
            'current' => [
                'version' => 1,
                'html' => block_template_default_template(),
                'css' => block_template_default_css(),
                'php' => block_template_default_php(),
                'settings' => block_template_default_settings(),
                'updated_at' => gmdate('c'),
                'updated_by' => null,
            ],
            'history' => [],
        ];
        block_template_storage_save($fallback);

        return $fallback;
    }
}

function block_template_storage_load(): array
{
    return block_template_storage_bootstrap();
}

function block_template_storage_save(array $payload): void
{
    $path = block_template_storage_path();
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Nie udało się zapisać konfiguracji szablonu blokady.');
    }
    $result = @file_put_contents($path, $json, LOCK_EX);
    if ($result === false) {
        throw new RuntimeException('Nie udało się zapisać pliku konfiguracji szablonu blokady.');
    }
}

function block_template_current(): array
{
    $storage = block_template_storage_load();

    return $storage['current'] ?? [];
}

function block_template_history(): array
{
    $storage = block_template_storage_load();

    return array_values($storage['history'] ?? []);
}

function block_template_sanitize_color(?string $value, string $default = '#0ea5e9'): string
{
    $candidate = trim((string) ($value ?? ''));
    if ($candidate === '') {
        return $default;
    }
    if ($candidate[0] !== '#') {
        $candidate = '#' . $candidate;
    }
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $candidate)) {
        return strtolower($candidate);
    }

    return $default;
}

function block_template_sanitize_radius($value, int $default = 24): string
{
    if ($value === null || $value === '') {
        return (string) $default;
    }
    if (is_numeric($value)) {
        $radius = (int) round((float) $value);
    } elseif (is_string($value)) {
        $radius = (int) round((float) preg_replace('/[^0-9.\-]/', '', $value));
    } else {
        $radius = $default;
    }
    if ($radius < 0) {
        $radius = 0;
    }
    if ($radius > 160) {
        $radius = 160;
    }

    return (string) $radius;
}

function block_template_sanitize_mode(?string $mode): string
{
    $value = trim((string) ($mode ?? ''));
    if ($value === '') {
        return '';
    }

    if (function_exists('mb_substr')) {
        $value = mb_substr($value, 0, 160);
    } else {
        $value = substr($value, 0, 160);
    }

    return $value;
}

function block_template_sanitize_safe_home(?string $value): string
{
    $candidate = trim((string) ($value ?? ''));
    if ($candidate === '') {
        return '';
    }

    if (stripos($candidate, 'javascript:') === 0) {
        return '';
    }

    if (preg_match('/^https?:\/\//i', $candidate)) {
        return $candidate;
    }

    if ($candidate[0] === '/') {
        return $candidate;
    }

    return '';
}

function block_template_mode_slug(?string $mode): string
{
    $value = trim((string) ($mode ?? ''));
    if ($value === '') {
        return 'default';
    }

    if (function_exists('mb_strtolower')) {
        $value = mb_strtolower($value);
    } else {
        $value = strtolower($value);
    }
    $slug = preg_replace('/[^a-z0-9\+]+/i', '-', $value);
    $slug = trim((string) $slug, '-');

    return $slug !== '' ? $slug : 'default';
}

function block_template_validate_php_snippet(?string $snippet): ?string
{
    $code = trim((string) ($snippet ?? ''));
    if ($code === '') {
        return null;
    }

    try {
        $closure = eval('return function(array $context) {' . $code . '};');
        if (!$closure instanceof Closure) {
            return 'Kod PHP musi zwracać tablicę z wartościami placeholderów.';
        }
        $result = $closure(block_template_default_sample_data());
        if ($result !== null && !is_array($result)) {
            return 'Kod PHP powinien zwracać tablicę (np. return [\'mode\' => "Nowa wartość"]).';
        }
    } catch (Throwable $exception) {
        return $exception->getMessage();
    }

    return null;
}

function block_template_execute_php_snippet(?string $snippet, array $context): array
{
    $code = trim((string) ($snippet ?? ''));
    if ($code === '') {
        return [];
    }

    try {
        $closure = eval('return function(array $context) {' . $code . '};');
        if ($closure instanceof Closure) {
            $result = $closure($context);
            if (is_array($result)) {
                return $result;
            }
        }
    } catch (Throwable $exception) {
        error_log('[block_template] PHP snippet execution failed: ' . $exception->getMessage());
    }

    return [];
}

function block_template_render_tokens(string $template, array $context): string
{
    $rendered = $template;

    foreach ($context as $key => $value) {
        if (is_object($value) && method_exists($value, '__toString')) {
            $value = (string) $value;
        } elseif (!is_scalar($value)) {
            continue;
        }

        $stringValue = (string) $value;
        $rawToken = '{{{' . $key . '}}}';
        if (str_contains($rendered, $rawToken)) {
            $rendered = str_replace($rawToken, $stringValue, $rendered);
        }
        $escapedToken = '{{' . $key . '}}';
        if (str_contains($rendered, $escapedToken)) {
            $rendered = str_replace($escapedToken, htmlspecialchars($stringValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $rendered);
        }
    }

    $rendered = preg_replace('/\{\{\{\s*([a-z0-9_\-]+)\s*\}\}\}/i', '', $rendered) ?? $rendered;
    $rendered = preg_replace('/\{\{\s*([a-z0-9_\-]+)\s*\}\}/i', '', $rendered) ?? $rendered;

    return $rendered;
}

function block_template_determine_mode_color(array $settings, string $modeSlug, string $fallback): string
{
    $palette = $settings['mode_palette'] ?? [];
    if (is_array($palette)) {
        if (array_key_exists($modeSlug, $palette)) {
            return block_template_sanitize_color((string) $palette[$modeSlug], $fallback);
        }
        foreach ($palette as $key => $color) {
            if (!is_string($key)) {
                continue;
            }
            $normalizedKey = function_exists('mb_strtolower') ? mb_strtolower($key) : strtolower($key);
            if ($normalizedKey === (function_exists('mb_strtolower') ? mb_strtolower($modeSlug) : strtolower($modeSlug))) {
                return block_template_sanitize_color((string) $color, $fallback);
            }
        }
    }

    return $fallback;
}

function block_template_render_page(array $template, array $context): array
{
    $htmlTemplate = (string) ($template['html'] ?? block_template_default_template());
    $cssTemplate = (string) ($template['css'] ?? block_template_default_css());
    $settings = $template['settings'] ?? block_template_default_settings();
    if (!is_array($settings)) {
        $settings = block_template_default_settings();
    }

    $mode = (string) ($context['mode'] ?? '');
    $modeSlug = block_template_mode_slug($mode);
    $primary = block_template_sanitize_color($settings['primary_color'] ?? '#0ea5e9', '#0ea5e9');
    $radius = block_template_sanitize_radius($settings['border_radius'] ?? '24', 24);
    $modeColor = block_template_determine_mode_color($settings, $modeSlug, $primary);

    $cssContext = array_merge($settings, [
        'primary_color' => $primary,
        'border_radius' => $radius,
        'mode_color' => $modeColor,
        'mode_slug' => $modeSlug,
    ]);

    $themeCss = block_template_render_tokens($cssTemplate, $cssContext);

    $renderContext = array_merge($context, [
        'primary_color' => $primary,
        'border_radius' => $radius,
        'mode_color' => $modeColor,
        'mode_slug' => $modeSlug,
        'theme_css' => '<style id="remoteaccesor-theme">' . $themeCss . '</style>',
    ]);

    if (!isset($renderContext['mode_upper'])) {
        $renderContext['mode_upper'] = function_exists('mb_strtoupper')
            ? mb_strtoupper((string) ($renderContext['mode'] ?? ''), 'UTF-8')
            : strtoupper((string) ($renderContext['mode'] ?? ''));
    }

    $extra = block_template_execute_php_snippet($template['php'] ?? '', $renderContext);
    if ($extra) {
        $renderContext = array_merge($renderContext, $extra);
    }

    $html = block_template_render_tokens($htmlTemplate, $renderContext);

    return [
        'html' => $html,
        'context' => $renderContext,
        'css' => $themeCss,
    ];
}

function block_template_save(array $input, ?int $userId = null): array
{
    $storage = block_template_storage_load();
    $current = $storage['current'] ?? [];
    $history = $storage['history'] ?? [];

    $html = isset($input['html']) ? (string) $input['html'] : '';
    $css = isset($input['css']) ? (string) $input['css'] : '';
    $php = isset($input['php']) ? (string) $input['php'] : '';
    $settings = isset($input['settings']) && is_array($input['settings']) ? $input['settings'] : [];

    if (trim($html) === '') {
        throw new InvalidArgumentException('Szablon HTML nie może być pusty.');
    }

    $phpValidation = block_template_validate_php_snippet($php);
    if ($phpValidation !== null) {
        throw new InvalidArgumentException('Błąd w kodzie PHP: ' . $phpValidation);
    }

    $primary = block_template_sanitize_color($settings['primary_color'] ?? '#0ea5e9', '#0ea5e9');
    $radius = block_template_sanitize_radius($settings['border_radius'] ?? '24', 24);
    $defaultSafeHome = block_template_sanitize_safe_home($settings['default_safe_home'] ?? '/');
    $modePalette = [];
    if (isset($settings['mode_palette']) && is_array($settings['mode_palette'])) {
        foreach ($settings['mode_palette'] as $key => $color) {
            if (!is_string($key)) {
                continue;
            }
            $modePalette[block_template_mode_slug($key)] = block_template_sanitize_color((string) $color, $primary);
        }
    }

    $nextVersion = ((int) ($current['version'] ?? 1)) + 1;
    $newCurrent = [
        'version' => $nextVersion,
        'html' => $html,
        'css' => $css,
        'php' => $php,
        'settings' => [
            'primary_color' => $primary,
            'border_radius' => $radius,
            'default_safe_home' => $defaultSafeHome !== '' ? $defaultSafeHome : '/',
            'mode_palette' => $modePalette,
        ],
        'updated_at' => gmdate('c'),
        'updated_by' => $userId,
    ];

    if ($current) {
        array_unshift($history, $current);
    }
    if (count($history) > BLOCK_TEMPLATE_HISTORY_LIMIT) {
        $history = array_slice($history, 0, BLOCK_TEMPLATE_HISTORY_LIMIT);
    }

    $storage['current'] = $newCurrent;
    $storage['history'] = $history;
    block_template_storage_save($storage);

    return [
        'current' => $newCurrent,
        'history' => $history,
    ];
}

function block_template_rollback(?int $userId = null): array
{
    $storage = block_template_storage_load();
    $current = $storage['current'] ?? [];
    $history = $storage['history'] ?? [];

    if (!$history) {
        throw new RuntimeException('Brak poprzednich wersji szablonu.');
    }

    $previous = array_shift($history);
    if (!is_array($previous)) {
        throw new RuntimeException('Poprzednia wersja szablonu jest nieprawidłowa.');
    }

    if ($current) {
        array_unshift($history, $current);
    }

    $restoredFrom = $previous['version'] ?? null;
    $previous['version'] = ((int) ($current['version'] ?? 1)) + 1;
    $previous['restored_from_version'] = $restoredFrom;
    $previous['updated_at'] = gmdate('c');
    $previous['updated_by'] = $userId;

    if (count($history) > BLOCK_TEMPLATE_HISTORY_LIMIT) {
        $history = array_slice($history, 0, BLOCK_TEMPLATE_HISTORY_LIMIT);
    }

    $storage['current'] = $previous;
    $storage['history'] = $history;
    block_template_storage_save($storage);

    return [
        'current' => $previous,
        'history' => $history,
    ];
}

function block_template_history_summary(array $history): array
{
    $summary = [];
    foreach ($history as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $summary[] = [
            'version' => (int) ($entry['version'] ?? 0),
            'updated_at' => $entry['updated_at'] ?? null,
            'updated_by' => $entry['updated_by'] ?? null,
            'restored_from_version' => $entry['restored_from_version'] ?? null,
        ];
    }

    return $summary;
}

function block_template_default_sample_data(): array
{
    return [
        'mode' => 'Bezpieczny internet+',
        'mode_upper' => 'BEZPIECZNY INTERNET+',
        'original_url' => 'https://example.com/blocked',
        'original_host' => 'example.com',
        'application_id' => 'APP-SECURE-12345',
        'safe_home' => 'https://remoteaccesor.tomekf1846.pl/',
        'logo_url' => remoteaccesor_asset('img/logo.png'),
        'rendered_at' => gmdate('c'),
        'alerts_endpoint' => remoteaccesor_url('API/alerts.php'),
        'navigation_endpoint' => remoteaccesor_url('API/navigation.php'),
        'unblock_endpoint' => remoteaccesor_url('API/unblock-request.php'),
    ];
}

function block_template_ensure_tables(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS block_device_modes (
            agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            mode VARCHAR(160) NOT NULL DEFAULT \'\',
            safe_home TEXT NULL,
            updated_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_block_modes_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS block_device_modes (
            agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            mode VARCHAR(160) NOT NULL DEFAULT \'\',
            safe_home TEXT NULL,
            updated_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_block_modes_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS block_template_alerts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        application_id VARCHAR(255) NULL,
        mode VARCHAR(160) NULL,
        mode_slug VARCHAR(160) NULL,
        original_url TEXT NULL,
        original_host VARCHAR(255) NULL,
        payload LONGTEXT NULL,
        client_ip VARCHAR(45) NULL,
        user_agent TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_block_alerts_application (application_id),
        KEY idx_block_alerts_mode (mode_slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS block_navigation_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        application_id VARCHAR(255) NULL,
        mode VARCHAR(160) NULL,
        mode_slug VARCHAR(160) NULL,
        original_url TEXT NULL,
        original_host VARCHAR(255) NULL,
        safe_home TEXT NULL,
        navigated_to TEXT NULL,
        event_context LONGTEXT NULL,
        client_ip VARCHAR(45) NULL,
        user_agent TEXT NULL,
        occurred_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_navigation_application (application_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS block_unblock_requests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(255) NULL,
            original_url TEXT NULL,
            reason TEXT NULL,
            status VARCHAR(32) NOT NULL DEFAULT \'pending\',
            client_ip VARCHAR(45) NULL,
            user_agent TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_unblock_application (application_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS block_unblock_requests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(255) NULL,
            original_url TEXT NULL,
            reason TEXT NULL,
            status VARCHAR(32) NOT NULL DEFAULT \'pending\',
            client_ip VARCHAR(45) NULL,
            user_agent TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_unblock_application (application_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    $ensured = true;
}

function block_template_device_display_name(array $row): string
{
    $candidates = [
        $row['custom_display_name'] ?? null,
        $row['computer_name'] ?? null,
        $row['hostname'] ?? null,
        $row['application_id'] ?? null,
    ];
    foreach ($candidates as $candidate) {
        $value = trim((string) ($candidate ?? ''));
        if ($value !== '') {
            return $value;
        }
    }

    return 'Nieznany komputer';
}

function block_template_get_device_settings(PDO $pdo, string $applicationId): ?array
{
    block_template_ensure_tables($pdo);

    $stmt = $pdo->prepare('SELECT a.id AS agent_id, a.application_id, a.computer_name, a.hostname, lbl.display_name AS custom_display_name,
        modes.mode, modes.safe_home, modes.updated_at, modes.updated_by
        FROM agents a
        LEFT JOIN block_device_modes modes ON modes.agent_id = a.id
        LEFT JOIN agent_labels lbl ON lbl.agent_id = a.id
        WHERE a.application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    $row = normalize_array_keys_lower($row);
    $mode = block_template_sanitize_mode($row['mode'] ?? '');
    $safeHome = block_template_sanitize_safe_home($row['safe_home'] ?? '');

    return [
        'agent_id' => isset($row['agent_id']) ? (int) $row['agent_id'] : null,
        'application_id' => (string) ($row['application_id'] ?? $applicationId),
        'mode' => $mode,
        'mode_slug' => block_template_mode_slug($mode),
        'safe_home' => $safeHome,
        'updated_at' => $row['updated_at'] ?? null,
        'updated_by' => isset($row['updated_by']) ? (int) $row['updated_by'] : null,
        'display_name' => block_template_device_display_name($row),
    ];
}

function block_template_update_device_settings(PDO $pdo, string $applicationId, string $mode, ?string $safeHome, ?int $userId = null): array
{
    block_template_ensure_tables($pdo);

    $agentId = resolve_agent_id($pdo, $applicationId);
    if ($agentId === null) {
        throw new RuntimeException('Nie znaleziono agenta o identyfikatorze: ' . $applicationId);
    }

    $modeValue = block_template_sanitize_mode($mode);
    $safeHomeValue = block_template_sanitize_safe_home($safeHome);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO block_device_modes (agent_id, mode, safe_home, updated_by, created_at, updated_at)
            VALUES (:agent, :mode, :safe_home, :user, NOW(), NOW())
            ON DUPLICATE KEY UPDATE mode = VALUES(mode), safe_home = VALUES(safe_home), updated_by = VALUES(updated_by), updated_at = NOW()');
        $stmt->execute([
            ':agent' => $agentId,
            ':mode' => $modeValue,
            ':safe_home' => $safeHomeValue !== '' ? $safeHomeValue : null,
            ':user' => $userId,
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    return block_template_get_device_settings($pdo, $applicationId) ?? [
        'agent_id' => $agentId,
        'application_id' => $applicationId,
        'mode' => $modeValue,
        'mode_slug' => block_template_mode_slug($modeValue),
        'safe_home' => $safeHomeValue,
        'updated_at' => gmdate('c'),
        'updated_by' => $userId,
    ];
}

function block_template_list_device_settings(PDO $pdo): array
{
    block_template_ensure_tables($pdo);

    try {
        $stmt = $pdo->query('SELECT a.id AS agent_id, a.application_id, a.computer_name, a.hostname, lbl.display_name AS custom_display_name,
            modes.mode, modes.safe_home, modes.updated_at, modes.updated_by
            FROM agents a
            LEFT JOIN block_device_modes modes ON modes.agent_id = a.id
            LEFT JOIN agent_labels lbl ON lbl.agent_id = a.id
            ORDER BY a.application_id ASC');
    } catch (Throwable $exception) {
        $stmt = $pdo->query('SELECT a.id AS agent_id, a.application_id, a.computer_name, a.hostname,
            modes.mode, modes.safe_home, modes.updated_at, modes.updated_by
            FROM agents a
            LEFT JOIN block_device_modes modes ON modes.agent_id = a.id
            ORDER BY a.application_id ASC');
    }

    $devices = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $row = normalize_array_keys_lower($row);
        $mode = block_template_sanitize_mode($row['mode'] ?? '');
        $safeHome = block_template_sanitize_safe_home($row['safe_home'] ?? '');
        $devices[] = [
            'agent_id' => isset($row['agent_id']) ? (int) $row['agent_id'] : null,
            'application_id' => (string) ($row['application_id'] ?? ''),
            'display_name' => block_template_device_display_name($row),
            'mode' => $mode,
            'mode_slug' => block_template_mode_slug($mode),
            'safe_home' => $safeHome,
            'updated_at' => $row['updated_at'] ?? null,
            'updated_by' => isset($row['updated_by']) ? (int) $row['updated_by'] : null,
        ];
    }

    return $devices;
}

function block_template_log_alert(PDO $pdo, array $payload): void
{
    block_template_ensure_tables($pdo);

    $stmt = $pdo->prepare('INSERT INTO block_template_alerts (application_id, mode, mode_slug, original_url, original_host, payload, client_ip, user_agent, created_at)
        VALUES (:app, :mode, :slug, :url, :host, :payload, :ip, :agent, NOW())');
    $stmt->execute([
        ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
        ':mode' => isset($payload['mode']) ? block_template_sanitize_mode($payload['mode']) : null,
        ':slug' => block_template_mode_slug($payload['mode'] ?? ''),
        ':url' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
        ':host' => isset($payload['original_host']) ? (string) $payload['original_host'] : null,
        ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ':agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
    ]);
}

function block_template_log_navigation(PDO $pdo, array $payload): void
{
    block_template_ensure_tables($pdo);

    $stmt = $pdo->prepare('INSERT INTO block_navigation_events (application_id, mode, mode_slug, original_url, original_host, safe_home, navigated_to, event_context, client_ip, user_agent, occurred_at, created_at)
        VALUES (:app, :mode, :slug, :url, :host, :safe, :target, :context, :ip, :agent, :occurred, NOW())');
    $stmt->execute([
        ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
        ':mode' => isset($payload['mode']) ? block_template_sanitize_mode($payload['mode']) : null,
        ':slug' => block_template_mode_slug($payload['mode'] ?? ''),
        ':url' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
        ':host' => isset($payload['original_host']) ? (string) $payload['original_host'] : null,
        ':safe' => isset($payload['safe_home']) ? block_template_sanitize_safe_home($payload['safe_home']) : null,
        ':target' => isset($payload['navigated_to']) ? (string) $payload['navigated_to'] : null,
        ':context' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ':agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        ':occurred' => isset($payload['ts']) ? (string) $payload['ts'] : null,
    ]);
}

function block_template_store_unblock_request(PDO $pdo, array $payload): int
{
    block_template_ensure_tables($pdo);

    $stmt = $pdo->prepare('INSERT INTO block_unblock_requests (application_id, original_url, reason, status, client_ip, user_agent, created_at, updated_at)
        VALUES (:app, :url, :reason, :status, :ip, :agent, NOW(), NOW())');
    $stmt->execute([
        ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
        ':url' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
        ':reason' => isset($payload['reason']) ? (string) $payload['reason'] : null,
        ':status' => $payload['status'] ?? 'pending',
        ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ':agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
    ]);

    return (int) $pdo->lastInsertId();
}


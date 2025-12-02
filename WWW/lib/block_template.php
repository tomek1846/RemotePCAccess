<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/admin.php';

function block_template_default_theme(): array
{
    return [
        'primary_color' => '#0ea5e9',
        'primary_color_dark' => '#60a5fa',
        'accent_color' => '#ef4444',
        'border_radius' => '28px',
        'shadow' => '0 32px 80px rgba(15, 23, 42, 0.25)',
    ];
}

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
            'note' => 'Dostęp ograniczony do witryn systemowych RemoteAccesor.',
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
            throw new InvalidArgumentException('Nie można zablokować stron systemowych RemoteAccesor.');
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

function block_template_normalize_color($value, string $default): string
{
    $candidate = trim((string) ($value ?? ''));
    if ($candidate === '') {
        return $default;
    }
    if ($candidate[0] !== '#') {
        $candidate = '#' . ltrim($candidate, '#');
    }
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $candidate)) {
        return strtoupper($candidate);
    }

    return $default;
}

function block_template_normalize_radius($value, string $default): string
{
    $candidate = trim((string) ($value ?? ''));
    if ($candidate === '') {
        return $default;
    }
    if (!preg_match('/^[0-9]+(\.[0-9]+)?(px|rem|em|%)$/i', $candidate)) {
        return $default;
    }

    return $candidate;
}

function block_template_normalize_shadow($value, string $default): string
{
    $candidate = trim((string) ($value ?? ''));
    if ($candidate === '') {
        return $default;
    }

    return $candidate;
}

function block_template_default_html(): string
{
    return <<<'HTML'
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width,initial-scale=1" />
    <title>{{original_host}} — zablokowano przez RemoteAccesor</title>
    <style>
        * {
            box-sizing: border-box;
        }

        .sr-only {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border: 0;
        }

        body.lock-template {
            margin: 0;
            min-height: 100vh;
            font-family: 'Inter', 'Segoe UI', system-ui, -apple-system, sans-serif;
            background: radial-gradient(circle at 12% -8%, rgba(14, 165, 233, 0.18), transparent 30%),
                radial-gradient(circle at 85% -10%, rgba(251, 146, 60, 0.18), transparent 28%),
                linear-gradient(180deg, #0f172a 0%, #020617 100%);
            color: #f8fafc;
            display: flex;
            flex-direction: column;
            align-items: stretch;
        }

        main.lock-main {
            flex: 1;
            padding: clamp(32px, 6vw, 96px) clamp(16px, 6vw, 96px);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .lock-card {
            max-width: 1040px;
            width: 100%;
            background: rgba(15, 23, 42, 0.84);
            border-radius: 36px;
            box-shadow: 0 36px 160px rgba(15, 23, 42, 0.65), 0 0 0 1px rgba(255, 255, 255, 0.02) inset;
            padding: clamp(32px, 5vw, 60px);
            display: grid;
            gap: clamp(24px, 4vw, 40px);
            animation: cardEnter 420ms ease-out both;
            border: 1px solid rgba(148, 163, 184, 0.25);
            position: relative;
        }

        .lock-card::before {
            content: '';
            position: absolute;
            inset: 18px;
            border-radius: 28px;
            background: linear-gradient(135deg, rgba(248, 113, 113, 0.16), rgba(14, 165, 233, 0.12));
            opacity: 0.65;
            filter: blur(20px);
            z-index: 0;
        }

        .lock-card__content,
        .lock-card__visual {
            position: relative;
            z-index: 1;
        }

        .lock-card__grid {
            display: grid;
            gap: clamp(24px, 4vw, 48px);
            align-items: center;
        }

        @media (min-width: 940px) {
            .lock-card__grid {
                grid-template-columns: minmax(320px, 1fr) minmax(360px, 1.2fr);
            }
        }

        .lock-stop {
            position: relative;
            width: min(360px, 70vw);
            aspect-ratio: 1;
            margin: 0 auto;
            display: grid;
            place-items: center;
            background: radial-gradient(circle at 50% 40%, #f97316, #dc2626 40%, #7f1d1d 90%);
            border-radius: 32px;
            box-shadow: 0 0 70px rgba(248, 113, 113, 0.6), inset 0 0 52px rgba(248, 250, 252, 0.16);
            overflow: hidden;
        }

        .lock-stop::before,
        .lock-stop::after {
            content: '';
            position: absolute;
            inset: -20px;
            border-radius: 38px;
            background: radial-gradient(circle, rgba(249, 115, 22, 0.65), rgba(248, 113, 113, 0));
            animation: stopPulse 2.6s ease-in-out infinite;
            z-index: -1;
        }

        .lock-stop::after {
            animation-delay: 1s;
        }

        .lock-stop__label {
            font-size: clamp(72px, 18vw, 118px);
            font-weight: 900;
            letter-spacing: 0.22em;
            color: #f8fafc;
            text-shadow: 0 12px 28px rgba(15, 23, 42, 0.5);
        }

        .lock-stop__glow {
            position: absolute;
            inset: 18px;
            border-radius: 24px;
            background: radial-gradient(circle at 50% 35%, rgba(254, 240, 138, 0.65), rgba(248, 113, 113, 0.18));
            filter: blur(4px);
            opacity: 0.9;
        }

        .lock-stop__meta {
            margin-top: 14px;
            text-align: center;
            color: rgba(226, 232, 240, 0.85);
            font-weight: 700;
            letter-spacing: 0.08em;
        }

        .lock-title {
            margin: 0 0 4px;
            font-size: clamp(30px, 5vw, 46px);
            line-height: 1.1;
            font-weight: 800;
            color: #f1f5f9;
        }

        .lock-subtitle {
            margin: 0;
            color: rgba(226, 232, 240, 0.8);
            font-size: clamp(16px, 2.4vw, 20px);
            line-height: 1.6;
        }

        .lock-url {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin-top: clamp(10px, 1.8vw, 18px);
            padding: clamp(12px, 2vw, 18px);
            border-radius: 18px;
            background: rgba(15, 23, 42, 0.7);
            border: 1px solid rgba(148, 163, 184, 0.35);
            font-family: 'JetBrains Mono', 'Fira Code', monospace;
            font-size: clamp(14px, 2.2vw, 18px);
            color: #fef3c7;
            word-break: break-all;
            text-decoration: none;
        }

        .lock-url:hover,
        .lock-url:focus-visible {
            border-color: rgba(14, 165, 233, 0.9);
            outline: none;
            box-shadow: 0 0 0 3px rgba(14, 165, 233, 0.18);
        }

        .lock-details {
            display: grid;
            gap: 10px;
            margin: clamp(16px, 3vw, 24px) 0;
        }

        .lock-details__item {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            font-size: clamp(14px, 2vw, 16px);
            color: rgba(226, 232, 240, 0.85);
        }

        .lock-details__item dt {
            text-transform: uppercase;
            letter-spacing: 0.14em;
            font-weight: 600;
            color: rgba(248, 250, 252, 0.6);
        }

        .lock-details__item dd {
            margin: 0;
            font-weight: 600;
            color: #f8fafc;
        }

        .lock-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 6px;
        }

        .lock-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 14px 22px;
            border-radius: 14px;
            border: 1px solid transparent;
            font-size: clamp(15px, 2.4vw, 18px);
            font-weight: 700;
            cursor: pointer;
            transition: transform 160ms ease, box-shadow 160ms ease, border-color 160ms ease;
            text-decoration: none;
            min-width: 140px;
        }

        .lock-button--primary {
            background: linear-gradient(135deg, #0ea5e9, #6366f1);
            color: #0b1120;
            box-shadow: 0 18px 44px rgba(99, 102, 241, 0.42);
        }

        .lock-button--ghost {
            background: rgba(148, 163, 184, 0.12);
            color: #e2e8f0;
            border-color: rgba(148, 163, 184, 0.35);
        }

        .lock-button:hover,
        .lock-button:focus-visible {
            transform: translateY(-1px);
            box-shadow: 0 20px 50px rgba(14, 165, 233, 0.25);
            outline: none;
        }

        .lock-hint {
            margin: 8px 0 0;
            color: rgba(226, 232, 240, 0.7);
            font-size: 14px;
        }

        .lock-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            color: rgba(226, 232, 240, 0.65);
            font-size: 14px;
        }

        .lock-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 14px;
            background: rgba(14, 165, 233, 0.14);
            border: 1px solid rgba(14, 165, 233, 0.25);
            color: #e0f2fe;
            border-radius: 999px;
            font-weight: 700;
            font-size: 13px;
            letter-spacing: 0.2px;
        }

        .lock-meta__item {
            display: inline-flex;
            flex-direction: column;
            gap: 2px;
            padding: 10px 12px;
            border-radius: 12px;
            background: rgba(15, 23, 42, 0.7);
            border: 1px solid rgba(148, 163, 184, 0.25);
        }

        .lock-meta__item span {
            color: rgba(226, 232, 240, 0.6);
            text-transform: uppercase;
            font-size: 12px;
            letter-spacing: 0.12em;
        }

        .lock-meta__item strong {
            font-size: 15px;
            color: #f8fafc;
        }

        .lock-modal {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.78);
            display: grid;
            place-items: center;
            padding: clamp(16px, 5vw, 48px);
            z-index: 20;
            backdrop-filter: blur(10px);
        }

        .lock-modal[hidden] {
            display: none;
        }

        .lock-modal__dialog {
            max-width: 620px;
            width: min(620px, 100%);
            background: linear-gradient(135deg, rgba(15, 23, 42, 0.92), rgba(15, 23, 42, 0.98));
            border-radius: 22px;
            padding: clamp(20px, 4vw, 30px);
            box-shadow: 0 26px 90px rgba(15, 23, 42, 0.7);
            border: 1px solid rgba(148, 163, 184, 0.25);
            color: #e2e8f0;
        }

        .lock-modal__dialog h2 {
            margin: 6px 0 8px;
            font-size: clamp(22px, 3vw, 26px);
        }

        .lock-modal__dialog p {
            margin: 0 0 14px;
            color: rgba(226, 232, 240, 0.85);
        }

        .lock-field {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin: 10px 0 4px;
        }

        .lock-field label,
        .lock-field span {
            font-weight: 700;
            font-size: 14px;
            letter-spacing: 0.2px;
        }

        .lock-input {
            width: 100%;
            border-radius: 14px;
            border: 1px solid rgba(148, 163, 184, 0.4);
            background: rgba(15, 23, 42, 0.75);
            color: #e2e8f0;
            padding: 12px 14px;
            font-size: 16px;
        }

        .lock-input:focus {
            outline: none;
            border-color: rgba(14, 165, 233, 0.9);
            box-shadow: 0 0 0 3px rgba(14, 165, 233, 0.2);
        }

        .lock-modal__actions {
            margin-top: 18px;
            display: flex;
            gap: 10px;
            justify-content: flex-end;
            flex-wrap: wrap;
        }

        .lock-modal__button {
            border: none;
            border-radius: 12px;
            padding: 12px 18px;
            font-weight: 700;
            cursor: pointer;
            font-size: 15px;
        }

        .lock-modal__button--cancel {
            background: rgba(148, 163, 184, 0.14);
            color: #e2e8f0;
            border: 1px solid rgba(148, 163, 184, 0.35);
        }

        .lock-modal__button--submit {
            background: linear-gradient(135deg, #0ea5e9, #22d3ee);
            color: #0f172a;
            box-shadow: 0 12px 32px rgba(14, 165, 233, 0.35);
        }

        .lock-toast {
            position: fixed;
            right: clamp(16px, 4vw, 32px);
            bottom: clamp(16px, 4vw, 32px);
            background: rgba(2, 6, 23, 0.92);
            color: #f8fafc;
            padding: 14px 20px;
            border-radius: 14px;
            box-shadow: 0 16px 40px rgba(15, 23, 42, 0.6);
            font-size: 15px;
            opacity: 0;
            transform: translateY(20px);
            transition: opacity 180ms ease, transform 180ms ease;
        }

        .lock-toast.is-visible {
            opacity: 1;
            transform: translateY(0);
        }

        footer.lock-footer {
            padding: clamp(16px, 3vw, 32px);
            text-align: center;
            color: rgba(226, 232, 240, 0.7);
            font-size: clamp(13px, 1.8vw, 15px);
        }

        @keyframes stopPulse {
            0%, 100% {
                transform: scale(1);
                opacity: 0.7;
            }
            50% {
                transform: scale(1.12);
                opacity: 0.42;
            }
        }

        @keyframes cardEnter {
            from {
                opacity: 0;
                transform: translateY(18px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @media (max-width: 640px) {
            .lock-modal__dialog {
                border-radius: 24px;
            }
        }
    </style>
</head>
<body class="lock-template" data-device-id="{{application_id}}" data-mode="{{mode}}" data-original-url="{{original_url}}" data-original-host="{{original_host}}" data-alerts-endpoint="{{alerts_endpoint}}" data-unblock-endpoint="{{unblock_endpoint}}" data-navigation-endpoint="{{navigation_endpoint}}" data-safe-home="{{safe_home}}" data-admin-endpoint="{{admin_unlock_endpoint}}">
    <main class="lock-main">
        <section class="lock-card" data-lock-card>
            <div class="lock-card__grid">
                <div class="lock-card__visual" aria-hidden="true">
                    <div class="lock-stop">
                        <span class="lock-stop__glow"></span>
                        <span class="lock-stop__label">STOP</span>
                    </div>
                    <div class="lock-stop__meta">
                        <span>RemoteAccesor zablokował tę stronę</span>
                    </div>
                </div>
                <div class="lock-card__content">
                    <div class="lock-meta">
                        <span class="lock-meta__item">
                            <span>Zegarek</span>
                            <strong data-live-clock aria-live="polite">--:--:--</strong>
                        </span>
                        <span class="lock-meta__item">
                            <span>Wersja</span>
                            <strong>{{app_version}}</strong>
                        </span>
                    </div>
                    <h1 class="lock-title">RemoteAccesor zablokował stronę</h1>
                    <p class="lock-subtitle">Dostęp wstrzymano przez aktywną politykę bezpieczeństwa. Poniżej znajdziesz szczegóły blokady oraz opcje dla administratora.</p>
                    <a class="lock-url" href="{{original_url}}" rel="noopener noreferrer" target="_blank">{{original_url}}</a>
                    <dl class="lock-details">
                        <div class="lock-details__item">
                            <dt>Adres</dt>
                            <dd>{{original_host}}</dd>
                        </div>
                        <div class="lock-details__item">
                            <dt>Tryb uruchomiony</dt>
                            <dd>{{mode}}</dd>
                        </div>
                        <div class="lock-details__item">
                            <dt>Komputer</dt>
                            <dd>{{application_id}}</dd>
                        </div>
                    </dl>
                    <div class="lock-actions">
                        <button class="lock-button lock-button--ghost" type="button" data-safe-home>Zamknij</button>
                        <button class="lock-button lock-button--primary" type="button" data-open-admin>Dostęp administratora</button>
                    </div>
                    <p class="lock-hint">Użyj hasła awaryjnego skonfigurowanego dla tego komputera, aby otworzyć blokowaną stronę.</p>
                </div>
            </div>
        </section>
    </main>
    <footer class="lock-footer">
        &copy; {{year}} RemoteAccesor. Wszelkie prawa zastrzeżone.
    </footer>
    <div class="lock-modal" data-modal hidden>
        <div class="lock-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="modal-title">
            <div class="lock-pill">Tryb awaryjny</div>
            <h2 id="modal-title">Otwórz blokadę jako administrator</h2>
            <p>Podaj hasło awaryjne, aby odblokować stronę i przejść dalej.</p>
            <div class="lock-field">
                <span>Hasło awaryjne</span>
                <input class="lock-input" type="password" data-admin-password autocomplete="current-password" placeholder="Wpisz hasło" />
            </div>
            <div class="lock-modal__actions">
                <button type="button" class="lock-modal__button lock-modal__button--cancel" data-modal-close>Zamknij</button>
                <button type="button" class="lock-modal__button lock-modal__button--submit" data-admin-submit>Przyznaj dostęp</button>
            </div>
            <p class="lock-hint">Ta operacja jest dostępna tylko dla osób znających hasło awaryjne ustawione podczas konfiguracji komputera.</p>
        </div>
    </div>
    <div class="lock-toast" data-toast hidden></div>
    <script>
        (function () {
            const docTitle = '{{original_host}} — zablokowano przez RemoteAccesor';
            if (document.title !== docTitle) {
                document.title = docTitle;
            }

            const body = document.body;
            const liveClock = document.querySelector('[data-live-clock]');
            const modal = document.querySelector('[data-modal]');
            const toast = document.querySelector('[data-toast]');
            const adminPassword = modal ? modal.querySelector('[data-admin-password]') : null;
            const safeHomeLink = document.querySelector('[data-safe-home]');
            const adminLink = document.querySelector('[data-open-admin]');
            const closeButton = modal ? modal.querySelector('[data-modal-close]') : null;
            const submitButton = modal ? modal.querySelector('[data-admin-submit]') : null;
            const queueKey = 'remoteaccesor.lock.alerts.queue';

            const deviceId = body.dataset.deviceId || '';
            const mode = body.dataset.mode || '';
            const originalUrl = body.dataset.originalUrl || '';
            const originalHost = body.dataset.originalHost || '';
            const alertsEndpoint = body.dataset.alertsEndpoint || '/API/alerts.php';
            const adminEndpoint = body.dataset.adminEndpoint || '/API/admin_access.php';
            const navigationEndpoint = body.dataset.navigationEndpoint || '/API/navigation.php';
            const safeHome = body.dataset.safeHome || '';

            const formatClock = (date) => {
                return date.toLocaleTimeString('pl-PL', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            };

            if (liveClock) {
                const updateClock = () => {
                    liveClock.textContent = formatClock(new Date());
                };
                updateClock();
                setInterval(updateClock, 1000);
            }

            const readQueue = () => {
                try {
                    const raw = window.localStorage.getItem(queueKey);
                    if (!raw) {
                        return [];
                    }
                    const parsed = JSON.parse(raw);
                    return Array.isArray(parsed) ? parsed : [];
                } catch (error) {
                    return [];
                }
            };

            const writeQueue = (queue) => {
                try {
                    window.localStorage.setItem(queueKey, JSON.stringify(queue.slice(-25)));
                } catch (error) {
                    /* ignore quota errors */
                }
            };

            const flushQueue = () => {
                const queue = readQueue();
                if (!queue.length) {
                    return;
                }
                const next = queue.shift();
                if (!next) {
                    writeQueue(queue);
                    return;
                }
                sendAlert(next, 0).finally(() => {
                    writeQueue(queue);
                    if (queue.length) {
                        setTimeout(flushQueue, 1500);
                    }
                });
            };

            const sendAlert = (payload, attempt) => {
                const maxAttempts = 4;
                return fetch(alertsEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                    credentials: 'omit',
                }).catch((error) => {
                    if (attempt >= maxAttempts) {
                        return Promise.reject(error);
                    }
                    return new Promise((resolve) => setTimeout(resolve, 600 * (attempt + 1)))
                        .then(() => sendAlert(payload, attempt + 1));
                });
            };

            const showToast = (message) => {
                if (!toast) {
                    return;
                }
                toast.textContent = message;
                toast.hidden = false;
                requestAnimationFrame(() => {
                    toast.classList.add('is-visible');
                    setTimeout(() => toast.classList.remove('is-visible'), 3200);
                });
            };

            flushQueue();

            const goSafe = (event) => {
                event.preventDefault();
                const destination = safeHome || (safeHomeLink ? (safeHomeLink.getAttribute('href') || '') : '');
                const payload = {
                    application_id: deviceId || null,
                    destination: destination || null,
                    original_url: originalUrl || null,
                    clicked_at: new Date().toISOString(),
                };
                fetch(navigationEndpoint, {
                    method: 'PUT',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                    credentials: 'omit',
                }).catch(() => {
                    /* fire and forget */
                }).finally(() => {
                    if (destination) {
                        window.location.assign(destination);
                    } else if (window.history.length > 1) {
                        window.history.back();
                    } else {
                        window.location.assign('about:blank');
                    }
                });
            };

            const openAdmin = () => {
                if (!modal) {
                    return;
                }
                modal.hidden = false;
                modal.style.opacity = '0';
                requestAnimationFrame(() => {
                    modal.style.transition = 'opacity 160ms ease';
                    modal.style.opacity = '1';
                });
                if (adminPassword) {
                    adminPassword.focus();
                }
            };

            const closeAdmin = () => {
                if (!modal) {
                    return;
                }
                modal.style.opacity = '0';
                setTimeout(() => {
                    modal.hidden = true;
                    modal.style.transition = '';
                }, 160);
            };

            const submitAdmin = () => {
                if (!adminPassword) {
                    return;
                }
                const value = adminPassword.value.trim();
                if (value.length < 4) {
                    showToast('Podaj hasło awaryjne, aby otworzyć stronę.');
                    adminPassword.focus();
                    return;
                }
                if (submitButton) {
                    submitButton.disabled = true;
                    submitButton.textContent = 'Sprawdzanie...';
                }
                fetch(adminEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        application_id: deviceId || null,
                        password: value,
                        original_url: originalUrl || null,
                        original_host: originalHost || null,
                    }),
                    credentials: 'omit',
                })
                    .then((response) => response.json().catch(() => ({ success: false })))
                    .then((data) => {
                        if (!data || data.success !== true) {
                            throw new Error(data && data.message ? data.message : 'Nie udało się potwierdzić hasła.');
                        }
                        showToast('Dostęp administratora został odblokowany.');
                        setTimeout(() => {
                            const target = data.redirect_url || originalUrl || safeHome || 'about:blank';
                            window.location.assign(target);
                        }, 500);
                    })
                    .catch((error) => {
                        showToast(error && error.message ? error.message : 'Nie udało się przyznać dostępu.');
                    })
                    .finally(() => {
                        if (submitButton) {
                            submitButton.disabled = false;
                            submitButton.textContent = 'Przyznaj dostęp';
                        }
                    });
            };

            if (safeHomeLink) {
                safeHomeLink.addEventListener('click', goSafe);
            }

            if (adminLink) {
                adminLink.addEventListener('click', (event) => {
                    event.preventDefault();
                    openAdmin();
                });
            }

            if (closeButton) {
                closeButton.addEventListener('click', () => closeAdmin());
            }

            if (submitButton) {
                submitButton.addEventListener('click', () => submitAdmin());
            }

            if (modal) {
                modal.addEventListener('click', (event) => {
                    if (event.target === modal) {
                        closeAdmin();
                    }
                });
                document.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape' && !modal.hidden) {
                        closeAdmin();
                    }
                });
            }
        })();
    </script>
</body>
</html>
HTML;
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
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_templates (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            template_html LONGTEXT NOT NULL,
            theme_json LONGTEXT DEFAULT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            updated_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_templates_created FOREIGN KEY (created_by) REFERENCES accounts(id) ON DELETE SET NULL,
            CONSTRAINT fk_lock_templates_updated FOREIGN KEY (updated_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_templates (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            template_html LONGTEXT NOT NULL,
            theme_json LONGTEXT DEFAULT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            updated_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_templates_created FOREIGN KEY (created_by) REFERENCES accounts(id) ON DELETE SET NULL,
            CONSTRAINT fk_lock_templates_updated FOREIGN KEY (updated_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_template_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            template_html LONGTEXT NOT NULL,
            theme_json LONGTEXT DEFAULT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_template_history_account FOREIGN KEY (created_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_template_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            template_html LONGTEXT NOT NULL,
            theme_json LONGTEXT DEFAULT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_template_history_account FOREIGN KEY (created_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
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
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_unblock_requests (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            original_host VARCHAR(255) DEFAULT NULL,
            reason LONGTEXT DEFAULT NULL,
            status VARCHAR(32) DEFAULT "pending",
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_unblock_requests (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            original_host VARCHAR(255) DEFAULT NULL,
            reason LONGTEXT DEFAULT NULL,
            status VARCHAR(32) DEFAULT "pending",
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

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

function block_template_decode_theme(?string $json): array
{
    $defaults = block_template_default_theme();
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

    return array_merge($defaults, array_filter($decoded, 'is_scalar'));
}

function block_template_encode_theme(array $theme): string
{
    $defaults = block_template_default_theme();
    $merged = array_merge($defaults, $theme);
    $merged['primary_color'] = block_template_normalize_color($merged['primary_color'] ?? null, $defaults['primary_color']);
    $merged['primary_color_dark'] = block_template_normalize_color($merged['primary_color_dark'] ?? null, $defaults['primary_color_dark']);
    $merged['accent_color'] = block_template_normalize_color($merged['accent_color'] ?? null, $defaults['accent_color']);
    $merged['border_radius'] = block_template_normalize_radius($merged['border_radius'] ?? null, $defaults['border_radius']);
    $merged['shadow'] = block_template_normalize_shadow($merged['shadow'] ?? null, $defaults['shadow']);

    return json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function block_template_get_current(PDO $pdo, bool $bootstrap = true): array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->query('SELECT id, template_html, theme_json, updated_at, created_at FROM lock_templates ORDER BY id DESC LIMIT 1');
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$row && $bootstrap) {
        $defaults = block_template_default_theme();
        $html = block_template_default_html();
        block_template_save($pdo, $html, $defaults, null, false);
        return block_template_get_current($pdo, false);
    }

    if (!$row) {
        return [
            'id' => null,
            'template_html' => block_template_default_html(),
            'theme' => block_template_default_theme(),
            'updated_at' => null,
            'created_at' => null,
        ];
    }

    return [
        'id' => (int) $row['id'],
        'template_html' => (string) $row['template_html'],
        'theme' => block_template_decode_theme($row['theme_json'] ?? null),
        'updated_at' => $row['updated_at'] ?? null,
        'created_at' => $row['created_at'] ?? null,
    ];
}

function block_template_save(PDO $pdo, string $html, array $theme, ?int $accountId, bool $createHistory = true): array
{
    block_template_ensure_tables($pdo);

    $cleanHtml = trim($html);
    if ($cleanHtml === '') {
        throw new InvalidArgumentException('Szablon nie może być pusty.');
    }

    try {
        $themeJson = block_template_encode_theme($theme);
    } catch (Throwable $exception) {
        throw new InvalidArgumentException('Nie udało się zapisać ustawień motywu.', 0, $exception);
    }

    $pdo->beginTransaction();
    try {
        $current = block_template_get_current($pdo, false);
        if ($createHistory && $current && $current['id']) {
            $historyStmt = $pdo->prepare('INSERT INTO lock_template_history (template_html, theme_json, created_by) VALUES (:html, :theme, :account)');
            $historyStmt->execute([
                ':html' => $current['template_html'],
                ':theme' => json_encode($current['theme'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':account' => $accountId,
            ]);
        }

        if ($current && $current['id']) {
            $stmt = $pdo->prepare('UPDATE lock_templates SET template_html = :html, theme_json = :theme, updated_by = :account WHERE id = :id');
            $stmt->execute([
                ':html' => $cleanHtml,
                ':theme' => $themeJson,
                ':account' => $accountId,
                ':id' => $current['id'],
            ]);
            $pdo->commit();
            admin_log_action('lock_template.updated', ['account_id' => $accountId]);
            return block_template_get_current($pdo, false);
        }

        $stmt = $pdo->prepare('INSERT INTO lock_templates (template_html, theme_json, created_by, updated_by) VALUES (:html, :theme, :created_account, :updated_account)');
        $stmt->execute([
            ':html' => $cleanHtml,
            ':theme' => $themeJson,
            ':created_account' => $accountId,
            ':updated_account' => $accountId,
        ]);
        $pdo->commit();
        admin_log_action('lock_template.created', ['account_id' => $accountId]);
        return block_template_get_current($pdo, false);
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function block_template_history(PDO $pdo, int $limit = 10): array
{
    block_template_ensure_tables($pdo);
    $limit = max(1, min(50, $limit));
    $stmt = $pdo->prepare('SELECT id, template_html, theme_json, created_at FROM lock_template_history ORDER BY id DESC LIMIT :limit');
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $history = [];
    foreach ($rows as $row) {
        $history[] = [
            'id' => (int) $row['id'],
            'template_html' => (string) $row['template_html'],
            'theme' => block_template_decode_theme($row['theme_json'] ?? null),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    return $history;
}

function block_template_restore_version(PDO $pdo, int $versionId, ?int $accountId): array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('SELECT template_html, theme_json FROM lock_template_history WHERE id = :id');
    $stmt->execute([':id' => $versionId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$row) {
        throw new InvalidArgumentException('Nie znaleziono wskazanej wersji.');
    }

    $theme = block_template_decode_theme($row['theme_json'] ?? null);
    $current = block_template_save($pdo, (string) $row['template_html'], $theme, $accountId, false);
    admin_log_action('lock_template.restored', ['version_id' => $versionId, 'account_id' => $accountId]);

    return $current;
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

function block_template_log_unblock_request(PDO $pdo, array $payload): array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('INSERT INTO lock_unblock_requests (application_id, original_url, original_host, reason) VALUES (:app, :url, :host, :reason)');
    $stmt->execute([
        ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
        ':url' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
        ':host' => isset($payload['original_host']) ? (string) $payload['original_host'] : null,
        ':reason' => isset($payload['reason']) ? (string) $payload['reason'] : null,
    ]);

    $id = (int) $pdo->lastInsertId();
    return [
        'id' => $id,
    ];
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

function block_template_render(string $templateHtml, array $context): string
{
    $map = [];
    foreach ($context as $key => $value) {
        $map['{{' . $key . '}}'] = (string) $value;
    }

    return strtr($templateHtml, $map);
}

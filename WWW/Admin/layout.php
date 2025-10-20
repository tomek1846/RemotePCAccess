<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/admin.php';

function admin_asset_url(string $asset): string
{
    $normalized = ltrim($asset, '/');
    $path = __DIR__ . '/../assets/' . $normalized;
    $url = remoteaccesor_asset($normalized);
    $mtime = @filemtime($path);
    if ($mtime) {
        $url .= '?v=' . rawurlencode((string) $mtime);
    }

    return $url;
}

function admin_nav_items(): array
{
    return [
        [
            'id' => 'dashboard',
            'label' => 'Strona główna',
            'description' => 'Podsumowanie systemu',
            'href' => remoteaccesor_url('Admin/index.php'),
        ],
        [
            'id' => 'users',
            'label' => 'Zarządzanie użytkownikami',
            'description' => 'Konta, bezpieczeństwo, blokady',
            'href' => remoteaccesor_url('Admin/users.php'),
        ],
        [
            'id' => 'agents',
            'label' => 'Zarządzanie agentami',
            'description' => 'Uprawnienia i widoczność komputerów',
            'href' => remoteaccesor_url('Admin/agents.php'),
        ],
        [
            'id' => 'tools',
            'label' => 'Inne narzędzia',
            'description' => 'Przydatne skróty i moduły',
            'href' => remoteaccesor_url('Admin/index.php#narzedzia'),
        ],
    ];
}

function admin_page_start(string $title, array $currentUser, string $activeNav = 'dashboard', array $options = []): void
{
    $bodyClass = trim('admin-layout ' . ($options['body_class'] ?? ''));
    $brand = $options['brand'] ?? 'Panel administratora';
    $subtitle = $options['subtitle'] ?? null;
    $styles = array_values(array_unique(array_merge(['styles.css'], $options['styles'] ?? [])));
    $headScripts = array_values(array_unique($options['head_scripts'] ?? []));
    $bodyData = $options['body_data'] ?? [];
    $pageId = $options['page_id'] ?? null;

    $dataAttributes = '';
    foreach ($bodyData as $key => $value) {
        if (!is_scalar($value)) {
            continue;
        }
        $dataAttributes .= ' data-' . htmlspecialchars((string) $key) . '="' . htmlspecialchars((string) $value, ENT_QUOTES) . '"';
    }

    $initialClock = gmdate('H:i:s');
    $navItems = admin_nav_items();
    ?>
    <!DOCTYPE html>
    <html lang="pl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="author" content="tomekf1846">
        <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
        <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
        <title><?= htmlspecialchars($title) ?></title>
        <?php foreach ($styles as $style): ?>
            <link rel="stylesheet" href="<?= htmlspecialchars(admin_asset_url($style), ENT_QUOTES) ?>">
        <?php endforeach; ?>
        <?php foreach ($headScripts as $script): ?>
            <script defer src="<?= htmlspecialchars(admin_asset_url($script), ENT_QUOTES) ?>"></script>
        <?php endforeach; ?>
    </head>
    <body class="<?= htmlspecialchars($bodyClass) ?>"<?= $dataAttributes ?><?php if ($pageId): ?> data-admin-page="<?= htmlspecialchars($pageId) ?>"<?php endif; ?>>
        <?php remoteaccesor_render_block_notice(); ?>
        <header class="admin-topbar">
            <div class="admin-topbar__left">
                <span class="admin-topbar__brand"><?= htmlspecialchars($brand) ?></span>
                <?php if ($subtitle): ?>
                    <span class="admin-topbar__subtitle"><?= htmlspecialchars($subtitle) ?></span>
                <?php endif; ?>
            </div>
            <div class="admin-topbar__clock" data-admin-clock><?= htmlspecialchars($initialClock) ?></div>
            <div class="admin-topbar__profile">
                <div class="admin-topbar__avatar" aria-hidden="true">
                    <?php
                    $nickname = trim((string) ($currentUser['nickname'] ?? ''));
                    $initials = '';
                    if ($nickname !== '') {
                        $parts = preg_split('/\s+/', $nickname);
                        $firstPart = $parts[0] ?? $nickname;
                        if (function_exists('mb_substr')) {
                            $initials = mb_strtoupper(mb_substr($firstPart, 0, 1));
                            if (isset($parts[1])) {
                                $initials .= mb_strtoupper(mb_substr($parts[1], 0, 1));
                            }
                        } else {
                            $initials = strtoupper(substr($firstPart, 0, 1));
                            if (isset($parts[1])) {
                                $initials .= strtoupper(substr($parts[1], 0, 1));
                            }
                        }
                    } else {
                        $seed = (string) ($currentUser['user_id'] ?? 'ADM');
                        $initials = strtoupper(substr($seed, 0, 2));
                    }
                    echo htmlspecialchars($initials ?: 'A');
                    ?>
                </div>
                <div class="admin-topbar__profile-info">
                    <strong><?= htmlspecialchars($nickname !== '' ? $nickname : 'Administrator') ?></strong>
                    <span><?= htmlspecialchars($currentUser['user_id'] ?? '') ?></span>
                </div>
                <div class="admin-topbar__profile-actions">
                    <a href="<?= htmlspecialchars(remoteaccesor_url('profile.php')) ?>" class="admin-topbar__profile-link">Profil</a>
                    <a href="<?= htmlspecialchars(remoteaccesor_url('logout.php')) ?>" class="admin-topbar__profile-link">Wyloguj</a>
                </div>
            </div>
        </header>
        <nav class="admin-nav" aria-label="Główne sekcje panelu">
            <?php foreach ($navItems as $item): ?>
                <?php $isActive = $item['id'] === $activeNav; ?>
                <a class="admin-nav__link<?= $isActive ? ' is-active' : '' ?>" href="<?= htmlspecialchars($item['href'], ENT_QUOTES) ?>">
                    <span class="admin-nav__label"><?= htmlspecialchars($item['label']) ?></span>
                    <span class="admin-nav__description"><?= htmlspecialchars($item['description']) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="admin-global-status admin-header__status" data-global-status hidden role="status" aria-live="polite"></div>
        <main class="admin-content">
<?php
}

function admin_page_end(array $options = []): void
{
    $scripts = array_values(array_unique(array_merge(['admin-dashboard.js'], $options['scripts'] ?? [])));
    ?>
        </main>
        <?php foreach ($scripts as $script): ?>
            <script defer src="<?= htmlspecialchars(admin_asset_url($script), ENT_QUOTES) ?>"></script>
        <?php endforeach; ?>
    </body>
    </html>
<?php
}


<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/panel_client.php';

function admin_asset_url(string $asset): string
{
    $normalized = ltrim($asset, '/');
    $path = __DIR__ . '/../assets/' . $normalized;
    $url = remoteaccessor_asset($normalized);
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
            'href' => remoteaccessor_url('Admin/index.php'),
        ],
        [
            'id' => 'users',
            'label' => 'Zarządzanie użytkownikami',
            'description' => 'Konta, bezpieczeństwo, blokady',
            'href' => remoteaccessor_url('Admin/users.php'),
        ],
        [
            'id' => 'roles',
            'label' => 'Zarządzanie rolami',
            'description' => 'Tworzenie, edycja i statystyki ról',
            'href' => remoteaccessor_url('Admin/roles.php'),
        ],
        [
            'id' => 'agents',
            'label' => 'Zarządzanie agentami',
            'description' => 'Uprawnienia i widoczność komputerów',
            'href' => remoteaccessor_url('Admin/agents.php'),
        ],
        [
            'id' => 'tools',
            'label' => 'Baza Danych',
            'description' => 'Bezpośredni dostęp do bazy danych',
            'href' => remoteaccessor_url('Admin/BazaDanych'),
        ],
    ];
}

function admin_page_start(string $title, array $currentUser, string $activeNav = 'dashboard', array $options = []): void
{
    $bodyClass = trim('admin-layout ' . ($options['body_class'] ?? ''));
    $brandTitle = $options['brand_title'] ?? 'RemoteAccessor';
    $brandTagline = $options['brand'] ?? 'Panel administratora';
    $subtitle = $options['subtitle'] ?? null;
    $styles = array_values(array_unique(array_merge(['styles.css'], $options['styles'] ?? [])));
    $headScripts = array_values(array_unique($options['head_scripts'] ?? []));
    $bodyData = $options['body_data'] ?? [];
    $pageId = $options['page_id'] ?? null;

    if ($isPanelApp) {
        $bodyClass = trim($bodyClass . ' admin-layout--panel-app');
    }
    $bodyData['panel-client'] = $isPanelApp ? 'app' : 'browser';

    $dataAttributes = '';
    foreach ($bodyData as $key => $value) {
        if (!is_scalar($value)) {
            continue;
        }
        $dataAttributes .= ' data-' . htmlspecialchars((string) $key) . '="' . htmlspecialchars((string) $value, ENT_QUOTES) . '"';
    }

    $now = new DateTimeImmutable('now');
    $initialClock = $now->format('d.m.Y H:i:s');
    $initialClockIso = $now->format(DATE_ATOM);
    $navItems = admin_nav_items();
    $profileUserIdentifier = trim((string) ($currentUser['user_id'] ?? ''));
    if ($profileUserIdentifier === '' && isset($currentUser['id'])) {
        $profileUserIdentifier = (string) $currentUser['id'];
    }
    $profileUserUrl = $profileUserIdentifier !== ''
        ? remoteaccessor_url('Profile/user.php') . '?userid=' . rawurlencode($profileUserIdentifier)
        : null;
    $hasAdminAccess = !empty($currentUser['is_admin']);
    $isPanelApp = panel_client_is_app();
    ?>
    <!DOCTYPE html>
    <html lang="pl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="author" content="tomekf1846">
        <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.ico'), ENT_QUOTES) ?>">
        <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>">
        <title><?= htmlspecialchars($title) ?></title>
        <?php foreach ($styles as $style): ?>
            <link rel="stylesheet" href="<?= htmlspecialchars(admin_asset_url($style), ENT_QUOTES) ?>">
        <?php endforeach; ?>
        <?php foreach ($headScripts as $script): ?>
            <script defer src="<?= htmlspecialchars(admin_asset_url($script), ENT_QUOTES) ?>"></script>
        <?php endforeach; ?>
    </head>
    <body class="<?= htmlspecialchars($bodyClass) ?>"<?= $dataAttributes ?><?php if ($pageId): ?> data-admin-page="<?= htmlspecialchars($pageId) ?>"<?php endif; ?>>
        <?php remoteaccessor_render_block_notice(); ?>
        <header class="topbar topbar--admin">
            <div class="topbar__brand">
                <a href="https://remoteaccessor.tomekf1846.pl/" class="topbar__brand-link" aria-label="Powrót do strony głównej RemoteAccessor">
                    <div class="topbar__logo topbar__logo--image">
                        <img src="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="RemoteAccessor" loading="lazy" />
                    </div>
                    <div>
                        <h1><?= htmlspecialchars($brandTitle) ?></h1>
                        <p><?= htmlspecialchars($brandTagline) ?></p>
                        <?php if ($subtitle): ?>
                            <p class="topbar__alias"><?= htmlspecialchars($subtitle) ?></p>
                        <?php endif; ?>
                    </div>
                </a>
            </div>
            <div class="topbar__meta topbar__meta--center">
                <span>Godzina i Data: <strong data-live-clock data-live-clock-iso="<?= htmlspecialchars($initialClockIso, ENT_QUOTES) ?>"><?= htmlspecialchars($initialClock) ?></strong></span>
            </div>
            <div class="topbar__actions">
                <div class="topbar__account" data-account>
                    <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
                        <span><?= htmlspecialchars($currentUser['nickname'] ?? 'Administrator') ?></span>
                        <span class="badge badge--admin">Administrator</span>
                        <span class="topbar__caret" aria-hidden="true"></span>
                    </button>
                    <div class="topbar__dropdown" data-account-menu>
                        <a href="<?= htmlspecialchars(remoteaccessor_url('../index.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Panel Główny</a>
                        <?php if ($profileUserUrl !== null): ?>
                            <a href="<?= htmlspecialchars($profileUserUrl, ENT_QUOTES) ?>" class="topbar__dropdown-item">Mój Profil</a>
                        <?php endif; ?>
                        <a href="<?= htmlspecialchars(remoteaccessor_url('Profile/profile.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zarządzanie Profilem</a>
                        <a href="<?= htmlspecialchars(remoteaccessor_url('Profile/profile.php#security'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zabezpieczenia</a>
                        <a href="<?= htmlspecialchars(remoteaccessor_url('Profile/profile.php#computers'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Dodawanie Komputera</a>
                        <a href="<?= htmlspecialchars(remoteaccessor_url('Profile/profile.php#logincode'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Kod logowania</a>
                        <?php if (!$isPanelApp): ?>
                            <a href="<?= htmlspecialchars(remoteaccessor_url('logout.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Wyloguj się</a>
                        <?php endif; ?>
                    </div>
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

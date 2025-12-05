<?php
declare(strict_types=1);
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/lib/computers.php';
require_once __DIR__ . '/lib/computer_categories.php';
require_once __DIR__ . '/lib/dashboard_preferences.php';
require_once __DIR__ . '/lib/utils.php';

$errorBackUrl = remoteaccesor_url();
$isAdmin = !empty($currentUser['is_admin']);
$isPanelApp = panel_client_is_app();
$accessibleAgents = $currentUser['agents'] ?? [];
$csrfToken = auth_generate_csrf();
$profileUserIdentifier = trim((string) ($currentUser['user_id'] ?? ''));
$viewMode = 'list';
if ($profileUserIdentifier === '' && isset($currentUser['id'])) {
    $profileUserIdentifier = (string) $currentUser['id'];
}
$profileUserUrl = $profileUserIdentifier !== ''
    ? remoteaccesor_url('Profile/user.php') . '?userid=' . rawurlencode($profileUserIdentifier)
    : null;
try {
    $pdo = remoteaccesor_pdo();
    $computers = fetch_computers($pdo);
    if (!$isAdmin) {
        $allowedSet = array_flip(array_map('strval', $accessibleAgents));
        $computers = array_filter($computers, static function (array $computer) use ($allowedSet): bool {
            $appId = (string) ($computer['application_id'] ?? '');
            return $appId !== '' && isset($allowedSet[$appId]);
        });
    }
    $computers = array_values(array_filter($computers, static function (array $computer): bool {
        return ($computer['permissions']['is_visible'] ?? true) !== false;
    }));
    $summary = summarize_statuses($computers);
    $accountId = (int) ($currentUser['id'] ?? 0);
    if ($accountId > 0) {
        try {
            $viewMode = dashboard_preferences_get_view_mode($pdo, $accountId);
        } catch (Throwable $ignored) {
            $viewMode = 'list';
        }
    }
    $categoryData = [
        'items' => [],
        'map' => [],
        'assignments' => [],
        'states' => [],
    ];

    if ($accountId > 0) {
        try {
            $categoryData = account_categories_load($pdo, $accountId);
        } catch (Throwable $ignored) {
            $categoryData = [
                'items' => [],
                'map' => [],
                'assignments' => [],
                'states' => [],
            ];
        }
    }

    account_categories_assign_computers($computers, $categoryData);

    $uncategorizedKey = account_categories_uncategorized_key();
    $groupsByKey = [];
    foreach ($categoryData['items'] as $category) {
        $key = $category['key'];
        $groupsByKey[$key] = [
            'id' => (int) $category['id'],
            'name' => $category['name'],
            'key' => $key,
            'sort_order' => (int) ($category['sort_order'] ?? 0),
            'expanded' => isset($category['expanded']) ? (bool) $category['expanded'] : ($categoryData['states'][$key] ?? true),
            'computers' => [],
        ];
    }

    $uncategorizedHasComputers = false;
    foreach ($computers as $computer) {
        $key = $computer['category_key'] ?? $uncategorizedKey;
        if (!isset($groupsByKey[$key])) {
            $groupsByKey[$key] = [
                'id' => $computer['category_id'] ?? null,
                'name' => $computer['category_name'] ?? 'Bez kategorii',
                'key' => $key,
                'sort_order' => isset($computer['category_sort_order'])
                    ? (int) $computer['category_sort_order']
                    : ($key === $uncategorizedKey ? PHP_INT_MAX : PHP_INT_MAX - 1),
                'expanded' => $categoryData['states'][$key] ?? true,
                'computers' => [],
            ];
        }
        if ($key === $uncategorizedKey) {
            $uncategorizedHasComputers = true;
            $groupsByKey[$key]['name'] = 'Bez kategorii';
            $groupsByKey[$key]['sort_order'] = PHP_INT_MAX;
        }
        $groupsByKey[$key]['computers'][] = $computer;
    }

    if (!$uncategorizedHasComputers) {
        unset($groupsByKey[$uncategorizedKey]);
    }

    $computerGroups = array_values($groupsByKey);
    usort($computerGroups, static function (array $a, array $b): int {
        $orderA = $a['sort_order'] ?? 0;
        $orderB = $b['sort_order'] ?? 0;
        if ($orderA === $orderB) {
            return strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        }

        return $orderA <=> $orderB;
    });

    foreach ($computerGroups as &$group) {
        $group['count'] = count($group['computers']);
        $group['is_uncategorized'] = $group['key'] === $uncategorizedKey;
    }
    unset($group);

    if (!function_exists('remoteaccesor_group_body_id')) {
        function remoteaccesor_group_body_id(string $key): string
        {
            $normalized = preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($key));
            $normalized = $normalized !== null ? trim($normalized, '-') : '';
            if ($normalized === '') {
                $normalized = 'uncategorized';
            }

            return 'group-body-' . $normalized;
        }
    }
} catch (Throwable $exception) {
    remoteaccesor_render_error(
        'Błąd bazy danych',
        'Nie udało się pobrać listy komputerów. Spróbuj ponownie później.',
        500,
        $exception,
        null,
        null,
        $errorBackUrl
    );
}

$now = new DateTimeImmutable('now');
$stylesVersion = @filemtime(__DIR__ . '/assets/styles.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/assets/app.js') ?: time();
$hlsVersion = @filemtime(__DIR__ . '/assets/hls.min.js') ?: time();
$basePath = remoteaccesor_base_path();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>RemoteAccesor – panel główny</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccesor_asset('hls.min.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $hlsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>"></script>
</head>
<body class="layout<?= $viewMode === 'preview' ? ' layout--preview' : '' ?><?= $isPanelApp ? ' layout--panel-app' : ' layout--browser' ?>" data-view-mode="<?= htmlspecialchars($viewMode, ENT_QUOTES) ?>" data-view-preference-url="API/dashboard_view.php" data-refresh-url="API/inventory.php" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" data-add-token-url="API/auth/add_token.php" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
<?php remoteaccesor_render_block_notice(); ?>
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image">
            <img src="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="RemoteAccesor" loading="lazy" />
        </div>
        <div>
            <p class="eyebrow">Panel kontrolny</p>
            <h1>RemoteAccesor</h1>
        </div>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span class="pill pill--soft"><?= htmlspecialchars($isAdmin ? 'Administrator' : 'Użytkownik') ?></span>
        <span class="topbar__clock">Aktualny czas: <strong data-live-clock><?= $now->format('d.m.Y H:i:s') ?></strong></span>
    </div>
    <div class="topbar__actions">
        <div class="topbar__account" data-account>
            <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
                <span><?= htmlspecialchars($currentUser['nickname'] ?? 'Użytkownik') ?></span>
                <?php if ($isAdmin): ?>
                    <span class="badge badge--admin">Administrator</span>
                <?php endif; ?>
                <span class="topbar__caret" aria-hidden="true"></span>
            </button>
            <div class="topbar__dropdown" data-account-menu>
                <?php if ($isAdmin): ?>
                    <a href="<?= htmlspecialchars(remoteaccesor_url('Admin/index.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Panel Admina</a>
                <?php endif; ?>
                <?php if ($profileUserUrl !== null): ?>
                    <a href="<?= htmlspecialchars($profileUserUrl, ENT_QUOTES) ?>" class="topbar__dropdown-item">Mój Profil</a>
                <?php endif; ?>
                <a href="<?= htmlspecialchars(remoteaccesor_url('Profile/profile.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zarządzanie Profilem</a>
                <a href="<?= htmlspecialchars(remoteaccesor_url('Profile/profile.php#security'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zabezpieczenia</a>
                <a href="<?= htmlspecialchars(remoteaccesor_url('Profile/profile.php#computers'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Dodawanie Komputera</a>
                <a href="<?= htmlspecialchars(remoteaccesor_url('Profile/profile.php#logincode'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Kod logowania</a>
                <?php if (!$isPanelApp): ?>
                    <a href="<?= htmlspecialchars(remoteaccesor_url('logout.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Wyloguj się</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</header>
<main class="page">
    <section class="hero">
        <div class="hero__content">
            <p class="eyebrow">Nowy układ</p>
            <h2>Przejrzysty podgląd wszystkich urządzeń</h2>
            <p class="hero__lead">Szybsze filtrowanie, klarowne karty oraz uporządkowane sekcje dla interfejsów, bram i historii przeglądania.</p>
            <div class="hero__actions">
                <button type="button" class="btn btn--primary" data-token-modal-open>Dodaj komputer</button>
                <a class="btn btn--ghost" href="https://remoteaccesor.tomekf1846.pl/Download" target="_blank" rel="noopener">Pobierz agenta</a>
            </div>
        </div>
        <div class="hero__widgets">
            <article class="widget">
                <p class="widget__label">Konto</p>
                <h3 class="widget__value"><?= htmlspecialchars($currentUser['nickname'] ?? 'Użytkownik') ?></h3>
                <p class="widget__note"><?= htmlspecialchars($isAdmin ? 'Pełny dostęp administracyjny' : 'Standardowy dostęp do Twoich maszyn') ?></p>
            </article>
            <article class="widget">
                <p class="widget__label">Czas serwera</p>
                <h3 class="widget__value" data-live-clock><?= $now->format('d.m.Y H:i:s') ?></h3>
                <p class="widget__note">Aktualizowany w czasie rzeczywistym</p>
            </article>
        </div>
    </section>

    <section class="stat-grid" aria-label="Podsumowanie statusów">
        <article class="stat-card">
            <div class="stat-card__icon stat-card__icon--all" aria-hidden="true"></div>
            <div>
                <p class="stat-card__label">Wszystkie urządzenia</p>
                <p class="stat-card__value" data-summary="total"><?= $summary['total'] ?></p>
            </div>
        </article>
        <article class="stat-card stat-card--online">
            <div class="stat-card__icon stat-card__icon--online" aria-hidden="true"></div>
            <div>
                <p class="stat-card__label">Online</p>
                <p class="stat-card__value" data-summary="online"><?= $summary['online'] ?></p>
            </div>
        </article>
        <article class="stat-card stat-card--offline">
            <div class="stat-card__icon stat-card__icon--offline" aria-hidden="true"></div>
            <div>
                <p class="stat-card__label">Offline</p>
                <p class="stat-card__value" data-summary="offline"><?= $summary['offline'] ?></p>
            </div>
        </article>
        <article class="stat-card stat-card--neutral">
            <div class="stat-card__icon stat-card__icon--preview" aria-hidden="true"></div>
            <div>
                <p class="stat-card__label">Widok</p>
                <p class="stat-card__value"><?= $viewMode === 'preview' ? 'Podgląd' : 'Lista' ?></p>
            </div>
        </article>
    </section>

    <section class="control-panel">
        <div class="control-panel__row">
            <div class="panel-card">
                <div class="panel-card__header">
                    <p class="eyebrow">Tryb wyświetlania</p>
                    <span class="pill">Live</span>
                </div>
                <div class="pill-switch" role="group" aria-label="Tryb wyświetlania">
                    <button type="button" data-view-mode="list" class="<?= $viewMode === 'list' ? 'is-active' : '' ?>" aria-pressed="<?= $viewMode === 'list' ? 'true' : 'false' ?>">Lista</button>
                    <button type="button" data-view-mode="preview" class="<?= $viewMode === 'preview' ? 'is-active' : '' ?>" aria-pressed="<?= $viewMode === 'preview' ? 'true' : 'false' ?>">Podgląd</button>
                </div>
                <p class="panel-card__note">Przełącz pomiędzy kompaktowym widokiem listy a bogatym podglądem.</p>
            </div>
            <div class="panel-card">
                <div class="panel-card__header">
                    <p class="eyebrow">Filtry</p>
                    <span class="pill pill--soft">Status</span>
                </div>
                <div class="chip-group" role="group" aria-label="Filtr statusu">
                    <button type="button" class="chip is-active" data-filter="all">Wszystkie</button>
                    <button type="button" class="chip" data-filter="online">Online</button>
                    <button type="button" class="chip" data-filter="offline">Offline</button>
                </div>
                <p class="panel-card__note">Odfiltruj szum, aby szybko znaleźć właściwą maszynę.</p>
            </div>
            <div class="panel-card">
                <div class="panel-card__header">
                    <p class="eyebrow">Kategorie</p>
                    <span class="pill pill--soft">Sekcje</span>
                </div>
                <p class="panel-card__note">Grupuj i ukrywaj interfejsy, bramy oraz odwiedzane strony w uporządkowanych okienkach.</p>
                <div class="panel-card__actions">
                    <button type="button" class="btn btn--ghost" data-category-modal-open>Zarządzaj kategoriami</button>
                </div>
            </div>
        </div>
        <div class="panel-card panel-card--wide">
            <div class="panel-card__header">
                <p class="eyebrow">Wyszukiwarka</p>
                <span class="pill">Natychmiastowe filtrowanie</span>
            </div>
            <div class="control-panel__search">
                <label for="search" class="sr-only">Wyszukaj komputer</label>
                <input type="search" id="search" name="search" placeholder="Szukaj po nazwie, hoście, lokalizacji..." data-search-input />
            </div>
        </div>
        <div class="tool-grid">
            <article class="tool-card">
                <div class="tool-card__icon" aria-hidden="true"></div>
                <div>
                    <h3>Interfejsy i bramy</h3>
                    <p>Większe panele z pełną listą interfejsów i bram, zebrane w jednym miejscu.</p>
                </div>
            </article>
            <article class="tool-card">
                <div class="tool-card__icon tool-card__icon--history" aria-hidden="true"></div>
                <div>
                    <h3>Odwiedzane strony</h3>
                    <p>Historia przeglądania jest dostępna w osobnym okienku, aby nie zagracać pulpitu.</p>
                </div>
            </article>
            <article class="tool-card">
                <div class="tool-card__icon tool-card__icon--shield" aria-hidden="true"></div>
                <div>
                    <h3>Zablokowane adresy</h3>
                    <p>Lista blokad trzymana jest w oddzielnej sekcji, dzięki czemu łatwo ją przeglądać i edytować.</p>
                </div>
            </article>
        </div>
    </section>

    <section class="board">
        <div class="board__header">
            <div>
                <p class="eyebrow">Twoje urządzenia</p>
                <h3>Przejrzysta tablica komputerów</h3>
            </div>
            <div class="board__actions">
                <button type="button" class="btn btn--ghost" data-token-modal-open>Dodaj komputer</button>
                <button type="button" class="btn btn--primary" data-category-modal-open>Przypisz do kategorii</button>
            </div>
        </div>
        <div class="board__grid" data-grid>
            <?php if (!$computers): ?>
                <div class="empty-state" role="status">
                    <h2 class="empty-state__title">Brak zarejestrowanych komputerów</h2>
                    <p class="empty-state__description">
                        <?php if ($isAdmin): ?>
                            Zacznij od zainstalowania agenta na pierwszym urządzeniu, aby pojawiło się na liście.
                        <?php else: ?>
                            Nie dodano jeszcze żadnych komputerów. Zainstaluj agenta na swoim urządzeniu i dodaj token, aby uzyskać dostęp.
                        <?php endif; ?>
                    </p>
                    <div class="empty-state__actions">
                        <a class="btn btn--ghost" href="https://remoteaccesor.tomekf1846.pl/Download" target="_blank" rel="noopener">Pobierz agenta</a>
                        <button type="button" class="btn btn--primary" data-token-modal-open>Dodaj komputer</button>
                    </div>
                </div>
            <?php endif; ?>
            <?php foreach ($computerGroups as $group): ?>
                <?php
                $groupBodyId = remoteaccesor_group_body_id((string) ($group['key'] ?? ''));
                $groupClasses = 'computer-group' . ($group['expanded'] ? '' : ' computer-group--collapsed');
                ?>
                <section class="<?= htmlspecialchars($groupClasses, ENT_QUOTES) ?>" data-group data-group-key="<?= htmlspecialchars($group['key'], ENT_QUOTES) ?>" data-group-name="<?= htmlspecialchars($group['name'], ENT_QUOTES) ?>" data-group-expanded="<?= $group['expanded'] ? 'true' : 'false' ?>" data-group-sort="<?= (int) ($group['sort_order'] ?? 0) ?>"<?= $group['id'] !== null ? ' data-group-id="' . (int) $group['id'] . '"' : '' ?>>
                    <header class="computer-group__header" data-group-header>
                        <button type="button" class="computer-group__toggle" data-group-toggle aria-expanded="<?= $group['expanded'] ? 'true' : 'false' ?>" aria-controls="<?= htmlspecialchars($groupBodyId, ENT_QUOTES) ?>">
                            <span class="computer-group__label">
                                <span class="computer-group__chevron" aria-hidden="true"></span>
                                <span class="computer-group__title" data-group-title><?= htmlspecialchars($group['name']) ?></span>
                            </span>
                            <span class="computer-group__count" data-group-count><?= (int) $group['count'] ?></span>
                        </button>
                    </header>
                    <div class="computer-group__body" id="<?= htmlspecialchars($groupBodyId, ENT_QUOTES) ?>" data-group-body aria-hidden="<?= $group['expanded'] ? 'false' : 'true' ?>"<?= $group['expanded'] ? '' : ' hidden' ?>>
                        <div class="computer-group__cards" data-group-cards>
                            <?php foreach ($group['computers'] as $computer): ?>
                                <?php
                                $status = $computer['status_summary'];
                                $timezone = $computer['timezone'] ?? null;
                                $lastHeartbeatDt = $status['last_heartbeat'] ?? null;
                                $lastHeartbeat = format_datetime($lastHeartbeatDt, $timezone);
                                $lastHeartbeatDiff = diff_for_humans($lastHeartbeatDt);
                                $lastHeartbeatIso = $lastHeartbeatDt instanceof DateTimeImmutable
                                    ? $lastHeartbeatDt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)
                                    : null;
                                [$lat, $lng] = explode_loc($computer['loc'] ?? $computer['location'] ?? null);
                                $locationParts = array_filter([
                                    $computer['city'] ?? null,
                                    $computer['region'] ?? null,
                                    $computer['country'] ?? null,
                                ]);
                                $location = $locationParts ? implode(', ', $locationParts) : null;
                                $state = $status['state'];
                                $applicationId = (string) ($computer['application_id'] ?? '');
                                $baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer';
                                $customName = $computer['custom_display_name'] ?? null;
                                $displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;
                                $publicIp = isset($computer['public_ip']) ? trim((string) $computer['public_ip']) : null;
                                if ($publicIp === '' && isset($computer['ip_address'])) {
                                    $publicIp = trim((string) $computer['ip_address']);
                                }
                                if ($publicIp === '') {
                                    $publicIp = null;
                                }
                                $canAccessHome = (bool) ($computer['permissions']['home_access'] ?? true);
                                $categoryKey = $computer['category_key'] ?? $uncategorizedKey;
                                $categoryIdAttr = isset($computer['category_id']) && $computer['category_id'] !== null
                                    ? ' data-category-id="' . (int) $computer['category_id'] . '"'
                                    : '';
                                $detailsUrl = ($canAccessHome && $applicationId !== '')
                                    ? 'computer.php?application_id=' . rawurlencode($applicationId)
                                    : null;
                                $cardClasses = 'computer-card computer-card--' . $state;
                                if ($detailsUrl !== null) {
                                    $cardClasses .= ' computer-card--has-link';
                                }
                                $detailAttr = $detailsUrl !== null
                                    ? ' data-detail-url="' . htmlspecialchars($detailsUrl, ENT_QUOTES) . '"'
                                    : '';
                                ?>
                                <article class="<?= htmlspecialchars($cardClasses, ENT_QUOTES) ?>" data-status="<?= htmlspecialchars($state) ?>" data-app-id="<?= htmlspecialchars($applicationId) ?>" data-search="<?= htmlspecialchars($computer['search_index']) ?>" data-category-key="<?= htmlspecialchars($categoryKey, ENT_QUOTES) ?>"<?= $categoryIdAttr ?><?= $detailAttr ?>>
                                    <header class="computer-card__header">
                                        <div>
                                            <span class="status-dot status-dot--<?= htmlspecialchars($state) ?>" aria-hidden="true" data-status-dot></span>
                                            <h2 data-display-name><?= htmlspecialchars($displayName) ?></h2>
                                            <p class="computer-card__subtitle">ID: <?= htmlspecialchars($computer['application_id'] ?? 'brak') ?></p>
                                        </div>
                                        <span class="computer-card__hostname<?= empty($computer['hostname']) ? ' is-hidden' : '' ?>" data-hostname><?= !empty($computer['hostname']) ? htmlspecialchars($computer['hostname']) : '' ?></span>
                                    </header>
                                    <div class="computer-card__preview" data-preview hidden>
                                        <div class="computer-card__preview-player" data-preview-player>
                                            <video class="computer-card__preview-video" data-preview-video autoplay muted playsinline preload="metadata"></video>
                                            <div class="computer-card__preview-overlay" data-preview-overlay>
                                                <div class="computer-card__preview-icon" aria-hidden="true"></div>
                                                <p class="computer-card__preview-message" data-preview-message>Ładowanie podglądu…</p>
                                            </div>
                                        </div>
                                    </div>
                                    <dl class="computer-card__meta">
                                        <div>
                                            <dt>Status</dt>
                                            <dd data-status-label><?= htmlspecialchars($status['label']) ?></dd>
                                        </div>
                                        <div>
                                            <dt>Ostatni heartbeat</dt>
                                            <dd data-heartbeat>
                                                <span data-heartbeat-value class="<?= $lastHeartbeat ? '' : 'is-hidden' ?>"><?= $lastHeartbeat ? htmlspecialchars($lastHeartbeat) : '' ?></span>
                                                <span class="muted <?= ($lastHeartbeat && $lastHeartbeatDiff) ? '' : 'is-hidden' ?>" data-heartbeat-diff<?= $lastHeartbeatIso ? ' data-relative="' . htmlspecialchars($lastHeartbeatIso) . '" data-relative-prefix=" " data-relative-suffix=" temu"' : '' ?>><?= ($lastHeartbeat && $lastHeartbeatDiff) ? htmlspecialchars($lastHeartbeatDiff) . ' temu' : '' ?></span>
                                                <span class="muted <?= $lastHeartbeat ? 'is-hidden' : '' ?>" data-heartbeat-empty>brak danych</span>
                                            </dd>
                                        </div>
                                        <div>
                                            <dt>Lokalizacja</dt>
                                            <dd data-location>
                                                <span data-location-value class="<?= $location ? '' : 'is-hidden' ?>"><?= $location ? htmlspecialchars($location) : '' ?></span>
                                                <span class="muted <?= $location ? 'is-hidden' : '' ?>" data-location-empty>brak danych</span>
                                                <span class="muted<?= ($lat && $lng) ? '' : ' is-hidden' ?>" data-location-coords><?= ($lat && $lng) ? htmlspecialchars($lat) . ', ' . htmlspecialchars($lng) : '' ?></span>
                                            </dd>
                                        </div>
                                        <?php if ($publicIp): ?>
                                            <div>
                                                <dt>Publiczny IP</dt>
                                                <dd><?= htmlspecialchars($publicIp) ?></dd>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($computer['cpu_name'] ?? $computer['cpu'])): ?>
                                            <div>
                                                <dt>CPU</dt>
                                                <dd><?= htmlspecialchars($computer['cpu_name'] ?? $computer['cpu']) ?></dd>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($computer['gpu_name'] ?? $computer['gpu'])): ?>
                                            <div>
                                                <dt>GPU</dt>
                                                <dd><?= htmlspecialchars($computer['gpu_name'] ?? $computer['gpu']) ?></dd>
                                            </div>
                                        <?php endif; ?>
                                    </dl>
                                    <footer class="computer-card__footer">
                                        <?php if ($canAccessHome && $detailsUrl !== null): ?>
                                            <a class="btn" href="<?= htmlspecialchars($detailsUrl, ENT_QUOTES) ?>">Szczegóły</a>
                                        <?php else: ?>
                                            <span class="btn is-disabled" aria-disabled="true">Szczegóły</span>
                                        <?php endif; ?>

                                        <details class="btn-dropdown">
                                            <summary class="btn btn--ghost">Więcej opcji</summary>
                                            <div class="btn-dropdown__menu">
                                                <a class="btn btn--ghost" href="Komunikaty/?application_id=<?= rawurlencode($applicationId) ?>" target="_blank" rel="noopener">Komunikaty</a>
                                                <a class="btn btn--ghost" href="Terminal/?application_id=<?= rawurlencode($applicationId) ?>" target="_blank" rel="noopener">Terminal</a>
                                                <a class="btn btn--ghost" href="LogErrors/?application_id=<?= rawurlencode($applicationId) ?>" target="_blank" rel="noopener">Logi i Błędy</a>
                                                <a class="btn btn--ghost" href="Performance/?application_id=<?= rawurlencode($applicationId) ?>" target="_blank" rel="noopener">Obciążenie</a>
                                                <a class="btn btn--ghost" href="FileManager/?application_id=<?= rawurlencode($applicationId) ?>" target="_blank" rel="noopener">Menadżer plików</a>
                                                <a class="btn btn--ghost" href="Internet/?application_id=<?= rawurlencode($applicationId) ?>" target="_blank" rel="noopener">Internet</a>
                                            </div>
                                        </details>
                                    </footer>
                                </article>
                            <?php endforeach; ?>
                        </div>
                        <p class="computer-group__empty<?= $group['count'] > 0 ? ' is-hidden' : '' ?>" data-group-empty>Brak komputerów do wyświetlenia.</p>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    </section>
</main>
<div class="modal" data-token-modal hidden>
    <div class="modal__overlay" data-token-modal-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="token-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-token-modal-close></button>
        <header class="modal__header">
            <h2 id="token-modal-title">Dodaj komputer</h2>
            <p>Wklej token wygenerowany przez agenta, aby dodać komputer do swojego konta.</p>
        </header>
        <section class="modal__body">
            <form class="modal__form modal__form--token" data-token-manager data-token-form novalidate>
                <div class="modal__section modal__section--token">
                    <label for="token-input">Token komputera</label>
                    <input
                        type="text"
                        id="token-input"
                        name="token"
                        placeholder="np. RA-XXXX-XXXX-XXXX"
                        autocomplete="off"
                        required
                        data-token-input
                        class="modal__input modal__input--token"
                    />
                    <p class="modal__hint modal__hint--token">Token znajdziesz w aplikacji agenta na urządzeniu, które chcesz dodać.</p>
                </div>
                <p class="modal__feedback is-hidden" data-token-status aria-live="polite"></p>
                <div class="modal__actions">
                    <button type="submit" class="btn btn--primary" data-token-submit>Dodaj komputer</button>
                    <button type="button" class="btn btn--ghost" data-token-modal-close>Anuluj</button>
                </div>
            </form>
        </section>
    </div>
</div>
<div class="modal" data-category-modal hidden>
    <div class="modal__overlay" data-category-modal-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="category-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-category-modal-close></button>
        <header class="modal__header">
            <h2 id="category-modal-title">Kategorie komputerów</h2>
            <p>Zarządzaj kategoriami i przypisaniami komputerów do sekcji.</p>
        </header>
        <section class="modal__body" data-category-manager>
            <form class="category-create" data-category-create>
                <label for="category-create-name" class="sr-only">Nazwa kategorii</label>
                <input type="text" id="category-create-name" name="name" placeholder="Nowa kategoria" autocomplete="off" maxlength="180" data-category-create-name />
                <button type="submit" class="btn btn--primary btn--small" data-category-create-submit>Dodaj</button>
            </form>
            <div class="category-sections">
                <section class="category-section">
                    <h3>Kategorie</h3>
                    <div class="category-list" data-category-list></div>
                </section>
                <section class="category-section">
                    <h3>Przypisania komputerów</h3>
                    <div class="category-assignments" data-category-assignments></div>
                </section>
            </div>
            <div class="category-status" data-category-status aria-live="polite"></div>
        </section>
    </div>
</div>
<footer class="footer">
    <small>&copy; <?= date('Y') ?> RemoteAccesor. Wszelkie prawa zastrzeżone.</small>
</footer>
</body>
</html>

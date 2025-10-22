<?php
declare(strict_types=1);
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/lib/computers.php';
require_once __DIR__ . '/lib/utils.php';

$errorBackUrl = remoteaccesor_url();
$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];
$csrfToken = auth_generate_csrf();
$pdo = null;
$computers = [];
$summary = [
    'total' => 0,
    'online' => 0,
    'offline' => 0,
    'unknown' => 0,
];
$onlineUsers = [];
$onlineAdmins = [];
$onlineWindow = new DateInterval('PT10M');
$nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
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
    try {
        $sql = <<<SQL
            SELECT
                a.id,
                a.user_id,
                a.nickname,
                a.is_admin,
                a.is_blocked,
                MAX(s.last_seen_at) AS last_seen_at,
                MAX(s.created_at) AS last_login_at
            FROM accounts a
            JOIN account_sessions s ON s.account_id = a.id AND s.is_active = 1
            GROUP BY a.id, a.user_id, a.nickname, a.is_admin, a.is_blocked
            ORDER BY (last_seen_at IS NULL), last_seen_at DESC, a.nickname ASC
        SQL;
        $stmt = $pdo->query($sql);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($row['is_blocked'])) {
                continue;
            }
            $lastSeenRaw = $row['last_seen_at'] ?? ($row['last_login_at'] ?? null);
            $lastSeen = parse_datetime($lastSeenRaw);
            if (!$lastSeen) {
                continue;
            }
            if ($lastSeen->add($onlineWindow) <= $nowUtc) {
                continue;
            }
            $userId = trim((string) ($row['user_id'] ?? ''));
            if ($userId === '') {
                $userId = (string) ($row['id'] ?? '');
            }
            if ($userId === '') {
                continue;
            }
            $displayName = trim((string) ($row['nickname'] ?? ''));
            if ($displayName === '') {
                $displayName = 'ID ' . $userId;
            }
            $entry = [
                'id' => (int) ($row['id'] ?? 0),
                'user_id' => $userId,
                'display_name' => $displayName,
                'last_seen_label' => format_datetime($lastSeen),
                'last_seen_relative' => diff_for_humans($lastSeen, $nowUtc),
                'profile_url' => 'https://remoteaccesor.tomekf1846.pl/Profil/user.php?userid=' . rawurlencode($userId),
                'last_seen_ts' => $lastSeen->getTimestamp(),
            ];
            if (!empty($row['is_admin'])) {
                $onlineAdmins[] = $entry;
            } else {
                $onlineUsers[] = $entry;
            }
        }
        $sortOnline = static function (array $a, array $b): int {
            return $b['last_seen_ts'] <=> $a['last_seen_ts'];
        };
        usort($onlineUsers, $sortOnline);
        usort($onlineAdmins, $sortOnline);
    } catch (Throwable $exception) {
        /* Ignore online list errors. */
        $onlineUsers = [];
        $onlineAdmins = [];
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
    <script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>"></script>
</head>
<body class="layout" data-refresh-url="API/inventory.php" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" data-add-token-url="API/auth/add_token.php" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
<?php remoteaccesor_render_block_notice(); ?>
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image">
            <img src="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="RemoteAccesor" loading="lazy" />
        </div>
        <div>
            <h1>RemoteAccesor</h1>
            <p>Centrum dowodzenia flotą komputerów</p>
        </div>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Godzina i Data: <strong data-live-clock><?= $now->format('d.m.Y H:i:s') ?></strong></span>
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
                    <a href="<?= htmlspecialchars(remoteaccesor_url('Admin/index.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Panel admina</a>
                <?php endif; ?>
                <a href="<?= htmlspecialchars(remoteaccesor_url('profile.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Mój profil</a>
                <a href="<?= htmlspecialchars(remoteaccesor_url('profile.php#security'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zabezpieczenia</a>
                <?php if ($isAdmin): ?>
                    <a href="<?= htmlspecialchars(remoteaccesor_url('profile.php#computers'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Dodawanie Komputera</a>
                <?php else: ?>
                    <button type="button" class="topbar__dropdown-item" data-token-modal-open>Dodawanie Komputera</button>
                <?php endif; ?>
                <a href="<?= htmlspecialchars(remoteaccesor_url('logout.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Wyloguj się</a>
            </div>
        </div>
    </div>
</header>
<main class="container">
    <section class="summary">
        <article class="summary__card">
            <span class="summary__label">Wszystkie</span>
            <span class="summary__value" data-summary="total"><?= $summary['total'] ?></span>
        </article>
        <article class="summary__card summary__card--online">
            <span class="summary__label">Online</span>
            <span class="summary__value" data-summary="online"><?= $summary['online'] ?></span>
        </article>
        <article class="summary__card summary__card--offline">
            <span class="summary__label">Offline</span>
            <span class="summary__value" data-summary="offline"><?= $summary['offline'] ?></span>
        </article>
        <article class="summary__card summary__card--unknown">
            <span class="summary__label">Brak danych</span>
            <span class="summary__value" data-summary="unknown"><?= $summary['unknown'] ?></span>
        </article>
    </section>

    <section class="online">
        <article class="online-card">
            <header class="online-card__header">
                <div>
                    <h2 class="online-card__title">Użytkownicy online</h2>
                    <p class="online-card__subtitle">Ostatnie aktywności w ciągu 10 minut</p>
                </div>
                <span class="online-card__badge" aria-label="Liczba użytkowników online"><?= count($onlineUsers) ?></span>
            </header>
            <?php if ($onlineUsers): ?>
                <ul class="online-card__list">
                    <?php foreach ($onlineUsers as $user): ?>
                        <li class="online-card__item">
                            <div class="online-card__details">
                                <span class="online-card__name"><?= htmlspecialchars($user['display_name'], ENT_QUOTES) ?></span>
                                <?php
                                    $relative = $user['last_seen_relative'] ?? '';
                                    $label = $user['last_seen_label'] ?? '';
                                ?>
                                <?php if ($relative !== '' || $label !== ''): ?>
                                    <span class="online-card__meta">
                                        Ostatnio widziany<?php if ($relative !== ''): ?> <?= htmlspecialchars($relative, ENT_QUOTES) ?> temu<?php endif; ?>
                                        <?php if ($label !== ''): ?>
                                            <span class="online-card__meta-time">(<?= htmlspecialchars($label, ENT_QUOTES) ?>)</span>
                                        <?php endif; ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <a class="btn btn--ghost" href="<?= htmlspecialchars($user['profile_url'], ENT_QUOTES) ?>">
                                Profil
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="online-card__empty">Brak aktywnych użytkowników.</p>
            <?php endif; ?>
        </article>

        <article class="online-card">
            <header class="online-card__header">
                <div>
                    <h2 class="online-card__title">Administratorzy online</h2>
                    <p class="online-card__subtitle">Ostatnie aktywności w ciągu 10 minut</p>
                </div>
                <span class="online-card__badge" aria-label="Liczba administratorów online"><?= count($onlineAdmins) ?></span>
            </header>
            <?php if ($onlineAdmins): ?>
                <ul class="online-card__list">
                    <?php foreach ($onlineAdmins as $admin): ?>
                        <li class="online-card__item">
                            <div class="online-card__details">
                                <span class="online-card__name"><?= htmlspecialchars($admin['display_name'], ENT_QUOTES) ?></span>
                                <?php
                                    $relative = $admin['last_seen_relative'] ?? '';
                                    $label = $admin['last_seen_label'] ?? '';
                                ?>
                                <?php if ($relative !== '' || $label !== ''): ?>
                                    <span class="online-card__meta">
                                        Ostatnio widziany<?php if ($relative !== ''): ?> <?= htmlspecialchars($relative, ENT_QUOTES) ?> temu<?php endif; ?>
                                        <?php if ($label !== ''): ?>
                                            <span class="online-card__meta-time">(<?= htmlspecialchars($label, ENT_QUOTES) ?>)</span>
                                        <?php endif; ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <a class="btn btn--ghost" href="<?= htmlspecialchars($admin['profile_url'], ENT_QUOTES) ?>">
                                Profil
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="online-card__empty">Brak aktywnych administratorów.</p>
            <?php endif; ?>
        </article>
    </section>

    <section class="board">
        <div class="board__controls">
            <div class="board__search">
                <label for="search" class="sr-only">Wyszukaj komputer</label>
                <input type="search" id="search" name="search" placeholder="Szukaj po nazwie, hoście, lokalizacji..." data-search-input />
            </div>
            <div class="board__filters" role="group" aria-label="Filtr statusu">
                <button type="button" class="is-active" data-filter="all">Wszystkie</button>
                <button type="button" data-filter="online">Online</button>
                <button type="button" data-filter="offline">Offline</button>
                <button type="button" data-filter="unknown">Brak danych</button>
            </div>
            <?php if (!$isAdmin): ?>
                <button type="button" class="btn btn--primary board__add-computer" data-token-modal-open>Dodaj komputer</button>
            <?php endif; ?>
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
                        <?php if (!$isAdmin): ?>
                            <button type="button" class="btn btn--primary" data-token-modal-open>Dodaj pierwszy komputer</button>
                        <?php endif; ?>
                        <a class="btn btn--ghost" href="https://remoteaccesor.tomekf1846.pl/Download" target="_blank" rel="noopener">Pobierz agenta</a>
                    </div>
                </div>
            <?php endif; ?>
            <?php foreach ($computers as $computer): ?>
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
                $baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer';
                $customName = $computer['custom_display_name'] ?? null;
                $displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;
                $canAccessHome = (bool) ($computer['permissions']['home_access'] ?? true);
                ?>
                <article class="computer-card computer-card--<?= htmlspecialchars($state) ?>" data-status="<?= htmlspecialchars($state) ?>" data-app-id="<?= htmlspecialchars($computer['application_id']) ?>" data-search="<?= htmlspecialchars($computer['search_index']) ?>">
                    <header class="computer-card__header">
                        <div>
                            <span class="status-dot status-dot--<?= htmlspecialchars($state) ?>" aria-hidden="true" data-status-dot></span>
                            <h2 data-display-name><?= htmlspecialchars($displayName) ?></h2>
                            <p class="computer-card__subtitle">ID: <?= htmlspecialchars($computer['application_id'] ?? 'brak') ?></p>
                        </div>
                        <span class="computer-card__hostname<?= empty($computer['hostname']) ? ' is-hidden' : '' ?>" data-hostname><?= !empty($computer['hostname']) ? htmlspecialchars($computer['hostname']) : '' ?></span>
                    </header>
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
                        <?php if ($canAccessHome): ?>
                            <a class="btn" href="computer.php?application_id=<?= urlencode($computer['application_id']) ?>">Szczegóły</a>
                        <?php else: ?>
                            <span class="btn is-disabled" aria-disabled="true">Szczegóły</span>
                        <?php endif; ?>
                        <a class="btn btn--ghost" href="Komunikaty/?application_id=<?= urlencode($computer['application_id']) ?>" target="_blank" rel="noopener">Komunikaty</a>
                    </footer>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
</main>
<?php if (!$isAdmin): ?>
    <div class="modal" data-token-modal hidden>
        <div class="modal__overlay" data-token-modal-close></div>
        <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="token-modal-title">
            <button type="button" class="modal__close" aria-label="Zamknij" data-token-modal-close></button>
            <header class="modal__header">
                <h2 id="token-modal-title">Rejestracja komputera</h2>
                <p>Wprowadź token wygenerowany przez aplikację agenta, aby przypisać komputer do swojego konta.</p>
            </header>
            <section class="modal__body" data-token-manager>
                <form class="token-form" data-token-form>
                    <label for="token-input" class="sr-only">Token komputera</label>
                    <div class="token-form__group">
                        <input type="text" id="token-input" name="token" placeholder="Wprowadź token" autocomplete="off" data-token-input maxlength="128" />
                        <button type="submit" class="btn btn--primary" data-token-submit>Dodaj</button>
                    </div>
                    <p class="token-form__hint">Token otrzymasz z aplikacji agenta zdalnego.</p>
                </form>
                <div class="token-form__status is-hidden" data-token-status></div>
            </section>
        </div>
    </div>
<?php endif; ?>
<footer class="footer">
    <small>&copy; <?= date('Y') ?> RemoteAccesor. Wszelkie prawa zastrzeżone.</small>
</footer>
</body>
</html>

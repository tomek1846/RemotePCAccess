<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/layout.php';

$currentUser = auth_require_admin();

$pdo = null;
$computers = [];
$computerSummary = [
    'total' => 0,
    'online' => 0,
    'offline' => 0,
    'unknown' => 0,
    'suspended' => 0,
];
$lockdownCount = 0;
$visibleCount = 0;
$hardwareCpu = [];
$hardwareOs = [];
$hardwareVersions = [];
$totalRamMb = 0;
$ramSamples = 0;
$monitorTotal = 0;
$monitorSamples = 0;
$accountStats = [
    'total' => 0,
    'admins' => 0,
    'blocked' => 0,
    'two_factor_enabled' => 0,
];
$sessionStats = [
    'total' => 0,
    'active' => 0,
];
$adminRows = [];
$auditEntries = admin_recent_audit_entries(6);
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$activeWindow = new DateInterval('PT10M');
$onlineAdmins = [];
$onlineUsers = [];

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    remoteaccessor_render_error(
        'Błąd bazy danych',
        'Nie udało się połączyć z bazą danych panelu administratora.',
        500,
        $exception,
        null,
        null,
        remoteaccessor_url('Admin/index.php')
    );
}

if ($pdo) {
    try {
        $computers = fetch_computers($pdo);
        $computerSummary = summarize_statuses($computers);
        foreach ($computers as $computer) {
            if (!empty($computer['permissions']['global_lockdown'])) {
                $lockdownCount++;
            }
            if (!empty($computer['permissions']['is_visible'])) {
                $visibleCount++;
            }
            $cpuModel = trim((string) ($computer['cpu_model'] ?? ''));
            if ($cpuModel !== '') {
                $hardwareCpu[$cpuModel] = ($hardwareCpu[$cpuModel] ?? 0) + 1;
            }
            $osName = trim((string) ($computer['os_name'] ?? ''));
            $osVersion = trim((string) ($computer['os_version'] ?? ''));
            $osKey = $osName;
            if ($osVersion !== '') {
                $osKey = $osKey !== '' ? $osKey . ' ' . $osVersion : $osVersion;
            }
            if ($osKey !== '') {
                $hardwareOs[$osKey] = ($hardwareOs[$osKey] ?? 0) + 1;
            }
            $agentVersion = trim((string) ($computer['agent_version'] ?? ''));
            if ($agentVersion !== '') {
                $hardwareVersions[$agentVersion] = ($hardwareVersions[$agentVersion] ?? 0) + 1;
            }
            $ramMb = (int) ($computer['ram_mb'] ?? 0);
            if ($ramMb > 0) {
                $totalRamMb += $ramMb;
                $ramSamples++;
            }
            $monitors = (int) ($computer['monitor_count'] ?? 0);
            if ($monitors > 0) {
                $monitorTotal += $monitors;
                $monitorSamples++;
            }
        }
    } catch (Throwable $exception) {
        remoteaccessor_render_error(
            'Błąd bazy danych',
            'Nie udało się pobrać listy komputerów.',
            500,
            $exception,
            null,
            null,
            remoteaccessor_url('Admin/index.php')
        );
    }

    try {
        $stmt = $pdo->query('SELECT COUNT(*) AS total,
            SUM(CASE WHEN is_admin = 1 THEN 1 ELSE 0 END) AS admins,
            SUM(CASE WHEN is_blocked = 1 THEN 1 ELSE 0 END) AS blocked,
            SUM(CASE WHEN two_factor_enabled = 1 THEN 1 ELSE 0 END) AS two_factor_enabled
            FROM accounts');
        if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $accountStats['total'] = (int) ($row['total'] ?? 0);
            $accountStats['admins'] = (int) ($row['admins'] ?? 0);
            $accountStats['blocked'] = (int) ($row['blocked'] ?? 0);
            $accountStats['two_factor_enabled'] = (int) ($row['two_factor_enabled'] ?? 0);
        }
    } catch (Throwable $exception) {
        /* Ignore stats errors. */
    }

    try {
        $stmt = $pdo->query('SELECT COUNT(*) AS total,
            SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active
            FROM account_sessions');
        if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $sessionStats['total'] = (int) ($row['total'] ?? 0);
            $sessionStats['active'] = (int) ($row['active'] ?? 0);
        }
    } catch (Throwable $exception) {
        /* Ignore session stats errors. */
    }

    try {
        $sql = <<<SQL
            SELECT
                a.id,
                a.user_id,
                a.nickname,
                a.email,
                a.created_at,
                a.updated_at,
                a.FristloginIP,
                a.LastloginIP,
                a.two_factor_enabled,
                a.is_blocked,
                a.blocked_until,
                MAX(s.last_seen_at) AS last_seen_at,
                MAX(s.created_at) AS last_login_at,
                MAX(s.ip_address) AS session_last_ip,
                SUM(CASE WHEN s.is_active = 1 THEN 1 ELSE 0 END) AS active_sessions
            FROM accounts a
            LEFT JOIN account_sessions s ON s.account_id = a.id
            WHERE a.is_admin = 1
            GROUP BY a.id, a.user_id, a.nickname, a.email, a.created_at, a.updated_at, a.FristloginIP, a.LastloginIP, a.two_factor_enabled, a.is_blocked, a.blocked_until
            ORDER BY (last_seen_at IS NULL), last_seen_at DESC, a.nickname ASC
        SQL;
        $stmt = $pdo->query($sql);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $lastSeen = $row['last_seen_at'] ?? ($row['last_login_at'] ?? null);
            $row['last_seen_at'] = parse_datetime($lastSeen);
            $row['last_login_at'] = parse_datetime($row['last_login_at'] ?? null);
            $row['created_at'] = parse_datetime($row['created_at'] ?? null);
            $row['session_last_ip'] = $row['session_last_ip'] ?? null;
            $row['active_sessions'] = (int) ($row['active_sessions'] ?? 0);
            $row['two_factor_enabled'] = !empty($row['two_factor_enabled']);
            $row['is_blocked'] = !empty($row['is_blocked']);
            $row['blocked_until'] = parse_datetime($row['blocked_until'] ?? null);
            $adminRows[] = $row;
        }
    } catch (Throwable $exception) {
        /* Ignore admin list errors. */
    }

    try {
        $onlineThreshold = $now->sub($activeWindow);
        $stmt = $pdo->prepare('SELECT
                a.id,
                a.user_id,
                a.nickname,
                a.email,
                a.is_admin,
                MAX(s.last_seen_at) AS last_seen_at,
                SUM(CASE WHEN s.is_active = 1 THEN 1 ELSE 0 END) AS active_sessions
            FROM account_sessions s
            JOIN accounts a ON a.id = s.account_id
            WHERE s.is_active = 1
                AND s.last_seen_at IS NOT NULL
                AND s.last_seen_at >= :threshold
            GROUP BY a.id, a.user_id, a.nickname, a.email, a.is_admin
            ORDER BY last_seen_at DESC, a.nickname ASC');
        $stmt->execute([
            ':threshold' => $onlineThreshold->format('Y-m-d H:i:s'),
        ]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $row['last_seen_at'] = parse_datetime($row['last_seen_at'] ?? null);
            $row['active_sessions'] = (int) ($row['active_sessions'] ?? 0);
            $row['is_admin'] = !empty($row['is_admin']);
            $row['profile_url'] = admin_external_profile_url($row['user_id'] ?? null);

            if ($row['is_admin']) {
                $onlineAdmins[] = $row;
            } else {
                $onlineUsers[] = $row;
            }
        }
    } catch (Throwable $exception) {
        /* Ignore online activity errors. */
    }
}

function admin_dashboard_top(array $counts, int $limit = 3): array
{
    $filtered = array_filter($counts, static fn ($value) => (int) $value > 0);
    if (!$filtered) {
        return [];
    }
    arsort($filtered);

    return array_slice($filtered, 0, $limit, true);
}

function admin_dashboard_percent(int $value, int $total): ?float
{
    if ($total <= 0) {
        return null;
    }

    return ($value / $total) * 100;
}

function admin_external_profile_url($userId): ?string
{
    if ($userId === null) {
        return null;
    }

    if (is_resource($userId)) {
        $userId = stream_get_contents($userId);
    }

    $userId = trim((string) $userId);
    if ($userId === '') {
        return null;
    }

    return 'https://remoteaccessor.tomekf1846.pl/Profile/user.php?userid=' . rawurlencode($userId);
}

function admin_dashboard_chart(array $data, int $total): array
{
    $chart = [];
    foreach ($data as $label => $count) {
        $count = (int) $count;
        $chart[] = [
            'label' => $label,
            'count' => $count,
            'percent' => admin_dashboard_percent($count, $total),
        ];
    }

    return $chart;
}

$avgRamMb = $ramSamples > 0 ? ($totalRamMb / $ramSamples) : null;
$avgMonitors = $monitorSamples > 0 ? ($monitorTotal / $monitorSamples) : null;
$activeAdminCount = 0;

foreach ($adminRows as &$adminRow) {
    $lastSeen = $adminRow['last_seen_at'];
    $status = 'offline';
    if ($lastSeen instanceof DateTimeImmutable) {
        $threshold = $lastSeen->add($activeWindow);
        if ($threshold > $now) {
            $status = 'online';
            $activeAdminCount++;
        }
    }
    if ($adminRow['is_blocked']) {
        $status = 'blocked';
    }
    $adminRow['status'] = $status;
    $adminRow['profile_url'] = admin_external_profile_url($adminRow['user_id'] ?? null);
}
unset($adminRow);

$hardwareTopCpu = admin_dashboard_top($hardwareCpu, 3);
$hardwareTopOs = admin_dashboard_top($hardwareOs, 3);
$hardwareTopVersions = admin_dashboard_top($hardwareVersions, 3);

$totalComputers = (int) ($computerSummary['total'] ?? 0);
$visiblePercent = admin_dashboard_percent($visibleCount, $totalComputers);
$lockdownPercent = admin_dashboard_percent($lockdownCount, $totalComputers);
$twoFactorPercent = admin_dashboard_percent((int) $accountStats['two_factor_enabled'], (int) $accountStats['total']);
$blockedPercent = admin_dashboard_percent((int) $accountStats['blocked'], (int) $accountStats['total']);
$adminPercent = admin_dashboard_percent((int) $accountStats['admins'], (int) $accountStats['total']);
$sessionActivePercent = admin_dashboard_percent((int) $sessionStats['active'], (int) $sessionStats['total']);
$avgRamGb = $avgRamMb ? $avgRamMb / 1024 : null;

$statusBreakdown = [
    [
        'id' => 'online',
        'label' => 'Online',
        'count' => (int) ($computerSummary['online'] ?? 0),
        'description' => 'Agenci aktywni i raportujący',
    ],
    [
        'id' => 'offline',
        'label' => 'Offline',
        'count' => (int) ($computerSummary['offline'] ?? 0),
        'description' => 'Brak połączenia z serwerem',
    ],
    [
        'id' => 'unknown',
        'label' => 'Brak danych',
        'count' => (int) ($computerSummary['unknown'] ?? 0),
        'description' => 'Agent nie raportował statusu',
    ],
    [
        'id' => 'suspended',
        'label' => 'Zawieszone',
        'count' => (int) ($computerSummary['suspended'] ?? 0),
        'description' => 'Agenci w trybie serwisowym',
    ],
];

foreach ($statusBreakdown as &$statusRow) {
    $statusRow['percent'] = admin_dashboard_percent($statusRow['count'], $totalComputers);
}
unset($statusRow);

$agentHealthIndicators = [
    [
        'label' => 'Łącznie urządzeń',
        'value' => $totalComputers,
        'hint' => $visiblePercent !== null
            ? sprintf('Widocznych w panelu: %d (%s)', $visibleCount, number_format($visiblePercent, 1, ',', ' ') . '%')
            : sprintf('Widocznych w panelu: %d', $visibleCount),
    ],
    [
        'label' => 'Tryb lockdown',
        'value' => $lockdownCount,
        'hint' => $lockdownPercent !== null
            ? sprintf('Ograniczony dostęp: %s floty', number_format($lockdownPercent, 1, ',', ' ') . '%')
            : 'Ograniczony dostęp wymagający uwagi',
        'accent' => $lockdownCount > 0 ? 'warning' : null,
    ],
    [
        'label' => 'Średnia pamięć RAM',
        'value' => $avgRamGb ? number_format($avgRamGb, 1) . ' GB' : 'brak danych',
        'hint' => $avgRamGb ? sprintf('Na podstawie %d agentów', $ramSamples) : 'Brak próbek raportujących RAM',
    ],
    [
        'label' => 'Średnia liczba monitorów',
        'value' => $avgMonitors ? number_format($avgMonitors, 1) : 'brak danych',
        'hint' => $avgMonitors ? sprintf('Na podstawie %d agentów', $monitorSamples) : 'Brak danych o monitorach',
    ],
];

$accountIndicators = [
    [
        'label' => 'Łącznie kont',
        'value' => (int) $accountStats['total'],
        'hint' => $adminPercent !== null
            ? sprintf('Administratorzy: %d (%s)', $accountStats['admins'], number_format($adminPercent, 1, ',', ' ') . '%')
            : sprintf('Administratorzy: %d', $accountStats['admins']),
    ],
    [
        'label' => 'Konta z 2FA',
        'value' => (int) $accountStats['two_factor_enabled'],
        'hint' => $twoFactorPercent !== null
            ? sprintf('Zabezpieczonych kont: %s', number_format($twoFactorPercent, 1, ',', ' ') . '%')
            : 'Brak danych o 2FA',
        'accent' => 'positive',
    ],
    [
        'label' => 'Zablokowane konta',
        'value' => (int) $accountStats['blocked'],
        'hint' => $blockedPercent !== null
            ? sprintf('Udział w bazie: %s', number_format($blockedPercent, 1, ',', ' ') . '%')
            : 'Monitoruj blokady i odwołania',
        'accent' => $accountStats['blocked'] > 0 ? 'warning' : null,
    ],
    [
        'label' => 'Aktywne sesje',
        'value' => (int) $sessionStats['active'],
        'hint' => $sessionActivePercent !== null
            ? sprintf('Łącznie sesji: %d (%s aktywnych)', $sessionStats['total'], number_format($sessionActivePercent, 1, ',', ' ') . '%')
            : sprintf('Łącznie sesji: %d', $sessionStats['total']),
    ],
];

$adminTotal = count($adminRows);
$adminOnlinePercent = admin_dashboard_percent($activeAdminCount, $adminTotal);

$hardwareChartCpu = admin_dashboard_chart($hardwareTopCpu, $totalComputers);
$hardwareChartOs = admin_dashboard_chart($hardwareTopOs, $totalComputers);
$hardwareChartVersions = admin_dashboard_chart($hardwareTopVersions, $totalComputers);

$quickActions = [
    [
        'label' => 'Zarządzanie użytkownikami',
        'description' => 'Wyszukaj konta, edytuj dane i blokuj dostęp.',
        'href' => remoteaccessor_url('Admin/users.php'),
    ],
    [
        'label' => 'Zarządzanie agentami',
        'description' => 'Kontroluj uprawnienia komputerów i tryby blokady.',
        'href' => remoteaccessor_url('Admin/agents.php'),
    ],
    [
        'label' => 'Terminal zdalny',
        'description' => 'Przeglądaj i wysyłaj polecenia do agentów.',
        'href' => remoteaccessor_url('Terminal/index.php'),
    ],
    [
        'label' => 'Menedżer plików',
        'description' => 'Zdalnie zarządzaj plikami i katalogami.',
        'href' => remoteaccessor_url('FileManager/index.php'),
    ],
    [
        'label' => 'Komunikaty',
        'description' => 'Informuj użytkowników o planowanych działaniach.',
        'href' => remoteaccessor_url('Komunikaty/index.php'),
    ],
    [
        'label' => 'Panel logów błędów',
        'description' => 'Szybko reaguj na komunikaty o błędach systemu.',
        'href' => remoteaccessor_url('LogErrors/index.php'),
    ],
];

$supportModules = [
    [
        'title' => 'Monitorowanie logów',
        'content' => 'Sprawdź szczegółowe logi serwera i eksportuj wpisy do analizy.',
        'href' => remoteaccessor_url('LogErrors/index.php'),
        'link_label' => 'Przejdź do logów',
    ],
    [
        'title' => 'Guard API',
        'content' => 'Konfiguruj limity i zabezpieczenia zewnętrznych integracji.',
        'href' => remoteaccessor_url('api_guard.php'),
        'link_label' => 'Otwórz Guard API',
    ],
    [
        'title' => 'Profil użytkownika',
        'content' => 'Sprawdź ustawienia i bezpieczeństwo swojego konta.',
        'href' => remoteaccessor_url('Profile/profile.php'),
        'link_label' => 'Mój profil',
    ],
];

admin_page_start(
    'Panel administratora – Strona główna',
    $currentUser,
    'dashboard',
    [
        'page_id' => 'admin-dashboard',
    ]
);

$windowCounter = 0;
?>
<section class="dashboard-hero">
    <div>
        <h1>Witaj, <?= htmlspecialchars($currentUser['nickname'] ?? $currentUser['user_id'] ?? 'Administrator') ?>!</h1>
        <p>System zarządza obecnie <?= (int) $computerSummary['total'] ?> urządzeniami i <?= (int) $accountStats['total'] ?> kontami użytkowników.</p>
    </div>
    <dl class="dashboard-hero__meta">
        <div>
            <dt>Aktywni administratorzy</dt>
            <dd><?= $activeAdminCount ?></dd>
        </div>
        <div>
            <dt>Użytkownicy online</dt>
            <dd><?= count($onlineUsers) ?></dd>
        </div>
        <div>
            <dt>Agenci online</dt>
            <dd><?= (int) ($computerSummary['online'] ?? 0) ?></dd>
        </div>
        <div>
            <dt>Aktywne sesje</dt>
            <dd><?= (int) $sessionStats['active'] ?></dd>
        </div>
    </dl>
</section>
<section class="dashboard-windows">
    <?php $windowId = 'dashboard-window-' . (++$windowCounter); ?>
    <article class="dashboard-window" data-window>
        <header class="dashboard-window__header">
            <div>
                <h2 class="dashboard-window__title">Aktywność użytkowników</h2>
                <p class="dashboard-window__subtitle">Monitoruj kto jest aktualnie zalogowany i przejdź bezpośrednio do profilu.</p>
            </div>
            <button type="button" class="dashboard-window__toggle" data-window-toggle data-window-label-open="Zwiń" data-window-label-closed="Pokaż" aria-expanded="true" aria-controls="<?= htmlspecialchars($windowId) ?>">
                <span class="dashboard-window__toggle-text">Zwiń</span>
                <span class="dashboard-window__chevron" aria-hidden="true"></span>
            </button>
        </header>
        <div class="dashboard-window__body" data-window-body id="<?= htmlspecialchars($windowId) ?>">
            <div class="dashboard-window__grid dashboard-window__grid--support">
                <section class="dashboard-window__section">
                    <h3 class="dashboard-window__section-title">Użytkownicy online (<?= count($onlineUsers) ?>)</h3>
                    <?php if (!$onlineUsers): ?>
                        <p class="dashboard-window__empty">Brak użytkowników online w tym momencie.</p>
                    <?php else: ?>
                        <div class="dashboard-window__table-wrapper">
                            <table class="dashboard-table dashboard-table--compact">
                                <thead>
                                    <tr>
                                        <th>Użytkownik</th>
                                        <th>Ostatnia aktywność</th>
                                        <th>Aktywne sesje</th>
                                        <th>Profil</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($onlineUsers as $user): ?>
                                        <?php
                                        $lastSeen = $user['last_seen_at'] instanceof DateTimeImmutable ? $user['last_seen_at'] : null;
                                        $lastSeenDisplay = $lastSeen ? format_datetime($lastSeen, null, 'd.m.Y H:i') : 'brak danych';
                                        $lastSeenRelative = $lastSeen ? diff_for_humans($lastSeen, $now) : null;
                                        $profileUrl = $user['profile_url'] ?? null;
                                        ?>
                                        <tr>
                                            <td>
                                                <strong><?= htmlspecialchars(admin_format_account_label($user)) ?></strong>
                                                <?php if (!empty($user['email'])): ?>
                                                    <div class="dashboard-table__muted"><?= htmlspecialchars($user['email']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div><?= htmlspecialchars($lastSeenDisplay) ?></div>
                                                <?php if ($lastSeenRelative): ?>
                                                    <div class="dashboard-table__muted"><?= htmlspecialchars($lastSeenRelative) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= (int) ($user['active_sessions'] ?? 0) ?></td>
                                            <td>
                                                <?php if ($profileUrl): ?>
                                                    <a class="btn btn--ghost btn--small" href="<?= htmlspecialchars($profileUrl, ENT_QUOTES) ?>">Profil</a>
                                                <?php else: ?>
                                                    <span class="dashboard-table__muted">Brak ID</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
                <section class="dashboard-window__section">
                    <h3 class="dashboard-window__section-title">Administratorzy online (<?= count($onlineAdmins) ?>)</h3>
                    <?php if (!$onlineAdmins): ?>
                        <p class="dashboard-window__empty">Brak administratorów online w tym momencie.</p>
                    <?php else: ?>
                        <div class="dashboard-window__table-wrapper">
                            <table class="dashboard-table dashboard-table--compact">
                                <thead>
                                    <tr>
                                        <th>Administrator</th>
                                        <th>Ostatnia aktywność</th>
                                        <th>Aktywne sesje</th>
                                        <th>Profil</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($onlineAdmins as $adminOnline): ?>
                                        <?php
                                        $lastSeen = $adminOnline['last_seen_at'] instanceof DateTimeImmutable ? $adminOnline['last_seen_at'] : null;
                                        $lastSeenDisplay = $lastSeen ? format_datetime($lastSeen, null, 'd.m.Y H:i') : 'brak danych';
                                        $lastSeenRelative = $lastSeen ? diff_for_humans($lastSeen, $now) : null;
                                        $profileUrl = $adminOnline['profile_url'] ?? null;
                                        ?>
                                        <tr>
                                            <td>
                                                <strong><?= htmlspecialchars(admin_format_account_label($adminOnline)) ?></strong>
                                                <?php if (!empty($adminOnline['email'])): ?>
                                                    <div class="dashboard-table__muted"><?= htmlspecialchars($adminOnline['email']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div><?= htmlspecialchars($lastSeenDisplay) ?></div>
                                                <?php if ($lastSeenRelative): ?>
                                                    <div class="dashboard-table__muted"><?= htmlspecialchars($lastSeenRelative) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= (int) ($adminOnline['active_sessions'] ?? 0) ?></td>
                                            <td>
                                                <?php if ($profileUrl): ?>
                                                    <a class="btn btn--ghost btn--small" href="<?= htmlspecialchars($profileUrl, ENT_QUOTES) ?>">Profil</a>
                                                <?php else: ?>
                                                    <span class="dashboard-table__muted">Brak ID</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </article>
    <?php $windowId = 'dashboard-window-' . (++$windowCounter); ?>
    <article class="dashboard-window" data-window>
        <header class="dashboard-window__header">
            <div>
                <h2 class="dashboard-window__title">Stan floty agentów</h2>
                <p class="dashboard-window__subtitle">Monitoruj status urządzeń i reaguj na odchylenia od normy.</p>
            </div>
            <button type="button" class="dashboard-window__toggle" data-window-toggle data-window-label-open="Zwiń" data-window-label-closed="Pokaż" aria-expanded="true" aria-controls="<?= htmlspecialchars($windowId) ?>">
                <span class="dashboard-window__toggle-text">Zwiń</span>
                <span class="dashboard-window__chevron" aria-hidden="true"></span>
            </button>
        </header>
        <div class="dashboard-window__body" data-window-body id="<?= htmlspecialchars($windowId) ?>">
            <div class="dashboard-window__metrics">
                <?php foreach ($agentHealthIndicators as $indicator): ?>
                    <?php
                    $metricClass = 'dashboard-metric';
                    if (!empty($indicator['accent'])) {
                        $metricClass .= ' dashboard-metric--' . preg_replace('/[^a-z0-9_-]+/i', '', (string) $indicator['accent']);
                    }
                    ?>
                    <div class="<?= htmlspecialchars($metricClass) ?>">
                        <span class="dashboard-metric__label"><?= htmlspecialchars($indicator['label']) ?></span>
                        <span class="dashboard-metric__value"><?= htmlspecialchars((string) $indicator['value']) ?></span>
                        <?php if (!empty($indicator['hint'])): ?>
                            <span class="dashboard-metric__hint"><?= htmlspecialchars($indicator['hint']) ?></span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="progress" role="list" aria-label="Statusy agentów">
                <?php foreach ($statusBreakdown as $status): ?>
                    <?php $statusId = preg_replace('/[^a-z0-9_-]+/i', '-', (string) ($status['id'] ?? 'status')); ?>
                    <div class="progress__row" role="listitem">
                        <div class="progress__label">
                            <strong><?= htmlspecialchars($status['label']) ?></strong>
                            <span><?= htmlspecialchars($status['description']) ?></span>
                        </div>
                        <div class="progress__track" aria-hidden="true">
                            <div class="progress__value progress__value--<?= htmlspecialchars($statusId) ?>" style="--progress-value: <?= $status['percent'] !== null ? htmlspecialchars(number_format($status['percent'], 2, '.', '')) : '0' ?>%;"></div>
                        </div>
                        <div class="progress__meta">
                            <span class="progress__count"><?= (int) $status['count'] ?></span>
                            <span class="progress__percent"><?= $status['percent'] !== null ? htmlspecialchars(number_format($status['percent'], 1, ',', ' ')) . '%' : '—' ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </article>
    <?php $windowId = 'dashboard-window-' . (++$windowCounter); ?>
    <article class="dashboard-window" data-window>
        <header class="dashboard-window__header">
            <div>
                <h2 class="dashboard-window__title">Bezpieczeństwo kont i sesji</h2>
                <p class="dashboard-window__subtitle">Kontroluj skuteczność zabezpieczeń i szybciej reaguj na nadużycia.</p>
            </div>
            <button type="button" class="dashboard-window__toggle" data-window-toggle data-window-label-open="Zwiń" data-window-label-closed="Pokaż" aria-expanded="true" aria-controls="<?= htmlspecialchars($windowId) ?>">
                <span class="dashboard-window__toggle-text">Zwiń</span>
                <span class="dashboard-window__chevron" aria-hidden="true"></span>
            </button>
        </header>
        <div class="dashboard-window__body" data-window-body id="<?= htmlspecialchars($windowId) ?>">
            <div class="dashboard-window__metrics">
                <?php foreach ($accountIndicators as $indicator): ?>
                    <?php
                    $metricClass = 'dashboard-metric';
                    if (!empty($indicator['accent'])) {
                        $metricClass .= ' dashboard-metric--' . preg_replace('/[^a-z0-9_-]+/i', '', (string) $indicator['accent']);
                    }
                    ?>
                    <div class="<?= htmlspecialchars($metricClass) ?>">
                        <span class="dashboard-metric__label"><?= htmlspecialchars($indicator['label']) ?></span>
                        <span class="dashboard-metric__value"><?= htmlspecialchars((string) $indicator['value']) ?></span>
                        <?php if (!empty($indicator['hint'])): ?>
                            <span class="dashboard-metric__hint"><?= htmlspecialchars($indicator['hint']) ?></span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="dashboard-window__table-wrapper">
                <table class="dashboard-table dashboard-table--compact">
                    <thead>
                        <tr>
                            <th>Wskaźnik</th>
                            <th>Wartość</th>
                            <th>Udział</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Konta z 2FA</td>
                            <td><?= (int) $accountStats['two_factor_enabled'] ?></td>
                            <td><?= $twoFactorPercent !== null ? htmlspecialchars(number_format($twoFactorPercent, 1, ',', ' ')) . '%' : '—' ?></td>
                        </tr>
                        <tr>
                            <td>Zablokowane konta</td>
                            <td><?= (int) $accountStats['blocked'] ?></td>
                            <td><?= $blockedPercent !== null ? htmlspecialchars(number_format($blockedPercent, 1, ',', ' ')) . '%' : '—' ?></td>
                        </tr>
                        <tr>
                            <td>Administratorzy</td>
                            <td><?= (int) $accountStats['admins'] ?></td>
                            <td><?= $adminPercent !== null ? htmlspecialchars(number_format($adminPercent, 1, ',', ' ')) . '%' : '—' ?></td>
                        </tr>
                        <tr>
                            <td>Administratorzy online</td>
                            <td><?= (int) $activeAdminCount ?> / <?= (int) $adminTotal ?></td>
                            <td><?= $adminOnlinePercent !== null ? htmlspecialchars(number_format($adminOnlinePercent, 1, ',', ' ')) . '%' : '—' ?></td>
                        </tr>
                        <tr>
                            <td>Aktywne sesje</td>
                            <td><?= (int) $sessionStats['active'] ?> / <?= (int) $sessionStats['total'] ?></td>
                            <td><?= $sessionActivePercent !== null ? htmlspecialchars(number_format($sessionActivePercent, 1, ',', ' ')) . '%' : '—' ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </article>
    <?php $windowId = 'dashboard-window-' . (++$windowCounter); ?>
    <article class="dashboard-window" data-window>
        <header class="dashboard-window__header">
            <div>
                <h2 class="dashboard-window__title">Konfiguracje sprzętowe</h2>
                <p class="dashboard-window__subtitle">Najpopularniejsze parametry raportowane przez agentów.</p>
            </div>
            <button type="button" class="dashboard-window__toggle" data-window-toggle data-window-label-open="Zwiń" data-window-label-closed="Pokaż" aria-expanded="true" aria-controls="<?= htmlspecialchars($windowId) ?>">
                <span class="dashboard-window__toggle-text">Zwiń</span>
                <span class="dashboard-window__chevron" aria-hidden="true"></span>
            </button>
        </header>
        <div class="dashboard-window__body" data-window-body id="<?= htmlspecialchars($windowId) ?>">
            <div class="dashboard-window__grid dashboard-window__grid--three">
                <div>
                    <h3>Najczęstsze procesory</h3>
                    <?php if ($hardwareChartCpu): ?>
                        <ul class="mini-chart">
                            <?php foreach ($hardwareChartCpu as $entry): ?>
                                <?php $percentValue = $entry['percent'] !== null ? number_format($entry['percent'], 2, '.', '') : '0'; ?>
                                <li class="mini-chart__item">
                                    <span class="mini-chart__label" title="<?= htmlspecialchars($entry['label']) ?>"><?= htmlspecialchars($entry['label']) ?></span>
                                    <span class="mini-chart__bar" style="--progress-value: <?= htmlspecialchars($percentValue) ?>%;"></span>
                                    <span class="mini-chart__value"><?= (int) $entry['count'] ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="dashboard-window__empty">Brak danych o procesorach.</p>
                    <?php endif; ?>
                </div>
                <div>
                    <h3>Systemy operacyjne</h3>
                    <?php if ($hardwareChartOs): ?>
                        <ul class="mini-chart">
                            <?php foreach ($hardwareChartOs as $entry): ?>
                                <?php $percentValue = $entry['percent'] !== null ? number_format($entry['percent'], 2, '.', '') : '0'; ?>
                                <li class="mini-chart__item">
                                    <span class="mini-chart__label" title="<?= htmlspecialchars($entry['label']) ?>"><?= htmlspecialchars($entry['label']) ?></span>
                                    <span class="mini-chart__bar" style="--progress-value: <?= htmlspecialchars($percentValue) ?>%;"></span>
                                    <span class="mini-chart__value"><?= (int) $entry['count'] ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="dashboard-window__empty">Brak danych o systemach operacyjnych.</p>
                    <?php endif; ?>
                </div>
                <div>
                    <h3>Wersje agentów</h3>
                    <?php if ($hardwareChartVersions): ?>
                        <ul class="mini-chart">
                            <?php foreach ($hardwareChartVersions as $entry): ?>
                                <?php $percentValue = $entry['percent'] !== null ? number_format($entry['percent'], 2, '.', '') : '0'; ?>
                                <li class="mini-chart__item">
                                    <span class="mini-chart__label" title="<?= htmlspecialchars($entry['label']) ?>"><?= htmlspecialchars($entry['label']) ?></span>
                                    <span class="mini-chart__bar" style="--progress-value: <?= htmlspecialchars($percentValue) ?>%;"></span>
                                    <span class="mini-chart__value"><?= (int) $entry['count'] ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="dashboard-window__empty">Brak danych o wersjach agentów.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </article>
    <?php $windowId = 'dashboard-window-' . (++$windowCounter); ?>
    <article class="dashboard-window" data-window>
        <header class="dashboard-window__header">
            <div>
                <h2 class="dashboard-window__title">Zespół administratorów</h2>
                <p class="dashboard-window__subtitle">Monitoruj dostęp kadry i zadbaj o aktualność danych kontaktowych.</p>
            </div>
            <button type="button" class="dashboard-window__toggle" data-window-toggle data-window-label-open="Zwiń" data-window-label-closed="Pokaż" aria-expanded="true" aria-controls="<?= htmlspecialchars($windowId) ?>">
                <span class="dashboard-window__toggle-text">Zwiń</span>
                <span class="dashboard-window__chevron" aria-hidden="true"></span>
            </button>
        </header>
        <div class="dashboard-window__body" data-window-body id="<?= htmlspecialchars($windowId) ?>">
            <?php if (!$adminRows): ?>
                <p class="dashboard-window__empty">Brak innych administratorów w systemie.</p>
            <?php else: ?>
                <div class="dashboard-window__metrics dashboard-window__metrics--inline">
                    <div class="dashboard-metric">
                        <span class="dashboard-metric__label">Łącznie administratorów</span>
                        <span class="dashboard-metric__value"><?= (int) $adminTotal ?></span>
                    </div>
                    <div class="dashboard-metric dashboard-metric--positive">
                        <span class="dashboard-metric__label">Aktywnych teraz</span>
                        <span class="dashboard-metric__value"><?= (int) $activeAdminCount ?></span>
                        <span class="dashboard-metric__hint"><?= $adminOnlinePercent !== null ? htmlspecialchars(number_format($adminOnlinePercent, 1, ',', ' ')) . '%' : 'brak danych' ?></span>
                    </div>
                </div>
                <div class="dashboard-window__table-wrapper">
                    <table class="dashboard-table">
                        <thead>
                            <tr>
                                <th>Administrator</th>
                                <th>Status</th>
                                <th>Ostatnia aktywność</th>
                                <th>Aktywne sesje</th>
                                <th>Profil</th>
                                <th>2FA</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($adminRows as $admin): ?>
                                <?php
                                $lastSeen = $admin['last_seen_at'] instanceof DateTimeImmutable ? $admin['last_seen_at'] : null;
                                $lastSeenDisplay = $lastSeen ? format_datetime($lastSeen, null, 'd.m.Y H:i') : 'brak danych';
                                $lastSeenRelative = $lastSeen ? diff_for_humans($lastSeen, $now) : null;
                                $profileUrl = $admin['profile_url'] ?? null;
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= htmlspecialchars(admin_format_account_label($admin)) ?></strong>
                                        <?php if (!empty($admin['email'])): ?>
                                            <div class="dashboard-table__muted"><?= htmlspecialchars($admin['email']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="status-badge status-badge--<?= htmlspecialchars($admin['status']) ?>">
                                            <?= $admin['status'] === 'online' ? 'Online' : ($admin['status'] === 'blocked' ? 'Zablokowany' : 'Offline') ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div><?= htmlspecialchars($lastSeenDisplay) ?></div>
                                        <?php if ($lastSeenRelative): ?>
                                            <div class="dashboard-table__muted"><?= htmlspecialchars($lastSeenRelative) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= (int) $admin['active_sessions'] ?></td>
                                    <td>
                                        <?php if ($profileUrl): ?>
                                            <a class="btn btn--ghost btn--small" href="<?= htmlspecialchars($profileUrl, ENT_QUOTES) ?>">Profil</a>
                                        <?php else: ?>
                                            <span class="dashboard-table__muted">Brak ID</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= $admin['two_factor_enabled'] ? 'Włączone' : 'Brak' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </article>
    <?php $windowId = 'dashboard-window-' . (++$windowCounter); ?>
    <article class="dashboard-window" data-window>
        <header class="dashboard-window__header">
            <div>
                <h2 class="dashboard-window__title">Logi systemowe</h2>
                <p class="dashboard-window__subtitle">Szybki podgląd ostatnich operacji administracyjnych.</p>
            </div>
            <button type="button" class="dashboard-window__toggle" data-window-toggle data-window-label-open="Zwiń" data-window-label-closed="Pokaż" aria-expanded="true" aria-controls="<?= htmlspecialchars($windowId) ?>">
                <span class="dashboard-window__toggle-text">Zwiń</span>
                <span class="dashboard-window__chevron" aria-hidden="true"></span>
            </button>
        </header>
        <div class="dashboard-window__body" data-window-body id="<?= htmlspecialchars($windowId) ?>">
            <?php if (!$auditEntries): ?>
                <p class="dashboard-window__empty">Brak zapisanych operacji administracyjnych.</p>
            <?php else: ?>
                <div class="log-window">
                    <?php foreach ($auditEntries as $entry): ?>
                        <?php
                        $timestamp = isset($entry['time']) ? parse_datetime($entry['time']) : null;
                        $context = $entry['context'] ?? [];
                        $details = [];
                        if (is_array($context)) {
                            if (isset($context['application_id'])) {
                                $details[] = 'Agent ' . $context['application_id'];
                            }
                            if (isset($context['custom_display_name'])) {
                                $details[] = 'Nazwa: ' . json_encode($context['custom_display_name'], JSON_UNESCAPED_UNICODE);
                            }
                        }
                        ?>
                        <article class="log-window__entry">
                            <header class="log-window__header">
                                <strong><?= htmlspecialchars($entry['action'] ?? 'operacja') ?></strong>
                                <span>
                                    <?php if ($timestamp): ?>
                                        <time datetime="<?= htmlspecialchars($timestamp->format(DATE_ATOM)) ?>"><?= htmlspecialchars(format_datetime($timestamp, null, 'd.m.Y H:i')) ?></time>
                                    <?php else: ?>
                                        <span>czas nieznany</span>
                                    <?php endif; ?>
                                </span>
                            </header>
                            <?php if ($details): ?>
                                <div class="log-window__details"><?= htmlspecialchars(implode(' • ', $details)) ?></div>
                            <?php endif; ?>
                            <?php if (!$details && !empty($context)): ?>
                                <pre class="log-window__raw"><?= htmlspecialchars(json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
                <div class="log-window__actions">
                    <a class="btn btn--ghost" href="<?= htmlspecialchars(remoteaccessor_url('LogErrors/index.php'), ENT_QUOTES) ?>">Pełny panel logów</a>
                </div>
            <?php endif; ?>
        </div>
    </article>
    <?php $windowId = 'dashboard-window-' . (++$windowCounter); ?>
    <article class="dashboard-window" data-window id="narzedzia">
        <header class="dashboard-window__header">
            <div>
                <h2 class="dashboard-window__title">Skróty i moduły administracyjne</h2>
                <p class="dashboard-window__subtitle">Najważniejsze narzędzia zebrane w jednym miejscu.</p>
            </div>
        </header>
        <div class="dashboard-window__body" data-window-body id="<?= htmlspecialchars($windowId) ?>">
            <div class="dashboard-actions__grid">
                <?php foreach ($quickActions as $action): ?>
                    <a class="dashboard-action" href="<?= htmlspecialchars($action['href'], ENT_QUOTES) ?>">
                        <strong><?= htmlspecialchars($action['label']) ?></strong>
                        <span><?= htmlspecialchars($action['description']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
            <div class="dashboard-window__grid dashboard-window__grid--support">
                <?php foreach ($supportModules as $module): ?>
                    <article class="dashboard-support">
                        <h3><?= htmlspecialchars($module['title']) ?></h3>
                        <p><?= htmlspecialchars($module['content']) ?></p>
                        <a class="dashboard-support__link" href="<?= htmlspecialchars($module['href'], ENT_QUOTES) ?>"><?= htmlspecialchars($module['link_label']) ?></a>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </article>
</section>
<?php admin_page_end(); ?>

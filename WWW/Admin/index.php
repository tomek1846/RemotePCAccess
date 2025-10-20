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

try {
    $pdo = remoteaccesor_pdo();
} catch (Throwable $exception) {
    remoteaccesor_render_error(
        'Błąd bazy danych',
        'Nie udało się połączyć z bazą danych panelu administratora.',
        500,
        $exception,
        null,
        null,
        remoteaccesor_url('Admin/index.php')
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
        remoteaccesor_render_error(
            'Błąd bazy danych',
            'Nie udało się pobrać listy komputerów.',
            500,
            $exception,
            null,
            null,
            remoteaccesor_url('Admin/index.php')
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

$avgRamMb = $ramSamples > 0 ? ($totalRamMb / $ramSamples) : null;
$avgMonitors = $monitorSamples > 0 ? ($monitorTotal / $monitorSamples) : null;
$activeAdminCount = 0;
$activeWindow = new DateInterval('PT10M');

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
}
unset($adminRow);

$hardwareTopCpu = admin_dashboard_top($hardwareCpu, 3);
$hardwareTopOs = admin_dashboard_top($hardwareOs, 3);
$hardwareTopVersions = admin_dashboard_top($hardwareVersions, 3);

admin_page_start(
    'Panel administratora – Strona główna',
    $currentUser,
    'dashboard',
    [
        'subtitle' => 'Podsumowanie infrastruktury i bezpieczeństwa',
        'page_id' => 'admin-dashboard',
    ]
);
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
            <dt>Agenci online</dt>
            <dd><?= (int) ($computerSummary['online'] ?? 0) ?></dd>
        </div>
        <div>
            <dt>Aktywne sesje</dt>
            <dd><?= (int) $sessionStats['active'] ?></dd>
        </div>
    </dl>
</section>
<section class="dashboard-summary">
    <article class="dashboard-card">
        <h2>Flota agentów</h2>
        <dl>
            <div><dt>Łącznie urządzeń</dt><dd><?= (int) $computerSummary['total'] ?></dd></div>
            <div><dt>Widoczne w panelu</dt><dd><?= (int) $visibleCount ?></dd></div>
            <div><dt>Zablokowane</dt><dd><?= (int) $lockdownCount ?></dd></div>
            <div><dt>Offline</dt><dd><?= (int) ($computerSummary['offline'] ?? 0) ?></dd></div>
            <div><dt>Zawieszone</dt><dd><?= (int) ($computerSummary['suspended'] ?? 0) ?></dd></div>
        </dl>
        <?php if ($avgRamMb): ?>
            <p class="dashboard-card__hint">Średnia pamięć RAM: <?= number_format($avgRamMb / 1024, 1) ?> GB na agent.</p>
        <?php else: ?>
            <p class="dashboard-card__hint">Brak danych o pamięci RAM agentów.</p>
        <?php endif; ?>
    </article>
    <article class="dashboard-card">
        <h2>Baza użytkowników</h2>
        <dl>
            <div><dt>Łącznie kont</dt><dd><?= (int) $accountStats['total'] ?></dd></div>
            <div><dt>Administratorzy</dt><dd><?= (int) $accountStats['admins'] ?></dd></div>
            <div><dt>Konta z 2FA</dt><dd><?= (int) $accountStats['two_factor_enabled'] ?></dd></div>
            <div><dt>Zablokowane konta</dt><dd><?= (int) $accountStats['blocked'] ?></dd></div>
        </dl>
        <p class="dashboard-card__hint">Wymuszaj 2FA i monitoruj blokady, aby chronić dostęp do zasobów.</p>
    </article>
    <article class="dashboard-card">
        <h2>Sesje i aktywność</h2>
        <dl>
            <div><dt>Aktywne sesje</dt><dd><?= (int) $sessionStats['active'] ?></dd></div>
            <div><dt>Łącznie sesji</dt><dd><?= (int) $sessionStats['total'] ?></dd></div>
            <div><dt>Agentów online</dt><dd><?= (int) ($computerSummary['online'] ?? 0) ?></dd></div>
            <div><dt>Śr. liczba monitorów</dt><dd><?= $avgMonitors ? number_format($avgMonitors, 1) : 'brak danych' ?></dd></div>
        </dl>
        <p class="dashboard-card__hint">W razie potrzeby skorzystaj z zdalnego wylogowania w widoku konta użytkownika.</p>
    </article>
</section>
<section class="dashboard-actions">
    <h2>Szybkie działania</h2>
    <div class="dashboard-actions__grid">
        <a class="dashboard-action" href="<?= htmlspecialchars(remoteaccesor_url('Admin/users.php'), ENT_QUOTES) ?>">
            <strong>Zarządzanie użytkownikami</strong>
            <span>Wyszukaj konta, edytuj dane i blokuj dostęp.</span>
        </a>
        <a class="dashboard-action" href="<?= htmlspecialchars(remoteaccesor_url('Admin/agents.php'), ENT_QUOTES) ?>">
            <strong>Zarządzanie agentami</strong>
            <span>Kontroluj uprawnienia komputerów i tryby blokady.</span>
        </a>
        <a class="dashboard-action" href="<?= htmlspecialchars(remoteaccesor_url('Terminal/index.php'), ENT_QUOTES) ?>">
            <strong>Terminal zdalny</strong>
            <span>Przeglądaj i wysyłaj polecenia do agentów.</span>
        </a>
        <a class="dashboard-action" href="<?= htmlspecialchars(remoteaccesor_url('FileManager/index.php'), ENT_QUOTES) ?>">
            <strong>Menedżer plików</strong>
            <span>Zdalnie zarządzaj plikami i katalogami.</span>
        </a>
        <a class="dashboard-action" href="<?= htmlspecialchars(remoteaccesor_url('Komunikaty/index.php'), ENT_QUOTES) ?>">
            <strong>Komunikaty</strong>
            <span>Informuj użytkowników o planowanych działaniach.</span>
        </a>
        <a class="dashboard-action" href="#narzedzia">
            <strong>Inne narzędzia</strong>
            <span>Poznaj dodatkowe moduły administracyjne.</span>
        </a>
    </div>
</section>
<section class="dashboard-hardware">
    <h2>Popularne konfiguracje</h2>
    <div class="dashboard-hardware__grid">
        <div>
            <h3>Najczęstsze procesory</h3>
            <?php if ($hardwareTopCpu): ?>
                <ol>
                    <?php foreach ($hardwareTopCpu as $label => $count): ?>
                        <li><span><?= htmlspecialchars($label) ?></span><span><?= $count ?></span></li>
                    <?php endforeach; ?>
                </ol>
            <?php else: ?>
                <p>Brak danych o procesorach.</p>
            <?php endif; ?>
        </div>
        <div>
            <h3>Systemy operacyjne</h3>
            <?php if ($hardwareTopOs): ?>
                <ol>
                    <?php foreach ($hardwareTopOs as $label => $count): ?>
                        <li><span><?= htmlspecialchars($label) ?></span><span><?= $count ?></span></li>
                    <?php endforeach; ?>
                </ol>
            <?php else: ?>
                <p>Brak danych o systemach operacyjnych.</p>
            <?php endif; ?>
        </div>
        <div>
            <h3>Wersje agentów</h3>
            <?php if ($hardwareTopVersions): ?>
                <ol>
                    <?php foreach ($hardwareTopVersions as $label => $count): ?>
                        <li><span><?= htmlspecialchars($label) ?></span><span><?= $count ?></span></li>
                    <?php endforeach; ?>
                </ol>
            <?php else: ?>
                <p>Brak danych o wersjach agentów.</p>
            <?php endif; ?>
        </div>
    </div>
</section>
<section class="dashboard-admins">
    <h2>Zespół administratorów</h2>
    <?php if (!$adminRows): ?>
        <p>Brak innych administratorów w systemie.</p>
    <?php else: ?>
        <table class="dashboard-table">
            <thead>
                <tr>
                    <th>Administrator</th>
                    <th>Status</th>
                    <th>Ostatnia aktywność</th>
                    <th>Aktywne sesje</th>
                    <th>2FA</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($adminRows as $admin): ?>
                    <?php
                    $lastSeen = $admin['last_seen_at'] instanceof DateTimeImmutable ? $admin['last_seen_at'] : null;
                    $lastSeenDisplay = $lastSeen ? format_datetime($lastSeen, null, 'd.m.Y H:i') : 'brak danych';
                    $lastSeenRelative = $lastSeen ? diff_for_humans($lastSeen, $now) : null;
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
                        <td><?= $admin['two_factor_enabled'] ? 'Włączone' : 'Brak' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<section class="dashboard-audit">
    <h2>Ostatnie działania administracyjne</h2>
    <?php if (!$auditEntries): ?>
        <p>Brak zapisanych operacji administracyjnych.</p>
    <?php else: ?>
        <ul class="dashboard-audit__list">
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
                <li>
                    <div class="dashboard-audit__header">
                        <strong><?= htmlspecialchars($entry['action'] ?? 'operacja') ?></strong>
                        <span><?= $timestamp ? htmlspecialchars(format_datetime($timestamp, null, 'd.m.Y H:i')) : 'czas nieznany' ?></span>
                    </div>
                    <?php if ($details): ?>
                        <div class="dashboard-audit__details"><?= htmlspecialchars(implode(' • ', $details)) ?></div>
                    <?php endif; ?>
                    <?php if (!$details && !empty($context)): ?>
                        <pre class="dashboard-audit__raw"><?= htmlspecialchars(json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
<section class="dashboard-tools" id="narzedzia">
    <h2>Inne moduły administracyjne</h2>
    <div class="dashboard-tools__grid">
        <article>
            <h3>Monitorowanie logów</h3>
            <p>Odwiedź <a href="<?= htmlspecialchars(remoteaccesor_url('LogErrors/index.php'), ENT_QUOTES) ?>">panel logów</a>, aby szybko reagować na błędy systemowe.</p>
        </article>
        <article>
            <h3>Guard API</h3>
            <p>Skonfiguruj limity w <a href="<?= htmlspecialchars(remoteaccesor_url('api_guard.php'), ENT_QUOTES) ?>">API Guard</a>, by chronić serwisy zewnętrzne.</p>
        </article>
        <article>
            <h3>Profile użytkowników</h3>
            <p>Zajrzyj do <a href="<?= htmlspecialchars(remoteaccesor_url('profile.php'), ENT_QUOTES) ?>">szczegółów konta</a>, aby zobaczyć panel z perspektywy użytkownika.</p>
        </article>
    </div>
</section>
<?php admin_page_end(); ?>

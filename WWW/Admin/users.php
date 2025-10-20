<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/admin_users.php';
require_once __DIR__ . '/layout.php';

$currentUser = auth_require_admin();
auth_start_session();

$query = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$limit = 100;
$pdoError = null;
$results = [];
$globalAlert = $_SESSION['admin_user_alerts_global'] ?? null;
unset($_SESSION['admin_user_alerts_global']);

try {
    $pdo = remoteaccesor_pdo();
    admin_users_ensure_schema($pdo);
    $results = admin_users_search($pdo, $query, $limit);
} catch (Throwable $exception) {
    $pdoError = $exception;
    $results = [];
}

$hasQuery = $query !== '';
$totalResults = count($results);

admin_page_start(
    'Panel administratora – Zarządzanie użytkownikami',
    $currentUser,
    'users',
    [
        'subtitle' => 'Przeglądaj konta, bezpieczeństwo i blokady',
        'page_id' => 'admin-users',
    ]
);
?>
<section class="dashboard-hero">
    <div>
        <h1>Zarządzanie użytkownikami</h1>
        <p>Wyszukuj konta po adresie IP, nicku, identyfikatorze użytkownika lub adresie e-mail i zarządzaj ich bezpieczeństwem.</p>
    </div>
    <dl class="dashboard-hero__meta">
        <div>
            <dt>Widoczne wyniki</dt>
            <dd><?= $totalResults ?></dd>
        </div>
        <div>
            <dt>Limit listy</dt>
            <dd><?= $limit ?></dd>
        </div>
        <div>
            <dt>Aktywne filtrowanie</dt>
            <dd><?= $hasQuery ? 'TAK' : 'NIE' ?></dd>
        </div>
    </dl>
</section>
<?php if ($globalAlert): ?>
    <div class="admin-alert admin-alert--success" role="status"><?= htmlspecialchars($globalAlert) ?></div>
<?php endif; ?>
<?php if ($pdoError): ?>
    <div class="admin-alert admin-alert--error" role="alert">
        <strong>Nie udało się pobrać listy użytkowników.</strong>
        <span><?= htmlspecialchars($pdoError->getMessage()) ?></span>
    </div>
<?php endif; ?>
<section class="dashboard-actions">
    <h2>Wyszukiwarka kont</h2>
    <form class="admin-search" method="get" action="<?= htmlspecialchars(remoteaccesor_url('Admin/users.php'), ENT_QUOTES) ?>">
        <label class="admin-search__label" for="search">Szukaj według IP, nicku, userID lub e-maila</label>
        <div class="admin-search__controls">
            <input type="search" id="search" name="q" value="<?= htmlspecialchars($query) ?>" placeholder="ADRES IP | NICK | USERID | EMAIL">
            <button type="submit" class="btn">Szukaj</button>
            <?php if ($hasQuery): ?>
                <a class="btn btn--ghost" href="<?= htmlspecialchars(remoteaccesor_url('Admin/users.php'), ENT_QUOTES) ?>">Wyczyść</a>
            <?php endif; ?>
        </div>
    </form>
</section>
<section class="dashboard-admins">
    <h2>Lista użytkowników</h2>
    <?php if (!$results): ?>
        <p><?= $hasQuery ? 'Brak wyników dla podanego zapytania.' : 'Brak kont do wyświetlenia.' ?></p>
    <?php else: ?>
        <table class="dashboard-table">
            <thead>
                <tr>
                    <th>Konto</th>
                    <th>Status</th>
                    <th>Ostatnia aktywność</th>
                    <th>Sesje</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($results as $row): ?>
                    <?php
                    $lastSeen = $row['last_seen_at'] ?? null;
                    $lastSeenDisplay = $lastSeen instanceof DateTimeImmutable ? format_datetime($lastSeen, null, 'd.m.Y H:i') : 'brak danych';
                    $lastSeenRelative = $lastSeen instanceof DateTimeImmutable ? diff_for_humans($lastSeen, null) : null;
                    $isBlocked = !empty($row['is_blocked']);
                    $status = $isBlocked ? 'blocked' : ($row['active_sessions'] > 0 ? 'online' : 'offline');
                    ?>
                    <tr>
                        <td>
                            <strong><?= htmlspecialchars(admin_format_account_label($row)) ?></strong>
                            <?php if (!empty($row['email'])): ?>
                                <div class="dashboard-table__muted"><?= htmlspecialchars($row['email']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($row['FristloginIP']) || !empty($row['LastloginIP'])): ?>
                                <div class="dashboard-table__muted">
                                    IP: <?= htmlspecialchars($row['LastloginIP'] ?: $row['FristloginIP']) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="status-badge status-badge--<?= htmlspecialchars($status) ?>">
                                <?= $isBlocked ? 'Zablokowany' : ($row['active_sessions'] > 0 ? 'Aktywny' : 'Offline') ?>
                            </span>
                            <?php if (!empty($row['is_admin'])): ?>
                                <span class="badge badge--admin">ADMIN</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div><?= htmlspecialchars($lastSeenDisplay) ?></div>
                            <?php if ($lastSeenRelative): ?>
                                <div class="dashboard-table__muted"><?= htmlspecialchars($lastSeenRelative) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= (int) $row['active_sessions'] ?></td>
                        <td>
                            <a class="btn btn--ghost" href="<?= htmlspecialchars(remoteaccesor_url('Admin/user.php'), ENT_QUOTES) ?>?id=<?= (int) $row['id'] ?>">Szczegóły</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<?php admin_page_end(); ?>

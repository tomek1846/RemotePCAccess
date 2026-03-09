<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/account_profile.php';
require_once __DIR__ . '/../lib/roles.php';
require_once __DIR__ . '/layout.php';

$currentUser = auth_require_admin();
auth_start_session();

$accountId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($accountId <= 0) {
    http_response_code(404);
    echo 'Nie znaleziono konta.';
    exit;
}

try {
    $pdo = remoteaccessor_pdo();
    roles_ensure_schema($pdo);
} catch (Throwable $exception) {
    remoteaccessor_render_error(
        'Błąd bazy danych',
        'Nie udało się nawiązać połączenia z bazą danych.',
        500,
        $exception,
        null,
        null,
        remoteaccessor_url('Admin/user_permissions.php')
    );
}

account_profile_ensure_schema($pdo);
$account = account_profile_fetch_account($pdo, $accountId);
if (!$account) {
    http_response_code(404);
    echo 'Nie znaleziono konta.';
    exit;
}

$alerts = $_SESSION['admin_user_role_alerts'][$accountId] ?? [];
$errors = $_SESSION['admin_user_role_errors'][$accountId] ?? [];
unset($_SESSION['admin_user_role_alerts'][$accountId], $_SESSION['admin_user_role_errors'][$accountId]);
if (empty($_SESSION['admin_user_role_alerts'])) {
    unset($_SESSION['admin_user_role_alerts']);
}
if (empty($_SESSION['admin_user_role_errors'])) {
    unset($_SESSION['admin_user_role_errors']);
}

$csrfToken = auth_generate_csrf();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? trim((string) $_POST['action']) : '';
    $token = isset($_POST['csrf']) ? (string) $_POST['csrf'] : '';
    $redirectUrl = remoteaccessor_url('Admin/user_permissions.php') . '?id=' . $accountId;

    try {
        if (!auth_validate_csrf($token)) {
            throw new InvalidArgumentException('Sesja wygasła. Odśwież stronę i spróbuj ponownie.');
        }

        if ($action !== 'update_roles') {
            throw new InvalidArgumentException('Nieznana operacja.');
        }

        $selected = isset($_POST['roles']) && is_array($_POST['roles'])
            ? array_map('intval', $_POST['roles'])
            : [];
        roles_set_account_roles($pdo, $accountId, $selected);
        $_SESSION['admin_user_role_alerts'][$accountId] = ['Role użytkownika zostały zaktualizowane.'];
    } catch (Throwable $exception) {
        $_SESSION['admin_user_role_errors'][$accountId] = [$exception->getMessage()];
    }

    header('Location: ' . $redirectUrl);
    exit;
}

$allRoles = roles_fetch_all($pdo);
$assignedRoles = roles_fetch_account_roles($pdo, $accountId);
$assignedRoleIds = array_map(static fn(array $role): int => (int) ($role['id'] ?? 0), $assignedRoles);

admin_page_start(
    'Role i uprawnienia użytkownika',
    $currentUser,
    'users',
    [
        'subtitle' => 'Przypisuj role i przeglądaj wynikowe uprawnienia dla konta',
        'page_id' => 'admin-user-permissions',
    ]
);
?>
<section class="dashboard-hero">
    <div>
        <h1>Role użytkownika</h1>
        <p>Zarządzaj rolami przypisanymi do konta <?= htmlspecialchars(admin_format_account_label($account)) ?>.</p>
    </div>
    <dl class="dashboard-hero__meta">
        <div>
            <dt>Przypisane role</dt>
            <dd><?= count($assignedRoles) ?></dd>
        </div>
        <div>
            <dt>Dostępne role</dt>
            <dd><?= count($allRoles) ?></dd>
        </div>
        <div>
            <dt>Administrator</dt>
            <dd><?= !empty($account['is_admin']) ? 'TAK' : 'NIE' ?></dd>
        </div>
    </dl>
</section>
<div class="user-permissions">
    <?php if ($alerts): ?>
        <div class="admin-alert admin-alert--success" role="status">
            <?php foreach ($alerts as $message): ?>
                <p><?= htmlspecialchars($message) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="admin-alert admin-alert--error" role="alert">
            <?php foreach ($errors as $message): ?>
                <p><?= htmlspecialchars($message) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <section class="user-permissions__card">
        <h2>Przypisz role</h2>
        <form method="post" class="user-permissions__form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="update_roles">
            <div class="user-permissions__roles">
                <?php foreach ($allRoles as $role): ?>
                    <?php
                    $roleId = (int) ($role['id'] ?? 0);
                    $checked = in_array($roleId, $assignedRoleIds, true);
                    $tokens = $role['badge_tokens'] ?? roles_badge_tokens($role['badge_config'] ?? []);
                    $badgeStyle = roles_style_attribute($tokens);
                    $dataAttrs = roles_badge_data_attribute_string($tokens);
                    ?>
                    <label class="user-permissions__role">
                        <input type="checkbox" name="roles[]" value="<?= $roleId ?>"<?= $checked ? ' checked' : '' ?>>
                        <span class="role-badge-wrapper" style="<?= htmlspecialchars($badgeStyle) ?>"<?= $dataAttrs ?>>
                            <span class="role-badge"><?= htmlspecialchars($role['display_name'] ?? '') ?></span>
                        </span>
                        <span class="user-permissions__role-info">
                            <strong><?= htmlspecialchars($role['display_name'] ?? '') ?></strong>
                            <?php if (!empty($role['description'])): ?>
                                <span><?= htmlspecialchars($role['description']) ?></span>
                            <?php endif; ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="user-permissions__actions">
                <button type="submit" class="btn btn--primary">Zapisz role</button>
                <a class="btn btn--ghost" href="<?= htmlspecialchars(remoteaccessor_url('Admin/user.php'), ENT_QUOTES) ?>?id=<?= $accountId ?>">Powrót do profilu</a>
            </div>
        </form>
    </section>
    <section class="user-permissions__card">
        <h2>Podsumowanie uprawnień</h2>
        <?php if (!$assignedRoles): ?>
            <p>Użytkownik nie ma przypisanych ról. Uprawnienia domyślne agentów będą stosowane bez zmian.</p>
        <?php else: ?>
            <div class="user-permissions__summary">
                <?php foreach ($assignedRoles as $role): ?>
                    <?php $summary = roles_permissions_summary($role); ?>
                    <article class="user-permissions__summary-card">
                        <header>
                            <h3><?= htmlspecialchars($role['display_name'] ?? '') ?></h3>
                            <?php if (!empty($role['description'])): ?>
                                <p><?= htmlspecialchars($role['description']) ?></p>
                            <?php endif; ?>
                        </header>
                        <div class="user-permissions__summary-columns">
                            <div>
                                <h4>Nowe agenty</h4>
                                <?php if (!$summary['default']): ?>
                                    <p class="user-hint user-hint--compact">Brak zmian domyślnych.</p>
                                <?php else: ?>
                                    <ul>
                                        <?php foreach ($summary['default'] as $label): ?>
                                            <li><?= htmlspecialchars($label) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </div>
                            <div>
                                <h4>Istniejące agenty</h4>
                                <?php if (!$summary['existing']): ?>
                                    <p class="user-hint user-hint--compact">Brak wymuszonych zmian.</p>
                                <?php else: ?>
                                    <ul>
                                        <?php foreach ($summary['existing'] as $entry): ?>
                                            <li><?= htmlspecialchars($entry['label']) ?> — <strong><?= $entry['value'] === true ? 'Włącz' : 'Wyłącz' ?></strong></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>
<?php admin_page_end(); ?>

<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/roles.php';
require_once __DIR__ . '/layout.php';

function admin_roles_collect_badge_data(array $source): array
{
    $colorType = in_array($source['role_color_type'] ?? 'static', ['static', 'gradient-2', 'gradient-3'], true)
        ? $source['role_color_type']
        : 'static';
    $backgroundColors = [];
    if ($colorType === 'static') {
        $backgroundColors[] = roles_sanitize_color((string) ($source['role_color_primary'] ?? '#38bdf8'));
    } elseif ($colorType === 'gradient-2') {
        $backgroundColors[] = roles_sanitize_color((string) ($source['role_color_gradient_1'] ?? '#38bdf8'));
        $backgroundColors[] = roles_sanitize_color((string) ($source['role_color_gradient_2'] ?? '#6366f1'));
    } else {
        $backgroundColors[] = roles_sanitize_color((string) ($source['role_color_gradient_3a'] ?? '#38bdf8'));
        $backgroundColors[] = roles_sanitize_color((string) ($source['role_color_gradient_3b'] ?? '#6366f1'));
        $backgroundColors[] = roles_sanitize_color((string) ($source['role_color_gradient_3c'] ?? '#8b5cf6'));
    }

    $borderType = in_array($source['role_border_type'] ?? 'none', ['none', 'pill', 'square'], true)
        ? $source['role_border_type']
        : 'none';
    $borderColorType = in_array($source['role_border_color_type'] ?? 'none', ['none', 'gradient-2', 'gradient-3'], true)
        ? $source['role_border_color_type']
        : 'none';
    $borderColors = [];
    if ($borderType !== 'none' && $borderColorType !== 'none') {
        if ($borderColorType === 'gradient-2') {
            $borderColors[] = roles_sanitize_color((string) ($source['role_border_gradient_1'] ?? '#22d3ee'));
            $borderColors[] = roles_sanitize_color((string) ($source['role_border_gradient_2'] ?? '#6366f1'));
        } else {
            $borderColors[] = roles_sanitize_color((string) ($source['role_border_gradient_3a'] ?? '#fde047'));
            $borderColors[] = roles_sanitize_color((string) ($source['role_border_gradient_3b'] ?? '#f97316'));
            $borderColors[] = roles_sanitize_color((string) ($source['role_border_gradient_3c'] ?? '#f43f5e'));
        }
    } else {
        $borderColorType = 'none';
    }

    $glowType = in_array($source['role_glow_type'] ?? 'none', ['none', 'gradient-2', 'gradient-3'], true)
        ? $source['role_glow_type']
        : 'none';
    $glowColors = [];
    if ($glowType !== 'none') {
        if ($glowType === 'gradient-2') {
            $glowColors[] = roles_sanitize_color((string) ($source['role_glow_gradient_1'] ?? '#bae6fd'));
            $glowColors[] = roles_sanitize_color((string) ($source['role_glow_gradient_2'] ?? '#c7d2fe'));
        } else {
            $glowColors[] = roles_sanitize_color((string) ($source['role_glow_gradient_3a'] ?? '#fde68a'));
            $glowColors[] = roles_sanitize_color((string) ($source['role_glow_gradient_3b'] ?? '#f97316'));
            $glowColors[] = roles_sanitize_color((string) ($source['role_glow_gradient_3c'] ?? '#fb7185'));
        }
    }

    return [
        'color' => [
            'type' => $colorType,
            'colors' => $backgroundColors,
        ],
        'border' => [
            'type' => $borderType,
            'background' => [
                'type' => $borderColorType,
                'colors' => $borderColors,
            ],
        ],
        'glow' => [
            'type' => $glowType,
            'colors' => $glowColors,
        ],
    ];
}

function admin_roles_collect_permissions(array $source): array
{
    $definitions = roles_permission_definitions();
    $default = [];
    $existing = [];

    foreach ($definitions as $key => $definition) {
        $isDefault = isset($source['role_permissions_default'][$key])
            && (string) $source['role_permissions_default'][$key] === '1';
        if ($isDefault) {
            $default[$key] = true;
        }

        $existingValue = isset($source['role_permissions_existing'][$key])
            ? (string) $source['role_permissions_existing'][$key]
            : 'inherit';

        if ($existingValue === 'enable') {
            $existing[$key] = true;
        } elseif ($existingValue === 'disable') {
            $existing[$key] = false;
        }
    }

    return [
        'default' => $default,
        'existing' => $existing,
    ];
}

function admin_roles_collect_role_data(array $source, bool $expectName): array
{
    $data = [];
    if ($expectName) {
        $data['name'] = (string) ($source['role_name'] ?? '');
    }
    $data['display_name'] = (string) ($source['role_display_name'] ?? '');
    $data['description'] = (string) ($source['role_description'] ?? '');
    $data['display_in_profile'] = !empty($source['role_display_in_profile']);
    $data['badge'] = admin_roles_collect_badge_data($source);
    $data['permissions'] = admin_roles_collect_permissions($source);

    return $data;
}

$currentUser = auth_require_admin();
auth_start_session();

$alerts = $_SESSION['admin_roles_alerts'] ?? [];
$errors = $_SESSION['admin_roles_errors'] ?? [];
unset($_SESSION['admin_roles_alerts'], $_SESSION['admin_roles_errors']);

try {
    $pdo = remoteaccessor_pdo();
    roles_ensure_schema($pdo);
} catch (Throwable $exception) {
    remoteaccessor_render_error(
        'Błąd bazy danych',
        'Nie udało się nawiązać połączenia z bazą danych ról.',
        500,
        $exception,
        null,
        null,
        remoteaccessor_url('Admin/roles.php')
    );
}

$csrfToken = auth_generate_csrf();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? trim((string) $_POST['action']) : '';
    $token = isset($_POST['csrf']) ? (string) $_POST['csrf'] : '';
    $redirectUrl = remoteaccessor_url('Admin/roles.php');

    try {
        if (!auth_validate_csrf($token)) {
            throw new InvalidArgumentException('Sesja wygasła. Odśwież stronę i spróbuj ponownie.');
        }

        switch ($action) {
            case 'create_role':
                $roleData = admin_roles_collect_role_data($_POST, true);
                roles_create_role($pdo, $roleData);
                $_SESSION['admin_roles_alerts'] = ['Nowa rola została dodana.'];
                break;

            case 'update_role':
                $roleId = isset($_POST['role_id']) ? (int) $_POST['role_id'] : 0;
                if ($roleId <= 0) {
                    throw new InvalidArgumentException('Nieprawidłowe ID roli.');
                }
                $roleData = admin_roles_collect_role_data($_POST, false);
                roles_update_role($pdo, $roleId, $roleData);
                $_SESSION['admin_roles_alerts'] = ['Zapisano zmiany roli.'];
                break;

            case 'delete_role':
                $roleId = isset($_POST['role_id']) ? (int) $_POST['role_id'] : 0;
                if ($roleId <= 0) {
                    throw new InvalidArgumentException('Nieprawidłowe ID roli.');
                }
                roles_delete_role($pdo, $roleId);
                $_SESSION['admin_roles_alerts'] = ['Rola została usunięta.'];
                break;

            default:
                throw new InvalidArgumentException('Nieznana operacja.');
        }
    } catch (Throwable $exception) {
        $_SESSION['admin_roles_errors'] = [$exception->getMessage()];
    }

    header('Location: ' . $redirectUrl);
    exit;
}

$roles = roles_fetch_all($pdo);
$permissionDefinitions = roles_permission_definitions();
$permissionGroups = [];
foreach ($permissionDefinitions as $key => $definition) {
    $group = $definition['group'] ?? 'Pozostałe';
    if (!isset($permissionGroups[$group])) {
        $permissionGroups[$group] = [];
    }
    $permissionGroups[$group][$key] = $definition;
}

$totalRoles = count($roles);
$totalMembers = 0;
$profileVisibleRoles = 0;
$defaultRolesCount = 0;
foreach ($roles as $role) {
    $totalMembers += (int) ($role['member_count'] ?? 0);
    if (!empty($role['display_in_profile'])) {
        $profileVisibleRoles++;
    }
    if (!empty($role['is_default'])) {
        $defaultRolesCount++;
    }
}

admin_page_start(
    'Panel administratora – Zarządzanie rolami',
    $currentUser,
    'roles',
    [
        'subtitle' => 'Twórz role, konfiguruj uprawnienia i nadaj im wygląd odznak',
        'page_id' => 'admin-roles',
        'scripts' => ['admin-roles.js'],
    ]
);
?>
<section class="dashboard-hero">
    <div>
        <h1>Zarządzanie rolami</h1>
        <p>Definiuj role użytkowników, konfiguruj ich uprawnienia oraz wygląd odznak wyświetlanych w systemie.</p>
    </div>
    <dl class="dashboard-hero__meta">
        <div>
            <dt>Liczba ról</dt>
            <dd><?= $totalRoles ?></dd>
        </div>
        <div>
            <dt>Członkowie ról</dt>
            <dd><?= number_format($totalMembers, 0, ',', ' ') ?></dd>
        </div>
        <div>
            <dt>Widoczne w profilach</dt>
            <dd><?= $profileVisibleRoles ?></dd>
        </div>
    </dl>
</section>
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
<section class="dashboard-actions">
    <h2>Role w systemie</h2>
    <p>Zarządzaj rolami i przypisuj im uprawnienia, które będą obowiązywać przy nadawaniu dostępu do agentów.</p>
    <div class="dashboard-actions__buttons">
        <button type="button" class="btn btn--primary" data-role-create-open>Dodaj nową rolę</button>
    </div>
</section>
<section class="dashboard-card">
    <?php if (!$roles): ?>
        <p>Brak zdefiniowanych ról.</p>
    <?php else: ?>
        <div class="role-table-wrapper">
            <table class="dashboard-table role-table">
                <thead>
                    <tr>
                        <th>Rola</th>
                        <th>Uprawnienia domyślne</th>
                        <th>Modyfikacje istniejących agentów</th>
                        <th>Widoczność w profilu</th>
                        <th>Członkowie</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($roles as $role): ?>
                        <?php
                        $badgeStyle = roles_style_attribute($role['badge_tokens']);
                        $badgeDataAttrs = roles_badge_data_attribute_string($role['badge_tokens']);
                        $summary = roles_permissions_summary($role);
                        $defaultPermissionsData = [];
                        foreach ($role['permissions']['default'] ?? [] as $key => $value) {
                            if (!empty($value)) {
                                $defaultPermissionsData[$key] = true;
                            }
                        }
                        $existingPermissionsData = [];
                        foreach ($role['permissions']['existing'] ?? [] as $key => $value) {
                            if ($value === true) {
                                $existingPermissionsData[$key] = 'enable';
                            } elseif ($value === false) {
                                $existingPermissionsData[$key] = 'disable';
                            }
                        }
                        $badgeConfig = $role['badge_config'];
                        $colorConfig = json_encode($badgeConfig['color']['colors'] ?? [], JSON_UNESCAPED_SLASHES);
                        $borderColorsConfig = json_encode($badgeConfig['border']['background']['colors'] ?? [], JSON_UNESCAPED_SLASHES);
                        $glowColorsConfig = json_encode($badgeConfig['glow']['colors'] ?? [], JSON_UNESCAPED_SLASHES);
                        ?>
                        <tr>
                            <td class="role-table__name">
                                <span class="role-badge-wrapper" style="<?= htmlspecialchars($badgeStyle) ?>"<?= $badgeDataAttrs ?>>
                                    <span class="role-badge"><?= htmlspecialchars($role['display_name']) ?></span>
                                </span>
                                <?php if (!empty($role['is_default'])): ?>
                                    <span class="role-table__tag role-table__tag--default">Domyślna rola</span>
                                <?php endif; ?>
                                <?php if (!empty($role['description'])): ?>
                                    <p class="role-table__description"><?= htmlspecialchars($role['description']) ?></p>
                                <?php endif; ?>
                            </td>
                            <td class="role-table__permissions">
                                <?php if (!$summary['default']): ?>
                                    <span class="role-table__muted">Brak</span>
                                <?php else: ?>
                                    <ul class="role-table__list">
                                        <?php foreach ($summary['default'] as $label): ?>
                                            <li><?= htmlspecialchars($label) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </td>
                            <td class="role-table__permissions">
                                <?php if (!$summary['existing']): ?>
                                    <span class="role-table__muted">Bez zmian</span>
                                <?php else: ?>
                                    <ul class="role-table__list">
                                        <?php foreach ($summary['existing'] as $entry): ?>
                                            <li>
                                                <?= htmlspecialchars($entry['label']) ?>:
                                                <strong><?= $entry['value'] === true ? 'Włącz' : 'Wyłącz' ?></strong>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </td>
                            <td><?= !empty($role['display_in_profile']) ? 'Tak' : 'Nie' ?></td>
                            <td><?= number_format((int) ($role['member_count'] ?? 0), 0, ',', ' ') ?></td>
                            <td class="role-table__actions">
                                <button
                                    type="button"
                                    class="btn btn--ghost"
                                    data-role-edit
                                    data-role-id="<?= (int) $role['id'] ?>"
                                    data-role-name="<?= htmlspecialchars($role['name']) ?>"
                                    data-role-display="<?= htmlspecialchars($role['display_name']) ?>"
                                    data-role-description="<?= htmlspecialchars($role['description'] ?? '') ?>"
                                    data-role-display-profile="<?= !empty($role['display_in_profile']) ? '1' : '0' ?>"
                                    data-role-color-type="<?= htmlspecialchars($badgeConfig['color']['type'] ?? 'static') ?>"
                                    data-role-colors='<?= htmlspecialchars($colorConfig, ENT_QUOTES) ?>'
                                    data-role-border-type="<?= htmlspecialchars($badgeConfig['border']['type'] ?? 'none') ?>"
                                    data-role-border-color-type="<?= htmlspecialchars($badgeConfig['border']['background']['type'] ?? 'none') ?>"
                                    data-role-border-colors='<?= htmlspecialchars($borderColorsConfig, ENT_QUOTES) ?>'
                                    data-role-glow-type="<?= htmlspecialchars($badgeConfig['glow']['type'] ?? 'none') ?>"
                                    data-role-glow-colors='<?= htmlspecialchars($glowColorsConfig, ENT_QUOTES) ?>'
                                    data-role-permissions-default='<?= htmlspecialchars(json_encode($defaultPermissionsData, JSON_UNESCAPED_SLASHES), ENT_QUOTES) ?>'
                                    data-role-permissions-existing='<?= htmlspecialchars(json_encode($existingPermissionsData, JSON_UNESCAPED_SLASHES), ENT_QUOTES) ?>'
                                >Edytuj</button>
                                <form method="post" class="role-table__delete" onsubmit="return confirm('Czy na pewno usunąć tę rolę?');">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
                                    <input type="hidden" name="action" value="delete_role">
                                    <input type="hidden" name="role_id" value="<?= (int) $role['id'] ?>">
                                    <button type="submit" class="btn btn--ghost"<?= !empty($role['is_default']) ? ' disabled' : '' ?>>Usuń</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<div class="modal" data-role-modal hidden>
    <div class="modal__dialog">
        <button type="button" class="modal__close" aria-label="Zamknij" data-role-modal-dismiss></button>
        <header class="modal__header">
            <h2 data-role-modal-title>Dodaj nową rolę</h2>
            <p>Zdefiniuj szczegóły roli oraz przypisz jej domyślne uprawnienia.</p>
        </header>
        <section class="modal__body">
            <form method="post" class="role-form" data-role-form>
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
                <input type="hidden" name="action" value="create_role" data-role-action>
                <input type="hidden" name="role_id" value="" data-role-id>
                <div class="role-form__row role-form__row--two">
                    <div class="role-form__group">
                        <label for="role-name">Nazwa systemowa</label>
                        <input type="text" id="role-name" name="role_name" placeholder="np. owner" autocomplete="off" required>
                        <p class="role-form__note">Używana w systemie, bez spacji (małe litery, cyfry, myślniki).</p>
                    </div>
                    <div class="role-form__group">
                        <label for="role-display-name">Wyświetlana nazwa</label>
                        <input type="text" id="role-display-name" name="role_display_name" placeholder="np. Właściciel" required>
                    </div>
                </div>
                <div class="role-form__group">
                    <label for="role-description">Opis roli</label>
                    <textarea id="role-description" name="role_description" rows="3" placeholder="Krótki opis celu tej roli"></textarea>
                </div>
                <div class="role-form__group role-form__group--checkbox">
                    <label>
                        <input type="checkbox" name="role_display_in_profile" value="1" checked>
                        Wyświetlaj odznakę roli w profilu publicznym użytkownika
                    </label>
                </div>
                <div class="role-preview" data-role-preview-wrapper>
                    <h3>Podgląd odznaki</h3>
                    <div class="role-preview__sample">
                        <span class="role-badge-wrapper" data-role-preview style="<?= htmlspecialchars(roles_style_attribute(roles_badge_tokens(roles_default_badge_config()))) ?>">
                            <span class="role-badge" data-role-preview-badge>Nowa rola</span>
                        </span>
                    </div>
                    <p class="role-preview__hint">Zmiana kolorów aktualizuje wygląd odznaki w czasie rzeczywistym.</p>
                </div>
                <div class="role-form__row role-form__row--two">
                    <div class="role-form__group">
                        <label for="role-color-type">Kolor tła odznaki</label>
                        <select id="role-color-type" name="role_color_type" data-role-color-type>
                            <option value="static">Kolor statyczny</option>
                            <option value="gradient-2">Gradient dwukolorowy</option>
                            <option value="gradient-3">Gradient trójkolorowy</option>
                        </select>
                        <p class="role-form__note">Określ, jak ma wyglądać tło odznaki roli.</p>
                    </div>
                    <div class="role-form__group">
                        <label for="role-border-type">Styl obramowania</label>
                        <select id="role-border-type" name="role_border_type" data-role-border-type>
                            <option value="none">Brak obramowania</option>
                            <option value="pill">Zaokrąglona ramka</option>
                            <option value="square">Kwadratowe krawędzie</option>
                        </select>
                        <p class="role-form__note">Wybierz sposób prezentacji obramowania odznaki.</p>
                    </div>
                </div>
                <div class="role-form__group">
                    <label>Kolory tła odznaki</label>
                    <div class="role-form__color-groups">
                        <div class="role-form__color-group" data-role-color-for="role" data-role-color-group="static">
                            <input type="color" name="role_color_primary" value="#38bdf8" data-role-default-color="#38bdf8">
                        </div>
                        <div class="role-form__color-group" data-role-color-for="role" data-role-color-group="gradient-2" hidden>
                            <input type="color" name="role_color_gradient_1" value="#38bdf8" data-role-default-color="#38bdf8" disabled>
                            <input type="color" name="role_color_gradient_2" value="#6366f1" data-role-default-color="#6366f1" disabled>
                        </div>
                        <div class="role-form__color-group" data-role-color-for="role" data-role-color-group="gradient-3" hidden>
                            <input type="color" name="role_color_gradient_3a" value="#38bdf8" data-role-default-color="#38bdf8" disabled>
                            <input type="color" name="role_color_gradient_3b" value="#6366f1" data-role-default-color="#6366f1" disabled>
                            <input type="color" name="role_color_gradient_3c" value="#8b5cf6" data-role-default-color="#8b5cf6" disabled>
                        </div>
                    </div>
                </div>
                <div class="role-form__row role-form__row--two">
                    <div class="role-form__group">
                        <label for="role-border-color-type">Kolor tła obramowania</label>
                        <select id="role-border-color-type" name="role_border_color_type" data-role-border-color-type>
                            <option value="none">Brak obramowania</option>
                            <option value="gradient-2">Gradient dwukolorowy</option>
                            <option value="gradient-3">Gradient trójkolorowy</option>
                        </select>
                    </div>
                    <div class="role-form__group">
                        <label for="role-glow-type">Poświata tekstu</label>
                        <select id="role-glow-type" name="role_glow_type" data-role-glow-type>
                            <option value="none">Brak poświaty</option>
                            <option value="gradient-2">Gradient dwukolorowy</option>
                            <option value="gradient-3">Gradient trójkolorowy</option>
                        </select>
                    </div>
                </div>
                <div class="role-form__row role-form__row--two">
                    <div class="role-form__group">
                        <label>Kolory obramowania</label>
                        <div class="role-form__color-groups">
                            <div class="role-form__color-group" data-role-color-for="border" data-role-color-group="gradient-2" hidden>
                                <input type="color" name="role_border_gradient_1" value="#22d3ee" data-role-default-color="#22d3ee" disabled>
                                <input type="color" name="role_border_gradient_2" value="#6366f1" data-role-default-color="#6366f1" disabled>
                            </div>
                            <div class="role-form__color-group" data-role-color-for="border" data-role-color-group="gradient-3" hidden>
                                <input type="color" name="role_border_gradient_3a" value="#fde047" data-role-default-color="#fde047" disabled>
                                <input type="color" name="role_border_gradient_3b" value="#f97316" data-role-default-color="#f97316" disabled>
                                <input type="color" name="role_border_gradient_3c" value="#f43f5e" data-role-default-color="#f43f5e" disabled>
                            </div>
                        </div>
                    </div>
                    <div class="role-form__group">
                        <label>Kolory poświaty</label>
                        <div class="role-form__color-groups">
                            <div class="role-form__color-group" data-role-color-for="glow" data-role-color-group="gradient-2" hidden>
                                <input type="color" name="role_glow_gradient_1" value="#bae6fd" data-role-default-color="#bae6fd" disabled>
                                <input type="color" name="role_glow_gradient_2" value="#c7d2fe" data-role-default-color="#c7d2fe" disabled>
                            </div>
                            <div class="role-form__color-group" data-role-color-for="glow" data-role-color-group="gradient-3" hidden>
                                <input type="color" name="role_glow_gradient_3a" value="#fde68a" data-role-default-color="#fde68a" disabled>
                                <input type="color" name="role_glow_gradient_3b" value="#f97316" data-role-default-color="#f97316" disabled>
                                <input type="color" name="role_glow_gradient_3c" value="#fb7185" data-role-default-color="#fb7185" disabled>
                            </div>
                        </div>
                    </div>
                </div>
                <section class="role-permissions">
                    <header class="role-permissions__header">
                        <div>Uprawnienie</div>
                        <div>Domyślnie dla nowych agentów</div>
                        <div>Modyfikacja istniejących agentów</div>
                    </header>
                    <?php foreach ($permissionGroups as $groupName => $groupPermissions): ?>
                        <h3 class="role-permissions__group"><?= htmlspecialchars($groupName) ?></h3>
                        <?php foreach ($groupPermissions as $key => $definition): ?>
                            <div class="role-permissions__row">
                                <div class="role-permissions__name">
                                    <strong><?= htmlspecialchars($definition['label']) ?></strong>
                                    <?php if (!empty($definition['description'])): ?>
                                        <p><?= htmlspecialchars($definition['description']) ?></p>
                                    <?php endif; ?>
                                </div>
                                <div class="role-permissions__default">
                                    <label>
                                        <input type="checkbox" name="role_permissions_default[<?= htmlspecialchars($key) ?>]" value="1">
                                        Włącz domyślnie
                                    </label>
                                </div>
                                <div class="role-permissions__existing">
                                    <select name="role_permissions_existing[<?= htmlspecialchars($key) ?>]">
                                        <option value="inherit">Bez zmian</option>
                                        <option value="enable">Włącz</option>
                                        <option value="disable">Wyłącz</option>
                                    </select>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </section>
                <footer class="modal__footer">
                    <button type="submit" class="btn btn--primary" data-role-submit>Dodaj rolę</button>
                    <button type="button" class="btn btn--ghost" data-role-modal-dismiss>Anuluj</button>
                </footer>
            </form>
        </section>
    </div>
</div>
<?php admin_page_end(['scripts' => ['admin-roles.js']]); ?>

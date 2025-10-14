<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);

if (!isset($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_csrf'];

$pdoError = null;
$pdo = null;
$computers = [];

try {
    $pdo = systeminfo_pdo();
    $computers = fetch_computers($pdo);
} catch (Throwable $exception) {
    $pdoError = $exception;
}

$permissionDefinitions = [
    'is_visible' => [
        'group' => 'Widoczność i publikacja',
        'label' => 'Wyświetlaj komputer w panelu użytkownika',
        'description' => 'Po odznaczeniu komputer nie pojawi się w panelu użytkowników. Zostanie oznaczony jako "Zawieszony" tylko w panelu administratora.',
    ],
    'view_metadata' => [
        'group' => 'Widoczność i publikacja',
        'label' => 'Udostępnij metadane systemowe',
        'description' => 'Kontroluje sekcję metadanych. Odznaczenie ukrywa szczegółowe informacje o urządzeniu.',
    ],
    'view_activity' => [
        'group' => 'Widoczność i publikacja',
        'label' => 'Pokazuj aktywność agenta',
        'description' => 'Decyduje o wyświetlaniu historii i statusu agenta użytkownikom.',
    ],
    'view_logs' => [
        'group' => 'Widoczność i publikacja',
        'label' => 'Pozwól przeglądać logi i komunikaty',
        'description' => 'Użytkownicy z tym uprawnieniem widzą sekcje logów, komunikatów oraz alertów.',
    ],
    'can_manage' => [
        'group' => 'Zarządzanie systemem',
        'label' => 'Zdalne zarządzanie komputerem',
        'description' => 'Globalny przełącznik. Po wyłączeniu blokuje wszystkie zdalne akcje, kolejkę poleceń, terminal i zarządzanie energią.',
    ],
    'manage_power' => [
        'group' => 'Zarządzanie systemem',
        'label' => 'Sterowanie zasilaniem i restartem',
        'description' => 'Wymaga włączonego zdalnego zarządzania. Pozwala wysyłać polecenia zasilania (restart, wyłącz).',
        'requires' => ['can_manage'],
    ],
    'manage_terminal' => [
        'group' => 'Zarządzanie systemem',
        'label' => 'Dostęp do terminala/PowerShell',
        'description' => 'Pozwala uruchamiać zdalny terminal oraz powłokę PowerShell w przeglądarce.',
        'requires' => ['can_manage'],
    ],
    'queue_commands' => [
        'group' => 'Zarządzanie systemem',
        'label' => 'Kolejka poleceń i automatyzacje',
        'description' => 'Udostępnia panel do kolejkowania poleceń oraz automatycznych akcji.',
        'requires' => ['can_manage'],
    ],
    'file_manager_access' => [
        'group' => 'Menedżer plików',
        'label' => 'Wejście do menedżera plików',
        'description' => 'Umożliwia otwarcie eksploratora plików w przeglądarce.',
        'requires' => ['can_manage'],
    ],
    'file_upload' => [
        'group' => 'Menedżer plików',
        'label' => 'Wgrywanie nowych plików',
        'description' => 'Zezwala użytkownikom wgrywać pliki na komputer z poziomu przeglądarki.',
        'requires' => ['file_manager_access'],
    ],
    'file_download' => [
        'group' => 'Menedżer plików',
        'label' => 'Pobieranie i podgląd plików',
        'description' => 'Pozwala pobierać pliki oraz generować podgląd z menedżera.',
        'requires' => ['file_manager_access'],
    ],
    'file_delete' => [
        'group' => 'Menedżer plików',
        'label' => 'Usuwanie plików i folderów',
        'description' => 'Uprawnia do trwałego usuwania elementów z poziomu menedżera plików.',
        'requires' => ['file_manager_access'],
    ],
    'file_rename' => [
        'group' => 'Menedżer plików',
        'label' => 'Zmiana nazw plików i katalogów',
        'description' => 'Dokładna kontrola możliwości zmiany nazw w eksploratorze plików.',
        'requires' => ['file_manager_access'],
    ],
    'file_edit' => [
        'group' => 'Menedżer plików',
        'label' => 'Edytor plików tekstowych',
        'description' => 'Umożliwia szybkie edytowanie plików tekstowych z poziomu panelu.',
        'requires' => ['file_manager_access'],
    ],
    'can_rename' => [
        'group' => 'Personalizacja',
        'label' => 'Zmiana nazwy komputera',
        'description' => 'Pozwala użytkownikom zmieniać przyjazną nazwę z poziomu panelu.',
    ],
];

$permissionGroups = [];
foreach ($permissionDefinitions as $key => $definition) {
    $groupName = $definition['group'] ?? 'Pozostałe';
    if (!isset($permissionGroups[$groupName])) {
        $permissionGroups[$groupName] = [];
    }
    $permissionGroups[$groupName][$key] = $definition;
}

$defaults = default_computer_permissions();

$formErrors = [];
$formOverrides = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? '';
    $applicationId = isset($_POST['application_id']) ? trim((string) $_POST['application_id']) : '';
    $customName = isset($_POST['custom_display_name']) ? trim((string) $_POST['custom_display_name']) : '';
    $rawPermissions = isset($_POST['permissions']) && is_array($_POST['permissions']) ? $_POST['permissions'] : [];

    $errors = [];

    if (!hash_equals($csrfToken, $token)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    }

    if ($applicationId === '') {
        $errors[] = 'Brakuje identyfikatora komputera.';
    }

    if ($customName !== '' && function_exists('mb_strlen') && mb_strlen($customName) > 120) {
        $errors[] = 'Własna nazwa może mieć maksymalnie 120 znaków.';
    }

    if (!$pdo || $pdoError) {
        $errors[] = 'Brak połączenia z bazą danych.';
    }

    if ($customName === '') {
        $customName = null;
    }

    $normalizedPermissions = [];
    foreach ($defaults as $key => $default) {
        $value = $rawPermissions[$key] ?? null;
        $normalizedPermissions[$key] = normalize_permission_flag($value, false);
    }

    foreach ($permissionDefinitions as $permissionKey => $definition) {
        if (!empty($definition['requires']) && $normalizedPermissions[$permissionKey]) {
            foreach ($definition['requires'] as $requiredKey) {
                if (empty($normalizedPermissions[$requiredKey])) {
                    $requiredLabel = $permissionDefinitions[$requiredKey]['label'] ?? $requiredKey;
                    $errors[] = sprintf('Uprawnienie "%s" wymaga aktywacji "%s".', $definition['label'], $requiredLabel);
                    break;
                }
            }
        }
    }

    if ($applicationId !== '') {
        $formOverrides[$applicationId] = [
            'custom_display_name' => $customName,
            'permissions' => $normalizedPermissions,
        ];
    }

    if (!$errors && $pdo) {
        try {
            save_custom_display_name($pdo, $applicationId, $customName, true);
            save_computer_permissions($pdo, $applicationId, $normalizedPermissions);

            $_SESSION['admin_flash'] = 'Zapisano uprawnienia dla komputera ' . $applicationId . '.';
            header('Location: ' . $_SERVER['REQUEST_URI']);
            exit;
        } catch (Throwable $exception) {
            $errors[] = 'Nie udało się zapisać zmian: ' . $exception->getMessage();
        }
    }

    if ($errors) {
        if ($applicationId !== '') {
            $formErrors[$applicationId] = $errors;
        } else {
            $formErrors['_global'] = $errors;
        }
    }

    if ($pdo && !$pdoError) {
        try {
            $computers = fetch_computers($pdo);
        } catch (Throwable $exception) {
            $pdoError = $exception;
        }
    }
}

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/../assets/admin.js') ?: time();

$sqlStatements = <<<SQL
CREATE TABLE agent_permissions (
    agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    is_visible TINYINT(1) NOT NULL DEFAULT 1,
    view_metadata TINYINT(1) NOT NULL DEFAULT 1,
    view_activity TINYINT(1) NOT NULL DEFAULT 1,
    view_logs TINYINT(1) NOT NULL DEFAULT 1,
    can_manage TINYINT(1) NOT NULL DEFAULT 1,
    manage_power TINYINT(1) NOT NULL DEFAULT 1,
    manage_terminal TINYINT(1) NOT NULL DEFAULT 1,
    queue_commands TINYINT(1) NOT NULL DEFAULT 1,
    file_manager_access TINYINT(1) NOT NULL DEFAULT 1,
    file_upload TINYINT(1) NOT NULL DEFAULT 1,
    file_download TINYINT(1) NOT NULL DEFAULT 1,
    file_delete TINYINT(1) NOT NULL DEFAULT 1,
    file_rename TINYINT(1) NOT NULL DEFAULT 1,
    file_edit TINYINT(1) NOT NULL DEFAULT 1,
    can_rename TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_agent_permissions_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
);

CREATE TABLE agent_permission_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    agent_id BIGINT UNSIGNED NOT NULL,
    changed_by VARCHAR(255) DEFAULT NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    payload JSON NOT NULL,
    CONSTRAINT fk_agent_permission_audit_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
);
SQL;

$summary = summarize_statuses($computers);
$computersCount = count($computers);
$suspendedCount = 0;
foreach ($computers as $computer) {
    if (($computer['permissions']['is_visible'] ?? true) === false) {
        $suspendedCount++;
    }
}
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Panel administratora – Uprawnienia komputerów</title>
    <link rel="stylesheet" href="../assets/styles.css?v=<?= urlencode((string) $stylesVersion) ?>">
    <script defer src="../assets/admin.js?v=<?= urlencode((string) $scriptVersion) ?>"></script>
</head>
<body class="admin-layout">
<header class="admin-header">
    <div class="admin-header__brand">
        <div class="admin-header__logo">ADM</div>
        <div>
            <h1>Panel administratora</h1>
            <p>Centralne zarządzanie nazwami i uprawnieniami komputerów</p>
        </div>
    </div>
    <nav class="admin-header__actions">
        <a class="btn btn--ghost" href="../index.php">&larr; Powrót do panelu użytkownika</a>
    </nav>
</header>
<main class="admin-content">
    <?php if ($flash): ?>
        <div class="admin-alert admin-alert--success" role="status"><?= htmlspecialchars($flash) ?></div>
    <?php endif; ?>
    <?php if (!empty($formErrors['_global'])): ?>
        <div class="admin-alert admin-alert--error" role="alert">
            <strong>Nie udało się zapisać zmian.</strong>
            <ul>
                <?php foreach ($formErrors['_global'] as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php if ($pdoError): ?>
        <div class="admin-alert admin-alert--error" role="alert">
            <strong>Brak połączenia z bazą danych.</strong>
            <span><?= htmlspecialchars($pdoError->getMessage()) ?></span>
        </div>
    <?php endif; ?>

    <section class="admin-overview">
        <div class="admin-overview__card">
            <h2>Podsumowanie floty</h2>
            <div class="admin-overview__stats">
                <div>
                    <span class="admin-overview__label">Łącznie urządzeń</span>
                    <span class="admin-overview__value"><?= $computersCount ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Aktywne (widoczne)</span>
                    <span class="admin-overview__value"><?= $computersCount - $suspendedCount ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Zawieszone</span>
                    <span class="admin-overview__value admin-overview__value--warning"><?= $suspendedCount ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Online</span>
                    <span class="admin-overview__value admin-overview__value--success"><?= $summary['online'] ?? 0 ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Offline</span>
                    <span class="admin-overview__value admin-overview__value--muted"><?= $summary['offline'] ?? 0 ?></span>
                </div>
            </div>
            <p>Każdy komputer ma własny panel konfiguracji. Możesz szybko zaznaczyć lub odznaczyć wszystkie uprawnienia, a także zweryfikować zależności pomiędzy poszczególnymi sekcjami.</p>
        </div>
        <div class="admin-overview__card">
            <h2>Baza danych – definicja uprawnień</h2>
            <p>W razie potrzeby uruchom poniższe zapytania SQL, aby zaktualizować strukturę bazy danych. Tabela <code>agent_permission_audit</code> pozwala na opcjonalne logowanie zmian.</p>
            <details class="sql-details">
                <summary>Wyświetl polecenia SQL</summary>
                <pre class="sql-details__code"><code><?= htmlspecialchars($sqlStatements) ?></code></pre>
            </details>
        </div>
    </section>

    <section class="admin-grid">
        <?php if (!$computers): ?>
            <p class="empty-state">Brak komputerów do wyświetlenia.</p>
        <?php endif; ?>
        <?php foreach ($computers as $computer): ?>
            <?php
            $applicationId = $computer['application_id'] ?? '';
            $baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer';
            $customName = $computer['custom_display_name'] ?? null;
            $permissions = $computer['permissions'] ?? $defaults;
            $status = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];

            if (isset($formOverrides[$applicationId])) {
                $override = $formOverrides[$applicationId];
                $customName = $override['custom_display_name'];
                foreach ($override['permissions'] as $key => $value) {
                    $permissions[$key] = $value;
                }
            }

            $displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;
            $statusState = htmlspecialchars(strtolower((string) ($status['state'] ?? 'unknown')));
            $statusLabel = htmlspecialchars($status['label'] ?? 'Brak danych');
            $errors = $formErrors[$applicationId] ?? [];
            $isSuspended = !$permissions['is_visible'];
            ?>
            <article class="admin-card<?= $isSuspended ? ' admin-card--suspended' : '' ?>" data-admin-card>
                <header class="admin-card__header">
                    <div class="admin-card__identity">
                        <span class="admin-card__state admin-card__state--<?= $statusState ?>" aria-hidden="true"></span>
                        <div>
                            <h2><?= htmlspecialchars($displayName) ?></h2>
                            <p class="admin-card__meta">ID agenta: <strong><?= htmlspecialchars($applicationId) ?></strong></p>
                        </div>
                    </div>
                    <div class="admin-card__toolbar">
                        <button type="button" class="btn btn--ghost" data-card-action="expand">Rozwiń sekcje</button>
                        <button type="button" class="btn btn--ghost" data-card-action="collapse">Zwiń sekcje</button>
                    </div>
                </header>
                <div class="admin-card__status" data-suspension-indicator>
                    <span class="status-chip status-chip--<?= $statusState ?>" data-status-chip data-default-label="<?= $statusLabel ?>" data-default-class="status-chip--<?= $statusState ?>"><?= $statusLabel ?></span>
                    <span class="status-chip status-chip--suspended" data-suspended-chip <?= $isSuspended ? '' : 'hidden' ?>>Zawieszony (niewidoczny dla użytkowników)</span>
                </div>
                <div class="admin-card__alert" data-permission-alert hidden></div>
                <form method="post" class="admin-card__form" novalidate>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                    <div class="form-row">
                        <div class="form-field">
                            <label for="custom_display_name_<?= htmlspecialchars($applicationId) ?>">Wyświetlana nazwa</label>
                            <input
                                type="text"
                                id="custom_display_name_<?= htmlspecialchars($applicationId) ?>"
                                name="custom_display_name"
                                maxlength="120"
                                value="<?= htmlspecialchars($customName ?? '') ?>"
                                placeholder="Pozostaw puste, aby użyć nazwy systemowej"
                            >
                            <p class="form-field__hint">Nazwa systemowa: <?= htmlspecialchars($baseName) ?>.</p>
                        </div>
                        <div class="form-field form-field--actions">
                            <span class="form-field__label">Szybkie akcje</span>
                            <div class="quick-actions">
                                <button type="button" class="chip" data-card-action="select-all">Zaznacz wszystko</button>
                                <button type="button" class="chip chip--ghost" data-card-action="clear-all">Odznacz wszystko</button>
                            </div>
                        </div>
                    </div>
                    <div class="permission-groups">
                        <?php foreach ($permissionGroups as $groupName => $groupPermissions): ?>
                            <?php
                            $enabledCount = 0;
                            $groupTotal = count($groupPermissions);
                            foreach ($groupPermissions as $permissionKey => $definition) {
                                if (!empty($permissions[$permissionKey])) {
                                    $enabledCount++;
                                }
                            }
                            ?>
                            <details class="permission-group" data-permission-group open>
                                <summary>
                                    <span><?= htmlspecialchars($groupName) ?></span>
                                    <span class="permission-group__counter" data-group-counter><?= $enabledCount ?> / <?= $groupTotal ?></span>
                                </summary>
                                <div class="permission-group__body">
                                    <?php foreach ($groupPermissions as $permissionKey => $definition): ?>
                                        <?php
                                        $isChecked = !empty($permissions[$permissionKey]);
                                        $requires = $definition['requires'] ?? [];
                                        $requiresAttr = $requires ? htmlspecialchars(implode(',', $requires)) : '';
                                        $inputId = $permissionKey . '_' . md5($applicationId);
                                        ?>
                                        <label class="permission-toggle<?= $isChecked ? ' is-active' : '' ?>" data-permission-row data-permission-key="<?= htmlspecialchars($permissionKey) ?>" data-permission-label="<?= htmlspecialchars($definition['label']) ?>">
                                            <input
                                                type="checkbox"
                                                class="permission-toggle__control"
                                                id="<?= htmlspecialchars($inputId) ?>"
                                                name="permissions[<?= htmlspecialchars($permissionKey) ?>]"
                                                value="1"
                                                <?= $isChecked ? 'checked' : '' ?>
                                                <?= $requiresAttr ? 'data-requires="' . $requiresAttr . '"' : '' ?>
                                                data-permission-input
                                            >
                                            <span class="permission-toggle__switch" aria-hidden="true">
                                                <span class="permission-toggle__thumb"></span>
                                                <span class="permission-toggle__option permission-toggle__option--on">TAK</span>
                                                <span class="permission-toggle__option permission-toggle__option--off">NIE</span>
                                            </span>
                                            <span class="permission-toggle__content">
                                                <span class="permission-toggle__title"><?= htmlspecialchars($definition['label']) ?></span>
                                                <span class="permission-toggle__description"><?= htmlspecialchars($definition['description']) ?></span>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </details>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($errors): ?>
                        <div class="admin-alert admin-alert--error" role="alert">
                            <ul>
                                <?php foreach ($errors as $error): ?>
                                    <li><?= htmlspecialchars($error) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <footer class="admin-card__footer">
                        <button type="submit" class="btn btn--primary">Zapisz uprawnienia</button>
                    </footer>
                </form>
            </article>
        <?php endforeach; ?>
    </section>
</main>
</body>
</html>

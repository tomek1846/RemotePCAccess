<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

$upcomingStatusNote = 'Zaimplementowane wkrótce';

function admin_audit_log_path(): string
{
    return __DIR__ . '/../storage/admin_audit.log';
}

function log_admin_change(string $action, array $context = []): void
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;

    $entry = [
        'time' => gmdate('c'),
        'action' => $action,
        'ip' => $ip,
    ];

    if ($forwarded) {
        $entry['forwarded_for'] = $forwarded;
    }

    if ($context) {
        $entry['context'] = $context;
    }

    $logPath = admin_audit_log_path();
    $directory = dirname($logPath);
    if (!is_dir($directory)) {
        return;
    }

    $payload = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        return;
    }

    @file_put_contents($logPath, $payload . PHP_EOL, FILE_APPEND | LOCK_EX);
}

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
        'group' => 'Widoczność i blokady',
        'label' => 'Wyświetl komputer w panelu użytkownika',
        'description' => 'Po wyłączeniu komputer znika z panelu pracownika i zostaje oznaczony jako zawieszony w administracji.',
        'quick_actions_exempt' => true,
    ],
    'can_manage' => [
        'group' => 'Widoczność i blokady',
        'label' => 'Zarządzanie agentem',
        'description' => 'Pozwala administratorom na zmianę ustawień agenta oraz dostęp do jego modułów.',
        'quick_actions_exempt' => true,
    ],
    'global_lockdown' => [
        'group' => 'Widoczność i blokady',
        'label' => 'Całkowita blokada komputera',
        'description' => 'Wyłącza wszystkie moduły, ukrywa komputer i pozostawia użytkownikowi jedynie komunikat o blokadzie.',
        'quick_actions_exempt' => true,
    ],
    'remote_clipboard' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Synchronizacja schowka',
        'description' => 'Pozwala kopiować i wklejać tekst między komputerem a przeglądarką.',
        'status_note' => $upcomingStatusNote,
    ],
    'remote_support' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Zdalne wsparcie i nagrania',
        'description' => 'Odblokowuje sesje wsparcia na żywo, nagrywanie i podgląd pulpitu.',
        'status_note' => $upcomingStatusNote,
    ],
    'remote_chat' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Czat operator ↔ użytkownik',
        'description' => 'Pozwala prowadzić dwukierunkową rozmowę podczas sesji wsparcia.',
        'requires' => ['remote_support'],
        'status_note' => $upcomingStatusNote,
    ],
    'allow_remote_camera' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Zdalna kamera',
        'description' => 'Pozwala włączyć podgląd z kamery internetowej urządzenia.',
        'requires' => ['remote_support'],
        'status_note' => $upcomingStatusNote,
    ],
    'allow_microphone' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Dostęp do mikrofonu',
        'description' => 'Umożliwia odsłuch mikrofonu w trakcie sesji wsparcia.',
        'requires' => ['remote_support'],
        'status_note' => $upcomingStatusNote,
    ],
    'allow_screen_streaming' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Strumieniowanie pulpitu na żywo',
        'description' => 'Pozwala transmitować obraz ekranu w trybie tylko do odczytu.',
        'requires' => ['remote_support'],
        'status_note' => $upcomingStatusNote,
    ],
    'allow_task_scheduling' => [
        'group' => 'Automatyzacja i skrypty',
        'label' => 'Planowanie zadań',
        'description' => 'Pozwala tworzyć harmonogramy zadań wykonywanych przez agenta.',
        'status_note' => $upcomingStatusNote,
    ],
    'allow_registry_edit' => [
        'group' => 'Automatyzacja i skrypty',
        'label' => 'Edytor rejestru systemu',
        'description' => 'Odblokowuje dostęp do zdalnego edytora rejestru Windows.',
        'status_note' => $upcomingStatusNote,
    ],
    'allow_script_execution' => [
        'group' => 'Automatyzacja i skrypty',
        'label' => 'Uruchamianie skryptów niestandardowych',
        'description' => 'Pozwala wysyłać i uruchamiać skrypty PowerShell/Bash w tle.',
        'status_note' => $upcomingStatusNote,
    ],
    'manage_processes' => [
        'group' => 'Operacje systemowe',
        'label' => 'Menedżer procesów',
        'description' => 'Pozwala przeglądać i zdalnie kończyć procesy uruchomione na komputerze.',
        'status_note' => $upcomingStatusNote,
    ],
    'manage_services' => [
        'group' => 'Operacje systemowe',
        'label' => 'Kontrola usług systemowych',
        'description' => 'Włącza możliwość uruchamiania i zatrzymywania usług Windows/Linux.',
        'status_note' => $upcomingStatusNote,
    ],
    'manage_updates' => [
        'group' => 'Operacje systemowe',
        'label' => 'Zarządzanie aktualizacjami',
        'description' => 'Pozwala wymuszać aktualizacje systemowe oraz planować instalacje poprawek.',
        'status_note' => $upcomingStatusNote,
    ],
    'manage_software' => [
        'group' => 'Operacje systemowe',
        'label' => 'Instalacja i odinstalowanie oprogramowania',
        'description' => 'Udostępnia katalog aplikacji oraz możliwość zdalnej instalacji/usunięcia programów.',
        'status_note' => $upcomingStatusNote,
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

$editablePermissionKeys = array_keys($permissionDefinitions);
$temporarilyDisabledPermissionKeys = array_values(array_intersect($editablePermissionKeys, temporarily_disabled_permission_keys()));

$computersIndex = [];
foreach ($computers as $computerRow) {
    $id = $computerRow['application_id'] ?? null;
    if ($id !== null && $id !== '') {
        $computersIndex[$id] = $computerRow;
    }
}

$defaults = default_computer_permissions();

$formErrors = [];
$formOverrides = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? '';
    $applicationId = isset($_POST['application_id']) ? trim((string) $_POST['application_id']) : '';
    $action = isset($_POST['action']) ? strtolower(trim((string) $_POST['action'])) : 'save';

    $errors = [];

    if (!hash_equals($csrfToken, $token)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    }

    if ($applicationId === '') {
        $errors[] = 'Brakuje identyfikatora komputera.';
    }

    if (!$pdo || $pdoError) {
        $errors[] = 'Brak połączenia z bazą danych.';
    }

    if ($action === 'delete') {
        $computerSnapshot = $applicationId !== '' && isset($computersIndex[$applicationId])
            ? $computersIndex[$applicationId]
            : null;
        if (!$errors && $pdo) {
            try {
                delete_computer($pdo, $applicationId);
                log_admin_change('delete_computer', [
                    'application_id' => $applicationId,
                    'custom_display_name' => $computerSnapshot['custom_display_name'] ?? null,
                ]);
                $_SESSION['admin_flash'] = 'Komputer ' . $applicationId . ' został całkowicie usunięty z systemu.';
                header('Location: ' . $_SERVER['REQUEST_URI']);
                exit;
            } catch (Throwable $exception) {
                $errors[] = 'Nie udało się usunąć komputera: ' . $exception->getMessage();
            }
        }

        if ($errors) {
            if ($applicationId !== '') {
                $formErrors[$applicationId] = $errors;
            } else {
                $formErrors['_global'] = $errors;
            }
        }
    } else {
        $customName = isset($_POST['custom_display_name']) ? trim((string) $_POST['custom_display_name']) : '';
        $rawPermissions = isset($_POST['permissions']) && is_array($_POST['permissions']) ? $_POST['permissions'] : [];
        $previousCustomName = null;

        if ($customName !== '' && function_exists('mb_strlen') && mb_strlen($customName) > 120) {
            $errors[] = 'Własna nazwa może mieć maksymalnie 120 znaków.';
        }

        if ($customName === '') {
            $customName = null;
        }

        $currentPermissions = $defaults;
        if ($applicationId !== '' && isset($computersIndex[$applicationId])) {
            $existing = $computersIndex[$applicationId]['permissions'] ?? null;
            $previousCustomName = $computersIndex[$applicationId]['custom_display_name'] ?? null;
            if (is_array($existing)) {
                $currentPermissions = array_merge($currentPermissions, $existing);
            }
        }

        $normalizedPermissions = [];
        foreach ($defaults as $key => $default) {
            $currentValue = array_key_exists($key, $currentPermissions)
                ? (bool) $currentPermissions[$key]
                : (bool) $default;

            if (!in_array($key, $editablePermissionKeys, true)) {
                $normalizedPermissions[$key] = $currentValue;
                continue;
            }

            if (in_array($key, $temporarilyDisabledPermissionKeys, true)) {
                $normalizedPermissions[$key] = false;
                continue;
            }

            if (array_key_exists($key, $rawPermissions)) {
                $normalizedPermissions[$key] = normalize_permission_flag($rawPermissions[$key], $currentValue);
            } else {
                $normalizedPermissions[$key] = $currentValue;
            }
        }

        $permissionChanges = [];
        foreach ($permissionDefinitions as $permissionKey => $definition) {
            if (!empty($definition['requires']) && !empty($normalizedPermissions[$permissionKey])) {
                foreach ($definition['requires'] as $requiredKey) {
                    if (empty($normalizedPermissions[$requiredKey])) {
                        $requiredLabel = $permissionDefinitions[$requiredKey]['label'] ?? $requiredKey;
                        $errors[] = sprintf('Uprawnienie "%s" wymaga aktywacji "%s".', $definition['label'], $requiredLabel);
                        break;
                    }
                }
            }

            $previousValue = array_key_exists($permissionKey, $currentPermissions)
                ? (bool) $currentPermissions[$permissionKey]
                : null;
            if ($previousValue !== $normalizedPermissions[$permissionKey]) {
                $permissionChanges[$permissionKey] = [
                    'from' => $previousValue,
                    'to' => $normalizedPermissions[$permissionKey],
                ];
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

                $logContext = [
                    'application_id' => $applicationId,
                ];

                if ($previousCustomName !== $customName) {
                    $logContext['custom_display_name'] = [
                        'from' => $previousCustomName,
                        'to' => $customName,
                    ];
                }

                if ($permissionChanges) {
                    $logContext['permission_changes'] = $permissionChanges;
                }

                log_admin_change('save_permissions', $logContext);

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

$summary = summarize_statuses($computers);
$computersCount = count($computers);
$suspendedCount = $summary['suspended'] ?? 0;
$lockdownCount = 0;
foreach ($computers as $computer) {
    if (!empty($computer['permissions']['global_lockdown'])) {
        $lockdownCount++;
    }
}
$activeVisibleCount = max(0, $computersCount - $suspendedCount);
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
                    <span class="admin-overview__value"><?= $activeVisibleCount ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Zawieszone</span>
                    <span class="admin-overview__value admin-overview__value--warning"><?= $suspendedCount ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Całkowicie zablokowane</span>
                    <span class="admin-overview__value admin-overview__value--danger"><?= $lockdownCount ?></span>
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
            <p>Każdy komputer ma własny panel konfiguracji. Wykorzystaj przełączniki do szybkiego budowania profili uprawnień – zależności oraz blokady są sprawdzane na bieżąco.</p>
        </div>
        <div class="admin-overview__card admin-overview__card--info">
            <h2>Bezpieczeństwo i strefa administracyjna</h2>
            <ul class="admin-overview__list">
                <li><strong>Całkowita blokada</strong> wyłącza wszystkie moduły i automatycznie ukrywa komputer przed użytkownikami.</li>
                <li>W każdej karcie znajdziesz <em>Strefę zagrożenia</em> umożliwiającą trwałe usunięcie komputera z systemu.</li>
                <li>Rozszerzone uprawnienia (procesy, aktualizacje, multimedia) pozwalają precyzyjnie sterować dostępem operacyjnym.</li>
            </ul>
            <p class="admin-overview__hint">Zmiany wymagają zapisu. Blokady oraz usunięcia są logowane natychmiast po zatwierdzeniu formularza.</p>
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
            $originalPermissions = $permissions;
            $status = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];

            if (isset($formOverrides[$applicationId])) {
                $override = $formOverrides[$applicationId];
                $customName = $override['custom_display_name'];
                foreach ($override['permissions'] as $key => $value) {
                    $permissions[$key] = $value;
                }
            }

            $displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;
            $statusStateRaw = strtolower((string) ($status['state'] ?? 'unknown'));
            $statusState = htmlspecialchars($statusStateRaw);
            $statusLabel = htmlspecialchars($status['label'] ?? 'Brak danych');
            $errors = $formErrors[$applicationId] ?? [];
            $pendingLockdown = !empty($permissions['global_lockdown']);
            $isVisible = array_key_exists('is_visible', $permissions) ? (bool) $permissions['is_visible'] : true;
            $pendingSuspended = !$isVisible || $pendingLockdown;
            $originalSuspended = $statusStateRaw === 'suspended';
            $originalLockdown = !empty($originalPermissions['global_lockdown']);
            $articleClasses = 'admin-card';
            if ($pendingSuspended) {
                $articleClasses .= ' admin-card--suspended';
            }
            if ($pendingLockdown) {
                $articleClasses .= ' admin-card--lockdown';
            }
            ?>
            <article class="<?= $articleClasses ?>" data-admin-card data-current-suspension="<?= $originalSuspended ? '1' : '0' ?>" data-current-lockdown="<?= $originalLockdown ? '1' : '0' ?>">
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
                    <span class="status-chip status-chip--suspended" data-suspended-chip <?= $pendingSuspended ? '' : 'hidden' ?>>Zawieszony (niewidoczny dla użytkowników)</span>
                    <span class="status-chip status-chip--lockdown" data-lockdown-chip <?= $pendingLockdown ? '' : 'hidden' ?>>Całkowita blokada aktywna</span>
                </div>
                <div class="admin-card__status-note" data-suspension-note hidden></div>
                <div class="admin-card__alert" data-permission-alert hidden></div>
                <form method="post" class="admin-card__form" novalidate>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                    <input type="hidden" name="action" value="save">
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
                    </div>
                    <div class="permission-groups">
                        <?php foreach ($permissionGroups as $groupName => $groupPermissions): ?>
                            <?php
                            $enabledCount = 0;
                            $groupTotal = 0;
                            foreach ($groupPermissions as $permissionKey => $definition) {
                                $isTemporarilyDisabled = in_array($permissionKey, $temporarilyDisabledPermissionKeys, true);
                                if (!$isTemporarilyDisabled) {
                                    $groupTotal++;
                                }
                                if (!$isTemporarilyDisabled && !empty($permissions[$permissionKey])) {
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
                                    <?php if ($groupName === 'Widoczność i blokady'): ?>
                                        <div class="permission-group__intro">
                                            <div>
                                                <h3>Szybkie akcje</h3>
                                                <p class="permission-group__intro-note">Sterują wszystkimi modułami poza widocznością i blokadą.</p>
                                            </div>
                                            <div class="permission-group__quick-actions" data-quick-actions>
                                                <button type="button" class="chip" data-card-action="select-all" data-quick-action>Zaznacz wszystko</button>
                                                <button type="button" class="chip chip--ghost" data-card-action="clear-all" data-quick-action>Odznacz wszystko</button>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <?php foreach ($groupPermissions as $permissionKey => $definition): ?>
                                        <?php
                                        $isChecked = !empty($permissions[$permissionKey]);
                                        $requires = $definition['requires'] ?? [];
                                        $requiresAttr = $requires ? htmlspecialchars(implode(',', $requires)) : '';
                                        $inputId = $permissionKey . '_' . md5($applicationId);
                                        $isTemporarilyDisabled = in_array($permissionKey, $temporarilyDisabledPermissionKeys, true);
                                        if ($isTemporarilyDisabled) {
                                            $isChecked = false;
                                        }
                                        $rowClasses = 'permission-toggle' . ($isChecked ? ' is-active' : '');
                                        if (!empty($definition['quick_actions_exempt'])) {
                                            $rowClasses .= ' permission-toggle--primary';
                                        }
                                        if ($isTemporarilyDisabled) {
                                            $rowClasses .= ' is-disabled';
                                        }
                                        $quickExemptAttr = !empty($definition['quick_actions_exempt']) ? ' data-quick-exempt' : '';
                                        $temporaryRowAttr = $isTemporarilyDisabled ? ' data-temporary-disabled="1"' : '';
                                        $temporaryInputAttr = $isTemporarilyDisabled ? ' disabled data-temporary-disabled="1" aria-disabled="true"' : '';
                                        ?>
                                        <label class="<?= $rowClasses ?>" data-permission-row data-permission-key="<?= htmlspecialchars($permissionKey) ?>" data-permission-label="<?= htmlspecialchars($definition['label']) ?>"<?= $temporaryRowAttr ?>>
                                            <input
                                                type="checkbox"
                                                class="permission-toggle__control"
                                                id="<?= htmlspecialchars($inputId) ?>"
                                                name="permissions[<?= htmlspecialchars($permissionKey) ?>]"
                                                value="1"
                                                <?= $isChecked ? 'checked' : '' ?>
                                                <?= $requiresAttr ? 'data-requires="' . $requiresAttr . '"' : '' ?>
                                                data-permission-input<?= $quickExemptAttr ?><?= $temporaryInputAttr ?>
                                            >
                                            <span class="permission-toggle__switch" aria-hidden="true">
                                                <span class="permission-toggle__thumb"></span>
                                                <span class="permission-toggle__option permission-toggle__option--on">TAK</span>
                                                <span class="permission-toggle__option permission-toggle__option--off">NIE</span>
                                            </span>
                                            <span class="permission-toggle__content">
                                                <span class="permission-toggle__title"><?= htmlspecialchars($definition['label']) ?></span>
                                                <span class="permission-toggle__description"><?= htmlspecialchars($definition['description']) ?></span>
                                                <?php if (!empty($definition['status_note'])): ?>
                                                    <span class="permission-toggle__status"><?= htmlspecialchars($definition['status_note']) ?></span>
                                                <?php endif; ?>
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
                <form method="post" class="admin-card__danger" data-confirm="Usunąć komputer <?= htmlspecialchars($displayName) ?>? Tej operacji nie można cofnąć." novalidate>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                    <input type="hidden" name="action" value="delete">
                    <div class="admin-card__danger-body">
                        <div>
                            <h3>Strefa zagrożenia</h3>
                            <p>Usuń wszystkie dane agenta, historię logów oraz konfigurację. Operacja jest natychmiastowa.</p>
                        </div>
                        <button type="submit" class="btn btn--danger">Usuń komputer</button>
                    </div>
                </form>
            </article>
        <?php endforeach; ?>
    </section>
</main>
</body>
</html>

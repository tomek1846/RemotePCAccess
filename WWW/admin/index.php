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
    'view_location' => [
        'group' => 'Widoczność i publikacja',
        'label' => 'Udostępnij lokalizację IP i mapę',
        'description' => 'Pokazuje lokalizację przybliżoną na podstawie IP: miasto, kraj oraz link do mapy.',
    ],
    'view_screenshots' => [
        'group' => 'Widoczność i publikacja',
        'label' => 'Wyświetl zrzuty ekranu i podglądy',
        'description' => 'Pozwala użytkownikom oglądać ostatnie zrzuty ekranu oraz miniatury pulpitu.',
    ],
    'view_performance' => [
        'group' => 'Widoczność i publikacja',
        'label' => 'Pokaż wykresy wydajności',
        'description' => 'Aktywuje prezentację historii obciążenia CPU, RAM i sieci.',
    ],
    'view_security' => [
        'group' => 'Widoczność i publikacja',
        'label' => 'Pokaż stan zabezpieczeń',
        'description' => 'Udostępnia informacje o zaporze, antywirusie oraz szyfrowaniu dysku.',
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
    'manage_processes' => [
        'group' => 'Zarządzanie systemem',
        'label' => 'Menedżer procesów',
        'description' => 'Pozwala przeglądać i zdalnie kończyć procesy uruchomione na komputerze.',
        'requires' => ['can_manage'],
    ],
    'manage_services' => [
        'group' => 'Zarządzanie systemem',
        'label' => 'Kontrola usług systemowych',
        'description' => 'Włącza możliwość uruchamiania i zatrzymywania usług Windows/Linux.',
        'requires' => ['can_manage'],
    ],
    'manage_updates' => [
        'group' => 'Zarządzanie systemem',
        'label' => 'Zarządzanie aktualizacjami',
        'description' => 'Pozwala wymuszać aktualizacje systemowe oraz planować instalacje poprawek.',
        'requires' => ['can_manage'],
    ],
    'manage_software' => [
        'group' => 'Zarządzanie systemem',
        'label' => 'Instalacja i odinstalowanie oprogramowania',
        'description' => 'Udostępnia katalog aplikacji oraz możliwość zdalnej instalacji/usunięcia programów.',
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
    'allow_notifications' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Wysyłanie powiadomień systemowych',
        'description' => 'Pozwala wysyłać użytkownikowi alerty, komunikaty toast i ostrzeżenia.',
    ],
    'allow_user_chat' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Odbieranie wiadomości od użytkownika',
        'description' => 'Udostępnia widget czatu, aby użytkownik komputera mógł poprosić o pomoc.',
    ],
    'remote_clipboard' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Synchronizacja schowka',
        'description' => 'Pozwala kopiować i wklejać tekst między komputerem a przeglądarką.',
        'requires' => ['can_manage'],
    ],
    'remote_support' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Zdalne wsparcie i nagrania',
        'description' => 'Odblokowuje moduł sesji wsparcia na żywo, nagrywanie i podgląd pulpitu.',
        'requires' => ['can_manage', 'allow_notifications'],
    ],
    'remote_chat' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Czat operator ↔ użytkownik',
        'description' => 'Pozwala prowadzić dwukierunkową rozmowę podczas sesji wsparcia.',
        'requires' => ['allow_user_chat'],
    ],
    'lock_input' => [
        'group' => 'Blokady i bezpieczeństwo',
        'label' => 'Blokada klawiatury i myszy',
        'description' => 'Tymczasowo dezaktywuje urządzenia wejścia na komputerze zdalnym.',
        'requires' => ['can_manage'],
    ],
    'lock_screen' => [
        'group' => 'Blokady i bezpieczeństwo',
        'label' => 'Natychmiastowe zablokowanie ekranu',
        'description' => 'Uruchamia blokadę systemu oraz wymusza ekran logowania.',
        'requires' => ['can_manage'],
    ],
    'block_usb_storage' => [
        'group' => 'Blokady i bezpieczeństwo',
        'label' => 'Blokada nośników USB',
        'description' => 'Odmawia montowania nowych dysków USB podczas sesji zdalnej.',
        'requires' => ['can_manage'],
    ],
    'block_network_sharing' => [
        'group' => 'Blokady i bezpieczeństwo',
        'label' => 'Wyłącz udostępnianie w sieci',
        'description' => 'Dezaktywuje udostępnianie plików, drukarek oraz protokoły SMB.',
        'requires' => ['can_manage'],
    ],
    'global_lockdown' => [
        'group' => 'Blokady i bezpieczeństwo',
        'label' => 'Całkowita blokada komputera',
        'description' => 'Natychmiast blokuje wszystkie pozostałe uprawnienia, ukrywa komputer i kończy aktywne sesje.',
    ],
    'allow_task_scheduling' => [
        'group' => 'Automatyzacja i skrypty',
        'label' => 'Planowanie zadań',
        'description' => 'Pozwala tworzyć harmonogramy zadań wykonywanych przez agenta.',
        'requires' => ['queue_commands'],
    ],
    'allow_registry_edit' => [
        'group' => 'Automatyzacja i skrypty',
        'label' => 'Edytor rejestru systemu',
        'description' => 'Odblokowuje dostęp do zdalnego edytora rejestru Windows.',
        'requires' => ['manage_terminal'],
    ],
    'allow_script_execution' => [
        'group' => 'Automatyzacja i skrypty',
        'label' => 'Uruchamianie skryptów niestandardowych',
        'description' => 'Pozwala wysyłać i uruchamiać skrypty PowerShell/Bash w tle.',
        'requires' => ['queue_commands'],
    ],
    'allow_remote_camera' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Zdalna kamera',
        'description' => 'Pozwala włączyć podgląd z kamery internetowej urządzenia.',
        'requires' => ['remote_support'],
    ],
    'allow_microphone' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Dostęp do mikrofonu',
        'description' => 'Umożliwia odsłuch mikrofonu w trakcie sesji wsparcia.',
        'requires' => ['remote_support'],
    ],
    'allow_screen_streaming' => [
        'group' => 'Komunikacja i wsparcie',
        'label' => 'Strumieniowanie pulpitu na żywo',
        'description' => 'Pozwala transmitować obraz ekranu w trybie tylko do odczytu.',
        'requires' => ['remote_support'],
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
        if (!$errors && $pdo) {
            try {
                delete_computer($pdo, $applicationId);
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

        if ($customName !== '' && function_exists('mb_strlen') && mb_strlen($customName) > 120) {
            $errors[] = 'Własna nazwa może mieć maksymalnie 120 znaków.';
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
            if (!empty($definition['requires']) && !empty($normalizedPermissions[$permissionKey])) {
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
            $pendingSuspended = empty($permissions['is_visible']) || $pendingLockdown;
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

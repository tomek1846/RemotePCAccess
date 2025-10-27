<?php
declare(strict_types=1);

use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/agent_updates.php';
require_once __DIR__ . '/layout.php';

$currentUser = auth_require_admin();

function admin_request_wants_json(): bool
{
    $requestedWith = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    if ($requestedWith === 'xmlhttprequest' || $requestedWith === 'fetch') {
        return true;
    }

    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    if ($accept === 'application/json' || strpos($accept, 'application/json') !== false) {
        return true;
    }

    return false;
}

function admin_json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);

if (!isset($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_csrf'];

$pdo = null;
$computers = [];
$updates = [];
$currentUpdate = null;
$updatesError = null;
$updateFormErrors = [];
$updateFormOverrides = [
    'version' => '',
    'release_date' => '',
    'changelog' => '',
    'recommended' => false,
];
$wantsJson = admin_request_wants_json();

try {
    $pdo = remoteaccesor_pdo();
    $computers = fetch_computers($pdo);
    try {
        ensure_agent_updates_storage();
        $updates = agent_updates_fetch_all($pdo);
        $currentUpdate = agent_updates_current($pdo);
    } catch (Throwable $updatesException) {
        $updatesError = $updatesException->getMessage();
    }
} catch (Throwable $exception) {
    if ($wantsJson) {
        admin_json_response([
            'success' => false,
            'message' => 'Nie udało się pobrać listy komputerów.',
            'errors' => [$exception->getMessage()],
        ], 500);
    }

    remoteaccesor_render_error(
        'Błąd bazy danych',
        'Nie udało się pobrać listy komputerów.',
        500,
        $exception,
        null,
        null,
        remoteaccesor_url('Admin/agents.php')
    );
}

$permissionDefinitions = [
    'global_lockdown' => [
        'group' => 'Blokady dostępu',
        'label' => 'Całkowita blokada dostępu',
        'description' => 'Wyłącza wszystkie moduły i pokazuje użytkownikowi komunikat o blokadzie, ale komputer pozostaje widoczny na liście.',
        'status_note' => 'Użytkownik z listy nadal zobaczy komputer, lecz przy wejściu zobaczy komunikat o blokadzie.',
        'quick_actions_exempt' => true,
    ],
    'is_visible' => [
        'group' => 'Blokady dostępu',
        'label' => 'Wyświetlany w panelu użytkownika',
        'description' => 'Wyłącz, aby ukryć komputer na liście głównej. Osoby z bezpośrednim linkiem nadal wejdą do widoku szczegółowego.',
        'quick_actions_exempt' => true,
    ],
    'home_access' => [
        'group' => 'Strona główna',
        'label' => 'Dostęp do strony głównej komputera',
        'description' => 'Kontroluje możliwość otwarcia strony szczegółowej komputera przez użytkowników panelu.',
    ],
    'can_manage_autostart' => [
        'group' => 'Strona główna',
        'label' => 'Dodawanie do autostartu',
        'description' => 'Zezwala na sterowanie funkcją autostartu agenta (gdy funkcja jest dostępna).',
        'requires' => ['home_access'],
        'visibility_key' => 'home_autostart_visible',
        'visibility_mode' => 'tri',
    ],
    'can_request_admin' => [
        'group' => 'Strona główna',
        'label' => 'Wymuszenia uprawnień administratora',
        'description' => 'Pozwala wysłać polecenie uruchomienia agenta z uprawnieniami administratora.',
        'requires' => ['home_access'],
        'visibility_key' => 'home_admin_request_visible',
        'visibility_mode' => 'tri',
    ],
    'can_manage' => [
        'group' => 'Strona główna',
        'label' => 'Zarządzanie urządzeniem',
        'description' => 'Steruje sekcją zdalnych poleceń oraz powiązanymi akcjami na stronie komputera.',
        'requires' => ['home_access'],
        'visibility_key' => 'home_manage_panel_visible',
        'visibility_mode' => 'tri',
    ],
    'can_rename' => [
        'group' => 'Strona główna',
        'label' => 'Zmiana nazwy komputera',
        'description' => 'Pozwala nadać własną nazwę wyświetlaną użytkownikom panelu.',
        'requires' => ['home_access'],
        'visibility_key' => 'home_rename_visible',
        'visibility_mode' => 'tri',
    ],
    'home_media_zone' => [
        'group' => 'Strona główna',
        'label' => 'Strefa multimediów',
        'description' => 'Pozwala korzystać z podglądu wideo i widżetu multimediów na stronie komputera.',
        'requires' => ['home_access'],
    ],
    'home_agent_info' => [
        'group' => 'Strona główna',
        'label' => 'Informacje o agencie',
        'description' => 'Udostępnia sekcję z danymi technicznymi i statusem agenta.',
        'requires' => ['home_access'],
        'visibility_key' => 'home_agent_info_visible',
        'visibility_mode' => 'tri',
    ],
    'home_credentials' => [
        'group' => 'Strona główna',
        'label' => 'Dane uwierzytelniające',
        'description' => 'Pozwala wyświetlać identyfikator oraz token dostępu agenta.',
        'requires' => ['home_access'],
        'visibility_key' => 'home_credentials_visible',
        'visibility_mode' => 'tri',
    ],
    'home_metadata' => [
        'group' => 'Strona główna',
        'label' => 'Metadane',
        'description' => 'Udostępnia sekcję z dodatkowymi metadanymi agenta.',
        'requires' => ['home_access'],
        'visibility_key' => 'home_metadata_visible',
        'visibility_mode' => 'tri',
    ],
    'file_manager_access' => [
        'group' => 'Menedżer plików',
        'label' => 'Zezwalaj na używanie menedżera',
        'description' => 'Po wyłączeniu menedżer plików nie będzie dostępny dla tego komputera.',
    ],
    'file_manager_rename' => [
        'group' => 'Menedżer plików',
        'label' => 'Zmiana nazw plików i katalogów',
        'description' => 'Kontroluje możliwość zmiany nazw elementów w menedżerze plików.',
        'requires' => ['file_manager_access'],
    ],
    'file_manager_delete' => [
        'group' => 'Menedżer plików',
        'label' => 'Usuwanie plików i katalogów',
        'description' => 'Pozwala usuwać pliki oraz katalogi na zdalnym komputerze.',
        'requires' => ['file_manager_access'],
    ],
    'file_manager_upload' => [
        'group' => 'Menedżer plików',
        'label' => 'Wysyłanie plików i katalogów',
        'description' => 'Pozwala wysyłać pliki z panelu do zdalnego komputera.',
        'requires' => ['file_manager_access'],
    ],
    'file_manager_create' => [
        'group' => 'Menedżer plików',
        'label' => 'Tworzenie katalogów i plików',
        'description' => 'Umożliwia tworzenie nowych katalogów oraz plików tekstowych.',
        'requires' => ['file_manager_access'],
    ],
    'file_manager_download' => [
        'group' => 'Menedżer plików',
        'label' => 'Pobieranie plików',
        'description' => 'Pozwala pobierać pliki z komputera przez menedżera.',
        'requires' => ['file_manager_access'],
    ],
    'file_manager_edit_text' => [
        'group' => 'Menedżer plików',
        'label' => 'Edycja plików w edytorze tekstowym',
        'description' => 'Zezwala na zapisywanie zmian w plikach tekstowych bezpośrednio w edytorze.',
        'requires' => ['file_manager_access', 'file_manager_open_text'],
    ],
    'file_manager_open_text' => [
        'group' => 'Menedżer plików',
        'label' => 'Otwieranie plików w edytorze tekstowym',
        'description' => 'Pozwala podglądać pliki tekstowe w wbudowanym edytorze.',
        'requires' => ['file_manager_access'],
    ],
    'file_manager_open_media' => [
        'group' => 'Menedżer plików',
        'label' => 'Otwieranie plików w odtwarzaczu',
        'description' => 'Umożliwia podgląd plików multimedialnych w przeglądarce.',
        'requires' => ['file_manager_access'],
    ],
    'home_manage_panel_visible' => [
        'group' => 'Strona główna',
        'label' => 'Widoczność panelu zarządzania',
        'description' => 'Steruje widocznością sekcji z poleceniami zdalnymi na stronie komputera.',
        'hidden' => true,
        'quick_actions_exempt' => true,
    ],
    'home_autostart_visible' => [
        'group' => 'Strona główna',
        'label' => 'Widoczność kontroli autostartu',
        'description' => 'Określa, czy opcja autostartu jest prezentowana użytkownikowi.',
        'hidden' => true,
        'quick_actions_exempt' => true,
    ],
    'home_admin_request_visible' => [
        'group' => 'Strona główna',
        'label' => 'Widoczność wymuszenia administratora',
        'description' => 'Pozwala ukryć przycisk wymuszania uprawnień administratora.',
        'hidden' => true,
        'quick_actions_exempt' => true,
    ],
    'home_rename_visible' => [
        'group' => 'Strona główna',
        'label' => 'Widoczność zmiany nazwy',
        'description' => 'Umożliwia ukrycie formularza zmiany nazwy komputera.',
        'hidden' => true,
        'quick_actions_exempt' => true,
    ],
    'home_agent_info_visible' => [
        'group' => 'Strona główna',
        'label' => 'Widoczność informacji o agencie',
        'description' => 'Steruje wyświetlaniem sekcji z informacjami o agencie.',
        'hidden' => true,
        'quick_actions_exempt' => true,
    ],
    'home_credentials_visible' => [
        'group' => 'Strona główna',
        'label' => 'Widoczność danych uwierzytelniających',
        'description' => 'Steruje widocznością sekcji z identyfikatorem i tokenem.',
        'hidden' => true,
        'quick_actions_exempt' => true,
    ],
    'home_metadata_visible' => [
        'group' => 'Strona główna',
        'label' => 'Widoczność metadanych',
        'description' => 'Pozwala ukryć sekcję z metadanymi agenta.',
        'hidden' => true,
        'quick_actions_exempt' => true,
    ],
];

$permissionGroups = [];
foreach ($permissionDefinitions as $key => $definition) {
    if (!empty($definition['hidden'])) {
        continue;
    }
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
    $action = isset($_POST['action']) ? strtolower(trim((string) $_POST['action'])) : '';
    $isUpdateAction = in_array($action, ['create_update', 'delete_update', 'set_current_update', 'toggle_update_recommendation'], true);

    $baseErrors = [];

    if (!hash_equals($csrfToken, $token)) {
        $baseErrors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    }

    if (!$pdo) {
        $baseErrors[] = 'Brak połączenia z bazą danych.';
    }

    if ($isUpdateAction) {
        $updateErrors = $baseErrors;

        if ($action === 'create_update') {
            $version = trim((string) ($_POST['update_version'] ?? ''));
            $releaseRaw = trim((string) ($_POST['update_release_date'] ?? ''));
            $changelog = trim((string) ($_POST['update_changelog'] ?? ''));
            $isRecommended = !empty($_POST['update_recommended']);

            $updateFormOverrides = [
                'version' => $version,
                'release_date' => $releaseRaw,
                'changelog' => $changelog,
                'recommended' => $isRecommended,
            ];

            if ($version === '') {
                $updateErrors[] = 'Podaj numer wersji aktualizacji.';
            }

            if ($changelog === '') {
                $updateErrors[] = 'Lista zmian nie może być pusta.';
            }

            $releaseDate = null;
            if ($releaseRaw !== '') {
                try {
                    $releaseDate = new DateTimeImmutable($releaseRaw);
                } catch (Throwable $exception) {
                    $updateErrors[] = 'Nieprawidłowa data wydania aktualizacji.';
                }
            } else {
                $releaseDate = new DateTimeImmutable('now');
            }

            $releaseDateUtc = null;
            if ($releaseDate instanceof DateTimeImmutable) {
                $releaseDateUtc = $releaseDate->setTimezone(new DateTimeZone('UTC'));
            }

            $fileInfo = $_FILES['update_archive'] ?? null;
            $tmpPath = null;
            $originalName = null;
            $fileSize = null;

            if (!is_array($fileInfo) || ($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $updateErrors[] = 'Prześlij archiwum ZIP z plikami aktualizacji.';
            } else {
                $tmpPath = $fileInfo['tmp_name'] ?? null;
                $originalName = (string) ($fileInfo['name'] ?? '');
                $fileSize = isset($fileInfo['size']) ? (int) $fileInfo['size'] : null;
                $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
                if ($extension !== 'zip') {
                    $updateErrors[] = 'Obsługiwane są wyłącznie archiwa ZIP.';
                } elseif (!$tmpPath || !is_uploaded_file($tmpPath)) {
                    $updateErrors[] = 'Nie udało się przetworzyć przesłanego archiwum.';
                }
            }

            $storedPath = null;
            if (!$updateErrors && $tmpPath) {
                try {
                    $random = bin2hex(random_bytes(6));
                } catch (Throwable $exception) {
                    $random = (string) mt_rand();
                }
                $safeBase = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $version ?: 'update');
                $targetName = gmdate('Ymd_His') . '_' . $random . '_' . $safeBase . '.zip';
                $directory = agent_updates_storage_dir();
                if (!is_dir($directory)) {
                    ensure_agent_updates_storage();
                }
                $storedPath = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $targetName;
                if (!@move_uploaded_file($tmpPath, $storedPath)) {
                    $updateErrors[] = 'Nie udało się zapisać pliku aktualizacji na serwerze.';
                }
            }

            if (!$updateErrors && $storedPath && $releaseDateUtc instanceof DateTimeImmutable) {
                try {
                    agent_updates_create($pdo, $version, $releaseDateUtc, $changelog, $storedPath, $originalName, $fileSize, $isRecommended);
                    admin_log_action('create_agent_update', [
                        'version' => $version,
                        'recommended' => $isRecommended,
                    ]);
                    $_SESSION['admin_flash'] = 'Aktualizacja ' . $version . ' została dodana.';
                    header('Location: ' . $_SERVER['REQUEST_URI']);
                    exit;
                } catch (Throwable $exception) {
                    $updateErrors[] = 'Nie udało się zapisać aktualizacji: ' . $exception->getMessage();
                    if (is_file($storedPath)) {
                        @unlink($storedPath);
                    }
                }
            } elseif ($updateErrors && $storedPath && is_file($storedPath)) {
                @unlink($storedPath);
            }

            $updateFormErrors = $updateErrors;
        } elseif ($action === 'delete_update') {
            $updateId = isset($_POST['update_id']) ? (int) $_POST['update_id'] : 0;
            if ($updateId <= 0) {
                $updateErrors[] = 'Niepoprawny identyfikator aktualizacji.';
            }
            if (!$updateErrors) {
                try {
                    $record = agent_updates_find($pdo, $updateId);
                    $wasCurrent = $record ? !empty($record['is_current']) : false;
                    agent_updates_delete($pdo, $updateId);
                    if ($wasCurrent) {
                        $latestStmt = $pdo->query('SELECT id FROM agent_updates ORDER BY release_date DESC, id DESC LIMIT 1');
                        $latestId = $latestStmt ? $latestStmt->fetchColumn() : false;
                        if ($latestId) {
                            agent_updates_set_current($pdo, (int) $latestId);
                        }
                    }
                    admin_log_action('delete_agent_update', [
                        'update_id' => $updateId,
                        'version' => $record['version'] ?? null,
                    ]);
                    $_SESSION['admin_flash'] = 'Aktualizacja została usunięta.';
                    header('Location: ' . $_SERVER['REQUEST_URI']);
                    exit;
                } catch (Throwable $exception) {
                    $updateErrors[] = 'Nie udało się usunąć aktualizacji: ' . $exception->getMessage();
                }
            }
            if ($updateErrors) {
                $formErrors['_global'] = array_merge($formErrors['_global'] ?? [], $updateErrors);
            }
        } elseif ($action === 'set_current_update') {
            $updateId = isset($_POST['update_id']) ? (int) $_POST['update_id'] : 0;
            if ($updateId <= 0) {
                $updateErrors[] = 'Niepoprawny identyfikator aktualizacji.';
            }
            if (!$updateErrors) {
                try {
                    agent_updates_set_current($pdo, $updateId);
                    admin_log_action('set_current_agent_update', ['update_id' => $updateId]);
                    $_SESSION['admin_flash'] = 'Aktualizacja została oznaczona jako aktualna wersja.';
                    header('Location: ' . $_SERVER['REQUEST_URI']);
                    exit;
                } catch (Throwable $exception) {
                    $updateErrors[] = 'Nie udało się zaktualizować statusu wersji: ' . $exception->getMessage();
                }
            }
            if ($updateErrors) {
                $formErrors['_global'] = array_merge($formErrors['_global'] ?? [], $updateErrors);
            }
        } elseif ($action === 'toggle_update_recommendation') {
            $updateId = isset($_POST['update_id']) ? (int) $_POST['update_id'] : 0;
            $recommended = !empty($_POST['recommended']);
            if ($updateId <= 0) {
                $updateErrors[] = 'Niepoprawny identyfikator aktualizacji.';
            }
            if (!$updateErrors) {
                try {
                    agent_updates_set_recommended($pdo, $updateId, $recommended);
                    admin_log_action('toggle_recommended_agent_update', [
                        'update_id' => $updateId,
                        'recommended' => $recommended,
                    ]);
                    $_SESSION['admin_flash'] = $recommended
                        ? 'Aktualizacja została oznaczona jako zalecana.'
                        : 'Aktualizacja nie jest już oznaczona jako zalecana.';
                    header('Location: ' . $_SERVER['REQUEST_URI']);
                    exit;
                } catch (Throwable $exception) {
                    $updateErrors[] = 'Nie udało się zmienić statusu zalecenia: ' . $exception->getMessage();
                }
            }
            if ($updateErrors) {
                $formErrors['_global'] = array_merge($formErrors['_global'] ?? [], $updateErrors);
            }
        }
    } else {
        $applicationId = isset($_POST['application_id']) ? trim((string) $_POST['application_id']) : '';
        $errors = $baseErrors;

        if ($applicationId === '') {
            $errors[] = 'Brakuje identyfikatora komputera.';
        }

        if ($action === 'delete') {
            $computerSnapshot = $applicationId !== '' && isset($computersIndex[$applicationId])
                ? $computersIndex[$applicationId]
                : null;
            if (!$errors && $pdo) {
                try {
                    delete_computer($pdo, $applicationId);
                    admin_log_action('delete_computer', [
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
                    $adminIp = $_SERVER['REMOTE_ADDR'] ?? null;
                    save_computer_permissions($pdo, $applicationId, $normalizedPermissions, $adminIp);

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

                    admin_log_action('save_permissions', $logContext);

                    if ($wantsJson) {
                        admin_json_response([
                            'success' => true,
                            'message' => 'Zmiany zostały zapisane.',
                            'application_id' => $applicationId,
                            'custom_display_name' => $customName,
                            'permissions' => $normalizedPermissions,
                        ]);
                    }

                    $_SESSION['admin_flash'] = 'Zmiany dla komputera ' . $applicationId . ' zostały zapisane.';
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

                if ($wantsJson) {
                    admin_json_response([
                        'success' => false,
                        'message' => 'Nie udało się zapisać zmian.',
                        'application_id' => $applicationId !== '' ? $applicationId : null,
                        'errors' => $errors,
                    ], 422);
                }
            }
        }
    }

    if (!$wantsJson && $pdo) {
        try {
            $computers = fetch_computers($pdo);
        } catch (Throwable $exception) {
            remoteaccesor_render_error(
                'Błąd bazy danych',
                'Nie udało się odświeżyć listy komputerów.',
                500,
                $exception,
                null,
                null,
                remoteaccesor_url('Admin/agents.php')
            );
        }

        try {
            $updates = agent_updates_fetch_all($pdo);
            $currentUpdate = agent_updates_current($pdo);
        } catch (Throwable $updatesException) {
            $updatesError = $updatesException->getMessage();
        }
    }
}

$summary = summarize_statuses($computers);
$computersCount = count($computers);
$suspendedCount = $summary['suspended'] ?? 0;
$lockdownCount = 0;
$visibleCount = 0;
foreach ($computers as $computer) {
    if (!empty($computer['permissions']['global_lockdown'])) {
        $lockdownCount++;
    }
    if (!empty($computer['permissions']['is_visible'])) {
        $visibleCount++;
    }
}

admin_page_start(
    'Panel administratora – Zarządzanie agentami',
    $currentUser,
    'agents',
    [
        'subtitle' => 'Centralne zarządzanie nazwami i uprawnieniami komputerów',
        'page_id' => 'admin-agents',
    ]
);
?>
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

    <section class="admin-updates" aria-labelledby="admin-updates-heading">
        <div class="admin-updates__header">
            <div>
                <h2 id="admin-updates-heading">System aktualizacji agenta</h2>
                <p>Zarządzaj wersjami agenta, publikuj pakiety aktualizacji oraz wymuszaj wyświetlanie komunikatu UNG na komputerach z przestarzałą wersją.</p>
            </div>
        </div>
        <?php if ($updatesError): ?>
            <div class="admin-alert admin-alert--error" role="alert">
                <strong>Nie udało się załadować listy aktualizacji.</strong>
                <p><?= htmlspecialchars($updatesError) ?></p>
            </div>
        <?php endif; ?>
        <div class="admin-updates__content">
            <article class="admin-updates__panel admin-updates__panel--form">
                <h3>Publikacja aktualizacji</h3>
                <p class="admin-updates__hint">Dodanie nowej wersji oznacza ją jako aktualną, a wszystkie poprzednie wersje staną się nieaktualne.</p>
                <?php if ($updateFormErrors): ?>
                    <div class="admin-alert admin-alert--error" role="alert">
                        <ul>
                            <?php foreach ($updateFormErrors as $error): ?>
                                <li><?= htmlspecialchars($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <form method="post" class="admin-updates__form" enctype="multipart/form-data">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="create_update">
                    <div class="form-row">
                        <div class="form-field">
                            <label for="update_version">Wersja</label>
                            <input type="text" id="update_version" name="update_version" value="<?= htmlspecialchars($updateFormOverrides['version']) ?>" placeholder="np. 1.0.7-FIX-tomek" required>
                        </div>
                        <div class="form-field">
                            <label for="update_release_date">Data premiery</label>
                            <?php $updateReleaseValue = $updateFormOverrides['release_date'] !== '' ? $updateFormOverrides['release_date'] : gmdate('Y-m-d\TH:i'); ?>
                            <input type="datetime-local" id="update_release_date" name="update_release_date" value="<?= htmlspecialchars($updateReleaseValue) ?>" required>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-field">
                            <label for="update_changelog">Lista zmian</label>
                            <textarea id="update_changelog" name="update_changelog" rows="5" placeholder="Wypisz najważniejsze zmiany oraz instrukcje instalacji." required><?= htmlspecialchars($updateFormOverrides['changelog']) ?></textarea>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-field">
                            <label for="update_archive">Archiwum aktualizacji (ZIP)</label>
                            <input type="file" id="update_archive" name="update_archive" accept=".zip" required>
                            <p class="form-field__hint">Dołącz pełny pakiet instalacyjny agenta.</p>
                        </div>
                        <div class="form-field">
                            <label>
                                <input type="checkbox" name="update_recommended" value="1" <?= $updateFormOverrides['recommended'] ? 'checked' : '' ?>>
                                Zalecaj aktualizację (wymuś UNG)
                            </label>
                            <p class="form-field__hint">Wymusza wyświetlanie okna UNG na starszych agentach przy starcie oraz po publikacji.</p>
                        </div>
                    </div>
                    <div class="form-row">
                        <button type="submit" class="btn btn--primary">Dodaj aktualizację</button>
                    </div>
                </form>
            </article>
            <article class="admin-updates__panel admin-updates__panel--list">
                <h3>Opublikowane wersje</h3>
                <?php if (!$updates): ?>
                    <p class="empty-state">Nie dodano jeszcze żadnych aktualizacji.</p>
                <?php else: ?>
                    <ul class="admin-updates__versions">
                        <?php foreach ($updates as $update): ?>
                            <?php
                            $releaseLabel = agent_updates_prepare_display_release($update['release_date'], $currentUser['timezone'] ?? null);
                            $changelogLines = preg_split('/\r?\n/', trim((string) $update['changelog']));
                            $changelogLines = array_values(array_filter($changelogLines, static fn($line) => trim((string) $line) !== ''));
                            $fileSizeLabel = null;
                            if (!empty($update['file_size'])) {
                                $fileSizeLabel = $update['file_size'] >= 1024
                                    ? sprintf('%.2f MB', $update['file_size'] / 1024 / 1024)
                                    : sprintf('%d KB', (int) ceil($update['file_size'] / 1024));
                            }
                            $downloadUrl = remoteaccesor_url('API/download_update.php') . '?id=' . urlencode((string) $update['id']);
                            ?>
                            <li class="admin-updates__item">
                                <header class="admin-updates__item-header">
                                    <div>
                                        <span class="admin-updates__version">Wersja <?= htmlspecialchars($update['version']) ?></span>
                                        <?php if (!empty($update['is_current'])): ?>
                                            <span class="badge badge--success">Aktualna</span>
                                        <?php else: ?>
                                            <span class="badge badge--muted">Nieaktualna</span>
                                        <?php endif; ?>
                                        <?php if (!empty($update['is_recommended'])): ?>
                                            <span class="badge badge--warning">Zalecana (UNG)</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="admin-updates__actions">
                                        <?php if (empty($update['is_current'])): ?>
                                            <form method="post">
                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="action" value="set_current_update">
                                                <input type="hidden" name="update_id" value="<?= (int) $update['id'] ?>">
                                                <button type="submit" class="btn btn--ghost">Ustaw jako aktualną</button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="post">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="action" value="toggle_update_recommendation">
                                            <input type="hidden" name="update_id" value="<?= (int) $update['id'] ?>">
                                            <input type="hidden" name="recommended" value="<?= $update['is_recommended'] ? '0' : '1' ?>">
                                            <button type="submit" class="btn btn--ghost<?= $update['is_recommended'] ? ' btn--warning' : '' ?>">
                                                <?= $update['is_recommended'] ? 'Wyłącz UNG' : 'Włącz UNG' ?>
                                            </button>
                                        </form>
                                        <form method="post" data-confirm="Usunąć aktualizację <?= htmlspecialchars($update['version']) ?>? Operacja jest nieodwracalna.">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_update">
                                            <input type="hidden" name="update_id" value="<?= (int) $update['id'] ?>">
                                            <button type="submit" class="btn btn--danger btn--ghost">Usuń</button>
                                        </form>
                                        <a class="btn btn--ghost" href="<?= htmlspecialchars($downloadUrl, ENT_QUOTES) ?>">Pobierz</a>
                                    </div>
                                </header>
                                <dl class="admin-updates__meta">
                                    <div>
                                        <dt>Data premiery</dt>
                                        <dd><?= htmlspecialchars($releaseLabel) ?></dd>
                                    </div>
                                    <?php if ($fileSizeLabel): ?>
                                        <div>
                                            <dt>Rozmiar archiwum</dt>
                                            <dd><?= htmlspecialchars($fileSizeLabel) ?></dd>
                                        </div>
                                    <?php endif; ?>
                                </dl>
                                <?php if ($changelogLines): ?>
                                    <ul class="admin-updates__changelog">
                                        <?php foreach ($changelogLines as $line): ?>
                                            <li><?= htmlspecialchars($line) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php else: ?>
                                    <p class="muted">Brak dodatkowych informacji o zmianach.</p>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </article>
        </div>
    </section>

    <section class="admin-overview">
        <div class="admin-overview__card">
            <h2>Podsumowanie floty</h2>
            <div class="admin-overview__stats">
                <div>
                    <span class="admin-overview__label">Łącznie urządzeń</span>
                    <span class="admin-overview__value" data-overview="total"><?= $computersCount ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Widoczne na liście</span>
                    <span class="admin-overview__value" data-overview="visible"><?= $visibleCount ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Zawieszone</span>
                    <span class="admin-overview__value admin-overview__value--warning" data-overview="suspended"><?= $suspendedCount ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Całkowicie zablokowane</span>
                    <span class="admin-overview__value admin-overview__value--danger" data-overview="lockdown"><?= $lockdownCount ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Online</span>
                    <span class="admin-overview__value admin-overview__value--success" data-overview="online"><?= $summary['online'] ?? 0 ?></span>
                </div>
                <div>
                    <span class="admin-overview__label">Offline</span>
                    <span class="admin-overview__value admin-overview__value--muted" data-overview="offline"><?= $summary['offline'] ?? 0 ?></span>
                </div>
            </div>
            <p>Każdy komputer ma własny panel konfiguracji. Steruj widocznością oraz blokadą dostępu, aby natychmiast reagować na zgłoszenia użytkowników.</p>
        </div>
        <div class="admin-overview__card admin-overview__card--info">
            <h2>Bezpieczeństwo i strefa administracyjna</h2>
            <ul class="admin-overview__list">
                <li><strong>Całkowita blokada</strong> wyłącza wszystkie moduły i wyświetla komunikat o blokadzie, pozostawiając komputer na liście.</li>
                <li><strong>Ukrycie z listy</strong> usuwa kafelek z panelu pracownika, ale nie blokuje wejścia z bezpośredniego linku.</li>
                <li>W każdej karcie znajdziesz <em>Strefę zagrożenia</em> umożliwiającą trwałe usunięcie komputera z systemu.</li>
            </ul>
            <p class="admin-overview__hint">Zmiany zapisują się automatycznie i są od razu rejestrowane w dzienniku administratora.</p>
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
            $originalVisible = array_key_exists('is_visible', $originalPermissions) ? (bool) $originalPermissions['is_visible'] : true;
            $articleClasses = 'admin-card';
            if ($pendingSuspended) {
                $articleClasses .= ' admin-card--suspended';
            }
            if ($pendingLockdown) {
                $articleClasses .= ' admin-card--lockdown';
            }
            ?>
            <article class="<?= $articleClasses ?>" data-admin-card data-current-suspension="<?= $originalSuspended ? '1' : '0' ?>" data-current-lockdown="<?= $originalLockdown ? '1' : '0' ?>" data-current-visibility="<?= $originalVisible ? '1' : '0' ?>">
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
                    <span class="status-chip status-chip--suspended" data-suspended-chip <?= (!$isVisible) ? '' : 'hidden' ?>>Ukryty w panelu użytkownika</span>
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
                                            <div class="permission-group__quick-actions" data-group-actions>
                                                <button type="button" class="chip" data-group-action="select-all">Nadaj wszystkie uprawnienia</button>
                                                <button type="button" class="chip chip--ghost" data-group-action="clear-all">Zabierz wszystkie uprawnienia</button>
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <div class="permission-group__quick-actions" data-group-actions>
                                            <button type="button" class="chip" data-group-action="select-all">Nadaj wszystkie uprawnienia</button>
                                            <?php if ($groupName === 'Strona główna'): ?>
                                                <button type="button" class="chip chip--ghost" data-group-action="hide-all">Ukryj wszystko możliwe</button>
                                            <?php endif; ?>
                                            <button type="button" class="chip chip--ghost" data-group-action="clear-all">Zabierz wszystkie uprawnienia</button>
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
                                        $visibilityKey = $definition['visibility_key'] ?? null;
                                        $visibilityMode = $definition['visibility_mode'] ?? null;
                                        $supportsTriState = $visibilityKey && $visibilityMode === 'tri';
                                        $visibilityChecked = true;
                                        if ($supportsTriState) {
                                            $visibilityChecked = !empty($permissions[$visibilityKey]);
                                            if ($isTemporarilyDisabled) {
                                                $visibilityChecked = false;
                                            }
                                            $rowClasses .= ' permission-toggle--tri';
                                        }
                                        if ($isTemporarilyDisabled) {
                                            $rowClasses .= ' is-disabled';
                                        }
                                        $quickExemptAttr = !empty($definition['quick_actions_exempt']) ? ' data-quick-exempt' : '';
                                        $temporaryRowAttr = $isTemporarilyDisabled ? ' data-temporary-disabled="1"' : '';
                                        $temporaryInputAttr = $isTemporarilyDisabled ? ' disabled data-temporary-disabled="1" aria-disabled="true"' : '';
                                        $rowTag = $supportsTriState ? 'div' : 'label';
                                        $rowAttributes = $supportsTriState ? ' data-visibility-key="' . htmlspecialchars($visibilityKey) . '"' : '';
                                        $triStateCurrent = 'deny';
                                        if ($supportsTriState) {
                                            if ($isChecked && $visibilityChecked) {
                                                $triStateCurrent = 'allow';
                                            } elseif (!$isChecked && !$visibilityChecked) {
                                                $triStateCurrent = 'hide';
                                            }
                                        }
                                        ?>
                                        <<?= $rowTag ?> class="<?= $rowClasses ?>" data-permission-row data-permission-key="<?= htmlspecialchars($permissionKey) ?>" data-permission-label="<?= htmlspecialchars($definition['label']) ?>"<?= $rowAttributes ?><?= $temporaryRowAttr ?>>
                                            <input
                                                type="checkbox"
                                                class="permission-toggle__control"
                                                id="<?= htmlspecialchars($inputId) ?>"
                                                name="permissions[<?= htmlspecialchars($permissionKey) ?>]"
                                                value="1"
                                                <?= $isChecked ? 'checked' : '' ?>
                                                <?= $requiresAttr ? 'data-requires="' . $requiresAttr . '"' : '' ?>
                                                data-permission-input
                                                data-permission-input-key="<?= htmlspecialchars($permissionKey) ?>"
                                                data-permission-role="primary"<?= $quickExemptAttr ?><?= $temporaryInputAttr ?>
                                            >
                                            <?php if ($supportsTriState): ?>
                                                <input
                                                    type="checkbox"
                                                    class="permission-toggle__control permission-toggle__control--ghost"
                                                    name="permissions[<?= htmlspecialchars($visibilityKey) ?>]"
                                                    value="1"
                                                    <?= $visibilityChecked ? 'checked' : '' ?>
                                                    data-permission-input
                                                    data-permission-input-key="<?= htmlspecialchars($visibilityKey) ?>"
                                                    data-permission-role="visibility"<?= $temporaryInputAttr ?>
                                                >
                                                <div class="permission-toggle__tri-switch" data-tristate-switch role="radiogroup" aria-label="Wybierz ustawienie uprawnienia">
                                                    <button type="button" class="permission-toggle__tri-option<?= $triStateCurrent === 'allow' ? ' is-selected' : '' ?>" data-tristate-option data-tristate-value="allow" aria-pressed="<?= $triStateCurrent === 'allow' ? 'true' : 'false' ?>"<?= $isTemporarilyDisabled ? ' disabled aria-disabled="true"' : '' ?>>TAK</button>
                                                    <button type="button" class="permission-toggle__tri-option<?= $triStateCurrent === 'deny' ? ' is-selected' : '' ?>" data-tristate-option data-tristate-value="deny" aria-pressed="<?= $triStateCurrent === 'deny' ? 'true' : 'false' ?>"<?= $isTemporarilyDisabled ? ' disabled aria-disabled="true"' : '' ?>>NIE</button>
                                                    <button type="button" class="permission-toggle__tri-option<?= $triStateCurrent === 'hide' ? ' is-selected' : '' ?>" data-tristate-option data-tristate-value="hide" aria-pressed="<?= $triStateCurrent === 'hide' ? 'true' : 'false' ?>"<?= $isTemporarilyDisabled ? ' disabled aria-disabled="true"' : '' ?>>UKRYJ</button>
                                                </div>
                                            <?php else: ?>
                                                <span class="permission-toggle__switch" aria-hidden="true">
                                                    <span class="permission-toggle__thumb"></span>
                                                    <span class="permission-toggle__option permission-toggle__option--on">TAK</span>
                                                    <span class="permission-toggle__option permission-toggle__option--off">NIE</span>
                                                </span>
                                            <?php endif; ?>
                                            <span class="permission-toggle__content">
                                                <span class="permission-toggle__title"><?= htmlspecialchars($definition['label']) ?></span>
                                                <span class="permission-toggle__description"><?= htmlspecialchars($definition['description']) ?></span>
                                                <?php if (!empty($definition['status_note'])): ?>
                                                    <span class="permission-toggle__status"><?= htmlspecialchars($definition['status_note']) ?></span>
                                                <?php endif; ?>
                                            </span>
                                        </<?= $rowTag ?>>
                                    <?php endforeach; ?>
                                </div>
                            </details>
                        <?php endforeach; ?>
                    </div>
                    <?php $hasErrors = !empty($errors); ?>
                    <div class="admin-alert admin-alert--error" role="alert" data-form-errors <?= $hasErrors ? '' : 'hidden' ?>>
                        <ul data-error-list>
                            <?php foreach ($errors as $error): ?>
                                <li><?= htmlspecialchars($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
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
<?php admin_page_end(['scripts' => ['admin.js']]); ?>

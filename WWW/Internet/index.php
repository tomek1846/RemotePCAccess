<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/block_template.php';

if (!function_exists('redirect_to_internet_page')) {
    function redirect_to_internet_page(string $applicationId, array $params = []): void
    {
        $query = array_merge(['application_id' => $applicationId], $params);
        header('Location: ' . remoteaccesor_url('Internet/index.php') . '?' . http_build_query($query));
        exit;
    }
}

if (!function_exists('internet_parse_host_input')) {
    function internet_parse_host_input($value): array
    {
        if (!is_string($value)) {
            return [];
        }

        $parts = preg_split('/[\r\n,;]+/', $value);
        if ($parts === false) {
            $parts = [$value];
        }

        $hosts = [];
        foreach ($parts as $part) {
            $candidate = trim($part);
            if ($candidate === '') {
                continue;
            }
            $hosts[$candidate] = true;
        }

        return array_slice(array_keys($hosts), 0, 500);
    }
}

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    remoteaccesor_render_error(
        'Niepoprawne żądanie',
        'Brakuje parametru identyfikującego komputer (application_id).',
        400,
        null,
        null,
        null,
        remoteaccesor_url('index.php')
    );
}

$isAdmin = !empty($currentUser['is_admin']);
$isPanelApp = panel_client_is_app();
$accessibleAgents = $currentUser['agents'] ?? [];
if (!$isAdmin) {
    $allowedSet = array_flip(array_map('strval', $accessibleAgents));
    if (!isset($allowedSet[$applicationId])) {
        remoteaccesor_render_error(
            'Brak uprawnień',
            'Nie masz dostępu do konfiguracji Internetu dla tego komputera.',
            403,
            null,
            null,
            null,
            remoteaccesor_url()
        );
    }
}

try {
    $pdo = remoteaccesor_pdo();
} catch (Throwable $exception) {
    remoteaccesor_render_error(
        'Błąd połączenia',
        'Nie udało się połączyć z bazą danych RemoteAccesor.',
        500,
        $exception,
        null,
        null,
        remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId)
    );
}

$computer = null;
try {
    $computer = fetch_computer($pdo, $applicationId);
} catch (Throwable $exception) {
    remoteaccesor_render_error(
        'Błąd bazy danych',
        'Nie udało się pobrać informacji o komputerze.',
        500,
        $exception,
        null,
        null,
        remoteaccesor_url('index.php')
    );
}

if (!$computer) {
    $computer = [
        'application_id' => $applicationId,
        'computer_name' => 'Nieznany komputer',
        'status_summary' => [
            'state' => 'unknown',
            'label' => 'Brak danych',
        ],
        'permissions' => default_computer_permissions(),
    ];
}

$permissions = $computer['permissions'] ?? default_computer_permissions();
$isLockdown = !empty($permissions['global_lockdown']);
$canAccessHome = (bool) ($permissions['home_access'] ?? true);
$canManageInternet = !$isLockdown && $canAccessHome;

$status = $computer['status_summary'] ?? determine_status($computer);
$statusState = strtolower((string) ($status['state'] ?? 'unknown'));
if (!in_array($statusState, ['online', 'offline', 'unknown'], true)) {
    $statusState = 'unknown';
}
$statusLabel = (string) ($status['label'] ?? 'Brak danych');
$isOnline = $statusState === 'online';
$showOfflineNotice = !$isOnline;

$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

$preferredTimezone = $computer['display_timezone'] ?? $computer['timezone'] ?? null;

$errors = [];

$csrfToken = auth_generate_csrf();
$accountId = isset($currentUser['id']) ? (int) $currentUser['id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $csrf = trim((string) ($_POST['csrf'] ?? ''));
    $targetApplication = trim((string) ($_POST['application_id'] ?? ''));
    if (!auth_validate_csrf($csrf)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    } elseif ($targetApplication !== $applicationId) {
        $errors[] = 'Przekazano niepoprawny identyfikator komputera.';
    } elseif (!$canManageInternet) {
        $errors[] = 'Nie masz uprawnień do zmiany trybów internetu dla tego komputera.';
    } else {
        if ($action === 'set_mode') {
            $modeSelection = trim((string) ($_POST['mode'] ?? ''));
            $safeHomeInput = trim((string) ($_POST['safe_home'] ?? ''));
            if ($modeSelection === '') {
                $errors[] = 'Wybierz tryb filtrowania.';
            } elseif ($modeSelection === 'Opcje własne') {
                $errors[] = 'Tryb własny nie jest już dostępny.';
            } else {
                $catalog = block_template_mode_catalog();
                if (!isset($catalog[$modeSelection])) {
                    $errors[] = 'Wybrano nieobsługiwany tryb filtrowania.';
                }
            }

            if (!$errors) {
                try {
                    block_template_set_device_mode(
                        $pdo,
                        $applicationId,
                        $modeSelection,
                        $safeHomeInput !== '' ? $safeHomeInput : null,
                        $accountId,
                        null
                    );
                    redirect_to_internet_page($applicationId, ['status' => 'mode-updated']);
                } catch (InvalidArgumentException $exception) {
                    $errors[] = $exception->getMessage();
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się zapisać zmian: ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'add_quick_blocks') {
            $blocksInput = (string) ($_POST['quick_blocks'] ?? '');
            $requestedBlocks = internet_parse_host_input($blocksInput);
            if (!$requestedBlocks) {
                $errors[] = 'Podaj co najmniej jeden adres do zablokowania.';
            }

            if (!$errors) {
                try {
                    $added = block_template_add_device_blocks($pdo, $applicationId, $requestedBlocks, $accountId);
                    if (!$added) {
                        $errors[] = 'Wszystkie wskazane adresy są już na liście blokad.';
                    } else {
                        redirect_to_internet_page($applicationId, ['status' => 'quick-block-added']);
                    }
                } catch (InvalidArgumentException $exception) {
                    $errors[] = $exception->getMessage();
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się zapisać dodatkowych blokad: ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'add_quick_unblocks') {
            $unblockInput = (string) ($_POST['quick_unblocks'] ?? '');
            $requestedUnblocks = internet_parse_host_input($unblockInput);
            if (!$requestedUnblocks) {
                $errors[] = 'Podaj co najmniej jeden adres do odblokowania.';
            }

            if (!$errors) {
                try {
                    $added = block_template_add_device_unblocks($pdo, $applicationId, $requestedUnblocks, $accountId);
                    if (!$added) {
                        $errors[] = 'Wszystkie wskazane adresy znajdują się już na liście wyjątków.';
                    } else {
                        redirect_to_internet_page($applicationId, ['status' => 'quick-unblock-added']);
                    }
                } catch (InvalidArgumentException $exception) {
                    $errors[] = $exception->getMessage();
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się zapisać odblokowanych stron: ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'remove_quick_block') {
            $blockId = isset($_POST['block_id']) ? (int) $_POST['block_id'] : 0;
            if ($blockId <= 0) {
                $errors[] = 'Niepoprawny identyfikator blokady.';
            }

            if (!$errors) {
                try {
                    if (block_template_remove_device_block($pdo, $applicationId, $blockId, $accountId)) {
                        redirect_to_internet_page($applicationId, ['status' => 'quick-block-removed']);
                    } else {
                        $errors[] = 'Nie znaleziono wskazanej blokady.';
                    }
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się usunąć blokady: ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'remove_quick_unblock') {
            $entryId = isset($_POST['unblock_id']) ? (int) $_POST['unblock_id'] : 0;
            if ($entryId <= 0) {
                $errors[] = 'Niepoprawny identyfikator odblokowania.';
            }

            if (!$errors) {
                try {
                    if (block_template_remove_device_unblock($pdo, $applicationId, $entryId, $accountId)) {
                        redirect_to_internet_page($applicationId, ['status' => 'quick-unblock-removed']);
                    } else {
                        $errors[] = 'Nie znaleziono wskazanego wpisu.';
                    }
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się usunąć odblokowania: ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'refresh_network_map') {
            if (!$canManageInternet) {
                $errors[] = 'Nie masz uprawnień do odświeżenia mapy sieci.';
            }

            if (!$errors) {
                try {
                    queue_remote_action(
                        $pdo,
                        $applicationId,
                        'REFRESH_NETWORK_MAP',
                        ['source' => 'internet-page', 'queued_at' => gmdate(DATE_ATOM)],
                        $currentUser['nickname'] ?? null
                    );
                    redirect_to_internet_page($applicationId, ['status' => 'network-map-queued']);
                } catch (ComputerPermissionException $exception) {
                    $errors[] = $exception->getMessage();
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się zlecić odświeżenia mapy: ' . $exception->getMessage();
                }
            }
        }
    }
}

$modeConfig = null;
try {
    $modeConfig = block_template_get_device_mode($pdo, $applicationId);
} catch (Throwable $exception) {
    $errors[] = 'Nie udało się pobrać konfiguracji trybu: ' . $exception->getMessage();
}

if (!$modeConfig) {
    $modeConfig = [
        'mode' => 'Dostęp do internetu',
        'safe_home' => null,
        'updated_at' => null,
    ];
}

$ruleSet = null;
try {
    $ruleSet = block_template_device_rule_set($pdo, $applicationId);
} catch (Throwable $exception) {
    $errors[] = 'Nie udało się pobrać zasad filtrowania: ' . $exception->getMessage();
}

if (!$ruleSet) {
    $ruleSet = block_template_prepare_rule_set('Dostęp do internetu');
}

$deviceBlocks = array_values($ruleSet['quick_blocks'] ?? []);
$deviceUnblocks = array_values($ruleSet['quick_unblocks'] ?? []);
$quickBlockCount = count($deviceBlocks);
$quickUnblockCount = count($deviceUnblocks);

$currentMode = (string) ($modeConfig['mode'] ?? 'Dostęp do internetu');
$currentIcon = $ruleSet['icon'] ?? null;
$currentBaseMode = $ruleSet['base_mode'] ?? $currentMode;
$currentSafeHome = $modeConfig['safe_home'] ?? null;
$mandatoryWhitelist = block_template_mandatory_whitelist();

$modeCatalog = block_template_mode_catalog();
if (!isset($modeCatalog[$currentMode]) && isset($modeCatalog[$currentBaseMode])) {
    $currentMode = $currentBaseMode;
}

$historySearch = isset($_GET['history_search']) ? trim((string) $_GET['history_search']) : '';
$historyLimit = isset($_GET['history_limit']) ? (int) $_GET['history_limit'] : 200;
if ($historyLimit < 1) {
    $historyLimit = 200;
}
$historyLimit = min($historyLimit, 500);

$historyFilters = ['limit' => $historyLimit];
if ($historySearch !== '') {
    $historyFilters['search'] = $historySearch;
}

$navigationHistory = [];
$blockedAttempts = [];
try {
    $navigationHistory = block_template_fetch_navigation_history($pdo, $applicationId, $historyFilters);
} catch (Throwable $exception) {
    $errors[] = 'Nie udało się pobrać historii odwiedzin: ' . $exception->getMessage();
}

try {
    $blockedAttempts = block_template_fetch_block_alerts($pdo, $applicationId, $historyFilters);
} catch (Throwable $exception) {
    $errors[] = 'Nie udało się pobrać listy zablokowanych stron: ' . $exception->getMessage();
}

$modeUpdatedAtRaw = $modeConfig['updated_at'] ?? null;
$modeUpdatedAt = null;
if ($modeUpdatedAtRaw instanceof DateTimeImmutable) {
    $modeUpdatedAt = $modeUpdatedAtRaw;
} elseif (is_string($modeUpdatedAtRaw) && $modeUpdatedAtRaw !== '') {
    $modeUpdatedAt = parse_datetime($modeUpdatedAtRaw);
}
$modeUpdatedLabel = $modeUpdatedAt ? format_datetime($modeUpdatedAt, $preferredTimezone) : null;

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$pageStylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$pageScriptsVersion = @filemtime(__DIR__ . '/internet.js') ?: time();

$basePath = remoteaccesor_base_path();
$applicationIdQuery = urlencode($applicationId);
$backUrl = remoteaccesor_url('computer.php') . '?application_id=' . $applicationIdQuery;
$historyClearUrl = remoteaccesor_url('Internet/index.php') . '?application_id=' . $applicationIdQuery;
$networkMapUrl = remoteaccesor_url('API/network_map_view.php') . '?application_id=' . $applicationIdQuery;

$statusParam = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
$flash = null;
if ($statusParam !== '') {
    switch ($statusParam) {
        case 'mode-updated':
            $flash = ['type' => 'success', 'message' => 'Zaktualizowano tryb dostępu do internetu.'];
            break;
        case 'quick-block-added':
            $flash = ['type' => 'success', 'message' => 'Dodano dodatkowe blokady stron.'];
            break;
        case 'quick-block-removed':
            $flash = ['type' => 'success', 'message' => 'Usunięto blokadę strony.'];
            break;
        case 'quick-unblock-added':
            $flash = ['type' => 'success', 'message' => 'Dodano odblokowane strony.'];
            break;
        case 'quick-unblock-removed':
            $flash = ['type' => 'success', 'message' => 'Usunięto odblokowanie strony.'];
            break;
        case 'network-map-queued':
            $flash = ['type' => 'success', 'message' => 'Zlecono ponowne wygenerowanie mapy sieci.'];
            break;
    }
}

$now = new DateTimeImmutable('now');
$currentModeLabel = $currentMode;
$blockedCount = count($ruleSet['blocked'] ?? []);
$allowedCount = count($ruleSet['whitelist'] ?? []);
$mandatoryWhitelistText = implode(', ', $mandatoryWhitelist);
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title><?= htmlspecialchars($displayName) ?> – Internet – RemoteAccesor</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_url('Internet/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $pageStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(remoteaccesor_url('Internet/internet.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $pageScriptsVersion) ?>"></script>
</head>
<body class="layout layout--internet<?= $isPanelApp ? ' layout--panel-app' : '' ?>"
      data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>"
      data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
<?php remoteaccesor_render_block_notice(); ?>
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image">
            <img src="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="RemoteAccesor" loading="lazy" />
        </div>
        <div>
            <h1><?= htmlspecialchars($displayName) ?></h1>
            <p class="topbar__alias">ID: <?= htmlspecialchars($applicationId) ?></p>
            <p class="topbar__alias<?= $customName ? '' : ' is-hidden' ?>" data-system-name>
                <?= $customName ? 'Nazwa systemowa: ' . htmlspecialchars($baseName) : '' ?>
            </p>
        </div>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Godzina i Data: <strong data-live-clock><?= htmlspecialchars($now->format('d.m.Y H:i:s')) ?></strong></span>
    </div>
    <nav class="topbar__actions">
        <span class="status-chip status-chip--<?= htmlspecialchars($statusState) ?>" data-status-chip><?= htmlspecialchars($statusLabel) ?></span>
        <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>">&larr; Powrót do panelu</a>
    </nav>
</header>
<main class="internet"
      data-internet-root
      data-safe-home="<?= htmlspecialchars((string) ($currentSafeHome ?? ''), ENT_QUOTES) ?>"
      data-current-mode="<?= htmlspecialchars($currentMode, ENT_QUOTES) ?>"
      data-network-map-url="<?= htmlspecialchars($networkMapUrl, ENT_QUOTES) ?>"
      data-application-id="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
      data-network-map-can-label="<?= $canManageInternet ? '1' : '0' ?>"
      data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
    <?php if ($flash): ?>
        <div class="alert alert--<?= htmlspecialchars($flash['type']) ?>" role="status" data-auto-dismiss="6000">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endif; ?>
    <?php if ($showOfflineNotice): ?>
        <div class="alert alert--warning" role="status">
            Agent jest obecnie offline. Zmiany zostaną zastosowane po ponownym połączeniu z komputerem.
        </div>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="alert alert--error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <section class="internet__hero-grid">
        <article class="panel panel--accent">
            <header class="panel__header">
                <div class="badge badge--soft" aria-hidden="true">Tryb</div>
                <div class="panel__icon" aria-hidden="true"><?= htmlspecialchars($currentIcon ?: '🟢') ?></div>
            </header>
            <div class="panel__body">
                <p class="eyebrow">Aktualny tryb dostępu</p>
                <h2 class="panel__title"><?= htmlspecialchars($currentModeLabel) ?></h2>
                <?php if ($currentBaseMode && $currentBaseMode !== $currentMode): ?>
                    <p class="tag">Bazowy: <?= htmlspecialchars($currentBaseMode) ?></p>
                <?php endif; ?>
                <?php if ($ruleSet['note'] ?? null): ?>
                    <p class="panel__note"><?= htmlspecialchars($ruleSet['note']) ?></p>
                <?php endif; ?>
                <dl class="stat-list">
                    <div class="stat-list__item">
                        <dt>Zablokowane wpisy</dt>
                        <dd><?= (int) $blockedCount ?></dd>
                    </div>
                    <div class="stat-list__item">
                        <dt>Dozwolone wpisy</dt>
                        <dd><?= (int) $allowedCount ?></dd>
                    </div>
                    <div class="stat-list__item">
                        <dt>Dodatkowe blokady</dt>
                        <dd><?= (int) $quickBlockCount ?></dd>
                    </div>
                    <div class="stat-list__item">
                        <dt>Odblokowane strony</dt>
                        <dd><?= (int) $quickUnblockCount ?></dd>
                    </div>
                    <div class="stat-list__item">
                        <dt>Ostatnia zmiana</dt>
                        <dd><?= $modeUpdatedLabel ? htmlspecialchars($modeUpdatedLabel) : 'brak danych' ?></dd>
                    </div>
                </dl>
            </div>
        </article>

        <article class="panel">
            <header class="panel__header">
                <p class="eyebrow">Ustawienia dostępu</p>
                <h2 class="panel__title">Strona domowa i wymagane domeny</h2>
            </header>
            <div class="panel__body panel__body--spaced">
                <div class="data-row">
                    <div>
                        <p class="muted">Strona domowa</p>
                        <?php if ($currentSafeHome): ?>
                            <a href="<?= htmlspecialchars($currentSafeHome, ENT_QUOTES) ?>" target="_blank" rel="noopener" class="data-row__value"><?= htmlspecialchars($currentSafeHome) ?></a>
                        <?php else: ?>
                            <span class="data-row__value muted">Nie ustawiono</span>
                        <?php endif; ?>
                    </div>
                    <div>
                        <p class="muted">Wymagane domeny</p>
                        <p class="data-row__value"><?= htmlspecialchars($mandatoryWhitelistText) ?></p>
                    </div>
                </div>
                <?php if ($canManageInternet): ?>
                    <form method="post" class="internet__safe-home-form">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="set_mode">
                        <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                        <label class="field">
                            <span>Strona domowa (bezpieczny start)</span>
                            <input type="url" name="safe_home" value="<?= htmlspecialchars((string) ($currentSafeHome ?? '')) ?>" placeholder="https://twoja-strona.pl" />
                        </label>
                        <div class="form-actions">
                            <button type="submit" name="mode" value="<?= htmlspecialchars($currentMode, ENT_QUOTES) ?>" class="btn">Zapisz stronę domową</button>
                            <p class="muted">Adres zostanie zapisany razem z trybem filtrowania.</p>
                        </div>
                    </form>
                <?php else: ?>
                    <p class="muted">Brak uprawnień do zmiany strony domowej dla tego komputera.</p>
                <?php endif; ?>
            </div>
        </article>

        <article class="panel panel--info">
            <header class="panel__header">
                <p class="eyebrow">Status agenta</p>
                <h2 class="panel__title"><?= htmlspecialchars($statusLabel) ?></h2>
            </header>
            <div class="panel__body">
                <p class="muted"><?= $isOnline ? 'Agent online – zmiany stosowane są natychmiast.' : 'Agent offline – zmiany czekają na połączenie.' ?></p>
                <ul class="status-list">
                    <li><span>ID agenta</span><strong><?= htmlspecialchars($applicationId) ?></strong></li>
                    <li><span>Nazwa komputera</span><strong><?= htmlspecialchars($displayName) ?></strong></li>
                    <li><span>Panel</span><strong><?= $isPanelApp ? 'Aplikacja' : 'Przeglądarka' ?></strong></li>
                </ul>
            </div>
        </article>
    </section>

    <section class="internet__quick-blocks" id="quick-blocks">
        <div class="panel">
            <header class="internet__section-header">
                <div>
                    <p class="eyebrow">Wyjątki</p>
                    <h2>Dodatkowe blokady i odblokowania</h2>
                    <p class="muted">Zarządzaj wyjątkami niezależnie od wybranego trybu filtrowania.</p>
                </div>
            </header>
            <div class="internet__quick-blocks-grid">
                <?php if ($canManageInternet): ?>
                    <div class="internet__quick-blocks-forms">
                        <form method="post" class="internet__quick-blocks-form">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                            <input type="hidden" name="action" value="add_quick_blocks">
                            <div>
                                <h3>Dodaj blokady</h3>
                                <p class="muted">Wpisz domeny lub adresy URL rozdzielone przecinkami lub nową linią.</p>
                            </div>
                            <textarea name="quick_blocks" placeholder="np. tiktok.com, youtube.com"></textarea>
                            <button class="btn" type="submit">Dodaj blokady</button>
                        </form>

                        <form method="post" class="internet__quick-blocks-form">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                            <input type="hidden" name="action" value="add_quick_unblocks">
                            <div>
                                <h3>Dodaj odblokowane strony</h3>
                                <p class="muted">Adresy podane tutaj będą dozwolone niezależnie od trybu.</p>
                            </div>
                            <textarea name="quick_unblocks" placeholder="np. dziennik.edu.pl"></textarea>
                            <button class="btn" type="submit">Dodaj wyjątki</button>
                        </form>
                    </div>
                <?php else: ?>
                    <div class="internet__quick-blocks-forms">
                        <form class="internet__quick-blocks-form is-disabled">
                            <div>
                                <h3>Dodaj blokady</h3>
                                <p class="muted">Brak uprawnień do zmiany blokad dla tego komputera.</p>
                            </div>
                        </form>
                        <form class="internet__quick-blocks-form is-disabled">
                            <div>
                                <h3>Dodaj odblokowane strony</h3>
                                <p class="muted">Brak uprawnień do modyfikacji wyjątków.</p>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>

                <div class="internet__quick-blocks-lists">
                    <article class="internet__quick-blocks-list">
                        <header class="internet__section-header">
                            <div>
                                <h3>Lista dodatkowych blokad (<?= (int) $quickBlockCount ?>)</h3>
                                <p class="muted">Najczęściej używane blokady dodane ręcznie.</p>
                            </div>
                        </header>
                        <?php if ($deviceBlocks): ?>
                            <ul>
                                <?php foreach ($deviceBlocks as $block): ?>
                                    <li>
                                        <div>
                                            <strong><?= htmlspecialchars((string) ($block['value'] ?? '')) ?></strong>
                                            <p class="muted">Dodano: <?= htmlspecialchars(format_datetime(parse_datetime((string) $block['created_at']), $preferredTimezone)) ?></p>
                                        </div>
                                        <?php if ($canManageInternet): ?>
                                            <form method="post">
                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                                <input type="hidden" name="action" value="remove_quick_block">
                                                <input type="hidden" name="block_id" value="<?= (int) ($block['id'] ?? 0) ?>">
                                                <button class="btn btn--ghost" type="submit">Usuń</button>
                                            </form>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p class="muted">Brak dodatkowych blokad.</p>
                        <?php endif; ?>
                    </article>

                    <article class="internet__quick-blocks-list">
                        <header class="internet__section-header">
                            <div>
                                <h3>Lista odblokowanych stron (<?= (int) $quickUnblockCount ?>)</h3>
                                <p class="muted">Wyjątki stosowane ponad aktualnym trybem.</p>
                            </div>
                        </header>
                        <?php if ($deviceUnblocks): ?>
                            <ul>
                                <?php foreach ($deviceUnblocks as $entry): ?>
                                    <li>
                                        <div>
                                            <strong><?= htmlspecialchars((string) ($entry['value'] ?? '')) ?></strong>
                                            <p class="muted">Dodano: <?= htmlspecialchars(format_datetime(parse_datetime((string) $entry['created_at']), $preferredTimezone)) ?></p>
                                        </div>
                                        <?php if ($canManageInternet): ?>
                                            <form method="post">
                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                                <input type="hidden" name="action" value="remove_quick_unblock">
                                                <input type="hidden" name="unblock_id" value="<?= (int) ($entry['id'] ?? 0) ?>">
                                                <button class="btn btn--ghost" type="submit">Usuń</button>
                                            </form>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p class="muted">Brak odblokowanych stron.</p>
                        <?php endif; ?>
                    </article>
                </div>
            </div>
        </div>
    </section>
    <section class="internet__modes">
        <header class="internet__section-header">
            <div>
                <h2>Tryby filtrowania</h2>
                <p>Wybierz jeden z przygotowanych trybów filtrowania.</p>
            </div>
        </header>
        <div class="internet__modes-grid">
            <?php foreach ($modeCatalog as $modeName => $definition): ?>
                <?php
                $icon = $definition['icon'] ?? '';
                $description = $definition['description'] ?? '';
                $note = $definition['note'] ?? '';
                $isActive = $currentMode === $modeName;
                ?>
                <article class="internet-card<?= $isActive ? ' internet-card--active' : '' ?>">
                    <header class="internet-card__header">
                        <span class="internet-card__icon" aria-hidden="true"><?= htmlspecialchars($icon ?: '🌐') ?></span>
                        <div>
                            <h3><?= htmlspecialchars($modeName) ?></h3>
                        </div>
                    </header>
                    <p class="internet-card__description"><?= htmlspecialchars($description) ?></p>
                    <?php if ($note): ?>
                        <p class="internet-card__note"><?= htmlspecialchars($note) ?></p>
                    <?php endif; ?>
                    <footer class="internet-card__actions">
                        <?php if ($canManageInternet): ?>
                            <form method="post">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="set_mode">
                                <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                <input type="hidden" name="mode" value="<?= htmlspecialchars($modeName) ?>">
                                <?php if ($currentSafeHome): ?>
                                    <input type="hidden" name="safe_home" value="<?= htmlspecialchars($currentSafeHome, ENT_QUOTES) ?>">
                                <?php endif; ?>
                                <button type="submit" class="btn">Ustaw tryb</button>
                            </form>
                            <?php if ($isActive): ?>
                                <span class="badge badge--active">Tryb jest obecnie aktywny</span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="btn is-disabled" aria-disabled="true">Brak dostępu</span>
                        <?php endif; ?>
                    </footer>
                </article>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="internet__network-map" data-network-map>
        <header class="internet__section-header internet__network-map__header">
            <div>
                <h2>Mapa sieci agenta</h2>
                <p>Ostatnia mapa urządzeń w sieci lokalnej wraz z kategoriami.</p>
                <p class="muted" data-network-map-updated>Ostatnia aktualizacja: trwa wczytywanie…</p>
            </div>
            <div class="internet__network-map__actions">
                <?php if ($canManageInternet): ?>
                    <form method="post" class="internet__network-map__refresh">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="refresh_network_map">
                        <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                        <button type="submit" class="btn btn--ghost" data-network-map-refresh<?= $isOnline ? '' : ' disabled' ?>>
                            Generuj nową mapę
                        </button>
                        <?php if (!$isOnline): ?>
                            <span class="muted">Agent offline – zlecenie zostanie wykonane po połączeniu.</span>
                        <?php endif; ?>
                    </form>
                <?php else: ?>
                    <p class="muted">Brak uprawnień do odświeżania mapy dla tego komputera.</p>
                <?php endif; ?>
            </div>
        </header>
        <div class="internet__network-map__body" data-network-map-body>
            <div class="network-map__placeholder">Ładowanie mapy sieci…</div>
        </div>
    </section>

    <section class="internet__history">
        <header class="internet__section-header">
            <div>
                <h2>Historia aktywności</h2>
                <p>Monitoruj odwiedzane strony oraz próby wejścia na zablokowane witryny.</p>
            </div>
            <form method="get" class="internet__history-filter">
                <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                <label>
                    <span>Wyszukaj</span>
                    <input type="search" name="history_search" value="<?= htmlspecialchars($historySearch) ?>" placeholder="fragment adresu" />
                </label>
                <label>
                    <span>Limit</span>
                    <select name="history_limit">
                        <?php foreach ([50, 100, 200, 300, 500] as $option): ?>
                            <option value="<?= $option ?>"<?= $historyLimit === $option ? ' selected' : '' ?>><?= $option ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit" class="btn btn--ghost">Zastosuj</button>
                <?php if ($historySearch !== '' || $historyLimit !== 200): ?>
                    <a class="btn btn--ghost" href="<?= htmlspecialchars($historyClearUrl, ENT_QUOTES) ?>" data-history-clear>Wyczyść</a>
                <?php endif; ?>
            </form>
        </header>
        <div class="internet__history-grid">
            <article class="internet__history-card">
                <h3>Odwiedzone strony</h3>
                <?php if ($navigationHistory): ?>
                    <div class="internet__table-wrapper">
                        <table class="internet__table">
                            <thead>
                                <tr>
                                    <th scope="col">Adres docelowy</th>
                                    <th scope="col">Oryginalny adres</th>
                                    <th scope="col">Aplikacja</th>
                                    <th scope="col">Użytkownik</th>
                                    <th scope="col">Czas</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($navigationHistory as $entry): ?>
                                    <?php
                                    $created = isset($entry['created_at']) ? parse_datetime((string) $entry['created_at']) : null;
                                    $createdLabel = $created ? format_datetime($created, $preferredTimezone) : null;
                                    $appName = trim((string) ($entry['application_name'] ?? ''));
                                    $appPath = trim((string) ($entry['application_path'] ?? ''));
                                    ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) ($entry['destination'] ?? '—')) ?></td>
                                        <td><?= htmlspecialchars((string) ($entry['original_url'] ?? '—')) ?></td>
                                        <td>
                                            <?php if ($appName !== '' || $appPath !== ''): ?>
                                                <div><?= htmlspecialchars($appName !== '' ? $appName : 'Nieznana aplikacja') ?></div>
                                                <?php if ($appPath !== ''): ?>
                                                    <div class="muted"><?= htmlspecialchars($appPath) ?></div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars((string) ($entry['user_name'] ?? '—')) ?></td>
                                        <td><?= $createdLabel ? htmlspecialchars($createdLabel) : '—' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted">Brak zapisanych odwiedzin dla wybranych filtrów.</p>
                <?php endif; ?>
            </article>
            <article class="internet__history-card">
                <h3>Zablokowane próby</h3>
                <?php if ($blockedAttempts): ?>
                    <div class="internet__table-wrapper">
                        <table class="internet__table">
                            <thead>
                                <tr>
                                    <th scope="col">Adres URL</th>
                                    <th scope="col">Tryb</th>
                                    <th scope="col">Powód</th>
                                    <th scope="col">Aplikacja</th>
                                    <th scope="col">Użytkownik</th>
                                    <th scope="col">Czas</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($blockedAttempts as $entry): ?>
                                    <?php
                                    $reported = isset($entry['reported_at']) ? parse_datetime((string) $entry['reported_at']) : null;
                                    $reportedLabel = $reported ? format_datetime($reported, $preferredTimezone) : null;
                                    $reasonLabel = isset($entry['reason']) && $entry['reason'] !== ''
                                        ? (string) $entry['reason']
                                        : (isset($entry['payload']['reason']) ? (string) $entry['payload']['reason'] : '');
                                    $appName = trim((string) ($entry['application_name'] ?? ''));
                                    $appPath = trim((string) ($entry['application_path'] ?? ''));
                                    ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) ($entry['original_url'] ?? '—')) ?></td>
                                        <td><?= htmlspecialchars((string) ($entry['mode'] ?? '—')) ?></td>
                                        <td><?= $reasonLabel !== '' ? htmlspecialchars($reasonLabel) : '—' ?></td>
                                        <td>
                                            <?php if ($appName !== '' || $appPath !== ''): ?>
                                                <div><?= htmlspecialchars($appName !== '' ? $appName : 'Nieznana aplikacja') ?></div>
                                                <?php if ($appPath !== ''): ?>
                                                    <div class="muted"><?= htmlspecialchars($appPath) ?></div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars((string) ($entry['user_name'] ?? '—')) ?></td>
                                        <td><?= $reportedLabel ? htmlspecialchars($reportedLabel) : '—' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted">Brak odnotowanych blokad dla wybranych filtrów.</p>
                <?php endif; ?>
            </article>
        </div>
    </section>
</main>
<footer class="internet__footer">© <?= htmlspecialchars((string) date('Y')) ?> RemoteAccesor. Wszelkie prawa zastrzeżone.</footer>


</body>
</html>

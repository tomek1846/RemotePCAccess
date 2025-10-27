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
            $customPayload = null;
            if ($modeSelection === '') {
                $errors[] = 'Wybierz tryb filtrowania.';
            } elseif ($modeSelection === 'Opcje własne') {
                $payloadJson = trim((string) ($_POST['custom_payload'] ?? ''));
                if ($payloadJson === '') {
                    $errors[] = 'Brakuje konfiguracji trybu własnego.';
                } else {
                    try {
                        $decoded = json_decode($payloadJson, true, 512, JSON_THROW_ON_ERROR);
                        if (!is_array($decoded)) {
                            $errors[] = 'Nie udało się odczytać konfiguracji trybu własnego.';
                        } else {
                            $customPayload = [
                                'name' => isset($decoded['name']) && is_string($decoded['name']) ? $decoded['name'] : '',
                                'icon' => isset($decoded['icon']) && is_string($decoded['icon']) ? $decoded['icon'] : '',
                                'base_mode' => isset($decoded['base_mode']) && is_string($decoded['base_mode'])
                                    ? $decoded['base_mode']
                                    : 'Dostęp do internetu',
                                'blocked' => array_values(array_filter(is_array($decoded['blocked'] ?? []) ? $decoded['blocked'] : [])),
                                'allowed' => array_values(array_filter(is_array($decoded['allowed'] ?? []) ? $decoded['allowed'] : [])),
                                'unblocked' => array_values(array_filter(is_array($decoded['unblocked'] ?? []) ? $decoded['unblocked'] : [])),
                            ];
                        }
                    } catch (Throwable $exception) {
                        $errors[] = 'Nie udało się odczytać konfiguracji trybu własnego.';
                    }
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
                        $customPayload
                    );
                    redirect_to_internet_page($applicationId, ['status' => 'mode-updated']);
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się zapisać zmian: ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'save_custom_mode') {
            $customNameInput = trim((string) ($_POST['custom_name'] ?? ''));
            $customIconInput = trim((string) ($_POST['custom_icon'] ?? ''));
            $customBaseInput = trim((string) ($_POST['custom_base_mode'] ?? ''));
            $customBlockedInput = (string) ($_POST['custom_blocked'] ?? '');
            $customAllowedInput = (string) ($_POST['custom_allowed'] ?? '');
            $customUnblockedInput = (string) ($_POST['custom_unblocked'] ?? '');
            $customSafeHome = trim((string) ($_POST['custom_safe_home'] ?? ''));

            if ($customNameInput === '') {
                $errors[] = 'Podaj nazwę dla trybu własnego.';
            }

            $customConfig = [
                'name' => $customNameInput,
                'icon' => $customIconInput,
                'base_mode' => $customBaseInput !== '' ? $customBaseInput : 'Dostęp do internetu',
                'blocked' => internet_parse_host_input($customBlockedInput),
                'allowed' => internet_parse_host_input($customAllowedInput),
                'unblocked' => internet_parse_host_input($customUnblockedInput),
            ];

            if (!$errors) {
                try {
                    block_template_set_device_mode(
                        $pdo,
                        $applicationId,
                        'Opcje własne',
                        $customSafeHome !== '' ? $customSafeHome : null,
                        $accountId,
                        $customConfig
                    );
                    redirect_to_internet_page($applicationId, ['status' => 'custom-saved']);
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się zapisać trybu własnego: ' . $exception->getMessage();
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
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się zapisać dodatkowych blokad: ' . $exception->getMessage();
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
        'custom_mode_name' => null,
        'custom_icon' => null,
        'custom_rules' => block_template_decode_custom_rules(null),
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
$quickBlockCount = count($deviceBlocks);

$currentMode = (string) ($modeConfig['mode'] ?? 'Dostęp do internetu');
$currentCustomName = $modeConfig['custom_mode_name'] ?? null;
$currentIcon = $ruleSet['icon'] ?? ($modeConfig['custom_icon'] ?? null);
$currentBaseMode = $ruleSet['base_mode'] ?? ($modeConfig['custom_rules']['base_mode'] ?? 'Dostęp do internetu');
$currentSafeHome = $modeConfig['safe_home'] ?? null;
$mandatoryWhitelist = block_template_mandatory_whitelist();

$existingCustomRules = $modeConfig['custom_rules'] ?? block_template_decode_custom_rules(null);
if (!is_array($existingCustomRules)) {
    $existingCustomRules = block_template_decode_custom_rules(null);
}

$existingCustomPayload = [
    'name' => (string) ($modeConfig['custom_mode_name'] ?? ''),
    'icon' => (string) ($modeConfig['custom_icon'] ?? ''),
    'base_mode' => (string) ($existingCustomRules['base_mode'] ?? 'Dostęp do internetu'),
    'blocked' => array_values($existingCustomRules['blocked'] ?? []),
    'allowed' => array_values($existingCustomRules['allowed'] ?? []),
    'unblocked' => array_values($existingCustomRules['unblocked'] ?? []),
];
if ($currentSafeHome) {
    $existingCustomPayload['safe_home'] = $currentSafeHome;
}

try {
    $existingCustomPayloadJson = json_encode($existingCustomPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $exception) {
    $existingCustomPayloadJson = json_encode(['base_mode' => 'Dostęp do internetu', 'blocked' => [], 'allowed' => [], 'unblocked' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

$modeCatalog = block_template_mode_catalog();
$availableIcons = block_template_available_icons();
$modeIcons = [];
foreach ($modeCatalog as $name => $definition) {
    $modeIcons[$name] = (string) ($definition['icon'] ?? '');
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

$statusParam = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
$flash = null;
if ($statusParam !== '') {
    switch ($statusParam) {
        case 'mode-updated':
            $flash = ['type' => 'success', 'message' => 'Zaktualizowano tryb dostępu do internetu.'];
            break;
        case 'custom-saved':
            $flash = ['type' => 'success', 'message' => 'Zapisano konfigurację trybu własnego.'];
            break;
        case 'quick-block-added':
            $flash = ['type' => 'success', 'message' => 'Dodano dodatkowe blokady stron.'];
            break;
        case 'quick-block-removed':
            $flash = ['type' => 'success', 'message' => 'Usunięto blokadę strony.'];
            break;
    }
}

$now = new DateTimeImmutable('now');
$currentModeLabel = $currentCustomName ? $currentCustomName : $currentMode;
$blockedCount = count($ruleSet['blocked'] ?? []);
$allowedCount = count($ruleSet['whitelist'] ?? []);

$existingCustomBlockedText = implode("\n", $existingCustomPayload['blocked'] ?? []);
$existingCustomAllowedText = implode("\n", $existingCustomPayload['allowed'] ?? []);
$existingCustomUnblockedText = implode("\n", $existingCustomPayload['unblocked'] ?? []);

$modeIconsJson = json_encode($modeIcons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
<body class="layout layout--internet"
      data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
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
      data-mode-icons='<?= htmlspecialchars($modeIconsJson, ENT_QUOTES) ?>'
      data-custom-config='<?= htmlspecialchars($existingCustomPayloadJson, ENT_QUOTES) ?>'
      data-safe-home="<?= htmlspecialchars((string) ($currentSafeHome ?? ''), ENT_QUOTES) ?>"
      data-current-mode="<?= htmlspecialchars($currentMode, ENT_QUOTES) ?>">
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

    <section class="internet__overview">
        <div class="internet__overview-main">
            <div class="internet__mode-icon" aria-hidden="true"><?= htmlspecialchars($currentIcon ?: '🟢') ?></div>
            <div>
                <h2>Aktualny tryb</h2>
                <p class="internet__mode-name">
                    <strong><?= htmlspecialchars($currentModeLabel) ?></strong>
                    <?php if ($currentMode === 'Opcje własne' && $currentBaseMode): ?>
                        <span class="internet__mode-badge">Bazowy: <?= htmlspecialchars($currentBaseMode) ?></span>
                    <?php endif; ?>
                </p>
                <?php if ($ruleSet['note'] ?? null): ?>
                    <p class="internet__mode-note"><?= htmlspecialchars($ruleSet['note']) ?></p>
                <?php endif; ?>
                <ul class="internet__summary">
                    <li><span>Zablokowane wpisy</span><strong><?= (int) $blockedCount ?></strong></li>
                    <li><span>Dozwolone wpisy</span><strong><?= (int) $allowedCount ?></strong></li>
                    <li><span>Dodatkowe blokady</span><strong><?= (int) $quickBlockCount ?></strong></li>
                    <li><span>Ostatnia zmiana</span><strong><?= $modeUpdatedLabel ? htmlspecialchars($modeUpdatedLabel) : 'brak danych' ?></strong></li>
                </ul>
            </div>
        </div>
        <div class="internet__overview-meta">
            <dl>
                <div>
                    <dt>Strona domowa</dt>
                    <dd>
                        <?php if ($currentSafeHome): ?>
                            <a href="<?= htmlspecialchars($currentSafeHome, ENT_QUOTES) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($currentSafeHome) ?></a>
                        <?php else: ?>
                            <span class="muted">Nie ustawiono</span>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>Wymagane domeny</dt>
                    <dd><?= htmlspecialchars($mandatoryWhitelistText) ?></dd>
                </div>
            </dl>
            <?php if ($canManageInternet): ?>
                <form method="post" class="internet__safe-home-form">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="set_mode">
                    <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                    <input type="hidden" name="mode" value="<?= htmlspecialchars($currentMode) ?>">
                    <?php if ($currentMode === 'Opcje własne'): ?>
                        <input type="hidden" name="custom_payload" value='<?= htmlspecialchars($existingCustomPayloadJson, ENT_QUOTES) ?>'>
                    <?php endif; ?>
                    <label class="internet__safe-home-field">
                        <span>Aktualizuj stronę startową</span>
                        <input type="url" name="safe_home" value="<?= htmlspecialchars((string) ($currentSafeHome ?? ''), ENT_QUOTES) ?>" placeholder="https://bezpieczna-strona.pl" />
                    </label>
                    <button type="submit" class="btn">Zapisz adres</button>
                </form>
            <?php else: ?>
                <p class="muted">Zmiana ustawień jest niedostępna dla tego komputera.</p>
            <?php endif; ?>
        </div>
    </section>

    <section class="internet__quick-blocks" id="quick-blocks">
        <header class="internet__section-header">
            <div>
                <h2>Dodatkowe blokady</h2>
                <p>Zablokuj konkretne adresy niezależnie od wybranego trybu filtrowania.</p>
            </div>
        </header>
        <div class="internet__quick-blocks-grid">
            <?php if ($canManageInternet): ?>
                <form method="post" class="internet__quick-blocks-form">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="add_quick_blocks">
                    <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                    <label class="internet__quick-blocks-field">
                        <span>Dodaj blokowane strony</span>
                        <textarea name="quick_blocks" rows="4" placeholder="np. youtube.com&#10;*.example.org"></textarea>
                    </label>
                    <p class="internet__quick-blocks-hint">Wpisz po jednym adresie w wierszu. Wzorzec z gwiazdką obejmie wszystkie pasujące subdomeny.</p>
                    <button type="submit" class="btn btn--ghost">Dodaj blokady</button>
                </form>
            <?php else: ?>
                <div class="internet__quick-blocks-form is-disabled">
                    <p class="muted">Nie masz uprawnień do dodawania blokad dla tego komputera.</p>
                </div>
            <?php endif; ?>
            <div class="internet__quick-blocks-list">
                <h3>Aktywne blokady</h3>
                <?php if ($deviceBlocks): ?>
                    <ul class="quick-blocks__list">
                        <?php foreach ($deviceBlocks as $block): ?>
                            <?php if (!isset($block['id'])) { continue; }
                            $typeLabel = 'domena';
                            if (($block['type'] ?? 'domain') === 'wildcard') {
                                $typeLabel = 'wzorzec';
                            } elseif (($block['type'] ?? 'domain') === 'url_regex') {
                                $typeLabel = 'regex';
                            }
                            ?>
                            <li class="quick-blocks__item">
                                <code><?= htmlspecialchars((string) $block['pattern']) ?></code>
                                <span class="quick-blocks__tag"><?= htmlspecialchars($typeLabel) ?></span>
                                <?php if ($canManageInternet): ?>
                                    <form method="post" class="quick-blocks__remove-form">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="remove_quick_block">
                                        <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                        <input type="hidden" name="block_id" value="<?= (int) $block['id'] ?>">
                                        <button type="submit" class="quick-blocks__remove" aria-label="Usuń blokadę <?= htmlspecialchars((string) $block['pattern']) ?>">×</button>
                                    </form>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="muted">Brak dodatkowych blokad dla tego komputera.</p>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <section class="internet__modes">
        <header class="internet__section-header">
            <div>
                <h2>Tryby filtrowania</h2>
                <p>Wybierz jeden z przygotowanych trybów lub utwórz własną konfigurację.</p>
            </div>
        </header>
        <div class="internet__modes-grid">
            <?php foreach ($modeCatalog as $modeName => $definition): ?>
                <?php
                $icon = $definition['icon'] ?? '';
                $description = $definition['description'] ?? '';
                $note = $definition['note'] ?? '';
                $isActive = $currentMode === $modeName || ($currentMode === 'Opcje własne' && $modeName === 'Opcje własne');
                $defaultCustomName = $modeName . ' (niestandardowy)';
                ?>
                <article class="internet-card<?= $isActive ? ' internet-card--active' : '' ?>">
                    <header class="internet-card__header">
                        <span class="internet-card__icon" aria-hidden="true"><?= htmlspecialchars($icon ?: '🌐') ?></span>
                        <div>
                            <h3><?= htmlspecialchars($modeName) ?></h3>
                            <?php if ($modeName === 'Opcje własne' && $currentCustomName): ?>
                                <p class="internet-card__subtitle">Obecna nazwa: <?= htmlspecialchars($currentCustomName) ?></p>
                            <?php endif; ?>
                        </div>
                    </header>
                    <p class="internet-card__description"><?= htmlspecialchars($description) ?></p>
                    <?php if ($note): ?>
                        <p class="internet-card__note"><?= htmlspecialchars($note) ?></p>
                    <?php endif; ?>
                    <footer class="internet-card__actions">
                        <?php if ($canManageInternet): ?>
                            <?php if ($modeName !== 'Opcje własne'): ?>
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
                            <?php else: ?>
                                <button type="button"
                                        class="btn"
                                        data-custom-trigger
                                        data-custom-existing="true"
                                        data-custom-base="<?= htmlspecialchars($currentBaseMode, ENT_QUOTES) ?>"
                                        data-custom-icon="<?= htmlspecialchars($currentIcon ?: '⬜', ENT_QUOTES) ?>"
                                        data-custom-name="<?= htmlspecialchars($currentCustomName ?: 'Mój tryb', ENT_QUOTES) ?>">
                                    Konfiguruj tryb własny
                                </button>
                            <?php endif; ?>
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
                                    <th scope="col">Czas</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($navigationHistory as $entry): ?>
                                    <?php
                                    $created = isset($entry['created_at']) ? parse_datetime((string) $entry['created_at']) : null;
                                    $createdLabel = $created ? format_datetime($created, $preferredTimezone) : null;
                                    ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) ($entry['destination'] ?? '—')) ?></td>
                                        <td><?= htmlspecialchars((string) ($entry['original_url'] ?? '—')) ?></td>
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
                                    ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) ($entry['original_url'] ?? '—')) ?></td>
                                        <td><?= htmlspecialchars((string) ($entry['mode'] ?? '—')) ?></td>
                                        <td><?= $reasonLabel !== '' ? htmlspecialchars($reasonLabel) : '—' ?></td>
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

<dialog class="internet-modal" data-custom-modal>
    <form method="post" class="internet-modal__form">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="action" value="save_custom_mode">
        <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
        <header class="internet-modal__header">
            <h2>Konfiguracja trybu własnego</h2>
            <button type="button" class="internet-modal__close" data-close-modal aria-label="Zamknij">×</button>
        </header>
        <div class="internet-modal__body">
            <label class="internet-modal__field">
                <span>Nazwa trybu</span>
                <input type="text" name="custom_name" value="<?= htmlspecialchars($existingCustomPayload['name'] ?? '') ?>" maxlength="120" required data-field="name" />
            </label>
            <label class="internet-modal__field">
                <span>Tryb bazowy</span>
                <select name="custom_base_mode" data-field="base">
                    <?php foreach ($modeCatalog as $modeName => $definition): ?>
                        <option value="<?= htmlspecialchars($modeName) ?>"<?= ($existingCustomPayload['base_mode'] ?? '') === $modeName ? ' selected' : '' ?>><?= htmlspecialchars($modeName) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <fieldset class="internet-modal__field internet-modal__icons">
                <legend>Ikona trybu</legend>
                <div class="icon-picker" data-icon-picker>
                    <?php $activeIcon = $existingCustomPayload['icon'] ?? '⬜'; ?>
                    <?php foreach ($availableIcons as $icon => $label): ?>
                        <label class="icon-picker__option" data-icon-option>
                            <input type="radio" name="custom_icon" value="<?= htmlspecialchars($icon) ?>"<?= $activeIcon === $icon ? ' checked' : '' ?>>
                            <span class="icon-picker__symbol" aria-hidden="true"><?= htmlspecialchars($icon) ?></span>
                            <span class="icon-picker__label"><?= htmlspecialchars(ucfirst($label)) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <p class="internet-modal__hint">Strony <code>tomekf1846.pl</code> oraz <code>tomekf1846.com.pl</code> i ich subdomeny są zawsze dozwolone.</p>
            <label class="internet-modal__field">
                <span>Dodatkowe blokowane adresy (po jednym w wierszu)</span>
                <textarea name="custom_blocked" rows="4" data-field="blocked"><?= htmlspecialchars($existingCustomBlockedText) ?></textarea>
            </label>
            <label class="internet-modal__field">
                <span>Dodatkowe dozwolone adresy (po jednym w wierszu)</span>
                <textarea name="custom_allowed" rows="3" data-field="allowed"><?= htmlspecialchars($existingCustomAllowedText) ?></textarea>
            </label>
            <label class="internet-modal__field">
                <span>Adresy do odblokowania z trybu bazowego (po jednym w wierszu)</span>
                <textarea name="custom_unblocked" rows="3" data-field="unblocked"><?= htmlspecialchars($existingCustomUnblockedText) ?></textarea>
            </label>
            <label class="internet-modal__field">
                <span>Strona domowa dla trybu własnego</span>
                <input type="url" name="custom_safe_home" value="<?= htmlspecialchars((string) ($currentSafeHome ?? ''), ENT_QUOTES) ?>" placeholder="https://bezpieczna-strona.pl" data-field="safe-home" />
            </label>
        </div>
        <footer class="internet-modal__footer">
            <button type="button" class="btn btn--ghost" data-close-modal>Anuluj</button>
            <button type="submit" class="btn">Zapisz tryb</button>
        </footer>
    </form>
</dialog>
</body>
</html>

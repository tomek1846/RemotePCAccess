<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/logs.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

$categories = systeminfo_log_categories();
$categoryLabels = [
    'ERROR' => 'Błędy',
    'WARNING' => 'Ostrzeżenia',
    'INFO' => 'Informacje',
    'TASK' => 'Zadania',
];

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    http_response_code(400);
    echo '<p>Brak parametru application_id.</p>';
    exit;
}

$actionId = null;
if (isset($_GET['action_id'])) {
    $actionIdValue = is_array($_GET['action_id']) ? reset($_GET['action_id']) : $_GET['action_id'];
    $actionIdValue = trim((string) $actionIdValue);
    if ($actionIdValue !== '' && ctype_digit($actionIdValue)) {
        $actionId = (int) $actionIdValue;
        if ($actionId <= 0) {
            $actionId = null;
        }
    }
}
$searchQuery = isset($_GET['search']) ? trim((string) $_GET['search']) : '';
$sortOption = isset($_GET['sort']) ? strtolower(trim((string) $_GET['sort'])) : 'newest';
$limitOption = isset($_GET['limit']) ? (int) $_GET['limit'] : 100;
$categoryFilterRaw = $_GET['category'] ?? $_GET['categories'] ?? null;
$selectedCategories = [];

if ($categoryFilterRaw) {
    $source = is_array($categoryFilterRaw) ? $categoryFilterRaw : explode(',', (string) $categoryFilterRaw);
    foreach ($source as $entry) {
        $normalized = systeminfo_normalize_log_category(is_string($entry) ? $entry : (string) $entry);
        if ($normalized) {
            $selectedCategories[$normalized] = true;
        }
    }
}

$pdoError = null;
$logsData = [
    'items' => [],
    'total' => 0,
    'counts' => array_fill_keys($categories, 0),
    'state_counts' => [
        'online' => 0,
        'offline' => 0,
        'unknown' => 0,
    ],
    'latest_log_timestamp' => null,
    'filters' => [
        'limit' => $limitOption,
        'offset' => 0,
        'sort' => $sortOption,
        'categories' => $selectedCategories,
        'application_id' => $applicationId !== '' ? $applicationId : null,
        'search' => $searchQuery,
    ],
];
$computer = null;

try {
    $pdo = systeminfo_pdo();
    $filters = [
        'limit' => $limitOption,
        'sort' => $sortOption,
    ];
    $filters['application_id'] = $applicationId;
    if ($actionId !== null) {
        $filters['action_id'] = $actionId;
    }
    if ($searchQuery !== '') {
        $filters['search'] = $searchQuery;
    }
    if ($selectedCategories) {
        $filters['categories'] = array_keys($selectedCategories);
    }

    $logsData = systeminfo_fetch_logs($pdo, $filters, true);

    if ($applicationId !== '') {
        $computer = fetch_computer($pdo, $applicationId);
    }
} catch (Throwable $e) {
    $pdoError = $e;
}

$initialLogs = $logsData['items'] ?? [];
$counts = $logsData['counts'] ?? array_fill_keys($categories, 0);
$stateCounts = $logsData['state_counts'] ?? ['online' => 0, 'offline' => 0, 'unknown' => 0];
$totalLogs = $logsData['total'] ?? count($initialLogs);
$latestLogTimestamp = $logsData['latest_log_timestamp'] ?? null;
$latestLogLabel = null;
$latestLogTz = $computer['display_timezone'] ?? $computer['timezone'] ?? null;
if ($latestLogTimestamp) {
    $latestDt = parse_datetime($latestLogTimestamp);
    if ($latestDt) {
        $latestLogLabel = format_datetime($latestDt, $latestLogTz);
    }
}
$appliedFilters = $logsData['filters'] ?? $filters ?? [];
$activeCategories = array_keys($appliedFilters['categories'] ?? []);

if (!$activeCategories) {
    $activeCategories = $categories;
}

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$pageStylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$pageScriptsVersion = @filemtime(__DIR__ . '/logerrors.js') ?: time();
$basePath = systeminfo_base_path();
$applicationIdQuery = urlencode($applicationId);
$logsEndpoint = systeminfo_url('API/logs.php');
$backUrl = $applicationId !== '' ? systeminfo_url('computer.php') . '?application_id=' . $applicationIdQuery : null;
$autoRefreshInterval = 10; // seconds

$displayName = 'Logi i błędy – RemoteAccesor';
$systemIdLabel = 'ID: ' . $applicationId;
$systemAliasLabel = null;
$statusSummary = null;
$statusState = 'unknown';
$statusLabel = 'Brak danych';
$lastHeartbeatLabel = null;

if ($computer) {
    $statusSummary = $computer['status_summary'] ?? determine_status($computer, (int) ($computer['status']['heartbeat_interval_seconds'] ?? 180));
    $statusState = strtolower((string) ($statusSummary['state'] ?? 'unknown'));
    $statusLabel = (string) ($statusSummary['label'] ?? 'Brak danych');
    $lastHeartbeat = $statusSummary['last_heartbeat'] ?? null;
    if ($lastHeartbeat instanceof DateTimeImmutable) {
        $tz = $computer['display_timezone'] ?? $computer['timezone'] ?? null;
        $lastHeartbeatLabel = format_datetime($lastHeartbeat, $tz) . ' (' . diff_for_humans($lastHeartbeat) . ' temu)';
    }
    $systemIdLabel = 'ID: ' . ($computer['application_id'] ?? $applicationId);
}

$baseName = is_array($computer) ? ($computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer') : 'Komputer';
$custom = is_array($computer) ? ($computer['custom_display_name'] ?? null) : null;
$topbarTitle = $custom ? $custom . ' (' . $baseName . ')' : $baseName;
$displayName = $topbarTitle . ' – Logi i błędy – RemoteAccesor';
if ($custom) {
    $systemAliasLabel = 'Nazwa systemowa: ' . $baseName;
}

$initialState = [
    'logs' => $initialLogs,
    'meta' => [
        'total' => $totalLogs,
        'counts' => $counts,
        'state_counts' => $stateCounts,
        'latest_log_timestamp' => $latestLogTimestamp,
        'limit' => $appliedFilters['limit'] ?? $limitOption,
        'offset' => $appliedFilters['offset'] ?? 0,
        'sort' => $appliedFilters['sort'] ?? $sortOption,
    ],
    'filters' => [
        'application_id' => $applicationId,
        'categories' => $activeCategories,
        'search' => $appliedFilters['search'] ?? $searchQuery,
        'limit' => $appliedFilters['limit'] ?? $limitOption,
        'sort' => $appliedFilters['sort'] ?? $sortOption,
        'action_id' => $actionId,
    ],
];

function h(?string $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function render_log_card(array $log): string
{
    $category = strtoupper((string) ($log['category'] ?? 'INFO'));
    $state = strtolower((string) ($log['status_summary']['state'] ?? 'unknown'));
    $priority = strtolower((string) ($log['priority'] ?? 'low'));
    $timestampIso = $log['log_timestamp'] ?? null;
    $timestampLabel = $log['log_timestamp_label'] ?? null;
    $timestampAgo = $log['log_timestamp_ago'] ?? null;
    $createdLabel = $log['created_at_label'] ?? null;
    $message = (string) ($log['message'] ?? '');
    $agentName = $log['agent']['display_name'] ?? ($log['application_id'] ?? 'Agent');
    $hostname = $log['agent']['hostname'] ?? null;
    $computerName = $log['agent']['computer_name'] ?? null;
    $responseId = $log['response_id'] ?? null;
    $insight = $log['insight'] ?? null;
    $statusLabel = $log['status_summary']['label'] ?? 'Brak danych';
    $lastHeartbeatLabel = $log['status_summary']['last_heartbeat_label'] ?? null;
    $lastHeartbeatAgo = $log['status_summary']['last_heartbeat_ago'] ?? null;
    $context = $log['context'] ?? [];
    $actionIdContext = null;
    if (is_array($context)) {
        if (array_key_exists('action_id', $context)) {
            $actionIdContext = $context['action_id'];
            unset($context['action_id']);
        } elseif (array_key_exists('actionId', $context)) {
            $actionIdContext = $context['actionId'];
            unset($context['actionId']);
        }
    }
    if ($actionIdContext === null && $responseId !== null && ctype_digit((string) $responseId)) {
        $actionIdContext = (int) $responseId;
    }

    $contextList = '';
    if (is_array($context) && $context) {
        $rows = [];
        foreach ($context as $key => $value) {
            if (is_array($value) || is_object($value)) {
                try {
                    $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    $value = '[złożony obiekt]';
                }
            } elseif (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif ($value === null) {
                $value = '—';
            }
            $rows[] = '<li><span>' . h((string) $key) . '</span><span>' . h((string) $value) . '</span></li>';
        }
        if ($rows) {
            $contextList = '<details class="log-card__context"><summary>Dodatkowe dane</summary><ul class="log-card__context-list">' . implode('', $rows) . '</ul></details>';
        }
    }

    $metaEntries = [];
    $metaEntries[] = '<div><dt>Agent</dt><dd>' . h($agentName) . '</dd></div>';
    if (!empty($log['application_id'])) {
        $metaEntries[] = '<div><dt>ID</dt><dd>' . h((string) $log['application_id']) . '</dd></div>';
    }
    if ($computerName && $computerName !== $agentName) {
        $metaEntries[] = '<div><dt>Nazwa komputera</dt><dd>' . h($computerName) . '</dd></div>';
    }
    if ($hostname) {
        $metaEntries[] = '<div><dt>Host</dt><dd>' . h($hostname) . '</dd></div>';
    }
    if ($responseId) {
        $metaEntries[] = '<div><dt>ID odpowiedzi</dt><dd>' . h($responseId) . '</dd></div>';
    }
    if ($actionIdContext !== null && $actionIdContext !== '') {
        $metaEntries[] = '<div><dt>ID akcji</dt><dd>' . h((string) $actionIdContext) . '</dd></div>';
    }

    $actionIdAttr = '';
    if ($actionIdContext !== null && $actionIdContext !== '') {
        $actionIdAttr = ' data-action-id="' . h((string) $actionIdContext) . '"';
    }
    if ($lastHeartbeatLabel) {
        $metaEntries[] = '<div><dt>Heartbeat</dt><dd>' . h($lastHeartbeatLabel) . '</dd></div>';
    }
    if ($createdLabel && $createdLabel !== $timestampLabel) {
        $metaEntries[] = '<div><dt>Zapisano</dt><dd>' . h($createdLabel) . '</dd></div>';
    }

    $metaHtml = $metaEntries ? '<dl class="log-card__meta">' . implode('', $metaEntries) . '</dl>' : '';
    $insightHtml = $insight ? '<div class="log-card__insight">' . h($insight) . '</div>' : '';

    $timeHtml = '';
    if ($timestampLabel || $timestampAgo) {
        $parts = [];
        if ($timestampLabel) {
            $parts[] = '<time datetime="' . h((string) $timestampIso) . '">' . h($timestampLabel) . '</time>';
        }
        if ($timestampAgo) {
            $parts[] = '<span class="log-card__ago">' . h($timestampAgo) . ' temu</span>';
        }
        $timeHtml = implode(' · ', $parts);
    }

    $heartbeatInfo = '';
    if ($lastHeartbeatAgo) {
        $heartbeatInfo = '<span class="log-card__heartbeat">HB: ' . h($lastHeartbeatAgo) . ' temu</span>';
    }

    return '<article class="log-card log-card--' . strtolower($category) . ' log-card--state-' . h($state) . ' log-card--priority-' . h($priority) . '" data-log-id="' . h((string) $log['id']) . '" data-category="' . h($category) . '" data-state="' . h($state) . '" data-priority="' . h($priority) . '"' . $actionIdAttr . '>
        <header class="log-card__header">
            <div class="log-card__identity">
                <span class="log-card__badge">' . h($category) . '</span>
                <div class="log-card__timestamps">' . $timeHtml . '</div>
            </div>
            <div class="log-card__status">
                <span class="status-chip status-chip--' . h($state) . '">' . h($statusLabel) . '</span>
                ' . $heartbeatInfo . '
                ' . ($responseId ? '<span class="log-card__response">ID odpowiedzi: ' . h($responseId) . '</span>' : '') . '
            </div>
        </header>
        <div class="log-card__body">
            <pre class="log-card__message">' . h($message) . '</pre>
            ' . $metaHtml . '
            ' . $contextList . '
        </div>
        <footer class="log-card__footer">
            <span class="log-card__priority">Priorytet: <strong>' . h(ucfirst($priority)) . '</strong></span>
            ' . $insightHtml . '
        </footer>
    </article>';
}

$logCardsHtml = $initialLogs ? implode("\n", array_map('render_log_card', $initialLogs)) : '';
$initialStateJson = json_encode(
    $initialState,
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
$now = new DateTimeImmutable('now');
$avatarUrl = $currentUser['avatar_url'] ?? null;
$nickname = $currentUser['nickname'] ?? 'Użytkownik';
$isAdminAccount = !empty($currentUser['is_admin']);
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= h($displayName) ?></title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('LogErrors/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $pageStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(systeminfo_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(systeminfo_url('LogErrors/logerrors.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $pageScriptsVersion) ?>" data-auto-refresh="<?= (int) $autoRefreshInterval ?>"></script>
</head>
<body class="layout layout--logs" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-api-endpoint="<?= htmlspecialchars($logsEndpoint, ENT_QUOTES) ?>" data-application-id="<?= h($applicationId) ?>" data-action-id="<?= h($actionId !== null ? (string) $actionId : '') ?>">
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo">
            <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" />
        </div>
        <div>
            <h1>RemoteAccesor</h1>
            <p class="topbar__alias">Nick: <?= h($nickname) ?></p>
            <p class="topbar__alias">Logi i błędy – <?= h($topbarTitle) ?></p>
            <?php if ($systemIdLabel): ?>
                <p class="topbar__alias"><?= h($systemIdLabel) ?></p>
            <?php endif; ?>
            <?php if ($systemAliasLabel): ?>
                <p class="topbar__alias"><?= h($systemAliasLabel) ?></p>
            <?php endif; ?>
        </div>
    </div>
    <div class="topbar__meta">
        <span>Godzina i Data: <strong data-live-clock><?= htmlspecialchars($now->format('d.m.Y H:i:s')) ?></strong></span>
        <div class="topbar__account" data-account>
            <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
                <?php if ($avatarUrl): ?>
                    <span class="topbar__avatar"><img src="<?= htmlspecialchars($avatarUrl, ENT_QUOTES) ?>" alt="Avatar użytkownika" /></span>
                <?php endif; ?>
                <span><?= h($nickname) ?></span>
                <?php if ($isAdminAccount): ?>
                    <span class="badge badge--admin">Administrator</span>
                <?php endif; ?>
                <span class="topbar__caret" aria-hidden="true"></span>
            </button>
            <div class="topbar__dropdown" data-account-menu>
                <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('profile.php'), ENT_QUOTES) ?>">Mój profil</a>
                <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('profile.php#security'), ENT_QUOTES) ?>">Zabezpieczenia</a>
                <button type="button" class="topbar__dropdown-item" data-token-modal-open>Dodawanie komputera</button>
                <?php if ($isAdminAccount): ?>
                    <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('Admin/index.php'), ENT_QUOTES) ?>">Panel admina</a>
                <?php endif; ?>
                <a class="topbar__dropdown-item topbar__dropdown-item--danger" href="<?= htmlspecialchars(systeminfo_url('logout.php'), ENT_QUOTES) ?>">Wyloguj się</a>
            </div>
        </div>
    </div>
    <nav class="topbar__actions">
        <span class="status-chip status-chip--<?= h($statusState) ?>" data-status-chip><?= h($statusLabel) ?></span>
        <?php if ($lastHeartbeatLabel): ?>
            <span class="topbar__alias">Ostatnie połączenie: <?= h($lastHeartbeatLabel) ?></span>
        <?php endif; ?>
        <?php if ($latestLogLabel): ?>
            <span class="topbar__alias">Ostatni log: <?= h($latestLogLabel) ?></span>
        <?php endif; ?>
        <?php if ($backUrl): ?>
            <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>">&larr; Powrót do komputera</a>
        <?php endif; ?>
    </nav>
</header>
<main class="logs-layout" data-auto-refresh-interval="<?= (int) $autoRefreshInterval ?>">
    <section class="logs-summary">
        <article class="summary__card summary__card--total">
            <span class="summary__label">Łącznie wpisów</span>
            <span class="summary__value" data-summary="total"><?= (int) $totalLogs ?></span>
            <span class="summary__delta" data-summary-latest><?= $latestLogLabel ? 'Ostatni wpis: ' . h($latestLogLabel) : 'Brak danych' ?></span>
        </article>
        <?php foreach ($categories as $category): ?>
            <article class="summary__card summary__card--<?= strtolower($category) ?>">
                <span class="summary__label"><?= h($categoryLabels[$category] ?? $category) ?></span>
                <span class="summary__value" data-summary-category="<?= h($category) ?>"><?= (int) ($counts[$category] ?? 0) ?></span>
            </article>
        <?php endforeach; ?>
        <article class="summary__card summary__card--offline">
            <span class="summary__label">Logi od agentów offline</span>
            <span class="summary__value" data-summary-state="offline"><?= (int) ($stateCounts['offline'] ?? 0) ?></span>
        </article>
    </section>

    <section class="logs-panel">
        <header class="logs-panel__toolbar">
            <div class="logs-panel__search">
                <label for="logs-search" class="sr-only">Wyszukaj w logach</label>
                <input type="search" id="logs-search" name="search" placeholder="Szukaj po treści, agencie, ID..." value="<?= h($searchQuery) ?>" data-logs-search />
            </div>
            <div class="logs-panel__filters" role="group" aria-label="Filtr kategorii">
                <?php foreach ($categories as $category):
                    $isActive = in_array($category, $activeCategories, true);
                ?>
                    <button type="button" class="logs-filter <?= $isActive ? 'is-active' : '' ?>" data-filter-category="<?= h($category) ?>">
                        <span><?= h($categoryLabels[$category] ?? $category) ?></span>
                        <span class="logs-filter__count" data-category-count="<?= h($category) ?>"><?= (int) ($counts[$category] ?? 0) ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="logs-panel__options">
                <label class="logs-option">
                    <span>Sortowanie</span>
                    <select data-logs-sort>
                        <option value="newest"<?= $sortOption === 'newest' ? ' selected' : '' ?>>Najnowsze</option>
                        <option value="oldest"<?= $sortOption === 'oldest' ? ' selected' : '' ?>>Najstarsze</option>
                        <option value="severity"<?= $sortOption === 'severity' ? ' selected' : '' ?>>Priorytet</option>
                    </select>
                </label>
                <label class="logs-option">
                    <span>Limit</span>
                    <select data-logs-limit>
                        <?php foreach ([25, 50, 100, 250, 500] as $option): ?>
                            <option value="<?= $option ?>"<?= $limitOption === $option ? ' selected' : '' ?>><?= $option ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="logs-option logs-option--toggle">
                    <input type="checkbox" data-logs-autorefresh checked />
                    <span>Auto-odświeżanie</span>
                    <span class="logs-refresh" data-refresh-status>Aktywne</span>
                </label>
            </div>
        </header>
        <?php if ($pdoError): ?>
            <div class="alert alert--error">
                <strong>Brak połączenia z bazą danych.</strong>
                <span><?= h($pdoError->getMessage()) ?></span>
            </div>
        <?php endif; ?>
        <div class="logs-panel__list" data-log-list>
            <?php if ($logCardsHtml): ?>
                <?= $logCardsHtml ?>
            <?php else: ?>
                <p class="logs-empty">Brak zarejestrowanych logów dla wybranych filtrów.</p>
            <?php endif; ?>
        </div>
    </section>
</main>

<div class="modal" data-token-modal hidden>
    <div class="modal__overlay" data-token-modal-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="token-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-token-modal-close></button>
        <div class="modal__content">
            <h2 id="token-modal-title">Rejestracja komputera</h2>
            <p>Wprowadź token z aplikacji agenta, aby połączyć komputer z kontem.</p>
            <form class="modal__form" data-token-form>
                <label for="modal-token">Token komputera</label>
                <input type="text" id="modal-token" name="token" autocomplete="off" />
                <div class="modal__actions">
                    <button type="button" class="btn btn--ghost" data-token-modal-close>Anuluj</button>
                    <button type="submit" class="btn btn--primary">Dodaj komputer</button>
                </div>
                <p class="modal__hint">Token znajdziesz w aplikacji RemoteAccesor Agent.</p>
            </form>
        </div>
    </div>
</div>
<script type="application/json" id="logs-bootstrap"><?= $initialStateJson ?></script>
</body>
</html>

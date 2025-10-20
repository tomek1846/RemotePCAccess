<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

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
            'Nie masz dostępu do edytora plików tekstowych dla tego komputera.',
            403,
            null,
            null,
            null,
            remoteaccesor_url()
        );
    }
}

$accountBlocked = ($currentUser['block_notice'] ?? null) !== null || auth_account_is_blocked($currentUser);
if ($accountBlocked) {
    remoteaccesor_render_error(
        'Konto zablokowane',
        'Twoje konto zostało zablokowane przez administratora. Edytor plików jest niedostępny.',
        423,
        null,
        null,
        remoteaccesor_url('logout.php'),
        remoteaccesor_url()
    );
}

$computer = null;
$pdo = null;

try {
    $pdo = remoteaccesor_pdo();
    $computer = fetch_computer($pdo, $applicationId);
} catch (Throwable $exception) {
    remoteaccesor_render_error(
        'Błąd bazy danych',
        'Nie udało się pobrać informacji o komputerze.',
        500,
        $exception,
        null,
        null,
        remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId)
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
    ];
}

$status = $computer['status_summary'] ?? determine_status($computer);
$statusState = strtolower((string) ($status['state'] ?? 'unknown'));
if (!in_array($statusState, ['online', 'offline', 'unknown'], true)) {
    $statusState = 'unknown';
}
$statusLabel = (string) ($status['label'] ?? 'Brak danych');
$isOnline = $statusState === 'online';

$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$pageStylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/text-editor.js') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$basePath = remoteaccesor_base_path();

$pollInterval = 1200;
$applicationIdQuery = urlencode($applicationId);
$backUrl = remoteaccesor_url('FileManager/index.php') . '?application_id=' . $applicationIdQuery;
$apiUrl = remoteaccesor_url('API/file_manager.php');
$downloadUrl = remoteaccesor_url('API/file_manager_download.php');
$adminRequestUrl = remoteaccesor_url('API/request_admin_privileges.php');
$initialAdminState = isset($computer['agent_is_admin'])
    ? ($computer['agent_is_admin'] ? 'true' : 'false')
    : 'unknown';
$now = new DateTimeImmutable('now');
$initialPath = isset($_GET['path']) ? trim((string) $_GET['path']) : '';
$initialNameParam = isset($_GET['name']) ? trim((string) $_GET['name']) : '';
$initialActionId = isset($_GET['action_id']) ? trim((string) $_GET['action_id']) : '';
$initialName = $initialNameParam !== ''
    ? $initialNameParam
    : ($initialPath !== '' ? basename(str_replace('\\', '/', $initialPath)) : '');
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title><?= htmlspecialchars($displayName) ?> – Edytor tekstu</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_url('FileManager/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $pageStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(remoteaccesor_url('FileManager/text-editor.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>"
        data-poll-interval="<?= (int) $pollInterval ?>"></script>
</head>
<body class="layout layout--file-viewer layout--text-editor"
      data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>"
      data-app-id="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
      data-fetch-url="<?= htmlspecialchars($apiUrl, ENT_QUOTES) ?>"
      data-download-url="<?= htmlspecialchars($downloadUrl, ENT_QUOTES) ?>"
      data-status-state="<?= htmlspecialchars($statusState, ENT_QUOTES) ?>"
      data-poll-interval="<?= (int) $pollInterval ?>"
      data-viewer-token="<?= htmlspecialchars((string) ($_GET['token'] ?? ''), ENT_QUOTES) ?>"
      data-back-url="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>"
      data-admin-request-url="<?= htmlspecialchars($adminRequestUrl, ENT_QUOTES) ?>"
      data-initial-admin="<?= htmlspecialchars($initialAdminState, ENT_QUOTES) ?>"
      data-initial-path="<?= htmlspecialchars($initialPath, ENT_QUOTES) ?>"
      data-initial-name="<?= htmlspecialchars($initialName, ENT_QUOTES) ?>"
      data-pending-action-id="<?= htmlspecialchars($initialActionId, ENT_QUOTES) ?>">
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
        <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>" data-viewer-back-link>&larr; Powrót do eksploratora</a>
    </nav>
</header>
<main class="file-viewer">
    <div class="file-viewer__alerts" data-alert-stack></div>
    <div class="file-viewer__workspace">
        <section class="viewer-shell viewer-shell--text">
            <header class="viewer-shell__header">
                <div class="viewer-shell__top">
                    <div class="viewer-shell__title">
                        <h2 class="viewer-shell__heading">Edytor tekstu</h2>
                    </div>
                    <div class="viewer-shell__fields">
                        <div class="viewer-field">
                            <span class="viewer-field__label">Nazwa pliku</span>
                            <span class="viewer-field__value viewer-field__value--primary" data-editor-name></span>
                        </div>
                        <div class="viewer-field">
                            <span class="viewer-field__label">Rozszerzenie</span>
                            <span class="viewer-field__value" data-editor-extension></span>
                        </div>
                        <div class="viewer-field viewer-field--status">
                            <span class="viewer-field__label">Stan zapisu</span>
                            <span class="viewer-field__value file-viewer__status is-hidden" data-viewer-status></span>
                        </div>
                    </div>
                </div>
                <div class="viewer-shell__meta">
                    <div class="viewer-shell__path">
                        <span class="viewer-shell__path-label">Ścieżka:</span>
                        <span class="viewer-shell__path-value file-viewer__path is-hidden" data-editor-path></span>
                    </div>
                    <div class="viewer-shell__toolbar">
                        <span class="viewer-shell__line file-viewer__line" data-editor-line>Linia 1</span>
                        <div class="viewer-shell__buttons">
                            <button type="button" class="btn btn--ghost" data-editor-search>Szukaj</button>
                            <button type="button" class="btn btn--ghost" data-editor-download>Pobierz</button>
                            <button type="button" class="btn" data-editor-save>Zapisz</button>
                            <button type="button" class="btn btn--ghost" data-editor-exit>Wyjście</button>
                        </div>
                    </div>
                </div>
            </header>
            <div class="viewer-shell__body">
                <div class="viewer-shell__editor">
                    <div class="viewer-shell__gutter">
                        <pre class="viewer-shell__lines" data-editor-lines>1</pre>
                    </div>
                    <textarea class="file-viewer__textarea" data-editor-text spellcheck="false"></textarea>
                </div>
            </div>
        </section>
    </div>
</main>
<footer class="footer">
    <small>&copy; <?= date('Y') ?> RemoteAccesor. Wszelkie prawa zastrzeżone.</small>
</footer>
</body>
</html>

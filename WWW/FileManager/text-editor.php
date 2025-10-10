<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    http_response_code(400);
    echo '<p>Brak parametru application_id.</p>';
    return;
}

$pdo = null;
$computer = null;
$pdoError = null;

try {
    $pdo = systeminfo_pdo();
    $computer = fetch_computer($pdo, $applicationId);
} catch (Throwable $exception) {
    $pdoError = $exception;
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

$pollInterval = 1200;
$backUrl = 'index.php?application_id=' . urlencode($applicationId);
$apiUrl = '../API/file_manager.php';
$adminRequestUrl = '../API/request_admin_privileges.php';
$initialAdminState = isset($computer['agent_is_admin'])
    ? ($computer['agent_is_admin'] ? 'true' : 'false')
    : 'unknown';
$now = new DateTimeImmutable('now');
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= htmlspecialchars($displayName) ?> – Edytor tekstu – Systeminfo</title>
    <link rel="stylesheet" href="../assets/styles.css?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="styles.css?v=<?= urlencode((string) $pageStylesVersion) ?>">
    <script defer src="../assets/app.js?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="text-editor.js?v=<?= urlencode((string) $scriptsVersion) ?>"
        data-poll-interval="<?= (int) $pollInterval ?>"></script>
</head>
<body class="layout layout--file-viewer layout--text-editor"
      data-app-id="<?= htmlspecialchars($applicationId) ?>"
      data-fetch-url="<?= htmlspecialchars($apiUrl) ?>"
      data-status-state="<?= htmlspecialchars($statusState) ?>"
      data-poll-interval="<?= (int) $pollInterval ?>"
      data-viewer-token="<?= htmlspecialchars((string) ($_GET['token'] ?? '')) ?>"
      data-back-url="<?= htmlspecialchars($backUrl) ?>"
      data-admin-request-url="<?= htmlspecialchars($adminRequestUrl) ?>"
      data-initial-admin="<?= htmlspecialchars($initialAdminState) ?>">
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo">SI</div>
        <div>
            <h1><?= htmlspecialchars($displayName) ?></h1>
            <p class="topbar__alias">ID: <?= htmlspecialchars($applicationId) ?></p>
            <p class="topbar__alias<?= $customName ? '' : ' is-hidden' ?>" data-system-name>
                <?= $customName ? 'Nazwa systemowa: ' . htmlspecialchars($baseName) : '' ?>
            </p>
        </div>
    </div>
    <div class="topbar__meta">
        <span>Godzina i Data: <strong data-live-clock><?= htmlspecialchars($now->format('d.m.Y H:i:s')) ?></strong></span>
    </div>
    <nav class="topbar__actions">
        <span class="status-chip status-chip--<?= htmlspecialchars($statusState) ?>" data-status-chip><?= htmlspecialchars($statusLabel) ?></span>
        <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl) ?>">&larr; Powrót do eksploratora</a>
    </nav>
</header>
<main class="file-viewer">
    <div class="file-viewer__workspace">
        <div class="file-viewer__terminal">
            <div class="file-viewer__terminal-header">
                <div class="file-viewer__terminal-lights" aria-hidden="true">
                    <span class="file-viewer__light file-viewer__light--close"></span>
                    <span class="file-viewer__light file-viewer__light--minimize"></span>
                    <span class="file-viewer__light file-viewer__light--maximize"></span>
                </div>
                <p class="file-viewer__terminal-title">Systeminfo – Edytor tekstu</p>
            </div>
            <?php if ($pdoError): ?>
                <div class="alert alert--error file-viewer__alert">
                    <strong>Brak połączenia z bazą danych.</strong>
                    <span><?= htmlspecialchars($pdoError->getMessage()) ?></span>
                </div>
            <?php endif; ?>
            <div class="file-viewer__alerts" data-alert-stack></div>
            <section class="file-viewer__panel file-viewer__panel--text">
                <div class="file-viewer__panel-layer" aria-hidden="true"></div>
                <div class="file-viewer__surface">
                    <div class="viewer-shell viewer-shell--text">
                        <header class="viewer-shell__header">
                            <div class="viewer-shell__top">
                                <div class="viewer-shell__title">
                                    <span class="viewer-shell__program">Systeminfo</span>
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
                        <div class="viewer-shell__status">
                            <div class="file-viewer__status-message is-hidden" data-status-message></div>
                        </div>
                        <div class="viewer-shell__body">
                            <div class="viewer-shell__editor">
                                <div class="viewer-shell__gutter">
                                    <pre class="viewer-shell__lines" data-editor-lines>1</pre>
                                </div>
                            <textarea class="file-viewer__textarea" data-editor-text spellcheck="false"></textarea>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </div>
</main>
</body>
</html>
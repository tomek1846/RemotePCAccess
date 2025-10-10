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

$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$pageStylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/media-viewer.js') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();

$pollInterval = 1200;
$backUrl = 'index.php?application_id=' . urlencode($applicationId);
$apiUrl = '../API/file_manager.php';
$now = new DateTimeImmutable('now');
$kind = isset($_GET['kind']) ? trim((string) $_GET['kind']) : '';
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= htmlspecialchars($displayName) ?> – Podgląd pliku – Systeminfo</title>
    <link rel="stylesheet" href="../assets/styles.css?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="styles.css?v=<?= urlencode((string) $pageStylesVersion) ?>">
    <script defer src="../assets/app.js?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="media-viewer.js?v=<?= urlencode((string) $scriptsVersion) ?>"
        data-poll-interval="<?= (int) $pollInterval ?>"></script>
</head>
<body class="layout layout--file-viewer layout--media-viewer"
      data-app-id="<?= htmlspecialchars($applicationId) ?>"
      data-fetch-url="<?= htmlspecialchars($apiUrl) ?>"
      data-status-state="<?= htmlspecialchars($statusState) ?>"
      data-poll-interval="<?= (int) $pollInterval ?>"
      data-viewer-token="<?= htmlspecialchars((string) ($_GET['token'] ?? '')) ?>"
      data-back-url="<?= htmlspecialchars($backUrl) ?>"
      data-media-kind="<?= htmlspecialchars($kind) ?>">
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
                <p class="file-viewer__terminal-title">Systeminfo – Odtwarzacz multimediów</p>
            </div>
            <?php if ($pdoError): ?>
                <div class="alert alert--error file-viewer__alert">
                    <strong>Brak połączenia z bazą danych.</strong>
                    <span><?= htmlspecialchars($pdoError->getMessage()) ?></span>
                </div>
            <?php endif; ?>
            <div class="file-viewer__alerts" data-alert-stack></div>
            <section class="file-viewer__panel file-viewer__panel--media">
                <div class="file-viewer__panel-layer" aria-hidden="true"></div>
                <div class="file-viewer__surface">
                    <div class="viewer-shell viewer-shell--media">
                        <header class="viewer-shell__header">
                            <div class="viewer-shell__top">
                                <div class="viewer-shell__title">
                                    <span class="viewer-shell__program">Systeminfo</span>
                                    <h2 class="viewer-shell__heading">Odtwarzacz multimediów</h2>
                                </div>
                                <div class="viewer-shell__fields">
                                    <div class="viewer-field">
                                        <span class="viewer-field__label">Nazwa pliku</span>
                                        <span class="viewer-field__value viewer-field__value--primary" data-media-title></span>
                                    </div>
                                    <div class="viewer-field">
                                        <span class="viewer-field__label">Rozszerzenie</span>
                                        <span class="viewer-field__value" data-media-extension></span>
                                    </div>
                                    <div class="viewer-field viewer-field--status">
                                        <span class="viewer-field__label">Stan</span>
                                        <span class="viewer-field__value file-viewer__status is-hidden" data-viewer-status></span>
                                    </div>
                                </div>
                            </div>
                            <div class="viewer-shell__meta">
                                <div class="viewer-shell__path">
                                    <span class="viewer-shell__path-label">Ścieżka:</span>
                                    <span class="viewer-shell__path-value file-viewer__path is-hidden" data-media-path></span>
                                </div>
                                <div class="viewer-shell__toolbar viewer-shell__toolbar--media">
                                    <div class="viewer-shell__buttons">
                                        <button type="button" class="btn btn--ghost" data-media-download>Pobierz</button>
                                        <button type="button" class="btn btn--ghost" data-media-exit>Wyjście</button>
                                    </div>
                                </div>
                            </div>
                        <div class="viewer-shell__body viewer-shell__body--media">
                            <div class="viewer-media" data-media-container>
                                <div class="file-viewer__placeholder" data-media-placeholder>Ładowanie podglądu…</div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
</main>
</body>
</html>
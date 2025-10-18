<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    http_response_code(400);
    echo '<p>Brak parametru application_id.</p>';
    return;
}

$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];
if (!$isAdmin) {
    $allowedSet = array_flip(array_map('strval', $accessibleAgents));
    if (!isset($allowedSet[$applicationId])) {
        http_response_code(403);
        echo '<p>Brak uprawnień do tego komputera.</p>';
        return;
    }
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
$basePath = systeminfo_base_path();

$pollInterval = 1200;
$applicationIdQuery = urlencode($applicationId);
$backUrl = systeminfo_url('FileManager/index.php') . '?application_id=' . $applicationIdQuery;
$apiUrl = systeminfo_url('API/file_manager.php');
$downloadUrl = systeminfo_url('API/file_manager_download.php');
$adminRequestUrl = systeminfo_url('API/request_admin_privileges.php');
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
$avatarUrl = $currentUser['avatar_url'] ?? null;
$nickname = $currentUser['nickname'] ?? 'Użytkownik';
$isAdmin = !empty($currentUser['is_admin']);
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= htmlspecialchars($displayName) ?> – Edytor tekstu – RemoteAccesor</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('FileManager/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $pageStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(systeminfo_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(systeminfo_url('FileManager/text-editor.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>"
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
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo">
            <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" />
        </div>
        <div>
            <h1>RemoteAccesor</h1>
            <p class="topbar__alias">Nick: <?= htmlspecialchars($nickname) ?></p>
            <p class="topbar__alias">Komputer: <?= htmlspecialchars($displayName) ?></p>
            <p class="topbar__alias">ID: <?= htmlspecialchars($applicationId) ?></p>
            <p class="topbar__alias<?= $customName ? '' : ' is-hidden' ?>" data-system-name>
                <?= $customName ? 'Nazwa systemowa: ' . htmlspecialchars($baseName) : '' ?>
            </p>
        </div>
    </div>
    <div class="topbar__meta">
        <span>Godzina i Data: <strong data-live-clock><?= htmlspecialchars($now->format('d.m.Y H:i:s')) ?></strong></span>
        <div class="topbar__account" data-account>
            <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
                <?php if ($avatarUrl): ?>
                    <span class="topbar__avatar"><img src="<?= htmlspecialchars($avatarUrl, ENT_QUOTES) ?>" alt="Avatar użytkownika" /></span>
                <?php endif; ?>
                <span><?= htmlspecialchars($nickname) ?></span>
                <?php if ($isAdmin): ?>
                    <span class="badge badge--admin">Administrator</span>
                <?php endif; ?>
                <span class="topbar__caret" aria-hidden="true"></span>
            </button>
            <div class="topbar__dropdown" data-account-menu>
                <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('profile.php'), ENT_QUOTES) ?>">Mój profil</a>
                <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('profile.php#security'), ENT_QUOTES) ?>">Zabezpieczenia</a>
                <button type="button" class="topbar__dropdown-item" data-token-modal-open>Dodawanie komputera</button>
                <?php if ($isAdmin): ?>
                    <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('Admin/index.php'), ENT_QUOTES) ?>">Panel admina</a>
                <?php endif; ?>
                <a class="topbar__dropdown-item topbar__dropdown-item--danger" href="<?= htmlspecialchars(systeminfo_url('logout.php'), ENT_QUOTES) ?>">Wyloguj się</a>
            </div>
        </div>
    </div>
    <nav class="topbar__actions">
        <span class="status-chip status-chip--<?= htmlspecialchars($statusState) ?>" data-status-chip><?= htmlspecialchars($statusLabel) ?></span>
        <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>" data-viewer-back-link>&larr; Powrót do eksploratora</a>
    </nav>
</header>
<main class="file-viewer">
    <div class="file-viewer__alerts" data-alert-stack></div>
    <div class="file-viewer__workspace">
        <?php if ($pdoError): ?>
            <div class="alert alert--error file-viewer__alert">
                <strong>Brak połączenia z bazą danych.</strong>
                <span><?= htmlspecialchars($pdoError->getMessage()) ?></span>
            </div>
        <?php endif; ?>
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
</body>
</html>

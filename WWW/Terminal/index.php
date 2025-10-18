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
    exit;
}

$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];
if (!$isAdmin) {
    $allowedSet = array_flip(array_map('strval', $accessibleAgents));
    if (!isset($allowedSet[$applicationId])) {
        http_response_code(403);
        echo '<p>Brak uprawnień do tego komputera.</p>';
        exit;
    }
}

$pdo = null;
$pdoError = null;
$computer = null;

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
        'permissions' => default_computer_permissions(),
    ];
}

$permissions = $computer['permissions'] ?? default_computer_permissions();
$isLockdown = !empty($permissions['global_lockdown']);
$canManage = (bool) ($permissions['can_manage'] ?? true);
$canAccessHome = (bool) ($permissions['home_access'] ?? true);
$canRequestAdmin = (bool) ($permissions['can_request_admin'] ?? true);
if ($isLockdown || !$canAccessHome) {
    $canManage = false;
    $canRequestAdmin = false;
}

$status = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];
$statusState = strtolower((string) ($status['state'] ?? 'unknown'));
if (!in_array($statusState, ['online', 'offline', 'unknown'], true)) {
    $statusState = 'unknown';
}
$isOnline = $statusState === 'online';
$statusLabel = (string) ($status['label'] ?? 'Brak danych');
$terminalAvailable = $isOnline && $canManage && !$isLockdown;
$terminalBlockedReason = null;
if ($isLockdown) {
    $terminalBlockedReason = 'lockdown';
} elseif (!$canAccessHome) {
    $terminalBlockedReason = 'home';
} elseif (!$canManage) {
    $terminalBlockedReason = 'permissions';
} elseif (!$isOnline) {
    $terminalBlockedReason = 'offline';
}
$preferredTimezone = $computer['display_timezone'] ?? $computer['timezone'] ?? null;
$lastHeartbeatLabel = null;
if (isset($status['last_heartbeat']) && $status['last_heartbeat'] instanceof DateTimeImmutable) {
    $lastHeartbeatLabel = format_datetime($status['last_heartbeat'], $preferredTimezone);
}

$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

$agentIsAdmin = array_key_exists('agent_is_admin', $computer) ? $computer['agent_is_admin'] : null;
if ($statusState !== 'online') {
    $agentIsAdmin = null;
}

$adminBadgeLabel = 'Nieokreślono';
$adminBadgeClass = 'badge badge--muted';
if ($agentIsAdmin === true) {
    $adminBadgeLabel = 'Administrator';
    $adminBadgeClass = 'badge badge--success';
} elseif ($agentIsAdmin === false) {
    $adminBadgeLabel = 'Zwykły użytkownik';
    $adminBadgeClass = 'badge badge--warning';
}

$stylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$globalStylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/terminal.js') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$basePath = systeminfo_base_path();
$pollInterval = 2000;
$applicationIdQuery = urlencode($applicationId);
$backUrl = systeminfo_url('computer.php') . '?application_id=' . $applicationIdQuery;
$apiUrl = systeminfo_url('API/powershell.php');
$initialAdminState = $agentIsAdmin === null ? 'unknown' : ($agentIsAdmin ? 'true' : 'false');
$defaultPrompt = 'PS C:\>';
$now = new DateTimeImmutable('now');
$adminRequestDisabled = !$canManage || $isLockdown || !$canRequestAdmin;
$terminalOverlayTitle = 'Agent offline';
$terminalOverlayMessage = 'Połącz komputer, aby korzystać ze zdalnego terminala.';
if ($terminalBlockedReason === 'lockdown') {
    $terminalOverlayTitle = 'Dostęp zablokowany';
    $terminalOverlayMessage = 'Terminal został wyłączony przez administratora podczas całkowitej blokady.';
} elseif ($terminalBlockedReason === 'permissions') {
    $terminalOverlayTitle = 'Zarządzanie wyłączone';
    $terminalOverlayMessage = 'Włącz zdalne zarządzanie, aby skorzystać z terminala.';
} elseif ($terminalBlockedReason === 'home') {
    $terminalOverlayTitle = 'Brak dostępu';
    $terminalOverlayMessage = 'Administrator wyłączył dostęp do tego modułu.';
}
 $avatarUrl = $currentUser['avatar_url'] ?? null;
$nickname = $currentUser['nickname'] ?? 'Użytkownik';
$isAdminAccount = !empty($currentUser['is_admin']);
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= htmlspecialchars($displayName) ?> – Terminal – RemoteAccesor</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $globalStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Terminal/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(systeminfo_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(systeminfo_url('Terminal/terminal.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>" data-poll-interval="<?= (int) $pollInterval ?>"></script>
</head>
<body
    class="layout layout--terminal"
    data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>"
    data-app-id="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
    data-application-id="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
    data-fetch-url="<?= htmlspecialchars($apiUrl, ENT_QUOTES) ?>"
    data-status-state="<?= htmlspecialchars($statusState, ENT_QUOTES) ?>"
    data-lockdown="<?= $isLockdown ? 'true' : 'false' ?>"
    data-initial-admin="<?= htmlspecialchars($initialAdminState, ENT_QUOTES) ?>"
    data-admin-request-url="<?= htmlspecialchars(systeminfo_url('API/request_admin_privileges.php'), ENT_QUOTES) ?>"
    data-can-request-admin="<?= ($canManage && $canRequestAdmin) ? 'true' : 'false' ?>"
    data-can-manage="<?= $canManage ? 'true' : 'false' ?>"
    data-can-access-home="<?= $canAccessHome ? 'true' : 'false' ?>"
    data-terminal-prompt="<?= htmlspecialchars($defaultPrompt, ENT_QUOTES) ?>"
    data-terminal-shell-default="powershell"
    data-terminal-shell="powershell"
    data-terminal-prompt-powershell="<?= htmlspecialchars($defaultPrompt, ENT_QUOTES) ?>"
    data-terminal-prompt-cmd="C:\\>"
    data-terminal-placeholder-powershell="Wpisz polecenie PowerShell i naciśnij Enter"
    data-terminal-placeholder-cmd="Wpisz polecenie CMD i naciśnij Enter"
    data-poll-interval="<?= (int) $pollInterval ?>"
>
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
        <span class="status-chip status-chip--<?= htmlspecialchars($statusState) ?>" data-status-chip><?= htmlspecialchars($statusLabel) ?></span>
        <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>">&larr; Powrót do panelu</a>
    </nav>
</header>
<main class="terminal-page">
    <?php if ($pdoError): ?>
        <div class="alert alert--error">
            <strong>Brak połączenia z bazą danych.</strong>
            <span><?= htmlspecialchars($pdoError->getMessage()) ?></span>
        </div>
    <?php endif; ?>
    <?php if ($isLockdown): ?>
        <div class="alert alert--warning">
            Ten komputer jest obecnie objęty całkowitą blokadą administracyjną. Terminal pozostaje wyłączony do czasu jej zdjęcia.
        </div>
    <?php elseif (!$canAccessHome): ?>
        <div class="alert alert--warning">
            Dostęp do terminala został wyłączony przez administratora.
        </div>
    <?php elseif (!$canManage): ?>
        <div class="alert alert--info">
            Zdalne zarządzanie tym komputerem jest wyłączone w uprawnieniach administratora.
        </div>
    <?php endif; ?>
    <div class="terminal-page__alerts" data-alert-stack></div>
    <section class="terminal-shell" data-terminal-shell>
        <div class="terminal-shell__toolbar">
            <div class="terminal-shell__toolbar-row">
                <div class="terminal-shell__mode" data-terminal-shell-switch>
                    <span class="terminal-shell__mode-title">Terminal</span>
                    <span class="terminal-shell__mode-label">Tryb:
                        <span class="terminal-shell__mode-current" data-terminal-shell-label>PowerShell</span>
                    </span>
                    <div class="terminal-shell__mode-buttons" role="group" aria-label="Wybierz tryb terminala">
                        <button type="button" class="btn btn--ghost btn--small is-active" data-terminal-shell-button="powershell">PowerShell</button>
                        <button type="button" class="btn btn--ghost btn--small" data-terminal-shell-button="cmd">CMD</button>
                    </div>
                </div>
                <div class="terminal-shell__toolbar-actions">
                    <div class="terminal-shell__history-controls">
                        <label class="terminal-shell__limit">
                            <span>Limit linii</span>
                            <select data-terminal-limit>
                                <option value="75">75</option>
                                <option value="100">100</option>
                                <option value="250" selected>250</option>
                                <option value="500">500</option>
                                <option value="1000">1000</option>
                                <option value="Infinity">Nieskończoność</option>
                            </select>
                        </label>
                        <button type="button" class="btn btn--ghost btn--small" data-terminal-history-clear>Wyczyść historię</button>
                    </div>
                    <button
                            type="button"
                            class="btn btn--ghost btn--small terminal-shell__width-toggle"
                            data-terminal-width-toggle
                            aria-pressed="false"
                    >Rozszerz terminal</button>
                    </div>
                </div>
                <form class="terminal-shell__admin" data-terminal-admin-form method="post">
                    <span class="<?= htmlspecialchars($adminBadgeClass) ?>" data-terminal-admin><?= htmlspecialchars($adminBadgeLabel) ?></span>
                    <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                    <button type="submit" class="btn btn--ghost btn--small" data-terminal-admin-button<?= $adminRequestDisabled ? ' disabled' : '' ?>>Wymuś uprawnienia administratora</button>
                </form>
            </div>
        </div>
        <div class="terminal" data-terminal-output>
            <div class="terminal__placeholder" data-terminal-placeholder>
                <p>Oczekiwanie na dane terminala…</p>
            </div>
        </div>
        <div class="terminal__overlay<?= $terminalAvailable ? '' : ' is-active' ?>" data-terminal-overlay data-overlay-reason="<?= htmlspecialchars($terminalBlockedReason ?? '') ?>">
            <div>
                <h3><?= htmlspecialchars($terminalOverlayTitle) ?></h3>
                <p><?= htmlspecialchars($terminalOverlayMessage) ?></p>
            </div>
        </div>
        <form class="terminal__input" data-terminal-form autocomplete="off">
            <label for="terminal-command" class="sr-only">Polecenie terminala</label>
            <div class="terminal__prompt" aria-hidden="true"><?= htmlspecialchars($defaultPrompt) ?></div>
            <input
                type="text"
                id="terminal-command"
                name="command"
                placeholder="Wpisz polecenie PowerShell i naciśnij Enter"
                autocomplete="off"
                spellcheck="false"
                data-terminal-command
                <?= $terminalAvailable ? '' : 'disabled' ?>
            />
            <button type="submit" class="btn btn--primary"<?= $terminalAvailable ? '' : ' disabled' ?>>Wyślij</button>
        </form>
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
</body>
</html>

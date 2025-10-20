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
            'Nie masz dostępu do menedżera plików dla tego komputera.',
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
        'Twoje konto zostało zablokowane przez administratora. Menedżer plików jest niedostępny.',
        423,
        null,
        null,
        remoteaccesor_url('logout.php'),
        remoteaccesor_url()
    );
}

$pdo = null;
$computer = null;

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
        'permissions' => default_computer_permissions(),
    ];
}

$permissions = $computer['permissions'] ?? default_computer_permissions();
$isLockdown = !empty($permissions['global_lockdown']);
$canAccessHome = (bool) ($permissions['home_access'] ?? true);
$canRequestAdmin = (bool) ($permissions['can_request_admin'] ?? true);
$fileManagerAccess = (bool) ($permissions['file_manager_access'] ?? true);
$fileManagerDownload = (bool) ($permissions['file_manager_download'] ?? true);
$fileManagerUpload = (bool) ($permissions['file_manager_upload'] ?? true);
$fileManagerDelete = (bool) ($permissions['file_manager_delete'] ?? true);
$fileManagerRename = (bool) ($permissions['file_manager_rename'] ?? true);
$fileManagerCreate = (bool) ($permissions['file_manager_create'] ?? true);
$fileManagerOpenText = (bool) ($permissions['file_manager_open_text'] ?? true);
$fileManagerEditText = (bool) ($permissions['file_manager_edit_text'] ?? true);
$fileManagerOpenMedia = (bool) ($permissions['file_manager_open_media'] ?? true);
if ($isLockdown || !$canAccessHome) {
    $canRequestAdmin = false;
    $fileManagerAccess = false;
    $fileManagerDownload = false;
    $fileManagerUpload = false;
    $fileManagerDelete = false;
    $fileManagerRename = false;
    $fileManagerCreate = false;
    $fileManagerOpenText = false;
    $fileManagerEditText = false;
    $fileManagerOpenMedia = false;
}

$status = $computer['status_summary'] ?? determine_status($computer);
$statusState = strtolower((string) ($status['state'] ?? 'unknown'));
if (!in_array($statusState, ['online', 'offline', 'unknown'], true)) {
    $statusState = 'unknown';
}
$statusLabel = (string) ($status['label'] ?? 'Brak danych');
$isOnline = $statusState === 'online';
$fileManagerAvailable = $isOnline && !$isLockdown && $canAccessHome && $fileManagerAccess;
$fileManagerBlockedReason = null;
if ($isLockdown) {
    $fileManagerBlockedReason = 'lockdown';
} elseif (!$canAccessHome) {
    $fileManagerBlockedReason = 'home';
} elseif (!$fileManagerAccess) {
    $fileManagerBlockedReason = 'permissions';
} elseif (!$isOnline) {
    $fileManagerBlockedReason = 'offline';
}
$agentIsAdmin = array_key_exists('agent_is_admin', $computer) ? $computer['agent_is_admin'] : null;
if (!$isOnline) {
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
$preferredTimezone = $computer['display_timezone'] ?? $computer['timezone'] ?? null;
$lastHeartbeatLabel = null;
if (isset($status['last_heartbeat']) && $status['last_heartbeat'] instanceof DateTimeImmutable) {
    $lastHeartbeatLabel = format_datetime($status['last_heartbeat'], $preferredTimezone);
}

$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$pageStylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/file-manager.js') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$basePath = remoteaccesor_base_path();

$pollInterval = 1200;
$applicationIdQuery = urlencode($applicationId);
$backUrl = remoteaccesor_url('computer.php') . '?application_id=' . $applicationIdQuery;
$apiUrl = remoteaccesor_url('API/file_manager.php');
$downloadUrl = remoteaccesor_url('API/file_manager_download.php');
$adminRequestUrl = remoteaccesor_url('API/request_admin_privileges.php');
$initialAdminState = $agentIsAdmin === null ? 'unknown' : ($agentIsAdmin ? 'true' : 'false');
$now = new DateTimeImmutable('now');
$adminRequestDisabled = $isLockdown || !$canRequestAdmin;
$fileManagerOverlayTitle = 'Agent offline';
$fileManagerOverlayMessage = 'Połącz komputer, aby zarządzać plikami.';
if ($fileManagerBlockedReason === 'lockdown') {
    $fileManagerOverlayTitle = 'Dostęp zablokowany';
    $fileManagerOverlayMessage = 'Menedżer plików został wyłączony przez administratora podczas całkowitej blokady.';
} elseif ($fileManagerBlockedReason === 'permissions') {
    $fileManagerOverlayTitle = 'Dostęp wyłączony';
    $fileManagerOverlayMessage = 'Administrator zablokował korzystanie z menedżera plików dla tego komputera.';
} elseif ($fileManagerBlockedReason === 'home') {
    $fileManagerOverlayTitle = 'Brak dostępu';
    $fileManagerOverlayMessage = 'Administrator wyłączył dostęp do tego modułu.';
}
$permissionPayload = [
    'access' => $fileManagerAccess,
    'download' => $fileManagerDownload,
    'upload' => $fileManagerUpload,
    'delete' => $fileManagerDelete,
    'rename' => $fileManagerRename,
    'create' => $fileManagerCreate,
    'open_text' => $fileManagerOpenText,
    'edit_text' => $fileManagerEditText,
    'open_media' => $fileManagerOpenMedia,
];
$permissionsJson = htmlspecialchars(json_encode($permissionPayload, JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title><?= htmlspecialchars($displayName) ?> – Menedżer plików – RemoteAccesor</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_url('FileManager/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $pageStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(remoteaccesor_url('FileManager/file-manager.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>"
        data-poll-interval="<?= (int) $pollInterval ?>"></script>
</head>
<body class="layout layout--file-manager"
      data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>"
      data-app-id="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
      data-fetch-url="<?= htmlspecialchars($apiUrl, ENT_QUOTES) ?>"
      data-download-url="<?= htmlspecialchars($downloadUrl, ENT_QUOTES) ?>"
      data-status-state="<?= htmlspecialchars($statusState) ?>"
      data-lockdown="<?= $isLockdown ? 'true' : 'false' ?>"
      data-poll-interval="<?= (int) $pollInterval ?>"
      data-initial-admin="<?= htmlspecialchars($initialAdminState, ENT_QUOTES) ?>"
      data-admin-request-url="<?= htmlspecialchars($adminRequestUrl, ENT_QUOTES) ?>"
      data-permissions="<?= $permissionsJson ?>"
      data-can-request-admin="<?= ($canRequestAdmin && !$isLockdown) ? 'true' : 'false' ?>">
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
<main class="file-manager">
    <?php if ($isLockdown): ?>
        <div class="alert alert--warning">
            Ten komputer jest objęty całkowitą blokadą administracyjną. Menedżer plików pozostaje niedostępny.
        </div>
<?php elseif (!$canAccessHome): ?>
        <div class="alert alert--warning">
            Dostęp do menedżera plików został wyłączony przez administratora.
        </div>
<?php elseif (!$fileManagerAccess): ?>
        <div class="alert alert--info">
            Dostęp do menedżera plików został wyłączony w uprawnieniach tego komputera.
        </div>
<?php endif; ?>
    <div class="file-manager__alerts" data-alert-stack></div>
    <div class="file-manager__layout" data-file-layout>
        <section class="file-manager__panel">
            <header class="file-manager__toolbar">
                <div class="file-manager__path">
                    <button type="button" class="btn btn--ghost btn--icon" data-nav-up title="Katalog nadrzędny">&#8679;</button>
                    <input type="text" class="file-manager__path-input" data-path-input placeholder="Ścieżka" />
                    <button type="button" class="btn" data-path-go>Przejdź</button>
                </div>
                <div class="file-manager__actions">
                    <button type="button" class="btn btn--ghost" data-log-toggle>Pokaż komunikaty</button>
                    <button type="button" class="btn btn--ghost" data-refresh>Odśwież</button>
                    <div class="file-manager__create" data-create-wrapper>
                        <button type="button" class="btn" data-create-toggle<?= $fileManagerCreate ? '' : ' disabled' ?>>Utwórz</button>
                        <div class="file-manager__create-menu" data-create-menu>
                            <button type="button" class="file-manager__create-item" data-create-directory<?= $fileManagerCreate ? '' : ' disabled' ?>>Nowy folder</button>
                            <button type="button" class="file-manager__create-item" data-create-file<?= ($fileManagerCreate && $fileManagerOpenText) ? '' : ' disabled' ?>>Nowy plik tekstowy</button>
                        </div>
                    </div>
                    <button type="button" class="btn btn--ghost" data-download<?= ($fileManagerDownload && $fileManagerAccess) ? '' : ' disabled' ?> disabled>Pobierz</button>
                    <button type="button" class="btn btn--ghost" data-rename<?= ($fileManagerRename && $fileManagerAccess) ? '' : ' disabled' ?> disabled>Zmień nazwę</button>
                    <button type="button" class="btn btn--ghost btn--danger" data-delete<?= ($fileManagerDelete && $fileManagerAccess) ? '' : ' disabled' ?> disabled>Usuń</button>
                    <label class="btn btn--ghost file-manager__upload<?= ($fileManagerUpload && $fileManagerAccess) ? '' : ' is-disabled' ?>">
                        <input type="file" data-upload-input hidden <?= ($fileManagerUpload && $fileManagerAccess) ? '' : 'disabled' ?> />
                        <span>Wybierz plik</span>
                    </label>
                    <button type="button" class="btn" data-upload<?= ($fileManagerUpload && $fileManagerAccess) ? '' : ' disabled' ?> disabled>Wyślij</button>
                </div>
            </header>
            <div class="file-manager__status" data-status-message></div>
            <div class="file-manager__admin">
                <span class="<?= htmlspecialchars($adminBadgeClass) ?>" data-file-manager-admin-badge><?= htmlspecialchars($adminBadgeLabel) ?></span>
                <form class="file-manager__admin-form" data-file-manager-admin-form method="post">
                    <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                    <button type="submit" class="btn btn--ghost btn--small" data-file-manager-admin-button<?= $adminRequestDisabled ? ' disabled' : '' ?>>Wymuś uprawnienia administratora</button>
                </form>
            </div>
            <div class="file-manager__table">
                <table>
                    <thead>
                        <tr>
                            <th>Nazwa</th>
                            <th>Typ</th>
                            <th>Rozmiar</th>
                            <th>Zmodyfikowano</th>
                            <th>Prawa</th>
                            <th class="file-manager__actions-column">Opcje</th>
                        </tr>
                    </thead>
                    <tbody data-file-rows>
                        <tr class="file-manager__empty" data-empty-state>
                            <td colspan="6">Brak danych – wybierz katalog do wyświetlenia.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="file-manager__overlay<?= $fileManagerAvailable ? '' : ' is-active' ?>" data-file-manager-overlay data-overlay-reason="<?= htmlspecialchars($fileManagerBlockedReason ?? '') ?>">
                <div>
                    <h3><?= htmlspecialchars($fileManagerOverlayTitle) ?></h3>
                    <p><?= htmlspecialchars($fileManagerOverlayMessage) ?></p>
                </div>
            </div>
        </section>
        <aside class="file-manager__log-panel" data-log-panel hidden>
            <header class="file-manager__log-header">
                <h2>Komunikaty</h2>
                <button type="button" class="btn btn--ghost btn--small" data-log-clear>Wyczyść</button>
            </header>
            <div class="file-manager__log" data-log-output>
                <div class="file-manager__log-placeholder" data-log-placeholder>
                    <p>Brak komunikatów – wykonaj operację, aby zobaczyć historię.</p>
                </div>
            </div>
        </aside>
    </div>
</main>
<footer class="footer">
    <small>&copy; <?= date('Y') ?> RemoteAccesor. Wszelkie prawa zastrzeżone.</small>
</footer>
</body>
</html>

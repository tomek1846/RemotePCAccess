<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';

$rawIds = $_GET['application_id'] ?? ($_GET['application_ids'] ?? null);
if ($rawIds === null && isset($_GET['id'])) {
    $rawIds = $_GET['id'];
}

$applicationIds = [];
if (is_array($rawIds)) {
    $applicationIds = array_map(static fn($value) => trim((string) $value), $rawIds);
} elseif (is_string($rawIds)) {
    $parts = preg_split('/[\s,;]+/', $rawIds) ?: [];
    $applicationIds = array_map(static fn($value) => trim((string) $value), $parts);
}

$applicationIds = array_values(array_unique(array_filter($applicationIds, static fn($value) => $value !== '')));

if (!$applicationIds) {
    remoteaccessor_render_error(
        'Brak komputerów',
        'Nie wskazano żadnych komputerów do podglądu.',
        400,
        null,
        null,
        null,
        remoteaccessor_url('index.php')
    );
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    remoteaccessor_render_error(
        'Błąd połączenia',
        'Nie udało się połączyć z bazą danych.',
        500,
        $exception,
        null,
        null,
        remoteaccessor_url('index.php')
    );
}

$isAdmin = !empty($currentUser['is_admin']);
$isPanelApp = panel_client_is_app();
$accessibleAgents = $currentUser['agents'] ?? [];
$allowedSet = $isAdmin ? [] : array_flip(array_map('strval', is_array($accessibleAgents) ? $accessibleAgents : []));

$sources = [];
foreach ($applicationIds as $applicationId) {
    if (!$isAdmin && !isset($allowedSet[$applicationId])) {
        continue;
    }
    try {
        $computer = fetch_computer($pdo, $applicationId);
    } catch (Throwable $exception) {
        $computer = null;
    }

    if (!$computer) {
        $computer = [
            'application_id' => $applicationId,
            'computer_name' => 'Nieznany komputer',
            'permissions' => default_computer_permissions(),
        ];
    }

    $permissions = $computer['permissions'] ?? default_computer_permissions();
    $canAccessHome = (bool) ($permissions['home_access'] ?? true);
    $mediaZoneAllowed = (bool) ($permissions['home_media_zone'] ?? true);
    $isLockdown = !empty($permissions['global_lockdown']);
    $streamAvailable = $mediaZoneAllowed && $canAccessHome && !$isLockdown;

    $customName = $computer['custom_display_name'] ?? null;
    $baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
    $displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;
    $systemName = $customName ? $baseName : '';

    $monitorsUrl = remoteaccessor_url('API/get_monitors.php') . '?application_id=' . rawurlencode($applicationId);

    $sources[] = [
        'application_id' => $applicationId,
        'display_name' => $displayName,
        'system_name' => $systemName,
        'monitors_url' => $monitorsUrl,
        'stream_available' => $streamAvailable,
    ];
}

if (!$sources) {
    remoteaccessor_render_error(
        'Brak dostępu',
        'Nie masz uprawnień do wyświetlenia wskazanych komputerów.',
        403,
        null,
        null,
        null,
        remoteaccessor_url('index.php')
    );
}

$stylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/multi.js') ?: time();
$baseStylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$hlsScriptVersion = @filemtime(__DIR__ . '/../assets/hls.min.js') ?: time();

$pageTitle = 'Mozaika ekranów – ' . count($sources) . ' komputer' . (count($sources) === 1 ? '' : 'ów');
$logoUrl = remoteaccessor_asset('img/logo.png');
$viewerStylesUrl = remoteaccessor_url('Ekran/styles.css') . '?v=' . urlencode((string) $stylesVersion);
$baseStylesUrl = remoteaccessor_asset('styles.css') . '?v=' . urlencode((string) $baseStylesVersion);
$multiScriptUrl = remoteaccessor_url('Ekran/multi.js') . '?v=' . urlencode((string) $scriptVersion);
$hlsScriptUrl = remoteaccessor_asset('hls.min.js') . '?v=' . urlencode((string) $hlsScriptVersion);
$panelUrl = remoteaccessor_url('index.php');

?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <link rel="shortcut icon" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($baseStylesUrl, ENT_QUOTES) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($viewerStylesUrl, ENT_QUOTES) ?>">
    <script src="<?= htmlspecialchars($hlsScriptUrl, ENT_QUOTES) ?>" defer></script>
    <script
        defer
        src="<?= htmlspecialchars($multiScriptUrl, ENT_QUOTES) ?>"
        data-view-mode="multi"
    ></script>
</head>
<body class="layout layout--screen<?= $isPanelApp ? ' layout--panel-app' : '' ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
<header class="topbar topbar--screen">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image">
            <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES) ?>" alt="RemoteAccessor" loading="lazy" />
        </div>
        <div>
            <h1>Mozaika ekranów</h1>
            <p>Łącznie komputerów: <strong><?= count($sources) ?></strong></p>
        </div>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Podgląd wielu agentów jednocześnie</span>
    </div>
    <nav class="topbar__actions">
        <a class="btn btn--ghost" href="<?= htmlspecialchars($panelUrl, ENT_QUOTES) ?>">← Powrót do listy</a>
    </nav>
</header>
<main class="screen-shell screen-shell--multi">
    <section class="screen-shell__section screen-shell__section--full">
        <div class="multi-grid" data-multi-grid>
            <?php foreach ($sources as $source): ?>
                <article
                    class="multi-board"
                    data-application-id="<?= htmlspecialchars($source['application_id'], ENT_QUOTES) ?>"
                    data-monitors-url="<?= htmlspecialchars($source['monitors_url'], ENT_QUOTES) ?>"
                    data-stream-available="<?= $source['stream_available'] ? 'true' : 'false' ?>"
                >
                    <header class="multi-board__header">
                        <div>
                            <h2><?= htmlspecialchars($source['display_name']) ?></h2>
                            <p>ID: <span><?= htmlspecialchars($source['application_id']) ?></span></p>
                            <?php if ($source['system_name']): ?>
                                <p class="multi-board__system">System: <?= htmlspecialchars($source['system_name']) ?></p>
                            <?php endif; ?>
                        </div>
                        <div class="multi-board__actions">
                            <span class="badge<?= $source['stream_available'] ? ' badge--success' : ' badge--warning' ?>">
                                <?= $source['stream_available'] ? 'Strumień aktywny' : 'Strumień zablokowany' ?>
                            </span>
                        </div>
                    </header>
                    <div class="screen-player__combined screen-player__combined--board" data-mosaic></div>
                    <p class="multi-board__empty" data-board-empty hidden>Trwa oczekiwanie na dane.</p>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
</main>
<script type="application/json" id="multi-sources"><?= json_encode($sources, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?></script>
</body>
</html>

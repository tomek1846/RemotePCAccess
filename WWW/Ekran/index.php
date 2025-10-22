<?php
declare(strict_types=1);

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
            'Nie masz dostępu do tego komputera.',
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
$mediaZoneAllowed = (bool) ($permissions['home_media_zone'] ?? true);
$canAccessHome = (bool) ($permissions['home_access'] ?? true);
$isLockdown = !empty($permissions['global_lockdown']);

$status = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];
$statusState = strtolower((string) ($status['state'] ?? 'unknown'));
if (!in_array($statusState, ['online', 'offline', 'unknown'], true)) {
    $statusState = 'unknown';
}
$isOffline = $statusState !== 'online';

$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

$streamAvailable = $mediaZoneAllowed && $canAccessHome && !$isLockdown;
$mediaEndpoint = remoteaccesor_url('API/media_stream.php');
$signalingEndpoint = remoteaccesor_url('API/webrtc_signaling.php');
$streamToken = isset($computer['token']) ? (string) $computer['token'] : '';
$stylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/viewer.js') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$backUrl = remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId);
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <title><?= htmlspecialchars($displayName) ?> – Podgląd ekranu – RemoteAccesor</title>
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_url('Ekran/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(remoteaccesor_url('Ekran/viewer.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>"></script>
</head>
<body class="screen-viewer" data-stream-available="<?= $streamAvailable ? 'true' : 'false' ?>">
<header class="screen-viewer__topbar">
    <div>
        <h1><?= htmlspecialchars($displayName) ?></h1>
        <p class="screen-viewer__subtitle">ID: <?= htmlspecialchars($applicationId) ?></p>
    </div>
    <nav class="screen-viewer__actions">
        <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>">&larr; Powrót do panelu</a>
    </nav>
</header>
<main
    class="screen-viewer__content"
    data-stream-container
    data-stream-status="<?= htmlspecialchars($statusState, ENT_QUOTES) ?>"
    data-stream-base="<?= htmlspecialchars($mediaEndpoint, ENT_QUOTES) ?>"
    data-stream-signaling="<?= htmlspecialchars($signalingEndpoint, ENT_QUOTES) ?>"
    data-stream-application="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
    <?php if ($streamToken !== ''): ?>data-stream-token="<?= htmlspecialchars($streamToken, ENT_QUOTES) ?>"<?php endif; ?>
>
    <?php if (!$streamAvailable): ?>
        <div class="screen-viewer__message screen-viewer__message--warning">
            <strong>Dostęp niedostępny.</strong>
            <p>Administrator wyłączył strefę multimediów lub komputer znajduje się w blokadzie.</p>
        </div>
    <?php else: ?>
        <section class="screen-viewer__player">
            <div class="screen-viewer__status is-hidden" data-stream-status-message></div>
            <div class="screen-viewer__controls" data-stream-controls>
                <label class="screen-viewer__control">
                    Monitor
                    <select class="screen-viewer__select" data-stream-monitor aria-label="Wybierz monitor"></select>
                </label>
                <div class="screen-viewer__meta">
                    <span class="screen-viewer__meta-item" data-stream-resolution aria-live="polite"></span>
                    <span class="screen-viewer__meta-item" data-stream-fps aria-live="polite"></span>
                    <span class="screen-viewer__meta-item" data-stream-timestamp aria-live="polite"></span>
                </div>
            </div>
            <div class="screen-viewer__canvas">
                <video
                    class="screen-viewer__video"
                    data-stream-video
                    playsinline
                    autoplay
                    muted
                    controls
                ></video>
                <img
                    class="screen-viewer__fallback is-hidden"
                    data-stream-fallback
                    alt="Podgląd ekranu"
                    decoding="async"
                />
            </div>
            <div class="screen-viewer__hint" data-stream-hint>
                <?php if ($isOffline): ?>
                    Komputer jest offline. Transmisja zostanie wznowiona automatycznie po ponownym połączeniu.
                <?php else: ?>
                    Transmisja w jakości Full HD 60 FPS z automatyczną akceleracją GPU.
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
</main>
</body>
</html>

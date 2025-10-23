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
$viewerQuery = http_build_query(['application_id' => $applicationId], '', '&', PHP_QUERY_RFC3986);
$fullViewUrl = remoteaccesor_url('Ekran/index.php') . '?' . $viewerQuery;
$viewMode = isset($_GET['view']) ? strtolower(trim((string) $_GET['view'])) : '';
$embedMode = $viewMode === 'embed';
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
<body class="screen-viewer<?= $embedMode ? ' screen-viewer--embed' : '' ?>" data-stream-available="<?= $streamAvailable ? 'true' : 'false' ?>">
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
    data-stream-full-url="<?= htmlspecialchars($fullViewUrl, ENT_QUOTES) ?>"
    <?php if ($streamToken !== ''): ?>data-stream-token="<?= htmlspecialchars($streamToken, ENT_QUOTES) ?>"<?php endif; ?>
>
    <?php if (!$streamAvailable): ?>
        <div class="screen-viewer__message screen-viewer__message--warning">
            <strong>Dostęp niedostępny.</strong>
            <p>Administrator wyłączył strefę multimediów lub komputer znajduje się w blokadzie.</p>
        </div>
    <?php else: ?>
        <section class="screen-viewer__player" data-stream-player>
            <div class="screen-viewer__status is-hidden" data-stream-status-message aria-live="polite"></div>
            <div class="screen-viewer__controls" data-stream-controls>
                <label class="screen-viewer__control">
                    Monitor
                    <select class="screen-viewer__select" data-stream-monitor aria-label="Wybierz monitor"></select>
                </label>
                <label class="screen-viewer__control">
                    Rozdzielczość
                    <select class="screen-viewer__select" data-stream-quality aria-label="Wybierz rozdzielczość"></select>
                </label>
                <label class="screen-viewer__control">
                    FPS
                    <select class="screen-viewer__select" data-stream-frame-rate aria-label="Wybierz liczbę klatek na sekundę"></select>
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
                    class="screen-viewer__image is-hidden"
                    data-stream-image
                    alt="Podgląd ekranu"
                    decoding="async"
                />
                <img
                    class="screen-viewer__fallback is-hidden"
                    data-stream-fallback
                    alt="Podgląd ekranu"
                    decoding="async"
                />
            </div>
            <div
                class="screen-viewer__hint"
                data-stream-hint
                data-hint-default="Transmisja w jakości Full HD 60 FPS z automatyczną akceleracją GPU."
                data-hint-waiting="Oczekiwanie na strumień wideo…"
            >
                Transmisja w jakości Full HD 60 FPS z automatyczną akceleracją GPU.
            </div>
            <div class="screen-viewer__overlay is-hidden" data-stream-overlay role="status" aria-live="polite">
                <div class="stream-error" data-error-card>
                    <div class="stream-error__icon" aria-hidden="true">
                        <svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" focusable="false" aria-hidden="true">
                            <rect x="10" y="18" width="30" height="24" rx="4" ry="4"></rect>
                            <line x1="20" y1="42" x2="30" y2="42"></line>
                            <line x1="24" y1="42" x2="24" y2="50"></line>
                            <line x1="16" y1="50" x2="32" y2="50"></line>
                            <circle cx="48" cy="22" r="10"></circle>
                            <line x1="42" y1="16" x2="54" y2="28"></line>
                        </svg>
                    </div>
                    <h2 class="stream-error__title" data-error-title>Brak podglądu</h2>
                    <p class="stream-error__description" data-error-description>Trwa przygotowywanie informacji o stanie ekranu.</p>
                    <a
                        class="stream-error__action<?= $embedMode ? '' : ' is-hidden' ?>"
                        data-error-action
                        href="<?= htmlspecialchars($fullViewUrl, ENT_QUOTES) ?>"
                        target="_top"
                        rel="noopener"
                    >
                        Otwórz pełny podgląd
                    </a>
                </div>
            </div>
        </section>
    <?php endif; ?>
</main>
</body>
</html>

<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';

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
$isPanelApp = panel_client_is_app();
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
$systemNameLine = $customName ? $baseName : '';

$stylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/viewer.js') ?: time();
$baseStylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$hlsScriptVersion = @filemtime(__DIR__ . '/../assets/hls.min.js') ?: time();

$heartbeatThresholdSeconds = max((int) ($computer['status']['heartbeat_interval_seconds'] ?? 0), 7);
$statusSummary = $computer['status_summary'] ?? determine_status($computer, $heartbeatThresholdSeconds);
$initialAgentState = strtolower((string) ($statusSummary['state'] ?? 'unknown'));
if (!in_array($initialAgentState, ['online', 'offline', 'unknown'], true)) {
    $initialAgentState = 'unknown';
}

$initialAgentOfflineReason = $statusSummary['offline_reason'] ?? null;
if (!is_string($initialAgentOfflineReason) || $initialAgentOfflineReason === '') {
    $initialAgentOfflineReason = null;
}
if (
    in_array($initialAgentOfflineReason, ['heartbeat', 'no_response'], true)
    && $initialAgentState !== 'online'
) {
    $initialAgentState = 'offline';
}

$lastHeartbeat = $statusSummary['last_heartbeat'] ?? null;
$initialAgentLastHeartbeatLabel = null;
$initialAgentLastHeartbeatIso = null;
if ($lastHeartbeat instanceof DateTimeImmutable) {
    $initialAgentLastHeartbeatLabel = format_datetime($lastHeartbeat, $computer['timezone'] ?? null);
    $initialAgentLastHeartbeatIso = $lastHeartbeat
        ->setTimezone(new DateTimeZone('UTC'))
        ->format(DATE_ATOM);
}

$initialOfflineSubtitle = 'Agent zgłosił rozłączenie. Czekamy na wznowienie strumienia.';
if ($initialAgentState === 'offline') {
    if ($initialAgentOfflineReason === 'heartbeat') {
        $initialOfflineSubtitle = 'Agent przestał odpowiadać (brak heartbeat). Czekamy na ponowne połączenie.';
    } elseif ($initialAgentOfflineReason === 'no_response') {
        $initialOfflineSubtitle = 'Agent przestał odpowiadać. Czekamy na ponowne połączenie.';
    } elseif ($initialAgentOfflineReason === 'reported') {
        $initialOfflineSubtitle = 'Agent zgłosił wyłączenie strumienia. Oczekiwanie na ponowne uruchomienie.';
    }
    if ($initialAgentLastHeartbeatLabel) {
        $initialOfflineSubtitle .= ' Ostatni heartbeat: ' . $initialAgentLastHeartbeatLabel . '.';
    }
}

$initialOfflineReasonLabel = remoteaccesor_format_offline_reason($initialAgentOfflineReason);

$initialOfflineHeartbeatText = $initialAgentLastHeartbeatLabel ?? 'Brak danych';
$initialOfflineHeartbeatClass = 'screen-player__offline-meta-value';
if (!$initialAgentLastHeartbeatLabel) {
    $initialOfflineHeartbeatClass .= ' is-empty';
}

$overlayShowsWaiting = $initialAgentState !== 'offline';
$overlayStatusAttributes = $overlayShowsWaiting ? ' aria-hidden="false"' : ' hidden aria-hidden="true"';
$spinnerAttributes = $overlayShowsWaiting ? ' aria-hidden="false"' : ' hidden aria-hidden="true"';
$offlineBannerAttributes = $initialAgentState === 'offline' ? ' aria-hidden="false"' : ' hidden aria-hidden="true"';

$apiMonitorsUrl = remoteaccesor_url('API/get_monitors.php') . '?application_id=' . urlencode($applicationId);

$generatedAt = new DateTimeImmutable('now');
$isEmbed = isset($_GET['view']) && strtolower((string) $_GET['view']) === 'embed';

$pageTitle = $isEmbed
    ? 'Podgląd ekranu – ' . $displayName
    : $displayName . ' – Podgląd ekranów';

$logoUrl = remoteaccesor_asset('img/logo.png');
$viewerStylesUrl = remoteaccesor_url('Ekran/styles.css') . '?v=' . urlencode((string) $stylesVersion);
$viewerScriptUrl = remoteaccesor_url('Ekran/viewer.js') . '?v=' . urlencode((string) $scriptsVersion);
$hlsScriptUrl = remoteaccesor_asset('hls.min.js') . '?v=' . urlencode((string) $hlsScriptVersion);
$assetBase = remoteaccesor_asset('styles.css') . '?v=' . urlencode((string) $baseStylesVersion);

?><!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <link rel="shortcut icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($assetBase, ENT_QUOTES) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($viewerStylesUrl, ENT_QUOTES) ?>">
    <script src="<?= htmlspecialchars($hlsScriptUrl, ENT_QUOTES) ?>" defer></script>
    <script
        defer
        src="<?= htmlspecialchars($viewerScriptUrl, ENT_QUOTES) ?>"
        data-application-id="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
        data-monitors-url="<?= htmlspecialchars($apiMonitorsUrl, ENT_QUOTES) ?>"
        data-view-mode="<?= $isEmbed ? 'embed' : 'page' ?>"
        data-agent-state="<?= htmlspecialchars($initialAgentState, ENT_QUOTES) ?>"
        data-agent-offline-reason="<?= htmlspecialchars($initialAgentOfflineReason ?? '', ENT_QUOTES) ?>"
        data-agent-last-heartbeat-label="<?= htmlspecialchars($initialAgentLastHeartbeatLabel ?? '', ENT_QUOTES) ?>"
        data-agent-last-heartbeat="<?= htmlspecialchars($initialAgentLastHeartbeatIso ?? '', ENT_QUOTES) ?>"
        data-agent-heartbeat-threshold="<?= (int) $heartbeatThresholdSeconds ?>"
    ></script>
</head>
<?php if ($isEmbed): ?>
<body class="screen-embed<?= $isPanelApp ? ' layout--panel-app' : '' ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
<div class="screen-embed__root">
    <?php if (!$streamAvailable): ?>
        <div class="screen-embed__overlay is-visible">
            <p>Podgląd ekranu jest niedostępny dla tego komputera.</p>
        </div>
    <?php else: ?>
            <div class="screen-embed__stage" data-screen-root data-screen-mode="embed">
                <video
                    class="screen-embed__video"
                    data-screen-video
                    playsinline
                    autoplay
                    muted
                ></video>
                <div class="screen-embed__overlay" data-screen-overlay>
                    <div class="screen-player__overlay-status screen-player__overlay-status--embed" data-screen-status<?= $overlayStatusAttributes ?>>
                        <div class="screen-player__spinner" data-screen-spinner<?= $spinnerAttributes ?>></div>
                        <p data-screen-message>Buforowanie strumienia…</p>
                    </div>
                    <div class="screen-player__offline screen-player__offline--embed" data-screen-offline-banner<?= $offlineBannerAttributes ?>>
                        <div class="screen-player__offline-card">
                            <div class="screen-player__offline-illustration" aria-hidden="true">
                                <div class="screen-player__offline-monitor">
                                    <span class="screen-player__offline-monitor-frame"></span>
                                    <span class="screen-player__offline-monitor-stand"></span>
                                    <span class="screen-player__offline-monitor-cross"></span>
                                    <span class="screen-player__offline-monitor-glow"></span>
                                </div>
                            </div>
                            <div class="screen-player__offline-content">
                                <h3 class="screen-player__offline-title" data-screen-offline-title>Agent jest offline</h3>
                                <p class="screen-player__offline-subtitle" data-screen-offline-subtitle><?= htmlspecialchars($initialAgentState === 'offline' ? $initialOfflineSubtitle : '', ENT_QUOTES) ?></p>
                                <dl class="screen-player__offline-meta">
                                    <div class="screen-player__offline-meta-item">
                                        <dt>Status połączenia</dt>
                                        <dd class="screen-player__offline-meta-value" data-screen-offline-reason><?= htmlspecialchars($initialOfflineReasonLabel, ENT_QUOTES) ?></dd>
                                    </div>
                                    <div class="screen-player__offline-meta-item">
                                        <dt>Ostatnia aktywność</dt>
                                        <dd>
                                            <time
                                                class="<?= htmlspecialchars($initialOfflineHeartbeatClass, ENT_QUOTES) ?>"
                                                data-screen-offline-heartbeat<?= $initialAgentLastHeartbeatIso ? ' datetime="' . htmlspecialchars($initialAgentLastHeartbeatIso, ENT_QUOTES) . '"' : '' ?>
                                            >
                                                <?= htmlspecialchars($initialOfflineHeartbeatText, ENT_QUOTES) ?>
                                            </time>
                                        </dd>
                                    </div>
                                </dl>
                                <p class="screen-player__offline-hint">Podgląd odświeży się automatycznie, gdy agent nawiąże połączenie.</p>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="screen-embed__controls" data-screen-controls>
                    <button type="button" class="screen-embed__control" data-monitor-prev aria-label="Poprzedni ekran">◀</button>
                    <span class="screen-embed__label" data-monitor-label>Ekran 0</span>
                    <button type="button" class="screen-embed__control" data-monitor-next aria-label="Następny ekran">▶</button>
                </div>
        </div>
    <?php endif; ?>
</div>
</body>
<?php else: ?>
<body class="layout layout--screen<?= $isPanelApp ? ' layout--panel-app' : '' ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
<header class="topbar topbar--screen">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image">
            <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES) ?>" alt="RemoteAccesor" loading="lazy" />
        </div>
        <div>
            <h1><?= htmlspecialchars($displayName) ?></h1>
            <p>ID: <strong><?= htmlspecialchars($applicationId) ?></strong></p>
            <p class="topbar__alias<?= $systemNameLine !== '' ? '' : ' is-hidden' ?>" data-system-name>
                <?= $systemNameLine !== '' ? 'Nazwa systemowa: ' . htmlspecialchars($systemNameLine) : '' ?>
            </p>
        </div>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Godzina i data: <strong data-screen-clock><?= htmlspecialchars($generatedAt->format('d.m.Y H:i:s')) ?></strong></span>
    </div>
    <nav class="topbar__actions">
        <a
            class="btn btn--ghost"
            href="<?= htmlspecialchars(remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId), ENT_QUOTES) ?>"
        >
            ← Powrót do komputera
        </a>
        <a
            class="btn btn--primary"
            href="<?= htmlspecialchars(remoteaccesor_url('Ekran/history.php') . '?application_id=' . urlencode($applicationId), ENT_QUOTES) ?>"
        >
            Historia nagrań
        </a>
    </nav>
</header>
<main class="screen-shell">
    <?php if (!$streamAvailable): ?>
        <section class="screen-shell__section">
            <div class="screen-block screen-block--restricted">
                <h2>Strumień niedostępny</h2>
                <p>Administrator zablokował podgląd ekranu dla tego komputera.</p>
            </div>
        </section>
    <?php else: ?>
        <section class="screen-shell__section">
            <div class="screen-player" data-screen-root data-screen-mode="page" data-player-view="single" data-monitor-count="0">
                <div class="screen-player__stage" data-screen-stage>
                    <video
                        class="screen-player__video"
                        data-screen-video
                        playsinline
                        autoplay
                        muted
                    ></video>
                    <button
                        type="button"
                        class="screen-player__fullscreen"
                        data-screen-fullscreen
                        aria-label="Przełącz pełny ekran"
                    >
                        ⤢
                    </button>
                    <div class="screen-player__overlay" data-screen-overlay>
                        <div class="screen-player__overlay-status" data-screen-status<?= $overlayStatusAttributes ?>>
                            <div class="screen-player__spinner" data-screen-spinner<?= $spinnerAttributes ?>></div>
                            <p data-screen-message>Oczekiwanie na dane o monitorach…</p>
                        </div>
                        <div class="screen-player__offline" data-screen-offline-banner<?= $offlineBannerAttributes ?>>
                            <div class="screen-player__offline-card">
                                <div class="screen-player__offline-illustration" aria-hidden="true">
                                    <div class="screen-player__offline-monitor">
                                        <span class="screen-player__offline-monitor-frame"></span>
                                        <span class="screen-player__offline-monitor-stand"></span>
                                        <span class="screen-player__offline-monitor-cross"></span>
                                        <span class="screen-player__offline-monitor-glow"></span>
                                    </div>
                                </div>
                                <div class="screen-player__offline-content">
                                    <h3 class="screen-player__offline-title" data-screen-offline-title>Agent jest offline</h3>
                                    <p class="screen-player__offline-subtitle" data-screen-offline-subtitle><?= htmlspecialchars($initialAgentState === 'offline' ? $initialOfflineSubtitle : '', ENT_QUOTES) ?></p>
                                    <dl class="screen-player__offline-meta">
                                        <div class="screen-player__offline-meta-item">
                                            <dt>Status połączenia</dt>
                                            <dd class="screen-player__offline-meta-value" data-screen-offline-reason><?= htmlspecialchars($initialOfflineReasonLabel, ENT_QUOTES) ?></dd>
                                        </div>
                                        <div class="screen-player__offline-meta-item">
                                            <dt>Ostatnia aktywność</dt>
                                            <dd>
                                                <time
                                                    class="<?= htmlspecialchars($initialOfflineHeartbeatClass, ENT_QUOTES) ?>"
                                                    data-screen-offline-heartbeat<?= $initialAgentLastHeartbeatIso ? ' datetime="' . htmlspecialchars($initialAgentLastHeartbeatIso, ENT_QUOTES) . '"' : '' ?>
                                                >
                                                    <?= htmlspecialchars($initialOfflineHeartbeatText, ENT_QUOTES) ?>
                                                </time>
                                            </dd>
                                        </div>
                                    </dl>
                                    <p class="screen-player__offline-hint">Podgląd odświeży się automatycznie, gdy agent nawiąże połączenie.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="screen-player__combined" data-screen-multi hidden aria-hidden="true"></div>
                <div class="screen-player__toolbar" data-screen-controls>
                    <button type="button" class="screen-player__button" data-monitor-prev aria-label="Poprzedni ekran">◀</button>
                    <span class="screen-player__label" data-monitor-label>Ekran 0</span>
                    <button type="button" class="screen-player__button" data-monitor-next aria-label="Następny ekran">▶</button>
                </div>
                <div class="screen-player__meta">
                    <div class="screen-player__view-toggle" data-view-toggle hidden>
                        <button type="button" class="screen-player__toggle is-active" data-view-mode="single" aria-pressed="true">
                            Pojedynczy ekran
                        </button>
                        <button type="button" class="screen-player__toggle" data-view-mode="combined" aria-pressed="false">
                            Tryb łączony
                        </button>
                    </div>
                        <div class="screen-player__quality" data-screen-settings hidden>
                            <label class="screen-player__select">
                                <span>Rozdzielczość</span>
                                <select data-screen-resolution></select>
                            </label>
                            <label class="screen-player__select">
                                <span>FPS</span>
                                <select data-screen-fps></select>
                            </label>
                            <label class="screen-player__select">
                                <span>Opóźnienie</span>
                                <select data-screen-latency></select>
                            </label>
                            <div class="screen-player__quality-info">
                                <span data-screen-quality-label></span>
                                <span class="screen-player__latency" data-screen-latency-indicator>Opóźnienie strumienia: --</span>
                                <span class="screen-player__quality-hint">Zwiększenie opóźnienia zmniejsza częstotliwość zacinania się odtwarzanego filmu.</span>
                            </div>
                        </div>
                </div>
                <p class="screen-player__empty" data-screen-empty hidden>Brak danych o monitorach.</p>
            </div>
        </section>
    <?php endif; ?>
</main>
<footer class="screen-footer">© 2025 RemoteAccesor. Wszelkie prawa zastrzeżone.</footer>
</body>
<?php endif; ?>
</html>

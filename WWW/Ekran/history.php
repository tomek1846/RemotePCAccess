<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/screen_history.php';

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    remoteaccessor_render_error(
        'Niepoprawne żądanie',
        'Brakuje parametru identyfikującego komputer (application_id).',
        400,
        null,
        null,
        null,
        remoteaccessor_url('index.php')
    );
}

$isAdmin = !empty($currentUser['is_admin']);
$isPanelApp = panel_client_is_app();
$accessibleAgents = $currentUser['agents'] ?? [];
if (!$isAdmin) {
    $allowedSet = array_flip(array_map('strval', $accessibleAgents));
    if (!isset($allowedSet[$applicationId])) {
        remoteaccessor_render_error(
            'Brak uprawnień',
            'Nie masz dostępu do tego komputera.',
            403,
            null,
            null,
            null,
            remoteaccessor_url()
        );
    }
}

try {
    $pdo = remoteaccessor_pdo();
    $computer = fetch_computer($pdo, $applicationId);
} catch (Throwable $exception) {
    remoteaccessor_render_error(
        'Błąd bazy danych',
        'Nie udało się pobrać informacji o komputerze.',
        500,
        $exception,
        null,
        null,
        remoteaccessor_url('computer.php') . '?application_id=' . urlencode($applicationId)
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
$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;
$systemNameLine = $customName ? $baseName : '';
$generatedAt = new DateTimeImmutable('now');
$timezone = $computer['timezone'] ?? null;

$historySessions = screen_history_list_sessions($applicationId);
$monitorsGrouped = [];
foreach ($historySessions as $session) {
    $monitorId = $session['monitor'];
    if (!isset($monitorsGrouped[$monitorId])) {
        $monitorsGrouped[$monitorId] = [];
    }
    $monitorsGrouped[$monitorId][] = $session;
}
ksort($monitorsGrouped);

$sessionPayload = [];
foreach ($historySessions as $session) {
    $startedLabel = $session['started_at'] instanceof DateTimeImmutable
        ? format_datetime($session['started_at'], $timezone)
        : null;
    $endedLabel = $session['ended_at'] instanceof DateTimeImmutable
        ? format_datetime($session['ended_at'], $timezone)
        : null;
    $sessionPayload[] = [
        'id' => $session['id'],
        'identifier' => $session['identifier'],
        'monitor' => $session['monitor'],
        'monitorLabel' => $session['monitor_label'],
        'cacheKey' => $session['cache_key'],
        'slug' => $session['slug'],
        'hasSource' => $session['has_source'],
        'durationSeconds' => $session['duration_seconds'],
        'sizeBytes' => $session['size_bytes'],
        'startedAt' => $session['started_at'] instanceof DateTimeImmutable ? $session['started_at']->format(DATE_ATOM) : null,
        'endedAt' => $session['ended_at'] instanceof DateTimeImmutable ? $session['ended_at']->format(DATE_ATOM) : null,
        'startedAtLabel' => $startedLabel,
        'endedAtLabel' => $endedLabel,
        'mp4Ready' => $session['mp4_path'] !== null,
    ];
}

$sessionJson = json_encode($sessionPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

$historyStylesVersion = @filemtime(__DIR__ . '/history.css') ?: time();
$historyScriptVersion = @filemtime(__DIR__ . '/history.js') ?: time();
$baseStylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();

$historyStylesUrl = remoteaccessor_url('Ekran/history.css') . '?v=' . urlencode((string) $historyStylesVersion);
$historyScriptUrl = remoteaccessor_url('Ekran/history.js') . '?v=' . urlencode((string) $historyScriptVersion);
$baseStylesUrl = remoteaccessor_url('assets/styles.css') . '?v=' . urlencode((string) $baseStylesVersion);
$logoUrl = remoteaccessor_asset('img/logo.png');

$screenUrl = remoteaccessor_url('Ekran/index.php') . '?application_id=' . urlencode($applicationId);
$computerUrl = remoteaccessor_url('computer.php') . '?application_id=' . urlencode($applicationId);
$exportUrl = remoteaccessor_url('Ekran/history_export.php');

$pageTitle = $displayName . ' – Historia nagrań ekranu';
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
    <link rel="stylesheet" href="<?= htmlspecialchars($historyStylesUrl, ENT_QUOTES) ?>">
    <script
        defer
        src="<?= htmlspecialchars($historyScriptUrl, ENT_QUOTES) ?>"
        data-application-id="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
        data-export-url="<?= htmlspecialchars($exportUrl, ENT_QUOTES) ?>"
        data-sessions='<?= htmlspecialchars($sessionJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>'
    ></script>
</head>
<body class="layout layout--screen-history<?= $isPanelApp ? ' layout--panel-app' : '' ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
<header class="topbar topbar--screen">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image">
            <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES) ?>" alt="RemoteAccessor" loading="lazy" />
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
        <a class="btn btn--ghost" href="<?= htmlspecialchars($computerUrl, ENT_QUOTES) ?>">← Powrót do komputera</a>
        <a class="btn" href="<?= htmlspecialchars($screenUrl, ENT_QUOTES) ?>">Podgląd na żywo</a>
    </nav>
</header>
<main class="history-shell" data-history-root>
    <aside class="history-sidebar">
        <h2>Lista nagrań</h2>
        <?php if (!$historySessions): ?>
            <p class="history-empty">Brak zapisanych nagrań ekranu dla tego komputera.</p>
        <?php else: ?>
            <?php foreach ($monitorsGrouped as $monitorId => $sessions): ?>
                <section class="history-group" data-history-monitor="<?= htmlspecialchars((string) $monitorId, ENT_QUOTES) ?>">
                    <?php $groupLabel = $sessions[0]['monitor_label'] ?? ('Monitor ' . $monitorId); ?>
                    <header class="history-group__header">
                        <h3><?= htmlspecialchars($groupLabel) ?></h3>
                        <span>ID monitora: <?= htmlspecialchars((string) $monitorId) ?></span>
                    </header>
                    <ul class="history-group__list">
                        <?php foreach ($sessions as $session): ?>
                            <?php
                            $identifier = $session['identifier'];
                            $startedLabel = $session['started_at'] instanceof DateTimeImmutable
                                ? format_datetime($session['started_at'], $timezone)
                                : 'Nieznany czas startu';
                            $endedLabel = $session['ended_at'] instanceof DateTimeImmutable
                                ? format_datetime($session['ended_at'], $timezone)
                                : null;
                            $duration = $session['duration_seconds'];
                            $durationLabel = $duration !== null && $duration > 0
                                ? gmdate('H:i:s', $duration)
                                : '—';
                            ?>
                            <li>
                                <button
                                    type="button"
                                    class="history-session"
                                    data-history-session="<?= htmlspecialchars($identifier, ENT_QUOTES) ?>"
                                >
                                    <span class="history-session__title"><?= htmlspecialchars($startedLabel) ?></span>
                                    <span class="history-session__meta">
                                        <?php if ($endedLabel): ?>
                                            <span>Zakończono: <?= htmlspecialchars($endedLabel) ?></span>
                                        <?php else: ?>
                                            <span>W trakcie lub brak danych zakończenia</span>
                                        <?php endif; ?>
                                        <span>Czas trwania: <?= htmlspecialchars($durationLabel) ?></span>
                                    </span>
                                </button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endforeach; ?>
        <?php endif; ?>
    </aside>
    <section class="history-viewer">
        <div class="history-player" data-history-player>
            <video
                class="history-player__video"
                data-history-video
                controls
                preload="metadata"
                playsinline
            ></video>
            <div class="history-player__overlay" data-history-overlay>
                <p data-history-overlay-text>
                    Wybierz nagranie z listy po lewej stronie, aby rozpocząć odtwarzanie.
                </p>
            </div>
        </div>
        <div class="history-details" data-history-details>
            <h2>Szczegóły nagrania</h2>
            <dl class="history-details__grid">
                <div>
                    <dt>Monitor</dt>
                    <dd data-history-detail="monitor">—</dd>
                </div>
                <div>
                    <dt>Rozpoczęcie</dt>
                    <dd data-history-detail="started">—</dd>
                </div>
                <div>
                    <dt>Zakończenie</dt>
                    <dd data-history-detail="ended">—</dd>
                </div>
                <div>
                    <dt>Czas trwania</dt>
                    <dd data-history-detail="duration">—</dd>
                </div>
                <div>
                    <dt>Rozmiar plików</dt>
                    <dd data-history-detail="size">—</dd>
                </div>
            </dl>
        </div>
        <div class="history-actions">
            <a class="btn is-disabled" data-history-download href="#" download aria-disabled="true" tabindex="-1">Pobierz MP4</a>
            <span class="history-actions__hint">
                Pobranie wymaga konwersji nagrania do formatu MP4. Może to zająć chwilę.
            </span>
        </div>
    </section>
</main>
<footer class="screen-footer">© 2025 RemoteAccessor. Wszelkie prawa zastrzeżone.</footer>
</body>
</html>

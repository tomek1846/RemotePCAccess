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
$mediaZoneAllowed = (bool) ($permissions['home_media_zone'] ?? true);
$canAccessHome = (bool) ($permissions['home_access'] ?? true);
$isLockdown = !empty($permissions['global_lockdown']);

if (!$mediaZoneAllowed || !$canAccessHome || $isLockdown) {
    remoteaccesor_render_error(
        'Strumień niedostępny',
        'Administrator zablokował podgląd ekranu dla tego komputera.',
        403,
        null,
        null,
        null,
        remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId)
    );
}

$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

$stylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/viewer.js') ?: time();
$backUrl = remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId);
$apiStatusUrl = remoteaccesor_url('API/stream_status.php');
$apiMonitorsUrl = remoteaccesor_url('API/get_monitors.php') . '?application_id=' . urlencode($applicationId);
$segmentsBase = '/RemoteAccesor/StreamSegments';
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= htmlspecialchars($displayName) ?> – Podgląd ekranów</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('styles.css'), ENT_QUOTES) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_url('Ekran/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <script src="https://cdn.jsdelivr.net/npm/hls.js@latest" defer></script>
    <script defer src="<?= htmlspecialchars(remoteaccesor_url('Ekran/viewer.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>"
            data-application-id="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
            data-monitors-url="<?= htmlspecialchars($apiMonitorsUrl, ENT_QUOTES) ?>"
            data-segments-base="<?= htmlspecialchars($segmentsBase, ENT_QUOTES) ?>"
            data-fps-min="15"
            data-fps-max="60"
            data-fps-default="30"></script>
</head>
<body class="screen-grid">
<header class="screen-grid__header">
    <div>
        <h1 class="screen-grid__title">Podgląd ekranów – <?= htmlspecialchars($displayName) ?></h1>
        <p class="screen-grid__subtitle">ID komputera: <?= htmlspecialchars($applicationId) ?></p>
    </div>
    <nav class="screen-grid__actions">
        <a class="screen-grid__back" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>">&larr; Powrót</a>
    </nav>
</header>
<main class="screen-grid__content">
    <section class="screen-grid__controls" data-controls>
        <label class="screen-grid__control">
            Liczba FPS
            <input type="range" min="15" max="60" step="5" value="30" data-fps-control />
            <span class="screen-grid__control-value" data-fps-label>30 FPS</span>
        </label>
    </section>
    <section class="screen-grid__monitors" data-monitor-grid>
        <div class="screen-grid__empty" data-empty-state>
            Oczekiwanie na dane o monitorach…
        </div>
    </section>
</main>
<template id="monitor-card">
    <article class="monitor" data-monitor>
        <header class="monitor__header">
            <h2 class="monitor__title">Monitor <span data-monitor-index></span></h2>
            <span class="monitor__status" data-monitor-status>offline</span>
        </header>
        <div class="monitor__player" data-player>
            <video class="monitor__video" playsinline muted controls></video>
            <div class="monitor__overlay" data-overlay></div>
        </div>
        <footer class="monitor__meta">
            <span data-resolution>–</span>
            <span data-fps>– FPS</span>
            <span data-last-seen>—</span>
        </footer>
    </article>
</template>
</body>
</html>

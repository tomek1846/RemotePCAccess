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

$status = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];
$statusState = strtolower((string) ($status['state'] ?? 'unknown'));
if (!in_array($statusState, ['online', 'offline', 'unknown'], true)) {
    $statusState = 'unknown';
}
$statusLabel = (string) ($status['label'] ?? 'Brak danych');
$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;
$showSystemName = $customName && $customName !== $baseName;
$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$pageStylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$pageScriptsVersion = @filemtime(__DIR__ . '/performance.js') ?: time();
$basePath = remoteaccesor_base_path();
$refreshUrl = remoteaccesor_url('API/performance_view.php') . '?application_id=' . urlencode($applicationId);
$backUrl = remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId);
$now = new DateTimeImmutable('now');
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>Obciążenie – <?= htmlspecialchars($displayName) ?></title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_url('Performance/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $pageStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccesor_url('Performance/performance.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $pageScriptsVersion) ?>" data-refresh-url="<?= htmlspecialchars($refreshUrl, ENT_QUOTES) ?>" data-application="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>" data-status="<?= htmlspecialchars($status['state'] ?? 'unknown', ENT_QUOTES) ?>"></script>
</head>
<body class="layout layout--performance<?= $isPanelApp ? ' layout--panel-app' : ' layout--browser' ?>" data-refresh-url="<?= htmlspecialchars($refreshUrl, ENT_QUOTES) ?>" data-application-id="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-refresh-interval="1500">
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image">
            <img src="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="RemoteAccesor" loading="lazy" />
        </div>
        <div class="topbar__brand-text">
            <h1 data-display-name><?= htmlspecialchars($displayName) ?></h1>
            <p class="topbar__alias">ID: <?= htmlspecialchars($applicationId) ?></p>
            <p class="topbar__alias" data-system-name <?= $showSystemName ? '' : 'hidden' ?>>
                Nazwa systemowa: <?= htmlspecialchars($baseName) ?>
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
<main class="performance-page">
    <section class="performance-intro">
        <div>
            <p class="muted">Podgląd w czasie rzeczywistym</p>
            <h2>Obciążenie i kondycja sprzętu</h2>
            <p class="muted">Widok odświeża się automatycznie częściej i działa offline, wyświetlając ostatnio zapisane dane.</p>
            <p class="muted" data-offline-indicator hidden>Wyświetlane są ostatnie dostępne dane z <strong data-offline-date>–</strong>.</p>
        </div>
        <div class="performance-intro__actions">
            <button type="button" class="btn" data-refresh-button>Odśwież</button>
            <div class="muted">Ostatnia aktualizacja: <strong data-last-updated>–</strong></div>
        </div>
    </section>
    <section>
        <p class="metrics-empty" data-empty-message hidden>Brak danych o obciążeniu. Poczekaj na pierwszy pomiar.</p>
        <section class="metrics-grid" data-metrics-grid>
            <article class="metric-card" data-card="os">
                <header>
                    <div>
                        <p class="muted">System operacyjny</p>
                        <h3 data-os-summary>–</h3>
                    </div>
                    <div class="badge">OS</div>
                </header>
                <div class="metric-content">
                    <dl class="metric-list">
                        <div><dt>Nazwa</dt><dd data-os-name>–</dd></div>
                        <div><dt>Wersja / kompilacja</dt><dd data-os-version>–</dd></div>
                        <div><dt>Architektura</dt><dd data-os-arch>–</dd></div>
                        <div><dt>Agent</dt><dd data-os-agent>–</dd></div>
                        <div><dt>Uprawnienia agenta</dt><dd data-os-admin>–</dd></div>
                        <div><dt>Autostart</dt><dd data-os-autostart>–</dd></div>
                        <div><dt>Aktualny użytkownik</dt><dd data-os-user>–</dd></div>
                        <div><dt>Adres lokalny</dt><dd data-os-ip-local>–</dd></div>
                        <div><dt>Adres publiczny</dt><dd data-os-ip-public>–</dd></div>
                    </dl>
                    <div class="metric-gauges">
                        <div class="dial dial--empty"><div class="dial__inner"><p>System</p><strong data-os-status>–</strong></div></div>
                    </div>
                </div>
            </article>
            <article class="metric-card" data-card="cpu">
                <header>
                    <div>
                        <p class="muted">Procesor</p>
                        <h3 data-cpu-model>–</h3>
                    </div>
                    <div class="badge">CPU</div>
                </header>
                <div class="metric-content">
                    <dl class="metric-list">
                        <div><dt>Częstotliwość</dt><dd data-cpu-frequency>–</dd></div>
                        <div><dt>Wątki</dt><dd data-cpu-threads>–</dd></div>
                        <div><dt>Rdzenie</dt><dd data-cpu-cores>–</dd></div>
                        <div><dt>TDP</dt><dd data-cpu-tdp>–</dd></div>
                    </dl>
                    <div class="metric-gauges">
                        <div class="dial" data-meter="cpu-usage"><div class="dial__inner"><p>Wykorzystanie</p><strong data-value>–</strong></div></div>
                        <div class="dial" data-meter="cpu-temperature"><div class="dial__inner"><p>Temperatura</p><strong data-value>–</strong></div></div>
                    </div>
                </div>
            </article>
            <article class="metric-card" data-card="gpu">
                <header>
                    <div>
                        <p class="muted">Karta graficzna</p>
                        <h3 data-gpu-model>–</h3>
                    </div>
                    <div class="badge">GPU</div>
                </header>
                <div class="metric-content">
                    <dl class="metric-list">
                        <div><dt>Częstotliwość</dt><dd data-gpu-frequency>–</dd></div>
                        <div><dt>Pamięć VRAM</dt><dd data-gpu-vram>–</dd></div>
                        <div><dt>Model</dt><dd data-gpu-label>–</dd></div>
                    </dl>
                    <div class="metric-gauges">
                        <div class="dial" data-meter="gpu-usage"><div class="dial__inner"><p>Wykorzystanie</p><strong data-value>–</strong></div></div>
                        <div class="dial" data-meter="gpu-temperature"><div class="dial__inner"><p>Temperatura</p><strong data-value>–</strong></div></div>
                    </div>
                </div>
            </article>
            <article class="metric-card" data-card="motherboard">
                <header>
                    <div>
                        <p class="muted">Płyta główna</p>
                        <h3 data-board-model>–</h3>
                    </div>
                    <div class="badge">BIOS</div>
                </header>
                <div class="metric-content">
                    <dl class="metric-list">
                        <div><dt>Producent</dt><dd data-board-vendor>–</dd></div>
                        <div><dt>Model</dt><dd data-board-label>–</dd></div>
                        <div><dt>Wersja BIOS</dt><dd data-board-bios>–</dd></div>
                        <div><dt>Wersja płyty</dt><dd data-board-version>–</dd></div>
                        <div><dt>Numer seryjny</dt><dd data-board-serial>–</dd></div>
                    </dl>
                    <div class="metric-gauges">
                        <div class="dial" data-meter="board-temperature"><div class="dial__inner"><p>Temperatura</p><strong data-value>–</strong></div></div>
                    </div>
                </div>
            </article>
            <article class="metric-card" data-card="ram">
                <header>
                    <div>
                        <p class="muted">Pamięć RAM</p>
                        <h3 data-ram-model>–</h3>
                    </div>
                    <div class="badge">RAM</div>
                </header>
                <div class="metric-content">
                    <dl class="metric-list">
                        <div><dt>Typ</dt><dd data-ram-type>–</dd></div>
                        <div><dt>Liczba kości</dt><dd data-ram-modules>–</dd></div>
                        <div><dt>Pojemność kości</dt><dd data-ram-stick>–</dd></div>
                        <div><dt>Całkowita pojemność</dt><dd data-ram-total>–</dd></div>
                        <div><dt>Taktowanie</dt><dd data-ram-clock>–</dd></div>
                        <div><dt>ECC</dt><dd data-ram-ecc>–</dd></div>
                        <div><dt>CL</dt><dd data-ram-cl>–</dd></div>
                    </dl>
                    <div class="metric-gauges">
                        <div class="dial" data-meter="ram-usage"><div class="dial__inner"><p>Wykorzystanie</p><strong data-value>–</strong></div></div>
                    </div>
                </div>
            </article>
            <article class="metric-card" data-card="disks">
                <header>
                    <div>
                        <p class="muted">Dyski</p>
                        <h3><span data-disk-count>0</span> urządzeń</h3>
                    </div>
                    <div class="badge">Storage</div>
                </header>
                <div class="metric-content metric-content--stacked">
                    <div class="metric-gauges">
                        <div class="dial" data-meter="disk-usage"><div class="dial__inner"><p>Obciążenie</p><strong data-value>–</strong></div></div>
                    </div>
                    <div class="disk-list" data-disk-list>
                        <p class="muted">Brak danych o dyskach.</p>
                    </div>
                </div>
            </article>
            <article class="metric-card" data-card="displays">
                <header>
                    <div>
                        <p class="muted">Ekrany</p>
                        <h3><span data-display-count>0</span> podłączone</h3>
                    </div>
                    <div class="badge">Display</div>
                </header>
                <div class="metric-content metric-content--stacked">
                    <div class="display-list" data-display-list>
                        <p class="muted">Brak danych o ekranach.</p>
                    </div>
                </div>
            </article>
        </section>
    </section>
</main>
<footer class="footer">
    <small>© 2025 RemoteAccesor. Wszelkie prawa zastrzeżone.</small>
</footer>
</body>
</html>

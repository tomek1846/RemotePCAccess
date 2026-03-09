<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/agent_updates.php';
require_once __DIR__ . '/../lib/downloads.php';

$pdo = remoteaccessor_pdo();
download_records_ensure_schema($pdo);

$builds = download_catalog_scan();
$recommendedUpdate = agent_updates_get_recommended($pdo) ?? agent_updates_get_current($pdo);
$latestUpdate = agent_updates_get_latest($pdo);
$recommendedVersion = $recommendedUpdate['version'] ?? ($latestUpdate['version'] ?? null);
$changelogLines = $recommendedUpdate ? agent_updates_split_changelog($recommendedUpdate['changelog'] ?? '') : [];
$recommendedRelease = $recommendedUpdate['released_at'] ?? ($latestUpdate['released_at'] ?? null);

$now = new DateTimeImmutable('now');
$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$downloadStylesVersion = @filemtime(__DIR__ . '/../assets/download.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$downloadScriptsVersion = @filemtime(__DIR__ . '/../assets/download.js') ?: time();
$basePath = remoteaccessor_base_path();
$csrfToken = auth_generate_csrf();
$isPanelApp = panel_client_is_app();

$profileUserIdentifier = trim((string) ($currentUser['user_id'] ?? ''));
if ($profileUserIdentifier === '' && isset($currentUser['id'])) {
    $profileUserIdentifier = (string) $currentUser['id'];
}
$profileUserUrl = $profileUserIdentifier !== ''
    ? remoteaccessor_url('Profile/user.php') . '?userid=' . rawurlencode($profileUserIdentifier)
    : null;
$isAdmin = !empty($currentUser['is_admin']);

$buildsJson = json_encode($builds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

function download_format_bytes(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB'];
    $size = $bytes;
    foreach ($units as $unit) {
        if ($size < 1024 || $unit === 'GB') {
            return number_format($size, 1) . ' ' . $unit;
        }
        $size /= 1024;
    }

    return $bytes . ' B';
}
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>RemoteAccessor – Centrum pobierania</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_asset('download.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $downloadStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccessor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(remoteaccessor_asset('download.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $downloadScriptsVersion) ?>"></script>
</head>
<body class="layout<?= $isPanelApp ? ' layout--panel-app' : ' layout--browser' ?>" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
<?php remoteaccessor_render_block_notice(); ?>
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image">
            <img src="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="RemoteAccessor" loading="lazy" />
        </div>
        <div>
            <h1>RemoteAccessor</h1>
            <p>Centrum pobierania</p>
        </div>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Godzina i Data: <strong data-live-clock><?= $now->format('d.m.Y H:i:s') ?></strong></span>
    </div>
    <div class="topbar__actions">
        <div class="topbar__account" data-account>
            <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
                <span><?= htmlspecialchars($currentUser['nickname'] ?? 'Użytkownik') ?></span>
                <?php if ($isAdmin): ?>
                    <span class="badge badge--admin">Administrator</span>
                <?php endif; ?>
                <span class="topbar__caret" aria-hidden="true"></span>
            </button>
            <div class="topbar__dropdown" data-account-menu>
                <?php if ($isAdmin): ?>
                    <a href="<?= htmlspecialchars(remoteaccessor_url('Admin/index.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Panel Admina</a>
                <?php endif; ?>
                <?php if ($profileUserUrl !== null): ?>
                    <a href="<?= htmlspecialchars($profileUserUrl, ENT_QUOTES) ?>" class="topbar__dropdown-item">Twój profil</a>
                <?php endif; ?>
                <a href="<?= htmlspecialchars(remoteaccessor_url('logout.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Wyloguj się</a>
            </div>
        </div>
    </div>
</header>
<main class="page download-page" data-download-page data-builds='<?= htmlspecialchars($buildsJson ?? '[]', ENT_QUOTES) ?>' data-recommended-version="<?= htmlspecialchars((string) ($recommendedVersion ?? ''), ENT_QUOTES) ?>">
    <section class="panel panel--highlight">
        <div class="panel__header">
            <div>
                <p class="panel__eyebrow">Aktualności</p>
                <h2>Rekomendowana wersja agenta</h2>
            </div>
            <?php if ($recommendedVersion): ?>
                <span class="badge badge--primary">v<?= htmlspecialchars($recommendedVersion) ?></span>
            <?php endif; ?>
        </div>
        <div class="panel__content">
            <div class="download-highlight">
                <div>
                    <p class="muted">Ostatnia publikacja</p>
                    <p class="download-highlight__date">
                        <?= $recommendedRelease && ($parsedDate = parse_datetime((string) $recommendedRelease))
                            ? htmlspecialchars((string) format_datetime($parsedDate))
                            : 'Brak danych' ?>
                    </p>
                </div>
                <div class="download-highlight__notes">
                    <h3>Changelog</h3>
                    <?php if ($changelogLines): ?>
                        <ul>
                            <?php foreach ($changelogLines as $line): ?>
                                <li><?= htmlspecialchars($line) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="muted">Brak wpisów w dzienniku zmian.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel__header">
            <div>
                <p class="panel__eyebrow">Instalacja</p>
                <h2>Wybierz pakiet do pobrania</h2>
            </div>
            <p class="muted">Zalogowanie jest wymagane – pobrane pliki są znakowane Twoimi danymi.</p>
        </div>
        <div class="panel__content">
            <form class="download-form" method="post" action="<?= htmlspecialchars(remoteaccessor_url('Download/download.php'), ENT_QUOTES) ?>" data-download-form>
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
                <input type="hidden" name="build_id" value="" data-build-id>
                <div class="download-form__grid">
                    <div class="download-form__group">
                        <h3>Rodzaj instalacji</h3>
                        <div class="download-choice">
                            <label><input type="radio" name="component" value="agent" checked data-component> Agent</label>
                            <label><input type="radio" name="component" value="panel" data-component> Panel</label>
                            <label><input type="radio" name="component" value="full" data-component> Full instalator</label>
                        </div>
                        <p class="hint">Agent i Panel dostępne są jako JAR/EXE, instalator pełny w MSI.</p>
                    </div>
                    <div class="download-form__group">
                        <h3>Format pliku</h3>
                        <div class="download-choice">
                            <label><input type="radio" name="installer_type" value="msi" data-format> MSI</label>
                            <label><input type="radio" name="installer_type" value="exe" data-format checked> EXE</label>
                            <label><input type="radio" name="installer_type" value="jar" data-format> JAR</label>
                        </div>
                        <p class="hint">MSI służy do pełnej instalacji, pozostałe formaty możesz użyć jako przenośne.</p>
                    </div>
                    <div class="download-form__group">
                        <label for="version">Wersja (najlepiej rekomendowana)</label>
                        <select name="version" id="version" data-build-select></select>
                        <p class="hint">Wybór innej wersji niż rekomendowana nie jest zalecany.</p>
                        <div class="alert alert--warning is-hidden" data-version-warning>Wybrano wersję inną niż rekomendowana.</div>
                    </div>
                    <div class="download-form__group">
                        <label for="appid">Identyfikator urządzenia (AppID) <span class="muted">opcjonalnie</span></label>
                        <input type="text" id="appid" name="app_id" placeholder="np. WIN-NEW-PC" maxlength="191">
                        <p class="hint">Id zostanie zapisane w zasobach agenta przy pobieraniu JAR/EXE.</p>
                    </div>
                </div>
                <div class="download-summary" data-build-summary>
                    <div>
                        <p class="muted">Wybrany plik</p>
                        <h3 data-summary-name>-</h3>
                        <p class="muted" data-summary-meta>-</p>
                    </div>
                    <div class="download-summary__actions">
                        <button type="submit" class="btn btn--primary">Pobierz</button>
                        <p class="hint">Plik zostanie oznaczony Twoim kontem i zapisany w dzienniku pobrań.</p>
                    </div>
                </div>
            </form>
        </div>
    </section>

    <section class="panel">
        <div class="panel__header">
            <div>
                <p class="panel__eyebrow">Dostępne pliki</p>
                <h2>Lista wykrytych instalatorów</h2>
            </div>
            <p class="muted">Pliki są skanowane z katalogu Download/assets i dobierane automatycznie.</p>
        </div>
        <div class="panel__content">
            <?php if (!$builds): ?>
                <p class="muted">Brak dostępnych plików instalatora. Umieść obrazy w katalogu assets i odśwież stronę.</p>
            <?php else: ?>
                <?php
                $grouped = [];
                foreach ($builds as $build) {
                    $grouped[$build['component']][] = $build;
                }
                ?>
                <?php foreach ($grouped as $component => $items): ?>
                    <h3 class="download-section-title"><?= htmlspecialchars(ucfirst($component)) ?></h3>
                    <div class="download-grid">
                        <?php foreach ($items as $item): ?>
                            <?php
                            $parsedModified = $item['modified'] ? parse_datetime((string) $item['modified']) : null;
                            $displayDate = $parsedModified ? format_datetime($parsedModified) : null;
                            ?>
                            <article class="download-card">
                                <header class="download-card__header">
                                    <span class="badge badge--ghost"><?= htmlspecialchars(strtoupper($item['installer_type'])) ?></span>
                                    <?php if ($item['version']): ?>
                                        <span class="badge badge--soft">v<?= htmlspecialchars((string) $item['version']) ?></span>
                                    <?php endif; ?>
                                </header>
                                <h4><?= htmlspecialchars($item['file_name']) ?></h4>
                                <dl>
                                    <div>
                                        <dt>Rozmiar</dt>
                                        <dd><?= htmlspecialchars(download_format_bytes((int) $item['size'])) ?></dd>
                                    </div>
                                    <div>
                                        <dt>Zmodyfikowano</dt>
                                        <dd><?= htmlspecialchars($displayDate ?? 'Brak danych') ?></dd>
                                    </div>
                                    <div>
                                        <dt>Typ</dt>
                                        <dd><?= htmlspecialchars($component === 'full' ? 'Instalator pełny' : ucfirst($component)) ?></dd>
                                    </div>
                                </dl>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
</main>
</body>
</html>

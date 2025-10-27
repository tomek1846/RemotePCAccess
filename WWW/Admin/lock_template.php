<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/block_template.php';
require_once __DIR__ . '/layout.php';

$currentUser = auth_require_admin();

try {
    $pdo = remoteaccesor_pdo();
} catch (Throwable $exception) {
    remoteaccesor_render_error(
        'Błąd bazy danych',
        'Nie udało się połączyć z bazą danych panelu administratora.',
        500,
        $exception,
        null,
        null,
        remoteaccesor_url('Admin/index.php')
    );
}

$template = block_template_get_current($pdo);
$history = block_template_history($pdo, 10);
$errors = [];
$messages = [];

$csrfToken = auth_generate_csrf();
$accountId = isset($currentUser['id']) ? (int) $currentUser['id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $csrf = trim((string) ($_POST['csrf'] ?? ''));
    if (!auth_validate_csrf($csrf)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    } else {
        if ($action === 'save_template') {
            $templateHtml = (string) ($_POST['template_html'] ?? '');
            $theme = [
                'primary_color' => block_template_normalize_color($_POST['theme_primary_color'] ?? null, $template['theme']['primary_color'] ?? '#0ea5e9'),
                'primary_color_dark' => block_template_normalize_color($_POST['theme_primary_color_dark'] ?? null, $template['theme']['primary_color_dark'] ?? '#60a5fa'),
                'accent_color' => block_template_normalize_color($_POST['theme_accent_color'] ?? null, $template['theme']['accent_color'] ?? '#ef4444'),
                'border_radius' => block_template_normalize_radius($_POST['theme_border_radius'] ?? null, $template['theme']['border_radius'] ?? '28px'),
                'shadow' => block_template_normalize_shadow($_POST['theme_shadow'] ?? null, $template['theme']['shadow'] ?? '0 32px 80px rgba(15, 23, 42, 0.25)'),
            ];
            try {
                $template = block_template_save($pdo, $templateHtml, $theme, $accountId, true);
                $messages[] = 'Szablon został zapisany.';
                $history = block_template_history($pdo, 10);
            } catch (Throwable $exception) {
                $errors[] = 'Nie udało się zapisać szablonu: ' . $exception->getMessage();
            }
        } elseif ($action === 'restore_version') {
            $versionId = (int) ($_POST['version_id'] ?? 0);
            if ($versionId < 1) {
                $errors[] = 'Wybierz wersję do przywrócenia.';
            } else {
                try {
                    $template = block_template_restore_version($pdo, $versionId, $accountId);
                    $messages[] = 'Przywrócono poprzednią wersję szablonu.';
                    $history = block_template_history($pdo, 10);
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się przywrócić wersji: ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'update_device_mode') {
            $applicationId = trim((string) ($_POST['application_id'] ?? ''));
            $modeSelection = trim((string) ($_POST['mode'] ?? ''));
            $customMode = trim((string) ($_POST['mode_custom'] ?? ''));
            $safeHome = trim((string) ($_POST['safe_home'] ?? ''));
            if ($modeSelection === '__custom__') {
                $modeSelection = $customMode;
            }
            if ($applicationId === '') {
                $errors[] = 'Wybierz urządzenie.';
            }
            if ($modeSelection === '') {
                $errors[] = 'Podaj nazwę trybu.';
            }
            if (!$errors) {
                try {
                    block_template_set_device_mode($pdo, $applicationId, $modeSelection, $safeHome !== '' ? $safeHome : null, $accountId);
                    $messages[] = 'Zapisano ustawienia urządzenia.';
                } catch (Throwable $exception) {
                    $errors[] = 'Nie udało się zapisać ustawień urządzenia: ' . $exception->getMessage();
                }
            }
        }
    }
}

$computers = [];
try {
    $computers = fetch_computers($pdo);
} catch (Throwable $exception) {
    $errors[] = 'Nie udało się pobrać listy komputerów: ' . $exception->getMessage();
    $computers = [];
}

$deviceConfigs = [];
if ($computers) {
    $applicationIds = array_values(array_filter(array_map(static function ($computer) {
        return isset($computer['application_id']) ? (string) $computer['application_id'] : null;
    }, $computers)));
    if ($applicationIds) {
        $deviceConfigs = block_template_list_device_modes($pdo, $applicationIds);
    }
}

$modeOptions = [
    'Bezpieczny internet+',
    'Edukacyjny',
    'Pełna blokada',
    'Tryb gościnny',
    'Domyślny',
];

$previewSample = [
    'mode' => 'BEZPIECZNY INTERNET+',
    'original_url' => 'https://example.com/filmy',
    'original_host' => 'example.com',
    'application_id' => 'SCHOOL-01',
    'safe_home' => 'https://remoteaccesor.example/safe',
    'alerts_endpoint' => remoteaccesor_url('API/alerts/'),
    'unblock_endpoint' => remoteaccesor_url('API/unblock-request/'),
    'navigation_endpoint' => remoteaccesor_url('API/navigation/'),
    'logo_url' => remoteaccesor_asset('img/logo.png'),
    'theme_primary_color' => $template['theme']['primary_color'] ?? '#0ea5e9',
    'theme_primary_color_dark' => $template['theme']['primary_color_dark'] ?? '#60a5fa',
    'theme_accent_color' => $template['theme']['accent_color'] ?? '#ef4444',
    'theme_border_radius' => $template['theme']['border_radius'] ?? '28px',
    'theme_shadow' => $template['theme']['shadow'] ?? '0 32px 80px rgba(15, 23, 42, 0.25)',
];

admin_page_start(
    'Szablon blokady treści',
    $currentUser,
    'lock-template',
    [
        'styles' => ['lock-template-admin.css'],
        'scripts' => ['lock-template-admin.js'],
        'body_data' => [
            'codemirror-base' => remoteaccesor_url('Admin/BazaDanych/js/vendor/codemirror'),
            'preview-sample' => json_encode($previewSample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ],
        'page_id' => 'lock-template',
        'subtitle' => 'Personalizacja strony blokady RemoteAccesor',
    ]
);
?>
<section class="lock-template-admin" data-lock-template>
    <header class="lock-template-admin__header">
        <div>
            <h2>Strona blokady RemoteAccesor</h2>
            <p>Zarządzaj wyglądem responsywnego szablonu blokady oraz przypisuj tryby filtracji do urządzeń.</p>
        </div>
        <div class="lock-template-admin__cta">
            <button type="button" class="btn btn--preview" data-template-preview>Podgląd</button>
            <button type="button" class="btn btn--preview" data-template-preview-mobile>Podgląd (mobile)</button>
        </div>
    </header>
    <?php if ($errors): ?>
        <div class="alert alert--error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php if ($messages): ?>
        <div class="alert alert--success" role="status">
            <ul>
                <?php foreach ($messages as $message): ?>
                    <li><?= htmlspecialchars($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="lock-template-admin__layout">
        <section class="lock-template-admin__editor">
            <h3>Edycja szablonu HTML</h3>
            <p>Użyj placeholderów Mustache (np. <code>{{'{'}}mode{{'}'}}</code>, <code>{{'{'}}original_url{{'}'}}</code>) aby wstawić dane urządzenia.</p>
            <form method="post" class="lock-template-admin__form">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="save_template">
                <label class="lock-template-admin__field">
                    <span>Szablon HTML</span>
                    <textarea name="template_html" data-code-editor><?= htmlspecialchars($template['template_html'] ?? block_template_default_html()) ?></textarea>
                </label>
                <fieldset class="lock-template-admin__theme">
                    <legend>Motyw globalny</legend>
                    <label>
                        <span>Kolor główny</span>
                        <input type="text" name="theme_primary_color" value="<?= htmlspecialchars($template['theme']['primary_color'] ?? '#0ea5e9') ?>" placeholder="#0ea5e9">
                    </label>
                    <label>
                        <span>Kolor gradientu (góra)</span>
                        <input type="text" name="theme_primary_color_dark" value="<?= htmlspecialchars($template['theme']['primary_color_dark'] ?? '#60a5fa') ?>" placeholder="#60a5fa">
                    </label>
                    <label>
                        <span>Kolor akcentu (STOP)</span>
                        <input type="text" name="theme_accent_color" value="<?= htmlspecialchars($template['theme']['accent_color'] ?? '#ef4444') ?>" placeholder="#ef4444">
                    </label>
                    <label>
                        <span>Promień zaokrągleń</span>
                        <input type="text" name="theme_border_radius" value="<?= htmlspecialchars($template['theme']['border_radius'] ?? '28px') ?>" placeholder="28px">
                    </label>
                    <label>
                        <span>Cień karty</span>
                        <input type="text" name="theme_shadow" value="<?= htmlspecialchars($template['theme']['shadow'] ?? '0 32px 80px rgba(15, 23, 42, 0.25)') ?>">
                    </label>
                </fieldset>
                <div class="lock-template-admin__actions">
                    <button type="button" class="btn" data-template-preview>Podgląd szablonu</button>
                    <button type="submit" class="btn btn--primary">Zapisz szablon</button>
                </div>
            </form>
        </section>
        <section class="lock-template-admin__preview" data-preview-container>
            <div class="lock-template-admin__preview-bar">
                <span>Podgląd</span>
                <div class="lock-template-admin__preview-controls">
                    <button type="button" data-preview-mode="desktop" class="is-active">Desktop</button>
                    <button type="button" data-preview-mode="mobile">Mobile</button>
                </div>
            </div>
            <iframe title="Podgląd szablonu blokady" data-preview-frame></iframe>
        </section>
    </div>

    <section class="lock-template-admin__history">
        <h3>Historia wersji</h3>
        <p>Zapisujemy poprzednie wersje szablonu, aby umożliwić szybki powrót do wcześniejszego wyglądu.</p>
        <?php if (!$history): ?>
            <p>Brak wcześniejszych wersji.</p>
        <?php else: ?>
            <ul class="lock-template-admin__history-list">
                <?php foreach ($history as $entry): ?>
                    <li>
                        <div>
                            <strong>Wersja #<?= (int) $entry['id'] ?></strong>
                            <span><?= htmlspecialchars($entry['created_at'] ?? '') ?></span>
                        </div>
                        <form method="post">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="restore_version">
                            <input type="hidden" name="version_id" value="<?= (int) $entry['id'] ?>">
                            <button type="submit" class="btn">Przywróć</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="lock-template-admin__devices" data-device-config>
        <h3>Tryby blokady dla urządzeń</h3>
        <form method="post" class="lock-template-admin__device-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="update_device_mode">
            <label>
                <span>Urządzenie (application_id)</span>
                <select name="application_id" data-device-select>
                    <option value="">— Wybierz komputer —</option>
                    <?php foreach ($computers as $computer): ?>
                        <?php $appId = (string) ($computer['application_id'] ?? ''); ?>
                        <?php $config = $deviceConfigs[$appId] ?? null; ?>
                        <option
                            value="<?= htmlspecialchars($appId) ?>"
                            data-mode="<?= htmlspecialchars($config['mode'] ?? '') ?>"
                            data-safe-home="<?= htmlspecialchars($config['safe_home'] ?? '') ?>"
                        ><?= htmlspecialchars(($computer['computer_name'] ?? 'Komputer') . ($appId !== '' ? ' (' . $appId . ')' : '')) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                <span>Tryb blokady</span>
                <select name="mode" data-mode-select>
                    <?php foreach ($modeOptions as $option): ?>
                        <option value="<?= htmlspecialchars($option) ?>"><?= htmlspecialchars($option) ?></option>
                    <?php endforeach; ?>
                    <option value="__custom__">Własny tryb…</option>
                </select>
            </label>
            <label data-mode-custom-wrapper hidden>
                <span>Nazwa własnego trybu</span>
                <input type="text" name="mode_custom" data-mode-custom placeholder="Wpisz nazwę trybu">
            </label>
            <label>
                <span>Bezpieczna strona domowa (safe_home)</span>
                <input type="url" name="safe_home" data-safe-home-input placeholder="https://bezpieczna.strona">
            </label>
            <div class="lock-template-admin__actions">
                <button type="submit" class="btn btn--primary">Zapisz tryb urządzenia</button>
            </div>
        </form>
        <?php if ($deviceConfigs): ?>
            <table class="lock-template-admin__device-table">
                <thead>
                    <tr>
                        <th>Urządzenie</th>
                        <th>Aktualny tryb</th>
                        <th>Bezpieczna strona</th>
                        <th>Ostatnia aktualizacja</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($deviceConfigs as $applicationId => $config): ?>
                        <tr>
                            <td><?= htmlspecialchars($applicationId) ?></td>
                            <td><?= htmlspecialchars($config['mode'] ?? '') ?></td>
                            <td><?= htmlspecialchars($config['safe_home'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($config['updated_at'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</section>
<?php
admin_page_end([
    'scripts' => ['lock-template-admin.js'],
]);

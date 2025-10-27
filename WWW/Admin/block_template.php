<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/block_template.php';
require_once __DIR__ . '/layout.php';

$currentUser = auth_require_admin();

$state = block_template_storage_load();
$currentTemplate = $state['current'] ?? [
    'html' => block_template_default_template(),
    'css' => block_template_default_css(),
    'php' => block_template_default_php(),
    'settings' => block_template_default_settings(),
];
$history = block_template_history_summary($state['history'] ?? []);

$initialPayload = [
    'template' => $currentTemplate,
    'history' => $history,
    'sample' => block_template_default_sample_data(),
];

$templateEndpoint = remoteaccesor_url('API/block_template.php');
$rollbackEndpoint = remoteaccesor_url('API/block_template_rollback.php');
$modesEndpoint = remoteaccesor_url('API/block_modes.php');

admin_page_start(
    'Panel administratora – Szablon blokady',
    $currentUser,
    'block-template',
    [
        'subtitle' => 'Konfiguracja strony blokady RemoteAccesor',
        'page_id' => 'admin-block-template',
        'styles' => ['admin-block-template.css', 'vendor/codemirror/codemirror.css'],
        'scripts' => [
            'vendor/codemirror/codemirror.js',
            'vendor/codemirror/mode/xml/xml.js',
            'vendor/codemirror/mode/javascript/javascript.js',
            'vendor/codemirror/mode/css/css.js',
            'vendor/codemirror/mode/htmlmixed/htmlmixed.js',
            'vendor/codemirror/mode/php/php.js',
            'admin-block-template.js',
        ],
        'body_data' => [
            'template-endpoint' => $templateEndpoint,
            'template-rollback-endpoint' => $rollbackEndpoint,
            'device-modes-endpoint' => $modesEndpoint,
        ],
    ]
);

$settings = $currentTemplate['settings'] ?? block_template_default_settings();
$primaryColor = $settings['primary_color'] ?? '#0ea5e9';
$borderRadius = $settings['border_radius'] ?? '24';
$defaultSafeHome = $settings['default_safe_home'] ?? '/';
$phpSnippet = $currentTemplate['php'] ?? block_template_default_php();
$cssSnippet = $currentTemplate['css'] ?? block_template_default_css();
$htmlTemplate = $currentTemplate['html'] ?? block_template_default_template();

?>
    <div class="block-template" data-block-template-app>
        <div class="block-template__intro">
            <h2>Szablon strony blokady</h2>
            <p>Zarządzaj wyglądem strony blokady RemoteAccesor oraz przypisuj tryby bezpieczeństwa poszczególnym urządzeniom. Zmiany można podejrzeć w trybie responsywnym, a w razie potrzeby wrócić do poprzedniej wersji szablonu.</p>
        </div>

        <section class="block-template__editors" aria-label="Edytor szablonu">
            <div class="block-template__toolbar">
                <div class="block-template__actions">
                    <button type="button" class="block-template__button" data-action="preview">Podgląd</button>
                    <button type="button" class="block-template__button block-template__button--primary" data-action="save">Zapisz</button>
                    <button type="button" class="block-template__button block-template__button--ghost" data-action="rollback">Przywróć poprzednią wersję</button>
                </div>
                <div class="block-template__settings" aria-label="Ustawienia motywu">
                    <label>
                        Kolor główny
                        <input type="color" name="primary_color" value="<?= htmlspecialchars($primaryColor, ENT_QUOTES) ?>" data-template-setting="primary_color">
                    </label>
                    <label>
                        Promień zaokrąglenia
                        <input type="number" name="border_radius" min="0" max="120" value="<?= htmlspecialchars((string) $borderRadius, ENT_QUOTES) ?>" data-template-setting="border_radius"> px
                    </label>
                    <label>
                        Domyślny adres powrotu
                        <input type="text" name="default_safe_home" value="<?= htmlspecialchars($defaultSafeHome, ENT_QUOTES) ?>" placeholder="/" data-template-setting="default_safe_home">
                    </label>
                </div>
            </div>

            <div class="block-template__editor" data-editor="html">
                <div class="block-template__editor-header">Szablon HTML</div>
                <textarea data-template-html><?= htmlspecialchars($htmlTemplate) ?></textarea>
            </div>

            <div class="block-template__editor" data-editor="css">
                <div class="block-template__editor-header">Motyw CSS</div>
                <textarea data-template-css><?= htmlspecialchars($cssSnippet) ?></textarea>
            </div>

            <div class="block-template__editor" data-editor="php">
                <div class="block-template__editor-header">Fragment PHP (opcjonalny)</div>
                <textarea data-template-php><?= htmlspecialchars($phpSnippet) ?></textarea>
            </div>
        </section>

        <section class="block-template__preview" aria-label="Podgląd responsywny">
            <div class="block-template__preview-toolbar">
                <h3>Podgląd</h3>
                <div class="block-template__preview-modes" role="group" aria-label="Tryb podglądu">
                    <button type="button" data-preview-mode="mobile">Mobile</button>
                    <button type="button" data-preview-mode="desktop" class="is-active">Desktop</button>
                </div>
            </div>
            <iframe title="Podgląd szablonu blokady" data-template-preview loading="lazy"></iframe>
            <div class="block-template__history" aria-live="polite" data-version-history></div>
        </section>

        <section class="block-template__devices" aria-label="Tryby urządzeń">
            <div class="block-template__devices-header">
                <h3>Tryby i strony powrotu urządzeń</h3>
                <p>Wybierz tryb wyświetlany na stronie blokady dla konkretnego komputera oraz zdefiniuj jego bezpieczną stronę startową.</p>
            </div>
            <div class="block-template__devices-table" data-device-table>
                <div class="block-template__devices-head">
                    <span>Urządzenie</span>
                    <span>Tryb</span>
                    <span>Bezpieczny adres</span>
                    <span>Akcja</span>
                </div>
                <div class="block-template__devices-body" data-device-rows>
                    <div class="block-template__empty" data-empty-state>Ładowanie listy urządzeń…</div>
                </div>
            </div>
        </section>
    </div>

    <script type="application/json" id="block-template-initial"><?= json_encode($initialPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<?php
admin_page_end([
    'scripts' => [],
]);

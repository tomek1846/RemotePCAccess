<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$errors = [];
$infoMessage = '';
$applicationId = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $applicationId = isset($_POST['application_id']) ? trim((string) $_POST['application_id']) : '';
} else {
    $applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
}

$pdo = null;
$pdoError = null;
$computer = null;
$agentId = null;

if ($applicationId !== '') {
    try {
        $pdo = systeminfo_pdo();
        $computer = fetch_computer($pdo, $applicationId);
        $agentId = resolve_agent_id($pdo, $applicationId);
    } catch (Throwable $e) {
        $pdoError = $e;
        $infoMessage = '❌ Nie można połączyć się z bazą danych.';
    }
}

$formDefaults = [
    'type' => 'INFO',
    'title' => '',
    'message' => '',
    'closable' => true,
    'theme' => 'aurora',
    'position' => 'top-right',
    'layer' => 'front',
    'screen_target' => 'auto',
    'width' => '',
    'height' => '',
    'image_url' => '',
    'buttons' => [],
];
$formState = $formDefaults;

$pendingMessages = [];

$action = $_POST['form_action'] ?? 'create_message';
$csrfValid = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? '';
    $csrfValid = hash_equals($_SESSION['csrf'], $token);

    if (!$csrfValid) {
        http_response_code(403);
        $errors[] = 'Błędny token bezpieczeństwa (CSRF). Odśwież stronę i spróbuj ponownie.';
    }

    if ($csrfValid && $applicationId === '') {
        $errors[] = 'Brakuje identyfikatora komputera. Wróć do listy i otwórz panel ponownie.';
    }

    if ($csrfValid && !$pdo) {
        $errors[] = 'Brak połączenia z bazą danych. Spróbuj ponownie później.';
    }

    if ($csrfValid && $applicationId !== '' && !$agentId && $pdo) {
        $errors[] = 'Nie znaleziono agenta powiązanego z tym komputerem.';
    }

    if ($csrfValid && !$errors) {
        if ($action === 'create_message') {
            $type = isset($_POST['type']) ? strtoupper(trim((string) $_POST['type'])) : 'INFO';
            $title = isset($_POST['title']) ? trim((string) $_POST['title']) : '';
            $message = isset($_POST['message']) ? trim((string) $_POST['message']) : '';
            $closable = isset($_POST['closable']);
            $theme = isset($_POST['theme']) ? trim((string) $_POST['theme']) : 'aurora';
            $position = isset($_POST['position']) ? trim((string) $_POST['position']) : 'top-right';
            $layer = isset($_POST['layer']) ? trim((string) $_POST['layer']) : 'front';
            $screenTarget = isset($_POST['screen_target']) ? trim((string) $_POST['screen_target']) : 'auto';
            $width = isset($_POST['width']) ? trim((string) $_POST['width']) : '';
            $height = isset($_POST['height']) ? trim((string) $_POST['height']) : '';
            $imageUrl = isset($_POST['image_url']) ? trim((string) $_POST['image_url']) : '';

            $formState = [
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'closable' => $closable,
                'theme' => $theme,
                'position' => $position,
                'layer' => $layer,
                'screen_target' => $screenTarget,
                'width' => $width,
                'height' => $height,
                'image_url' => $imageUrl,
                'buttons' => [],
            ];

            $validTypes = ['INFO', 'WARNING', 'ERROR'];
            if (!in_array($type, $validTypes, true)) {
                $errors[] = 'Nieobsługiwany typ komunikatu.';
            }
            if ($title === '' || $message === '') {
                $errors[] = 'Uzupełnij tytuł oraz treść komunikatu.';
            }

            $widthValue = null;
            $heightValue = null;
            if ($width !== '') {
                if (!ctype_digit($width)) {
                    $errors[] = 'Szerokość musi być liczbą dodatnią.';
                } else {
                    $widthValue = max(240, min(1600, (int) $width));
                }
            }
            if ($height !== '') {
                if (!ctype_digit($height)) {
                    $errors[] = 'Wysokość musi być liczbą dodatnią.';
                } else {
                    $heightValue = max(160, min(1200, (int) $height));
                }
            }

            $buttonsPayload = [];
            $rawButtons = $_POST['buttons'] ?? [];
            if (is_array($rawButtons)) {
                foreach ($rawButtons as $buttonRow) {
                    if (!is_array($buttonRow)) {
                        continue;
                    }
                    $label = isset($buttonRow['label']) ? trim((string) $buttonRow['label']) : '';
                    $href = isset($buttonRow['href']) ? trim((string) $buttonRow['href']) : '';
                    $behavior = isset($buttonRow['behavior']) ? trim((string) $buttonRow['behavior']) : 'link';
                    $styleName = isset($buttonRow['style']) ? trim((string) $buttonRow['style']) : 'primary';

                    if ($label === '') {
                        continue;
                    }

                    $buttonPayload = [
                        'label' => $label,
                        'behavior' => in_array($behavior, ['link', 'noop'], true) ? $behavior : 'link',
                        'style' => in_array($styleName, ['primary', 'ghost', 'danger'], true) ? $styleName : 'primary',
                    ];
                    if ($buttonPayload['behavior'] === 'link' && $href !== '') {
                        $buttonPayload['href'] = $href;
                    }

                    $buttonsPayload[] = $buttonPayload;
                }
            }

            $formState['buttons'] = $buttonsPayload;

            if (!$errors && $pdo && $agentId) {
                try {
                    $controlKey = $closable ? null : bin2hex(random_bytes(10));
                    $bodyPayload = [
                        'version' => 2,
                        'title' => $title,
                        'message' => [
                            'text' => $message,
                            'markdown' => false,
                        ],
                        'image' => $imageUrl !== '' ? $imageUrl : null,
                        'appearance' => [
                            'theme' => $theme,
                            'position' => $position,
                            'layer' => $layer,
                            'screen' => $screenTarget,
                            'width' => $widthValue,
                            'height' => $heightValue,
                        ],
                        'behavior' => [
                            'closable' => $closable,
                            'manual_close_key' => $controlKey,
                        ],
                        'buttons' => $buttonsPayload,
                        'meta' => [
                            'created_at' => gmdate('c'),
                            'created_from' => 'panel',
                            'created_by' => 'dashboard-user',
                        ],
                    ];

                    $encodedBody = json_encode($bodyPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

                    $stmt = $pdo->prepare('INSERT INTO agent_messages (agent_id, message_type, title, body, closable, created_at)
                        VALUES (:agent_id, :type, :title, :body, :closable, NOW())');
                    $stmt->execute([
                        ':agent_id' => $agentId,
                        ':type' => $type,
                        ':title' => $title,
                        ':body' => $encodedBody,
                        ':closable' => $closable ? 1 : 0,
                    ]);

                    $_SESSION['flash'] = '✅ Dodano komunikat #' . (int) $pdo->lastInsertId() . '.';
                    $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    header('Location: ' . $_SERVER['PHP_SELF'] . '?application_id=' . urlencode($applicationId));
                    exit;
                } catch (Throwable $e) {
                    $errors[] = 'Nie udało się zapisać komunikatu: ' . $e->getMessage();
                }
            }
        } elseif ($action === 'send_close_command' && $pdo && $agentId) {
            $messageId = isset($_POST['message_id']) ? (int) $_POST['message_id'] : 0;
            $controlKey = isset($_POST['control_key']) ? trim((string) $_POST['control_key']) : '';
            if ($messageId <= 0 && $controlKey === '') {
                $errors[] = 'Brakuje danych do zamknięcia komunikatu.';
            }

            if (!$errors) {
                try {
                    queue_remote_action(
                        $pdo,
                        $applicationId,
                        'CLOSE_NOTIFICATION',
                        array_filter([
                            'message_id' => $messageId > 0 ? $messageId : null,
                            'control_key' => $controlKey !== '' ? $controlKey : null,
                        ]),
                        'panel'
                    );
                    $_SESSION['flash'] = '📡 Wysłano polecenie zamknięcia powiadomienia.';
                    $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    header('Location: ' . $_SERVER['PHP_SELF'] . '?application_id=' . urlencode($applicationId));
                    exit;
                } catch (ComputerPermissionException $e) {
                    $errors[] = 'Zarządzanie tym komputerem jest zablokowane: ' . $e->getMessage();
                } catch (Throwable $e) {
                    $errors[] = 'Nie udało się wysłać polecenia zamknięcia: ' . $e->getMessage();
                }
            }
        } elseif ($action === 'delete_pending' && $pdo && $agentId) {
            $messageId = isset($_POST['message_id']) ? (int) $_POST['message_id'] : 0;
            if ($messageId <= 0) {
                $errors[] = 'Nieprawidłowy identyfikator komunikatu.';
            }

            if (!$errors) {
                try {
                    $delete = $pdo->prepare('DELETE FROM agent_messages WHERE id = :id AND agent_id = :agent_id AND delivered_at IS NULL');
                    $delete->execute([
                        ':id' => $messageId,
                        ':agent_id' => $agentId,
                    ]);
                    $_SESSION['flash'] = '🗑️ Usunięto komunikat #' . $messageId . ' z kolejki.';
                    $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    header('Location: ' . $_SERVER['PHP_SELF'] . '?application_id=' . urlencode($applicationId));
                    exit;
                } catch (Throwable $e) {
                    $errors[] = 'Nie udało się usunąć komunikatu: ' . $e->getMessage();
                }
            }
        }
    }
}

if ($pdo && $agentId) {
    $pendingStmt = $pdo->prepare('SELECT id, message_type, title, body, closable, created_at FROM agent_messages WHERE agent_id = :agent_id AND delivered_at IS NULL ORDER BY id DESC LIMIT 100');
    $pendingStmt->execute([':agent_id' => $agentId]);
    $pendingMessages = $pendingStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

$statusSummary = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];
$displayName = $computer['custom_display_name'] ?? ($computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer');
$statusState = strtolower((string) ($statusSummary['state'] ?? 'unknown'));
if (!in_array($statusState, ['online', 'offline', 'unknown'], true)) {
    $statusState = 'unknown';
}
$statusLabel = $statusSummary['label'] ?? 'Brak danych';
$heartbeat = $statusSummary['last_heartbeat'] ?? null;
$lastHeartbeat = $heartbeat instanceof DateTimeImmutable ? format_datetime($heartbeat, $computer['timezone'] ?? null) : null;

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$localStylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$basePath = systeminfo_base_path();
$backUrl = systeminfo_url('computer.php') . '?application_id=' . urlencode($applicationId);
$scriptVersion = @filemtime(__DIR__ . '/app.js') ?: time();

$initialState = $formState;
$initialState['closable'] = (bool) ($formState['closable'] ?? true);
$now = new DateTimeImmutable('now');
$avatarUrl = $currentUser['avatar_url'] ?? null;
$nickname = $currentUser['nickname'] ?? 'Użytkownik';
$isAdminAccount = !empty($currentUser['is_admin']);
?>
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Panel komunikatów – <?= htmlspecialchars($displayName) ?> – RemoteAccesor</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Komunikaty/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $localStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(systeminfo_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
</head>
<body class="layout notifications-layout" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo">
            <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" />
        </div>
        <div>
            <h1>RemoteAccesor</h1>
            <p class="topbar__alias">Nick: <?= htmlspecialchars($nickname) ?></p>
            <p class="topbar__alias">Panel komunikatów – <?= htmlspecialchars($displayName) ?></p>
            <p class="topbar__alias">ID: <span><?= htmlspecialchars($applicationId ?: '–') ?></span></p>
        </div>
    </div>
    <div class="topbar__meta">
        <span>Godzina i Data: <strong data-live-clock><?= htmlspecialchars($now->format('d.m.Y H:i:s')) ?></strong></span>
        <div class="topbar__account" data-account>
            <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
                <?php if ($avatarUrl): ?>
                    <span class="topbar__avatar"><img src="<?= htmlspecialchars($avatarUrl, ENT_QUOTES) ?>" alt="Avatar użytkownika" /></span>
                <?php endif; ?>
                <span><?= htmlspecialchars($nickname) ?></span>
                <?php if ($isAdminAccount): ?>
                    <span class="badge badge--admin">Administrator</span>
                <?php endif; ?>
                <span class="topbar__caret" aria-hidden="true"></span>
            </button>
            <div class="topbar__dropdown" data-account-menu>
                <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('profile.php'), ENT_QUOTES) ?>">Mój profil</a>
                <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('profile.php#security'), ENT_QUOTES) ?>">Zabezpieczenia</a>
                <button type="button" class="topbar__dropdown-item" data-token-modal-open>Dodawanie komputera</button>
                <?php if ($isAdminAccount): ?>
                    <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('Admin/index.php'), ENT_QUOTES) ?>">Panel admina</a>
                <?php endif; ?>
                <a class="topbar__dropdown-item topbar__dropdown-item--danger" href="<?= htmlspecialchars(systeminfo_url('logout.php'), ENT_QUOTES) ?>">Wyloguj się</a>
            </div>
        </div>
    </div>
    <nav class="topbar__actions">
        <span class="status-chip status-chip--<?= htmlspecialchars($statusState) ?>"><?= htmlspecialchars($statusLabel) ?></span>
        <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>">⟵ Powrót do komputera</a>
    </nav>
</header>
<main class="container notifications-grid" data-form-state='<?= htmlspecialchars(json_encode($initialState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>'>
    <?php if ($flash): ?>
        <div class="notice notice--success"><?= htmlspecialchars($flash) ?></div>
    <?php endif; ?>
    <?php foreach ($errors as $error): ?>
        <div class="notice notice--error"><?= htmlspecialchars($error) ?></div>
    <?php endforeach; ?>
    <?php if ($infoMessage): ?>
        <div class="notice notice--info"><?= htmlspecialchars($infoMessage) ?></div>
    <?php endif; ?>

    <?php if ($applicationId === ''): ?>
        <section class="panel">
            <h2>Wybierz komputer</h2>
            <p>Otwórz panel komunikatów z poziomu strony wybranego komputera.</p>
        </section>
    <?php else: ?>
        <section class="panel panel--form">
            <header class="panel__header">
                <h2>Nowy komunikat</h2>
                <p>Skonfiguruj wygląd i działanie powiadomienia zanim trafi na komputer.</p>
            </header>
            <form method="post" class="form" data-notification-form>
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                <input type="hidden" name="form_action" value="create_message">

                <div class="form__grid">
                    <div class="field">
                        <label for="type">Typ powiadomienia</label>
                        <select id="type" name="type">
                            <?php foreach (['INFO' => 'Informacja', 'WARNING' => 'Ostrzeżenie', 'ERROR' => 'Błąd'] as $value => $label): ?>
                                <option value="<?= $value ?>" <?= $formState['type'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="theme">Motyw graficzny</label>
                        <select id="theme" name="theme">
                            <option value="aurora" <?= $formState['theme'] === 'aurora' ? 'selected' : '' ?>>Zorza</option>
                            <option value="glass" <?= $formState['theme'] === 'glass' ? 'selected' : '' ?>>Szklany panel</option>
                            <option value="terminal" <?= $formState['theme'] === 'terminal' ? 'selected' : '' ?>>Terminal</option>
                            <option value="sunset" <?= $formState['theme'] === 'sunset' ? 'selected' : '' ?>>Zachód słońca</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="position">Pozycja na ekranie</label>
                        <select id="position" name="position">
                            <option value="top-right" <?= $formState['position'] === 'top-right' ? 'selected' : '' ?>>Prawy górny róg</option>
                            <option value="top-left" <?= $formState['position'] === 'top-left' ? 'selected' : '' ?>>Lewy górny róg</option>
                            <option value="center" <?= $formState['position'] === 'center' ? 'selected' : '' ?>>Środek ekranu</option>
                            <option value="bottom-right" <?= $formState['position'] === 'bottom-right' ? 'selected' : '' ?>>Prawy dolny róg</option>
                            <option value="bottom-left" <?= $formState['position'] === 'bottom-left' ? 'selected' : '' ?>>Lewy dolny róg</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="screen_target">Docelowy ekran</label>
                        <select id="screen_target" name="screen_target">
                            <option value="auto" <?= $formState['screen_target'] === 'auto' ? 'selected' : '' ?>>Automatycznie</option>
                            <option value="primary" <?= $formState['screen_target'] === 'primary' ? 'selected' : '' ?>>Ekran główny</option>
                            <option value="display-1" <?= $formState['screen_target'] === 'display-1' ? 'selected' : '' ?>>Ekran 1</option>
                            <option value="display-2" <?= $formState['screen_target'] === 'display-2' ? 'selected' : '' ?>>Ekran 2</option>
                            <option value="display-3" <?= $formState['screen_target'] === 'display-3' ? 'selected' : '' ?>>Ekran 3</option>
                            <option value="display-4" <?= $formState['screen_target'] === 'display-4' ? 'selected' : '' ?>>Ekran 4</option>
                        </select>
                    </div>
                    <div class="field field--split">
                        <div>
                            <label for="width">Szerokość (px)</label>
                            <input type="number" min="240" max="1600" id="width" name="width" value="<?= htmlspecialchars((string) $formState['width']) ?>" placeholder="automatycznie">
                        </div>
                        <div>
                            <label for="height">Wysokość (px)</label>
                            <input type="number" min="160" max="1200" id="height" name="height" value="<?= htmlspecialchars((string) $formState['height']) ?>" placeholder="automatycznie">
                        </div>
                    </div>
                    <div class="field">
                        <label for="layer">Warstwa</label>
                        <select id="layer" name="layer">
                            <option value="front" <?= $formState['layer'] === 'front' ? 'selected' : '' ?>>Nad aplikacjami</option>
                            <option value="normal" <?= $formState['layer'] === 'normal' ? 'selected' : '' ?>>Standardowa</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="image_url">Adres obrazu (opcjonalnie)</label>
                        <input type="url" id="image_url" name="image_url" value="<?= htmlspecialchars((string) $formState['image_url']) ?>" placeholder="https://...">
                    </div>
                </div>

                <div class="field">
                    <label for="title">Tytuł komunikatu</label>
                    <input type="text" id="title" name="title" value="<?= htmlspecialchars((string) $formState['title']) ?>" required>
                </div>
                <div class="field">
                    <label for="message">Treść komunikatu</label>
                    <textarea id="message" name="message" rows="5" required><?= htmlspecialchars((string) $formState['message']) ?></textarea>
                </div>

                <div class="field field--checkbox">
                    <label>
                        <input type="checkbox" name="closable" <?= $formState['closable'] ? 'checked' : '' ?>>
                        Powiadomienie zamykalne przez użytkownika
                    </label>
                    <p class="field__hint">Po wyłączeniu powiadomienie można zamknąć tylko z panelu lub po zakończeniu działania.</p>
                </div>

                <div class="field">
                    <div class="field__label-row">
                        <label>Przyciski w powiadomieniu</label>
                        <button type="button" class="btn btn--ghost" data-add-button>➕ Dodaj przycisk</button>
                    </div>
                    <p class="field__hint">Możesz dodać przyciski z własnym linkiem lub w formie dekoracyjnej.</p>
                    <div class="buttons-builder" data-buttons-container></div>
                    <template id="button-template">
                        <div class="button-row" data-button-row>
                            <div class="button-row__main">
                                <input type="text" name="buttons[__INDEX__][label]" placeholder="Tekst przycisku" required>
                                <input type="url" name="buttons[__INDEX__][href]" placeholder="https://... (opcjonalnie)">
                            </div>
                            <div class="button-row__options">
                                <select name="buttons[__INDEX__][behavior]">
                                    <option value="link">Otwórz link</option>
                                    <option value="noop">Brak akcji</option>
                                </select>
                                <select name="buttons[__INDEX__][style]">
                                    <option value="primary">Akcent</option>
                                    <option value="ghost">Półprzezroczysty</option>
                                    <option value="danger">Uwaga</option>
                                </select>
                                <button type="button" class="btn btn--danger" data-remove-button>Usuń</button>
                            </div>
                        </div>
                    </template>
                </div>

                <div class="form__actions">
                    <button type="submit" class="btn">💾 Wyślij komunikat</button>
                    <button type="reset" class="btn btn--ghost">Wyczyść</button>
                </div>
            </form>
        </section>

        <section class="panel panel--preview">
            <header class="panel__header">
                <h2>Podgląd powiadomienia</h2>
                <p>Przybliżony wygląd okna na komputerze użytkownika.</p>
            </header>
            <div class="preview" data-preview>
                <div class="preview__window preview__window--aurora" data-preview-window>
                    <div class="preview__image" data-preview-image hidden></div>
                    <div class="preview__content">
                        <h3 data-preview-title>Przykładowy tytuł</h3>
                        <p data-preview-message>Tu zobaczysz treść komunikatu.</p>
                        <div class="preview__meta">
                            <span data-preview-layer>Nad aplikacjami</span>
                            <span data-preview-size>Auto</span>
                            <span data-preview-screen>Ekran: auto</span>
                        </div>
                        <div class="preview__buttons" data-preview-buttons></div>
                    </div>
                </div>
            </div>
        </section>

        <section class="panel panel--screen">
            <header class="panel__header">
                <h2>Podgląd ekranu</h2>
                <p>Wkrótce dostępne – trwają prace nad streamingiem ekranu.</p>
            </header>
            <div class="screen-placeholder">🔒 Funkcja jeszcze niedostępna</div>
        </section>

        <section class="panel panel--queue">
            <header class="panel__header">
                <h2>Oczekujące komunikaty</h2>
                <p>Lista niewyświetlonych komunikatów oraz ich konfiguracja.</p>
            </header>
            <?php if (!$pendingMessages): ?>
                <p class="empty-state">Brak komunikatów oczekujących na wyświetlenie.</p>
            <?php else: ?>
                <ul class="queue" data-queue>
                    <?php foreach ($pendingMessages as $row): ?>
                        <?php
                        $payload = null;
                        $body = $row['body'] ?? null;
                        if ($body !== null && $body !== '') {
                            try {
                                $decoded = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
                                if (is_array($decoded)) {
                                    $payload = $decoded;
                                }
                            } catch (Throwable) {
                                $payload = null;
                            }
                        }
                        $messageText = $payload['message']['text'] ?? ($payload['text'] ?? ($body ?? ''));
                        $manualKey = null;
                        if (isset($payload['behavior']['manual_close_key']) && is_string($payload['behavior']['manual_close_key']) && $payload['behavior']['manual_close_key'] !== '') {
                            $manualKey = $payload['behavior']['manual_close_key'];
                        }
                        $buttons = [];
                        if (isset($payload['buttons']) && is_array($payload['buttons'])) {
                            foreach ($payload['buttons'] as $btn) {
                                if (!is_array($btn)) {
                                    continue;
                                }
                                $buttons[] = [
                                    'label' => $btn['label'] ?? 'Przycisk',
                                    'behavior' => $btn['behavior'] ?? 'link',
                                    'href' => $btn['href'] ?? null,
                                ];
                            }
                        }
                        $appearance = $payload['appearance'] ?? [];
                        $layerLabel = ($appearance['layer'] ?? 'front') === 'front' ? 'Nad aplikacjami' : 'Standardowa warstwa';
                        $screenLabel = $appearance['screen'] ?? 'auto';
                        $widthLabel = $appearance['width'] ?? null;
                        $heightLabel = $appearance['height'] ?? null;
                        ?>
                        <li class="queue__item">
                            <header class="queue__header">
                                <div>
                                    <span class="queue__id">#<?= (int) $row['id'] ?></span>
                                    <strong><?= htmlspecialchars($row['title'] ?? 'Bez tytułu') ?></strong>
                                    <span class="queue__type queue__type--<?= htmlspecialchars(strtolower((string) $row['message_type'])) ?>"><?= htmlspecialchars($row['message_type']) ?></span>
                                </div>
                                <time datetime="<?= htmlspecialchars((string) $row['created_at']) ?>">
                                    <?= htmlspecialchars((string) $row['created_at']) ?>
                                </time>
                            </header>
                            <div class="queue__body">
                                <p><?= nl2br(htmlspecialchars((string) $messageText)) ?></p>
                                <dl class="queue__details">
                                    <div><dt>Warstwa</dt><dd><?= htmlspecialchars($layerLabel) ?></dd></div>
                                    <div><dt>Ekran</dt><dd><?= htmlspecialchars((string) $screenLabel) ?></dd></div>
                                    <div><dt>Rozmiar</dt><dd><?= htmlspecialchars($widthLabel ? $widthLabel . '×' . ($heightLabel ?: 'auto') : ($heightLabel ? 'auto×' . $heightLabel : 'auto')) ?></dd></div>
                                    <div><dt>Zamykalny</dt><dd><?= ((int) $row['closable']) ? 'Tak' : 'Nie' ?></dd></div>
                                    <?php if (!empty($payload['image'])): ?>
                                        <div><dt>Obraz</dt><dd><?= htmlspecialchars((string) $payload['image']) ?></dd></div>
                                    <?php endif; ?>
                                </dl>
                                <?php if ($buttons): ?>
                                    <div class="queue__buttons">
                                        <?php foreach ($buttons as $btn): ?>
                                            <span class="queue__button">
                                                <?= htmlspecialchars($btn['label']) ?>
                                                <?php if (($btn['behavior'] ?? 'link') === 'link' && !empty($btn['href'])): ?>
                                                    <small>(link)</small>
                                                <?php else: ?>
                                                    <small>(bez akcji)</small>
                                                <?php endif; ?>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <footer class="queue__footer">
                                <?php if (!$row['closable'] && $manualKey): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                                        <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                        <input type="hidden" name="form_action" value="send_close_command">
                                        <input type="hidden" name="message_id" value="<?= (int) $row['id'] ?>">
                                        <input type="hidden" name="control_key" value="<?= htmlspecialchars($manualKey) ?>">
                                        <button type="submit" class="btn btn--ghost">📡 Zamknij zdalnie</button>
                                    </form>
                                <?php endif; ?>
                                <form method="post">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                                    <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                    <input type="hidden" name="form_action" value="delete_pending">
                                    <input type="hidden" name="message_id" value="<?= (int) $row['id'] ?>">
                                    <button type="submit" class="btn btn--danger">🗑️ Usuń</button>
                                </form>
                            </footer>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<div class="modal" data-token-modal hidden>
    <div class="modal__overlay" data-token-modal-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="token-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-token-modal-close></button>
        <div class="modal__content">
            <h2 id="token-modal-title">Rejestracja komputera</h2>
            <p>Wprowadź token z aplikacji agenta, aby połączyć komputer z kontem.</p>
            <form class="modal__form" data-token-form>
                <label for="modal-token">Token komputera</label>
                <input type="text" id="modal-token" name="token" autocomplete="off" />
                <div class="modal__actions">
                    <button type="button" class="btn btn--ghost" data-token-modal-close>Anuluj</button>
                    <button type="submit" class="btn btn--primary">Dodaj komputer</button>
                </div>
                <p class="modal__hint">Token znajdziesz w aplikacji RemoteAccesor Agent.</p>
            </form>
        </div>
    </div>
</div>
<script src="app.js?v=<?= urlencode((string) $scriptVersion) ?>" defer></script>
</body>
</html>

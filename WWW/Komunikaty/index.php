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
$computer = null;
$agentId = null;

if ($applicationId !== '') {
    try {
        $pdo = remoteaccesor_pdo();
        $computer = fetch_computer($pdo, $applicationId);
        $agentId = resolve_agent_id($pdo, $applicationId);
    } catch (Throwable $e) {
        remoteaccesor_render_error(
            'Błąd bazy danych',
            'Nie udało się pobrać informacji o komputerze.',
            500,
            $e,
            null,
            null,
            remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId)
        );
    }
}

$formDefaults = [
    'mode' => 'custom',
    'type' => 'INFO',
    'title' => '',
    'message' => '',
    'closable' => true,
    'theme' => 'aurora',
    'custom_theme' => [
        'background' => '#101b33',
        'text' => '#f8fafc',
        'accent' => '#60a5fa',
    ],
    'position' => '',
    'layer' => 'front',
    'screen_target' => 'display-1',
    'width' => '',
    'height' => '',
    'image_url' => '',
    'buttons' => [],
    'message_count' => 1,
    'placement_config' => [],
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
            $mode = isset($_POST['notification_mode']) ? trim((string) $_POST['notification_mode']) : 'custom';
            if (!in_array($mode, ['windows', 'custom'], true)) {
                $mode = 'custom';
            }

            $type = isset($_POST['type']) ? strtoupper(trim((string) $_POST['type'])) : 'INFO';
            $title = isset($_POST['title']) ? trim((string) $_POST['title']) : '';
            $message = isset($_POST['message']) ? trim((string) $_POST['message']) : '';
            $closable = isset($_POST['closable']);
            $theme = isset($_POST['theme']) ? trim((string) $_POST['theme']) : 'aurora';
            $position = isset($_POST['position']) ? trim((string) $_POST['position']) : '';
            $layer = isset($_POST['layer']) ? trim((string) $_POST['layer']) : 'front';
            $screenTarget = isset($_POST['screen_target']) ? trim((string) $_POST['screen_target']) : 'display-1';
            $width = isset($_POST['width']) ? trim((string) $_POST['width']) : '';
            $height = isset($_POST['height']) ? trim((string) $_POST['height']) : '';
            $imageUrl = isset($_POST['image_url']) ? trim((string) $_POST['image_url']) : '';
            $messageCount = isset($_POST['message_count']) ? (int) $_POST['message_count'] : 1;
            $messageCount = max(1, min(8, $messageCount));
            if ($mode === 'windows') {
                $messageCount = 1;
            }

            $customTheme = [
                'background' => isset($_POST['custom_theme_background']) ? trim((string) $_POST['custom_theme_background']) : '#101b33',
                'text' => isset($_POST['custom_theme_text']) ? trim((string) $_POST['custom_theme_text']) : '#f8fafc',
                'accent' => isset($_POST['custom_theme_accent']) ? trim((string) $_POST['custom_theme_accent']) : '#60a5fa',
            ];

            foreach ($customTheme as $key => $value) {
                if (!is_string($value) || !preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value)) {
                    $customTheme[$key] = $formDefaults['custom_theme'][$key] ?? '#60a5fa';
                }
            }

            $placementConfigRaw = $_POST['placement_config'] ?? '';
            $placementConfig = [];
            if (is_string($placementConfigRaw) && $placementConfigRaw !== '') {
                try {
                    $decodedPlacement = json_decode($placementConfigRaw, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decodedPlacement)) {
                        $placementConfig = $decodedPlacement;
                    }
                } catch (Throwable) {
                    $placementConfig = [];
                }
            }

            $formState = [
                'mode' => $mode,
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
                'message_count' => $messageCount,
                'custom_theme' => $customTheme,
                'placement_config' => $placementConfig,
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
            if ($mode === 'custom') {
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
            } else {
                $theme = 'windows-classic';
                $layer = 'front';
                $widthValue = null;
                $heightValue = null;
                $formState['theme'] = $theme;
                $formState['layer'] = $layer;
                $formState['width'] = '';
                $formState['height'] = '';
                $formState['image_url'] = '';
                $imageUrl = '';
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

                    $normalizedBehavior = in_array($behavior, ['link', 'noop', 'dismiss'], true) ? $behavior : 'link';
                    $buttonPayload = [
                        'label' => $label,
                        'behavior' => $normalizedBehavior,
                        'style' => in_array($styleName, ['primary', 'ghost', 'danger'], true) ? $styleName : 'primary',
                    ];
                    if ($normalizedBehavior === 'link' && $href !== '') {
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
                        'mode' => $mode,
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
                            'message_count' => $messageCount,
                        ],
                    ];

                    if ($mode === 'custom' && $theme === 'custom') {
                        $bodyPayload['appearance']['custom_theme'] = $customTheme;
                    }
                    if ($placementConfig) {
                        $bodyPayload['appearance']['grid_layout'] = $placementConfig;
                    }

                    $encodedBody = json_encode($bodyPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

                    $stmt = $pdo->prepare('INSERT INTO agent_messages (agent_id, message_type, title, body, closable, created_at) VALUES (:agent_id, :type, :title, :body, :closable, NOW())');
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

if (!function_exists('notifications_parse_resolution')) {
    function notifications_parse_resolution(?string $resolution): array
    {
        if (!is_string($resolution) || trim($resolution) === '') {
            return [0, 0];
        }

        if (preg_match('/(\d{3,5})\D+(\d{3,5})/', $resolution, $matches)) {
            return [(int) $matches[1], (int) $matches[2]];
        }

        return [0, 0];
    }
}

if (!function_exists('notifications_estimate_grid')) {
    function notifications_estimate_grid(?string $resolution): array
    {
        [$width, $height] = notifications_parse_resolution($resolution);
        $cols = 7;
        $rows = 5;

        if ($width > 0 && $height > 0) {
            $estimatedCols = (int) round($width / 320);
            $estimatedRows = (int) round($height / 320);
            if ($estimatedCols < 7) {
                $estimatedCols = 7;
            }
            if ($estimatedRows < 5) {
                $estimatedRows = 5;
            }
            if ($estimatedCols % 2 === 0) {
                $estimatedCols++;
            }
            if ($estimatedRows % 2 === 0) {
                $estimatedRows++;
            }
            $cols = min(15, max(7, $estimatedCols));
            $rows = min(11, max(5, $estimatedRows));
        }

        return [$cols, $rows];
    }
}

$monitorLayouts = [];
$rawMonitors = $computer['monitors'] ?? null;
$knownMonitors = [];
if (is_array($rawMonitors)) {
    $knownMonitors = $rawMonitors;
}

$monitorCountValue = isset($computer['monitor_count']) ? (int) $computer['monitor_count'] : null;
$monitorIndex = 0;
if ($knownMonitors) {
    foreach ($knownMonitors as $monitor) {
        $monitorIndex++;
        $id = 'display-' . $monitorIndex;
        $label = trim((string) ($monitor['label'] ?? $monitor['name'] ?? ''));
        if ($label === '') {
            $label = 'Monitor ' . $monitorIndex;
        }
        $resolution = isset($monitor['resolution']) && is_string($monitor['resolution']) ? trim($monitor['resolution']) : null;
        [$cols, $rows] = notifications_estimate_grid($resolution);
        $centerRow = (int) floor($rows / 2) + 1;
        $centerCol = (int) floor($cols / 2) + 1;
        $monitorLayouts[$id] = [
            'id' => $id,
            'label' => $label,
            'resolution' => $resolution,
            'rows' => $rows,
            'cols' => $cols,
            'center' => ['row' => $centerRow, 'col' => $centerCol],
        ];
    }
}

if ($monitorCountValue !== null && $monitorCountValue > $monitorIndex) {
    for ($i = $monitorIndex + 1; $i <= $monitorCountValue; $i++) {
        $id = 'display-' . $i;
        [$cols, $rows] = notifications_estimate_grid(null);
        $centerRow = (int) floor($rows / 2) + 1;
        $centerCol = (int) floor($cols / 2) + 1;
        $monitorLayouts[$id] = [
            'id' => $id,
            'label' => 'Monitor ' . $i,
            'resolution' => null,
            'rows' => $rows,
            'cols' => $cols,
            'center' => ['row' => $centerRow, 'col' => $centerCol],
        ];
    }
}

if (!$monitorLayouts) {
    [$cols, $rows] = notifications_estimate_grid(null);
    $monitorLayouts['display-1'] = [
        'id' => 'display-1',
        'label' => 'Monitor 1',
        'resolution' => null,
        'rows' => $rows,
        'cols' => $cols,
        'center' => ['row' => (int) floor($rows / 2) + 1, 'col' => (int) floor($cols / 2) + 1],
    ];
}

$defaultMonitorId = array_key_first($monitorLayouts);
$defaultMonitorLayout = $monitorLayouts[$defaultMonitorId];

if (!isset($formState['message_count']) || (int) $formState['message_count'] < 1) {
    $formState['message_count'] = 1;
}

$rawPlacement = $formState['placement_config'];
if (!is_array($rawPlacement)) {
    $rawPlacement = [];
}

$sanitizedPlacement = [];
foreach ($rawPlacement as $monitorId => $messages) {
    if (!isset($monitorLayouts[$monitorId]) || !is_array($messages)) {
        continue;
    }
    $layout = $monitorLayouts[$monitorId];
    foreach ($messages as $messageKey => $coords) {
        if (is_array($coords)) {
            $row = isset($coords['row']) ? (int) $coords['row'] : $layout['center']['row'];
            $col = isset($coords['col']) ? (int) $coords['col'] : $layout['center']['col'];
        } elseif (is_object($coords)) {
            $row = isset($coords->row) ? (int) $coords->row : $layout['center']['row'];
            $col = isset($coords->col) ? (int) $coords->col : $layout['center']['col'];
        } else {
            $row = $layout['center']['row'];
            $col = $layout['center']['col'];
        }

        $row = max(1, min($layout['rows'], $row));
        $col = max(1, min($layout['cols'], $col));
        $sanitizedPlacement[$monitorId][(string) $messageKey] = ['row' => $row, 'col' => $col];
    }
}

if (!$sanitizedPlacement) {
    $sanitizedPlacement = [
        $defaultMonitorId => [
            '1' => [
                'row' => $defaultMonitorLayout['center']['row'],
                'col' => $defaultMonitorLayout['center']['col'],
            ],
        ],
    ];
}

$formState['placement_config'] = $sanitizedPlacement;

if (!isset($monitorLayouts[$formState['screen_target'] ?? ''])) {
    $formState['screen_target'] = $defaultMonitorId;
}

$activeMonitorForPosition = $formState['screen_target'];
$primaryPlacement = $sanitizedPlacement[$activeMonitorForPosition]['1'] ?? null;
if ($primaryPlacement) {
    $positionRow = (int) ($primaryPlacement['row'] ?? $defaultMonitorLayout['center']['row']);
    $positionCol = (int) ($primaryPlacement['col'] ?? $defaultMonitorLayout['center']['col']);
    $formState['position'] = $formState['position'] !== '' ? $formState['position'] : ('grid:' . $activeMonitorForPosition . ':r' . $positionRow . ':c' . $positionCol);
} else {
    $formState['position'] = $formState['position'] !== '' ? $formState['position'] : ('grid:' . $activeMonitorForPosition . ':r' . $defaultMonitorLayout['center']['row'] . ':c' . $defaultMonitorLayout['center']['col']);
}

$monitorLayoutsJson = '[]';
try {
    $monitorLayoutsJson = json_encode(array_values($monitorLayouts), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    $monitorLayoutsJson = '[]';
}

$placementConfigJson = '[]';
try {
    $placementConfigJson = json_encode($formState['placement_config'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    $placementConfigJson = '[]';
}

$statusSummary = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];
$displayName = $computer['custom_display_name'] ?? ($computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer');
$statusState = $statusSummary['state'] ?? 'unknown';
$statusLabel = $statusSummary['label'] ?? 'Brak danych';
$heartbeat = $statusSummary['last_heartbeat'] ?? null;
$lastHeartbeat = $heartbeat instanceof DateTimeImmutable ? format_datetime($heartbeat, $computer['timezone'] ?? null) : null;

$logoLabel = $displayName;
if ($logoLabel === null || trim((string) $logoLabel) === '') {
    $logoLabel = 'PC';
}
if (function_exists('mb_substr') && function_exists('mb_strtoupper')) {
    $logoLabel = mb_strtoupper(mb_substr((string) $logoLabel, 0, 2));
} else {
    $logoLabel = strtoupper(substr((string) $logoLabel, 0, 2));
}

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$localStylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$basePath = remoteaccesor_base_path();
$backUrl = remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId);
$scriptVersion = @filemtime(__DIR__ . '/app.js') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$now = new DateTimeImmutable('now');

$initialState = $formState;
$initialState['closable'] = (bool) ($formState['closable'] ?? true);
$initialState['placement_config'] = $formState['placement_config'];
$initialState['monitor'] = $formState['screen_target'];
$initialStateJson = '{}';
try {
    $initialStateJson = json_encode($initialState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    $initialStateJson = '{}';
}
?>
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="author" content="tomekf1846">
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>Panel komunikatów – <?= htmlspecialchars($displayName) ?></title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_url('Komunikaty/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $localStylesVersion) ?>">
</head>
<body class="layout layout--notifications" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
<?php remoteaccesor_render_block_notice(); ?>
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo" aria-hidden="true">
            <?= htmlspecialchars($logoLabel) ?>
        </div>
        <div>
            <h1>Panel komunikatów</h1>
            <p class="topbar__alias">Komputer: <?= htmlspecialchars($displayName) ?></p>
            <p class="topbar__meta">ID: <code><?= htmlspecialchars($applicationId ?: '–') ?></code><?php if ($lastHeartbeat): ?> • Ostatni kontakt: <?= htmlspecialchars($lastHeartbeat) ?><?php endif; ?></p>
        </div>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Godzina i Data: <strong data-live-clock><?= htmlspecialchars($now->format('d.m.Y H:i:s')) ?></strong></span>
    </div>
    <div class="topbar__actions">
        <span class="status-badge status-badge--<?= htmlspecialchars($statusState) ?>"><?= htmlspecialchars($statusLabel) ?></span>
        <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>">⟵ Powrót do komputera</a>
    </div>
</header>
<main
    class="notifications-hub"
    data-notifications-root
    data-initial-state='<?= htmlspecialchars($initialStateJson, ENT_QUOTES) ?>'
    data-monitors='<?= htmlspecialchars($monitorLayoutsJson, ENT_QUOTES) ?>'
    data-placement='<?= htmlspecialchars($placementConfigJson, ENT_QUOTES) ?>'
    data-default-monitor="<?= htmlspecialchars($defaultMonitorId) ?>"
>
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
        <section class="panel panel--empty">
            <header class="panel__header">
                <h2>Wybierz komputer</h2>
                <p>Uruchom panel komunikatów z poziomu szczegółów wybranego urządzenia.</p>
            </header>
            <a class="btn btn--primary" href="<?= htmlspecialchars(remoteaccesor_url('index.php'), ENT_QUOTES) ?>">Przejdź do listy komputerów</a>
        </section>
    <?php else: ?>
        <form method="post" class="notification-form" data-message-form>
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
            <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
            <input type="hidden" name="form_action" value="create_message">
            <input type="hidden" name="position" value="<?= htmlspecialchars((string) $formState['position']) ?>" data-position-input>
            <input type="hidden" name="screen_target" value="<?= htmlspecialchars((string) $formState['screen_target']) ?>" data-screen-input>
            <input type="hidden" name="placement_config" value='<?= htmlspecialchars($placementConfigJson, ENT_QUOTES) ?>' data-placement-input>
            <div class="notifications-hub__grid notifications-hub__grid--main">
                <section class="panel panel--location" data-location-panel>
                    <header class="panel__header">
                        <h2>Ustawianie lokalizacji</h2>
                        <p>Wskaż monitor oraz miejsce, w którym pojawi się każdy komunikat.</p>
                    </header>
                    <div class="location">
                        <div class="location__monitors" role="tablist">
                            <?php foreach ($monitorLayouts as $monitor): ?>
                                <button
                                    type="button"
                                    class="location__monitor<?= $monitor['id'] === $formState['screen_target'] ? ' is-active' : '' ?>"
                                    data-monitor-button="<?= htmlspecialchars($monitor['id']) ?>"
                                >
                                    <span><?= htmlspecialchars($monitor['label']) ?></span>
                                    <?php if (!empty($monitor['resolution'])): ?>
                                        <small><?= htmlspecialchars($monitor['resolution']) ?></small>
                                    <?php endif; ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <div class="location__messages" data-message-list>
                            <?php $messageTotal = max(1, (int) $formState['message_count']); ?>
                            <?php for ($i = 1; $i <= $messageTotal; $i++): ?>
                                <button type="button" class="location__message<?= $i === 1 ? ' is-active' : '' ?>" data-message-target="<?= $i ?>">Komunikat <?= $i ?></button>
                            <?php endfor; ?>
                        </div>
                        <div class="location__count" data-custom-only>
                            <label for="message-count">Ilość komunikatów</label>
                            <input type="number" id="message-count" name="message_count" min="1" max="8" value="<?= (int) $formState['message_count'] ?>" data-message-count>
                            <p class="field__hint">Dotyczy wyłącznie trybu customowego.</p>
                        </div>
                        <div class="location__canvas">
                            <div class="monitor-map" data-monitor-canvas aria-live="polite"></div>
                        </div>
                        <p class="location__legend">Siatka dopasowuje się do rozdzielczości monitora. Środkowa kratka oznacza centrum ekranu.</p>
                    </div>
                </section>
                <section class="panel panel--config">
                    <header class="panel__header">
                        <h2>Konfigurowanie komunikatu</h2>
                        <p>Zdefiniuj treść, wygląd oraz działanie powiadomienia.</p>
                    </header>
                    <div class="config">
                        <fieldset class="config__mode">
                            <legend>Rodzaj powiadomienia</legend>
                            <label class="config__mode-option">
                                <input type="radio" name="notification_mode" value="windows" <?= $formState['mode'] === 'windows' ? 'checked' : '' ?>>
                                <div>
                                    <strong>Klasyczne Windows</strong>
                                    <span>Okno w stylu systemowym z podstawowymi opcjami.</span>
                                </div>
                            </label>
                            <label class="config__mode-option">
                                <input type="radio" name="notification_mode" value="custom" <?= $formState['mode'] !== 'windows' ? 'checked' : '' ?>>
                                <div>
                                    <strong>Customowe powiadomienia</strong>
                                    <span>Pełna kontrola nad motywem, wielkością i wieloma komunikatami.</span>
                                </div>
                            </label>
                        </fieldset>
                        <div class="config__fields">
                            <div class="field">
                                <label for="title">Tytuł komunikatu <span aria-hidden="true">*</span></label>
                                <input type="text" id="title" name="title" value="<?= htmlspecialchars((string) $formState['title']) ?>" required>
                            </div>
                            <div class="field">
                                <label for="message">Treść komunikatu <span aria-hidden="true">*</span></label>
                                <textarea id="message" name="message" rows="5" required><?= htmlspecialchars((string) $formState['message']) ?></textarea>
                            </div>
                        </div>
                        <div class="config__panel" data-mode-panel="windows">
                            <div class="field">
                                <label for="type">Typ powiadomienia</label>
                                <select id="type" name="type">
                                    <option value="INFO" <?= $formState['type'] === 'INFO' ? 'selected' : '' ?>>Powiadomienie</option>
                                    <option value="WARNING" <?= $formState['type'] === 'WARNING' ? 'selected' : '' ?>>Ostrzeżenie</option>
                                    <option value="ERROR" <?= $formState['type'] === 'ERROR' ? 'selected' : '' ?>>Błąd</option>
                                </select>
                            </div>
                            <p class="field__hint">Aby wysłać klasyczny komunikat Windows, uzupełnij tytuł, treść oraz wybierz typ.</p>
                        </div>
                        <div class="config__panel" data-mode-panel="custom">
                            <div class="field">
                                <label for="theme">Motyw graficzny</label>
                                <select id="theme" name="theme">
                                    <option value="aurora" <?= $formState['theme'] === 'aurora' ? 'selected' : '' ?>>Zorza</option>
                                    <option value="glass" <?= $formState['theme'] === 'glass' ? 'selected' : '' ?>>Szklany panel</option>
                                    <option value="terminal" <?= $formState['theme'] === 'terminal' ? 'selected' : '' ?>>Terminal</option>
                                    <option value="sunset" <?= $formState['theme'] === 'sunset' ? 'selected' : '' ?>>Zachód słońca</option>
                                    <option value="custom" <?= $formState['theme'] === 'custom' ? 'selected' : '' ?>>Własny motyw</option>
                                </select>
                            </div>
                            <div class="theme-custom" data-theme-custom>
                                <div class="field">
                                    <label for="custom-theme-background">Kolor tła</label>
                                    <input type="color" id="custom-theme-background" name="custom_theme_background" value="<?= htmlspecialchars((string) ($formState['custom_theme']['background'] ?? '#101b33')) ?>">
                                </div>
                                <div class="field">
                                    <label for="custom-theme-text">Kolor tekstu</label>
                                    <input type="color" id="custom-theme-text" name="custom_theme_text" value="<?= htmlspecialchars((string) ($formState['custom_theme']['text'] ?? '#f8fafc')) ?>">
                                </div>
                                <div class="field">
                                    <label for="custom-theme-accent">Kolor akcentu</label>
                                    <input type="color" id="custom-theme-accent" name="custom_theme_accent" value="<?= htmlspecialchars((string) ($formState['custom_theme']['accent'] ?? '#60a5fa')) ?>">
                                </div>
                            </div>
                            <div class="field">
                                <label for="layer">Warstwa</label>
                                <select id="layer" name="layer">
                                    <option value="front" <?= $formState['layer'] === 'front' ? 'selected' : '' ?>>Nad aplikacjami</option>
                                    <option value="normal" <?= $formState['layer'] === 'normal' ? 'selected' : '' ?>>Pod aplikacjami</option>
                                </select>
                            </div>
                            <div class="field field--split">
                                <div>
                                    <label for="width">Szerokość (px)</label>
                                    <input type="number" id="width" name="width" min="240" max="1600" value="<?= htmlspecialchars((string) $formState['width']) ?>" placeholder="automatycznie">
                                </div>
                                <div>
                                    <label for="height">Wysokość (px)</label>
                                    <input type="number" id="height" name="height" min="160" max="1200" value="<?= htmlspecialchars((string) $formState['height']) ?>" placeholder="automatycznie">
                                </div>
                            </div>
                            <div class="field">
                                <label for="image_url">Adres obrazu</label>
                                <input type="url" id="image_url" name="image_url" value="<?= htmlspecialchars((string) $formState['image_url']) ?>" placeholder="https://...">
                            </div>
                        </div>
                        <div class="field field--checkbox">
                            <label>
                                <input type="checkbox" name="closable" <?= $formState['closable'] ? 'checked' : '' ?>>
                                Zamykalność komunikatu przez użytkownika
                            </label>
                            <p class="field__hint">Po wyłączeniu komunikat można zamknąć jedynie z panelu administracyjnego.</p>
                        </div>
                        <div class="field">
                            <div class="field__label-row">
                                <label>Konfiguracja przycisków</label>
                                <button type="button" class="btn btn--ghost" data-add-button>➕ Dodaj przycisk</button>
                            </div>
                            <p class="field__hint">Dodaj przyciski otwierające stronę, bez akcji lub zamykające komunikat.</p>
                            <div class="buttons-builder" data-buttons-container></div>
                            <template id="button-template">
                                <div class="button-row" data-button-row>
                                    <div class="button-row__main">
                                        <input type="text" name="buttons[__INDEX__][label]" placeholder="Tekst przycisku">
                                        <input type="url" name="buttons[__INDEX__][href]" placeholder="https://...">
                                    </div>
                                    <div class="button-row__options">
                                        <select name="buttons[__INDEX__][behavior]" data-button-behavior>
                                            <option value="link">Otwórz stronę</option>
                                            <option value="noop">Nic nie rób</option>
                                            <option value="dismiss">Zamknij komunikat</option>
                                        </select>
                                        <select name="buttons[__INDEX__][style]">
                                            <option value="primary">Akcent</option>
                                            <option value="ghost">Subtelny</option>
                                            <option value="danger">Ostrzegawczy</option>
                                        </select>
                                        <button type="button" class="btn btn--danger btn--icon" data-remove-button aria-label="Usuń przycisk">✕</button>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </section>
                <section class="panel panel--preview">
                    <header class="panel__header">
                        <h2>Podgląd powiadomienia</h2>
                        <p>Zobacz jak będzie wyglądał komunikat przed wysłaniem.</p>
                    </header>
                    <div class="preview">
                        <div class="preview__window preview__window--aurora" data-preview-window data-preview-mode="custom">
                            <div class="preview__title-bar">
                                <span class="preview__icon" aria-hidden="true">🔔</span>
                                <h3 data-preview-title>Przykładowy tytuł</h3>
                                <span class="preview__close" aria-hidden="true">×</span>
                            </div>
                            <div class="preview__body">
                                <div class="preview__image" data-preview-image hidden></div>
                                <p data-preview-message>Tu zobaczysz treść komunikatu.</p>
                                <div class="preview__buttons" data-preview-buttons></div>
                            </div>
                        </div>
                        <dl class="preview__meta">
                            <div><dt>Warstwa</dt><dd data-preview-layer>Nad aplikacjami • Zamykalne</dd></div>
                            <div><dt>Ekran</dt><dd data-preview-screen>Ekran 1</dd></div>
                            <div><dt>Lokalizacja</dt><dd data-preview-location>Środek siatki</dd></div>
                            <div><dt>Rozmiar</dt><dd data-preview-size>Auto</dd></div>
                        </dl>
                    </div>
                </section>
            </div>
            <div class="form__actions">
                <button type="submit" class="btn btn--primary">Wyślij komunikat</button>
                <button type="reset" class="btn btn--ghost">Wyczyść pola</button>
            </div>
        </form>
        <div class="notifications-hub__grid notifications-hub__grid--secondary">
            <section class="panel panel--queue">
                <header class="panel__header">
                    <h2>Wyświetlane komunikaty</h2>
                    <p>Zarządzaj komunikatami oczekującymi na wyświetlenie lub aktywnymi na stacjach roboczych.</p>
                </header>
                <?php if (!$pendingMessages): ?>
                    <p class="empty-state">Brak komunikatów w kolejce.</p>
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
                                    <time datetime="<?= htmlspecialchars((string) $row['created_at']) ?>"><?= htmlspecialchars((string) $row['created_at']) ?></time>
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
                                                    <?php elseif (($btn['behavior'] ?? '') === 'dismiss'): ?>
                                                        <small>(zamyka komunikat)</small>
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
            <section class="panel panel--screen">
                <header class="panel__header">
                    <h2>Podgląd ekranu</h2>
                    <p>Wkrótce dostępne – planowany strumieniowany obraz z monitora.</p>
                </header>
                <div class="screen-placeholder">
                    <p>Podgląd ekranu będzie dostępny w kolejnej aktualizacji.</p>
                    <p class="field__hint">Funkcja pozwoli na bieżąco obserwować, gdzie pojawią się komunikaty.</p>
                </div>
            </section>
        </div>
    <?php endif; ?>
</main>
<footer class="footer">
    <small>&copy; <?= date('Y') ?> RemoteAccesor. Wszelkie prawa zastrzeżone.</small>
</footer>
<script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
<script defer src="app.js?v=<?= urlencode((string) $scriptVersion) ?>"></script>
</body>
</html>

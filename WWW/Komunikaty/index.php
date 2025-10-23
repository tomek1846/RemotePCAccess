<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/notifications_panel.php';

$currentUser = $currentUser ?? ($_SESSION['account'] ?? null);

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$errors = [];
$infoMessage = '';
$applicationId = '';
$savedThemeName = '';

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

if ($applicationId !== '' && !$computer) {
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
$streamAvailable = $mediaZoneAllowed && $canAccessHome && !$isLockdown;
$streamToken = isset($computer['token']) ? (string) $computer['token'] : '';
$mediaEndpoint = remoteaccesor_url('API/media_stream.php');
$signalingEndpoint = remoteaccesor_url('API/webrtc_signaling.php');
$viewerQuery = $applicationId !== ''
    ? http_build_query(['application_id' => $applicationId], '', '&', PHP_QUERY_RFC3986)
    : '';
$fullViewUrl = remoteaccesor_url('Ekran/index.php');
if ($viewerQuery !== '') {
    $fullViewUrl .= '?' . $viewerQuery;
}
$isStreamEmbeddable = $applicationId !== '' && $streamAvailable;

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
        'shape' => 'rounded',
        'border_style' => 'none',
        'border_width' => 0,
        'shadow' => 'medium',
        'gradient' => [
            'type' => 'none',
            'start' => '#101b33',
            'end' => '#60a5fa',
            'angle' => 135,
        ],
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
    'monitor_counts' => [],
    'custom_theme_id' => null,
];
$formState = $formDefaults;

$pendingMessages = [];
$deliveredMessages = [];
$customThemes = notifications_load_user_themes(isset($currentUser['id']) ? (int) $currentUser['id'] : null);
$availableThemes = [
    'aurora' => 'Zorza',
    'glass' => 'Szklany panel',
    'terminal' => 'Terminal',
    'sunset' => 'Zachód słońca',
    'midnight' => 'Nocny puls',
    'mint' => 'Miętowa bryza',
    'circuit' => 'Cyber siatka',
];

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
            $themeSelection = isset($_POST['theme']) ? trim((string) $_POST['theme']) : 'aurora';
            $position = isset($_POST['position']) ? trim((string) $_POST['position']) : '';
            $layer = isset($_POST['layer']) ? trim((string) $_POST['layer']) : 'front';
            $screenTarget = isset($_POST['screen_target']) ? trim((string) $_POST['screen_target']) : 'display-1';
            $width = isset($_POST['width']) ? trim((string) $_POST['width']) : '';
            $height = isset($_POST['height']) ? trim((string) $_POST['height']) : '';
            $imageUrl = isset($_POST['image_url']) ? trim((string) $_POST['image_url']) : '';
            $imageData = null;
            $formState['image_url'] = $imageUrl;
            if ($imageUrl !== ''
                && !str_starts_with($imageUrl, 'data:')
                && !preg_match('~^[a-z][a-z0-9+\.-]*://~i', $imageUrl)) {
                $imageUrl = remoteaccesor_absolute_url($imageUrl);
                $formState['image_url'] = $imageUrl;
            }
            $messageCount = isset($_POST['message_count']) ? (int) $_POST['message_count'] : 1;
            $messageCount = max(1, min(8, $messageCount));
            if ($mode === 'windows') {
                $messageCount = 1;
            }

            $monitorCountsRaw = $_POST['monitor_counts'] ?? '';
            $monitorCounts = [];
            if (is_string($monitorCountsRaw) && $monitorCountsRaw !== '') {
                try {
                    $decodedMonitorCounts = json_decode($monitorCountsRaw, true, 512, JSON_THROW_ON_ERROR);
                } catch (Throwable) {
                    $decodedMonitorCounts = [];
                }
                if (is_array($decodedMonitorCounts)) {
                    foreach ($decodedMonitorCounts as $monitorKey => $countValue) {
                        if (!is_string($monitorKey) || $monitorKey === '') {
                            continue;
                        }
                        $countInt = (int) $countValue;
                        if ($countInt < 1) {
                            continue;
                        }
                        $monitorCounts[$monitorKey] = max(1, min(8, $countInt));
                    }
                }
            }

            $selectedMonitorId = $screenTarget !== '' ? $screenTarget : $defaultMonitorId;
            $monitorCounts = notifications_normalize_monitor_counts(
                $monitorCounts,
                $monitorLayouts,
                $selectedMonitorId,
                $mode === 'windows' ? 1 : $messageCount
            );

            if ($mode === 'windows') {
                $monitorCounts = [$selectedMonitorId => 1];
            }

            $totalMessages = array_sum($monitorCounts);
            if ($totalMessages < 1) {
                $totalMessages = 1;
            }
            $messageCount = $totalMessages;

            $customThemeId = null;
            $customTheme = notifications_parse_custom_theme($_POST, $formDefaults['custom_theme']);
            $theme = $themeSelection;

            if (str_starts_with($themeSelection, 'saved:')) {
                $themeKey = substr($themeSelection, 6);
                if ($themeKey === '' || !isset($customThemes[$themeKey])) {
                    $errors[] = 'Wybrany motyw nie jest dostępny.';
                } else {
                    $customThemeId = $themeKey;
                    $storedTheme = $customThemes[$themeKey];
                    $customTheme = [
                        'background' => $storedTheme['background'],
                        'text' => $storedTheme['text'],
                        'accent' => $storedTheme['accent'],
                        'shape' => $storedTheme['shape'],
                        'border_style' => $storedTheme['border_style'],
                        'border_width' => $storedTheme['border_width'],
                        'shadow' => $storedTheme['shadow'],
                        'gradient' => $storedTheme['gradient'] ?? [
                            'type' => 'none',
                            'start' => $storedTheme['background'],
                            'end' => $storedTheme['accent'],
                            'angle' => 135,
                        ],
                    ];
                    $theme = 'custom';
                }
            } elseif ($themeSelection === 'custom') {
                $theme = 'custom';
            } elseif (!isset($availableThemes[$themeSelection])) {
                $theme = 'aurora';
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

            $hasUploadFile = isset($_FILES['image_upload']) && (int) ($_FILES['image_upload']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if ($hasUploadFile && $imageUrl !== '') {
                $errors[] = 'Wybierz tylko jeden sposób dodania obrazu: adres URL lub plik z dysku.';
            }

            try {
                if ($hasUploadFile && $errors === []) {
                    $uploadResult = notifications_store_uploaded_image(isset($currentUser['id']) ? (int) $currentUser['id'] : null, $_FILES['image_upload'] ?? []);
                    if ($uploadResult) {
                        $imageUrl = $uploadResult['url'] ?? '';
                        $imageData = $uploadResult['data_uri'] ?? null;
                    }
                }
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }

            if ($imageUrl !== '' && !$hasUploadFile && $errors === []) {
                try {
                    $fetchedImage = notifications_fetch_remote_image($imageUrl);
                    if ($fetchedImage && isset($fetchedImage['data_uri'])) {
                        $imageData = $fetchedImage['data_uri'];
                    }
                } catch (Throwable $e) {
                    $errors[] = 'Nie udało się pobrać obrazu z adresu URL: ' . $e->getMessage();
                }
            }

            $buttonsPayload = [];
            $buttonsRawJson = $_POST['buttons_payload'] ?? '';
            if (is_string($buttonsRawJson) && $buttonsRawJson !== '') {
                try {
                    $decodedButtons = json_decode($buttonsRawJson, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decodedButtons)) {
                        $rawButtons = $decodedButtons;
                    } else {
                        $rawButtons = [];
                    }
                } catch (Throwable) {
                    $rawButtons = [];
                }
            } else {
                $rawButtons = $_POST['buttons'] ?? [];
            }

            if (is_array($rawButtons)) {
                foreach ($rawButtons as $buttonRow) {
                    if (!is_array($buttonRow)) {
                        continue;
                    }
                    $label = isset($buttonRow['label']) ? trim((string) $buttonRow['label']) : '';
                    if ($label === '') {
                        continue;
                    }

                    $styleName = isset($buttonRow['style']) ? trim((string) $buttonRow['style']) : 'primary';
                    $style = in_array($styleName, ['primary', 'ghost', 'danger', 'info'], true) ? $styleName : 'primary';

                    $action = isset($buttonRow['action']) ? trim((string) $buttonRow['action']) : ($buttonRow['behavior'] ?? 'link');
                    $action = strtolower((string) $action);
                    $allowedActions = ['link', 'noop', 'dismiss', 'cmd', 'shutdown'];
                    if (!in_array($action, $allowedActions, true)) {
                        $action = 'link';
                    }

                    $buttonPayload = [
                        'label' => $label,
                        'style' => $style,
                        'action' => $action,
                    ];

                    if ($action === 'link') {
                        $href = isset($buttonRow['href']) ? trim((string) $buttonRow['href']) : '';
                        if ($href !== '' && !preg_match('~^https?://~i', $href)) {
                            $href = 'https://' . $href;
                        }
                        if ($href !== '' && !filter_var($href, FILTER_VALIDATE_URL)) {
                            $errors[] = 'Adres URL dla przycisku "' . htmlspecialchars($label) . '" jest nieprawidłowy.';
                        } elseif ($href !== '') {
                            $buttonPayload['href'] = $href;
                        }
                    } elseif ($action === 'cmd') {
                        $command = isset($buttonRow['command']) ? trim((string) $buttonRow['command']) : '';
                        if ($command === '') {
                            $errors[] = 'Polecenie CMD nie może być puste.';
                        } else {
                            $buttonPayload['command'] = $command;
                        }
                    }

                    $buttonsPayload[] = $buttonPayload;
                }
            }

            if ($mode === 'windows') {
                $buttonsPayload = [];
            }

            $formState = [
                'mode' => $mode,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'closable' => $closable,
                'theme' => $themeSelection,
                'position' => $position,
                'layer' => $layer,
                'screen_target' => $screenTarget,
                'width' => $width,
                'height' => $height,
                'image_url' => $imageUrl,
                'buttons' => $buttonsPayload,
                'message_count' => $messageCount,
                'custom_theme' => $customTheme,
                'placement_config' => $placementConfig,
                'monitor_counts' => $monitorCounts,
                'custom_theme_id' => $customThemeId,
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

            if ($mode === 'custom') {
                foreach ($monitorCounts as $monitorId => $count) {
                    if ($count < 1) {
                        continue;
                    }
                    $monitorPlacements = isset($placementConfig[$monitorId]) && is_array($placementConfig[$monitorId])
                        ? $placementConfig[$monitorId]
                        : [];
                    $definedCount = 0;
                    for ($i = 1; $i <= $count; $i++) {
                        if (isset($monitorPlacements[(string) $i]) || isset($monitorPlacements[$i])) {
                            $definedCount++;
                        }
                    }
                    if ($count > 1 && $definedCount < $count) {
                        $monitorLabel = $monitorLayouts[$monitorId]['label'] ?? $monitorId;
                        $errors[] = 'Ustal pozycje dla wszystkich komunikatów na monitorze ' . $monitorLabel . '.';
                        break;
                    }
                }
            }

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
                        'image_data' => $imageData,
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
                            'monitor_message_counts' => $monitorCounts,
                            'theme_source' => $customThemeId ? 'saved' : ($theme === 'custom' ? 'manual' : 'preset'),
                            'custom_theme_id' => $customThemeId,
                            'custom_theme_name' => $customThemeId && isset($customThemes[$customThemeId]) ? $customThemes[$customThemeId]['name'] : null,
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
        } elseif ($action === 'save_theme') {
            $mode = isset($_POST['notification_mode']) ? trim((string) $_POST['notification_mode']) : 'custom';
            if (!in_array($mode, ['windows', 'custom'], true)) {
                $mode = 'custom';
            }

            $themeSelection = isset($_POST['theme']) ? trim((string) $_POST['theme']) : 'custom';
            if ($themeSelection !== 'custom' && !str_starts_with($themeSelection, 'saved:')) {
                $errors[] = 'Najpierw wybierz motyw customowy, aby go zapisać.';
            }

            $savedThemeName = isset($_POST['saved_theme_name']) ? trim((string) $_POST['saved_theme_name']) : '';
            if ($savedThemeName === '') {
                $errors[] = 'Podaj nazwę zapisywanego motywu.';
            }

            $customTheme = notifications_parse_custom_theme($_POST, $formDefaults['custom_theme']);

            if (!$errors) {
                if (!isset($currentUser['id'])) {
                    $errors[] = 'Motywy można zapisywać po zalogowaniu.';
                } else {
                    try {
                        notifications_save_user_theme((int) $currentUser['id'], $savedThemeName, $customTheme);
                        $_SESSION['flash'] = '🎨 Zapisano motyw "' . $savedThemeName . '".';
                        $_SESSION['csrf'] = bin2hex(random_bytes(32));
                        header('Location: ' . $_SERVER['PHP_SELF'] . '?application_id=' . urlencode($applicationId));
                        exit;
                    } catch (Throwable $e) {
                        $errors[] = 'Nie udało się zapisać motywu: ' . $e->getMessage();
                    }
                }
            }

            $formState = $formDefaults;
            $formState['mode'] = $mode;
            $formState['theme'] = $themeSelection;
            $formState['custom_theme'] = $customTheme;
        } elseif ($action === 'send_close_command' && $pdo && $agentId) {
            $messageId = isset($_POST['message_id']) ? (int) $_POST['message_id'] : 0;
            $controlKey = isset($_POST['control_key']) ? trim((string) $_POST['control_key']) : '';
            if ($messageId <= 0 && $controlKey === '') {
                $errors[] = 'Brakuje danych do zamknięcia komunikatu.';
            }

            if (!$errors) {
                try {
                    $closePayload = [];
                    if ($messageId > 0) {
                        $closePayload['id'] = $messageId;
                    } elseif ($controlKey !== '') {
                        $closePayload['id'] = $controlKey;
                    }

                    queue_remote_action(
                        $pdo,
                        $applicationId,
                        'CLOSE_NOTIFICATION',
                        $closePayload,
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
        } elseif ($action === 'delete_history' && $pdo && $agentId) {
            $messageId = isset($_POST['message_id']) ? (int) $_POST['message_id'] : 0;
            if ($messageId <= 0) {
                $errors[] = 'Nieprawidłowy identyfikator komunikatu.';
            }

            if (!$errors) {
                try {
                    $delete = $pdo->prepare('DELETE FROM agent_messages WHERE id = :id AND agent_id = :agent_id AND delivered_at IS NOT NULL');
                    $delete->execute([
                        ':id' => $messageId,
                        ':agent_id' => $agentId,
                    ]);
                    $_SESSION['flash'] = '🗑️ Usunięto komunikat #' . $messageId . ' z historii.';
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

    $historyStmt = $pdo->prepare('SELECT id, message_type, title, body, closable, created_at, delivered_at FROM agent_messages WHERE agent_id = :agent_id AND delivered_at IS NOT NULL ORDER BY delivered_at DESC, id DESC LIMIT 5');
    $historyStmt->execute([':agent_id' => $agentId]);
    $deliveredMessages = $historyStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

if (!isset($monitorLayouts[$formState['screen_target'] ?? ''])) {
    $formState['screen_target'] = $defaultMonitorId;
}

$rawMonitorCounts = $formState['monitor_counts'];
if (!is_array($rawMonitorCounts)) {
    $rawMonitorCounts = [];
}

$normalizedMonitorCounts = notifications_normalize_monitor_counts(
    $rawMonitorCounts,
    $monitorLayouts,
    $formState['screen_target'],
    (int) ($formState['message_count'] ?? 1)
);

$formState['monitor_counts'] = $normalizedMonitorCounts;
$formState['message_count'] = max(1, array_sum($normalizedMonitorCounts));

$rawPlacement = $formState['placement_config'];
if (!is_array($rawPlacement)) {
    $rawPlacement = [];
}

$sanitizedPlacement = [];
foreach ($normalizedMonitorCounts as $monitorId => $count) {
    $layout = $monitorLayouts[$monitorId];
    $messages = isset($rawPlacement[$monitorId]) && is_array($rawPlacement[$monitorId]) ? $rawPlacement[$monitorId] : [];
    $sanitizedPlacement[$monitorId] = [];
    foreach ($messages as $messageKey => $coords) {
        $key = (string) $messageKey;
        if (!ctype_digit($key) || (int) $key < 1 || (int) $key > $count) {
            continue;
        }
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
        $sanitizedPlacement[$monitorId][$key] = ['row' => $row, 'col' => $col];
    }

    if ($count === 1 && !isset($sanitizedPlacement[$monitorId]['1'])) {
        $sanitizedPlacement[$monitorId]['1'] = [
            'row' => $layout['center']['row'],
            'col' => $layout['center']['col'],
        ];
    }
}

if (!$sanitizedPlacement) {
    $sanitizedPlacement = [
        $formState['screen_target'] => [
            '1' => [
                'row' => $monitorLayouts[$formState['screen_target']]['center']['row'],
                'col' => $monitorLayouts[$formState['screen_target']]['center']['col'],
            ],
        ],
    ];
    $formState['monitor_counts'] = [$formState['screen_target'] => 1];
    $formState['message_count'] = 1;
}

$formState['placement_config'] = $sanitizedPlacement;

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

$monitorCountsJson = '{}';
try {
    $monitorCountsJson = json_encode($formState['monitor_counts'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    $monitorCountsJson = '{}';
}

$placementConfigJson = '[]';
try {
    $placementConfigJson = json_encode($formState['placement_config'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    $placementConfigJson = '[]';
}

$statusSummary = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];
$customDisplayName = trim((string) ($computer['custom_display_name'] ?? ''));
$baseComputerName = trim((string) ($computer['computer_name'] ?? ''));
if ($baseComputerName === '') {
    $baseComputerName = trim((string) ($computer['hostname'] ?? ''));
}
if ($baseComputerName === '') {
    $baseComputerName = 'Komputer';
}
$hasCustomName = $customDisplayName !== '';
$displayName = $hasCustomName ? $customDisplayName . ' (' . $baseComputerName . ')' : $baseComputerName;
$systemNameLine = $hasCustomName ? $baseComputerName : '';
$topbarPrimaryLine = $displayName;
$statusState = strtolower((string) ($statusSummary['state'] ?? 'unknown'));
$allowedStatusStates = ['online', 'offline', 'unknown', 'suspended', 'lockdown'];
if (!in_array($statusState, $allowedStatusStates, true)) {
    $statusState = 'unknown';
}
$viewerStatusState = in_array($statusState, ['online', 'offline'], true) ? $statusState : 'unknown';
$isStreamOffline = $viewerStatusState !== 'online';
$statusLabel = $statusSummary['label'] ?? 'Brak danych';
$heartbeat = $statusSummary['last_heartbeat'] ?? null;
$lastHeartbeat = $heartbeat instanceof DateTimeImmutable ? format_datetime($heartbeat, $computer['timezone'] ?? null) : null;

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$localStylesVersion = @filemtime(__DIR__ . '/styles.css') ?: time();
$screenStylesVersion = @filemtime(__DIR__ . '/../Ekran/styles.css') ?: time();
$basePath = remoteaccesor_base_path();
$backUrl = remoteaccesor_url('computer.php') . '?application_id=' . urlencode($applicationId);
$scriptVersion = @filemtime(__DIR__ . '/app.js') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$screenScriptsVersion = @filemtime(__DIR__ . '/../Ekran/viewer.js') ?: time();
$now = new DateTimeImmutable('now');
$logoUrl = remoteaccesor_asset('img/logo.png');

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

$monitorLabelsById = [];
foreach ($monitorLayouts as $layout) {
    if (isset($layout['id'], $layout['label'])) {
        $monitorLabelsById[$layout['id']] = (string) $layout['label'];
    }
}
$firstMonitorId = array_key_first($monitorLayouts);
$defaultMonitorLabel = $firstMonitorId !== null && isset($monitorLayouts[$firstMonitorId]['label'])
    ? (string) $monitorLayouts[$firstMonitorId]['label']
    : 'Monitor 1';
$activeMonitorLabel = $monitorLabelsById[$formState['screen_target']] ?? $defaultMonitorLabel;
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
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_url('Ekran/styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $screenStylesVersion) ?>">
</head>
<body
    class="layout layout--notifications"
    data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>"
    data-stream-available="<?= $isStreamEmbeddable ? 'true' : 'false' ?>"
>
<?php remoteaccesor_render_block_notice(); ?>
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image" aria-hidden="true">
            <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES) ?>" alt="RemoteAccesor" loading="lazy">
        </div>
        <div>
            <h1><?= htmlspecialchars($topbarPrimaryLine) ?></h1>
            <p class="topbar__alias">ID: <?= htmlspecialchars($applicationId) ?></p>
            <p class="topbar__alias<?= $hasCustomName && $systemNameLine !== '' ? '' : ' is-hidden' ?>" data-system-name>
                <?= $hasCustomName && $systemNameLine !== '' ? 'Nazwa systemowa: ' . htmlspecialchars($systemNameLine) : '' ?>
            </p>
        </div>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Godzina i Data: <strong data-live-clock><?= htmlspecialchars($now->format('d.m.Y H:i:s')) ?></strong></span>
    </div>
    <nav class="topbar__actions" aria-label="Nawigacja panelu">
        <span class="status-chip status-chip--<?= htmlspecialchars($statusState) ?>" data-status-chip><?= htmlspecialchars($statusLabel) ?></span>
        <a class="btn btn--ghost" href="<?= htmlspecialchars($backUrl, ENT_QUOTES) ?>">&larr; Powrót do komputera</a>
    </nav>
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
        <form method="post" enctype="multipart/form-data" class="notification-form" data-message-form>
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
            <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
            <input type="hidden" name="form_action" value="create_message">
            <input type="hidden" name="position" value="<?= htmlspecialchars((string) $formState['position']) ?>" data-position-input>
            <input type="hidden" name="screen_target" value="<?= htmlspecialchars((string) $formState['screen_target']) ?>" data-screen-input>
            <input type="hidden" name="placement_config" value='<?= htmlspecialchars($placementConfigJson, ENT_QUOTES) ?>' data-placement-input>
            <input type="hidden" name="monitor_counts" value='<?= htmlspecialchars($monitorCountsJson, ENT_QUOTES) ?>' data-monitor-counts-input>
            <input type="hidden" name="buttons_payload" value='<?= htmlspecialchars(json_encode($formState['buttons'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>' data-buttons-input>
            <input type="hidden" name="saved_theme_name" value="" data-saved-theme>
            <div class="notifications-hub__grid notifications-hub__grid--main">
                <section class="panel panel--location" data-location-panel data-panel-id="location">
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
                        <div class="location__count field field--counter" data-custom-only>
                            <label for="message-count">
                                Ilość komunikatów
                                <span class="field__badge" data-monitor-hint><?= htmlspecialchars($activeMonitorLabel) ?></span>
                            </label>
                            <div class="counter-input">
                                <input type="number" id="message-count" name="message_count" min="0" max="8" step="1" value="<?= (int) $formState['message_count'] ?>" data-message-count>
                                <div class="counter-input__buttons" aria-hidden="true">
                                    <button type="button" data-counter-down aria-label="Zmniejsz liczbę komunikatów"><span aria-hidden="true">−</span></button>
                                    <button type="button" data-counter-up aria-label="Zwiększ liczbę komunikatów"><span aria-hidden="true">+</span></button>
                                </div>
                            </div>
                            <p class="field__hint">Dla dodatkowych monitorów możesz ustawić 0, aby nie wyświetlać na nich komunikatów. W trybie Klasyczne Windows komunikat pojawi się zawsze na głównym ekranie.</p>
                        </div>
                        <div class="location__canvas">
                            <div class="monitor-map" data-monitor-canvas aria-live="polite"></div>
                        </div>
                        <p class="location__legend">Siatka dopasowuje się do rozdzielczości monitora. Środkowa kratka oznacza centrum ekranu.</p>
                    </div>
                </section>
                <section class="panel panel--config" data-panel-id="config">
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
                                <select id="theme" name="theme" data-theme-select>
                                    <?php foreach ($availableThemes as $themeKey => $themeLabel): ?>
                                        <option value="<?= htmlspecialchars($themeKey) ?>" <?= $formState['theme'] === $themeKey ? 'selected' : '' ?>><?= htmlspecialchars($themeLabel) ?></option>
                                    <?php endforeach; ?>
                                    <optgroup label="Personalizacja">
                                        <option value="custom" <?= $formState['theme'] === 'custom' ? 'selected' : '' ?>>Własny motyw (ręczna edycja)</option>
                                        <?php foreach ($customThemes as $themeId => $themeConfig): ?>
                                            <?php
                                            try {
                                                $themeJson = json_encode($themeConfig, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                                            } catch (Throwable) {
                                                $themeJson = '{}';
                                            }
                                            $optionValue = 'saved:' . $themeId;
                                            ?>
                                            <option value="<?= htmlspecialchars($optionValue) ?>" <?= $formState['theme'] === $optionValue ? 'selected' : '' ?> data-theme-preset='<?= htmlspecialchars($themeJson, ENT_QUOTES) ?>'>Moje: <?= htmlspecialchars($themeConfig['name']) ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                </select>
                            </div>
                            <div class="theme-custom" data-theme-custom>
                                <div class="theme-custom__grid">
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
                                    <div class="field">
                                        <label for="custom-theme-shape">Kształt okna</label>
                                        <select id="custom-theme-shape" name="custom_theme_shape" data-theme-shape>
                                            <option value="rounded" <?= ($formState['custom_theme']['shape'] ?? 'rounded') === 'rounded' ? 'selected' : '' ?>>Zaokrąglone rogi</option>
                                            <option value="square" <?= ($formState['custom_theme']['shape'] ?? '') === 'square' ? 'selected' : '' ?>>Kwadratowe</option>
                                            <option value="pill" <?= ($formState['custom_theme']['shape'] ?? '') === 'pill' ? 'selected' : '' ?>>Pigułka</option>
                                            <option value="circle" <?= ($formState['custom_theme']['shape'] ?? '') === 'circle' ? 'selected' : '' ?>>Koło</option>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label for="custom-theme-gradient-type">Gradient tła</label>
                                        <?php $gradientType = strtolower((string) ($formState['custom_theme']['gradient']['type'] ?? 'none')); ?>
                                        <select id="custom-theme-gradient-type" name="custom_theme_gradient_type" data-theme-gradient>
                                            <option value="none" <?= $gradientType === 'none' ? 'selected' : '' ?>>Brak</option>
                                            <option value="linear" <?= $gradientType === 'linear' ? 'selected' : '' ?>>Liniowy</option>
                                            <option value="radial" <?= $gradientType === 'radial' ? 'selected' : '' ?>>Radialny</option>
                                        </select>
                                    </div>
                                    <div class="theme-custom__gradient" data-gradient-options>
                                        <div class="field">
                                            <label for="custom-theme-gradient-start">Kolor początkowy</label>
                                            <input type="color" id="custom-theme-gradient-start" name="custom_theme_gradient_start" value="<?= htmlspecialchars((string) ($formState['custom_theme']['gradient']['start'] ?? ($formState['custom_theme']['background'] ?? '#101b33'))) ?>" data-gradient-start>
                                        </div>
                                        <div class="field">
                                            <label for="custom-theme-gradient-end">Kolor końcowy</label>
                                            <input type="color" id="custom-theme-gradient-end" name="custom_theme_gradient_end" value="<?= htmlspecialchars((string) ($formState['custom_theme']['gradient']['end'] ?? ($formState['custom_theme']['accent'] ?? '#60a5fa'))) ?>" data-gradient-end>
                                        </div>
                                    </div>
                                    <?php $gradientAngle = (int) ($formState['custom_theme']['gradient']['angle'] ?? 135); ?>
                                    <div class="field field--range theme-custom__angle" data-gradient-angle-field>
                                        <label for="custom-theme-gradient-angle">Kąt <span data-gradient-angle-value><?= $gradientAngle ?>°</span></label>
                                        <div class="range-control">
                                            <input type="range" id="custom-theme-gradient-angle" name="custom_theme_gradient_angle" min="0" max="360" step="1" value="<?= $gradientAngle ?>" data-gradient-angle>
                                            <span class="range-control__info">0°–360°</span>
                                        </div>
                                    </div>
                                    <div class="field field--range">
                                        <label for="custom-theme-border-width">Obramowanie <span data-border-width-value><?= (int) ($formState['custom_theme']['border_width'] ?? 0) ?> px</span></label>
                                        <div class="range-control">
                                            <input type="range" id="custom-theme-border-width" name="custom_theme_border_width" min="0" max="8" value="<?= (int) ($formState['custom_theme']['border_width'] ?? 0) ?>" data-border-width>
                                            <select name="custom_theme_border_style" data-border-style>
                                                <option value="none" <?= ($formState['custom_theme']['border_style'] ?? 'none') === 'none' ? 'selected' : '' ?>>Brak</option>
                                                <option value="solid" <?= ($formState['custom_theme']['border_style'] ?? '') === 'solid' ? 'selected' : '' ?>>Pełne</option>
                                                <option value="dashed" <?= ($formState['custom_theme']['border_style'] ?? '') === 'dashed' ? 'selected' : '' ?>>Kreskowane</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="field">
                                        <label for="custom-theme-shadow">Cień</label>
                                        <select id="custom-theme-shadow" name="custom_theme_shadow" data-theme-shadow>
                                            <option value="none" <?= ($formState['custom_theme']['shadow'] ?? '') === 'none' ? 'selected' : '' ?>>Brak</option>
                                            <option value="soft" <?= ($formState['custom_theme']['shadow'] ?? '') === 'soft' ? 'selected' : '' ?>>Delikatny</option>
                                            <option value="medium" <?= ($formState['custom_theme']['shadow'] ?? 'medium') === 'medium' ? 'selected' : '' ?>>Średni</option>
                                            <option value="strong" <?= ($formState['custom_theme']['shadow'] ?? '') === 'strong' ? 'selected' : '' ?>>Mocny</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="theme-custom__actions">
                                    <button type="button" class="btn btn--secondary" data-save-theme>💾 Zapisz motyw</button>
                                    <p class="field__hint">Zapisane motywy będą dostępne wyłącznie dla Twojego konta.</p>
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
                            <div class="field field--file" data-custom-only>
                                <label for="image-upload">Załącz obraz z dysku</label>
                                <input type="file" id="image-upload" name="image_upload" accept="image/png,image/jpeg,image/webp,image/gif" data-image-upload>
                                <p class="field__hint">Plik zostanie zapisany na serwerze i automatycznie użyty jako grafika powiadomienia.</p>
                            </div>
                        </div>
                        <div class="field field--toggle">
                            <label class="toggle">
                                <input type="checkbox" name="closable" <?= $formState['closable'] ? 'checked' : '' ?> data-closable-toggle>
                                <span class="toggle__track" aria-hidden="true"><span class="toggle__thumb"></span></span>
                                <span class="toggle__label">Zamykalność komunikatu przez użytkownika</span>
                            </label>
                            <p class="field__hint">Po wyłączeniu komunikat można zamknąć jedynie z panelu administracyjnego.</p>
                        </div>
                        <div class="field field--buttons<?= $formState['mode'] === 'windows' ? ' is-hidden' : '' ?>" data-custom-only>
                            <div class="field__label-row">
                                <label>Konfiguracja przycisków</label>
                                <div class="field__label-actions">
                                    <button
                                        type="button"
                                        class="btn btn--secondary"
                                        data-open-button-editor
                                        <?= $formState['mode'] === 'windows' ? 'disabled aria-disabled="true"' : '' ?>
                                    >🛠️ Otwórz edytor</button>
                                </div>
                            </div>
                            <p class="field__hint">Przyciski są edytowane w osobnym oknie. Poniżej znajdziesz podsumowanie konfiguracji.</p>
                            <div class="buttons-summary" data-button-summary>
                                <?php if (!$formState['buttons']): ?>
                                    <p>Brak dodatkowych przycisków.</p>
                                <?php else: ?>
                                    <ul>
                                        <?php foreach ($formState['buttons'] as $btn): ?>
                                            <?php
                                            $actionLabel = match ($btn['action'] ?? ($btn['behavior'] ?? 'link')) {
                                                'dismiss' => 'Zamyka komunikat',
                                                'noop' => 'Bez akcji',
                                                'cmd' => 'Polecenie CMD',
                                                'shutdown' => 'Wyłącz komputer',
                                                default => 'Otwiera stronę',
                                            };
                                            ?>
                                            <li><strong><?= htmlspecialchars($btn['label'] ?? 'Przycisk') ?></strong> – <?= htmlspecialchars($actionLabel) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </section>
                <section class="panel panel--preview" data-panel-id="preview">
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
                                <div class="preview__content">
                                    <div class="preview__symbol" data-preview-symbol aria-hidden="true"></div>
                                    <div class="preview__message">
                                        <p data-preview-message>Tu zobaczysz treść komunikatu.</p>
                                    </div>
                                </div>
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
            <section class="panel panel--queue" data-panel-id="queue">
                <header class="panel__header">
                    <h2>Wyświetlane komunikaty</h2>
                    <p>Podgląd wiadomości oczekujących na dostarczenie wraz z możliwością zdalnego zamknięcia.</p>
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
                                    $action = $btn['action'] ?? ($btn['behavior'] ?? 'link');
                                    $style = $btn['style'] ?? 'primary';
                                    if (!in_array($style, ['primary', 'ghost', 'danger', 'info'], true)) {
                                        $style = 'primary';
                                    }
                                    $buttons[] = [
                                        'label' => $btn['label'] ?? 'Przycisk',
                                        'action' => $action,
                                        'href' => $btn['href'] ?? null,
                                        'command' => $btn['command'] ?? null,
                                        'style' => $style,
                                    ];
                                }
                            }
                            $appearance = $payload['appearance'] ?? [];
                            $layerLabel = ($appearance['layer'] ?? 'front') === 'front' ? 'Nad aplikacjami' : 'Standardowa warstwa';
                            $screenLabel = $appearance['screen'] ?? 'auto';
                            $widthLabel = $appearance['width'] ?? null;
                            $heightLabel = $appearance['height'] ?? null;
                            ?>
                            <li class="queue__item queue__item--pending">
                                <header class="queue__header">
                                    <div>
                                        <span class="queue__id">#<?= (int) $row['id'] ?></span>
                                        <strong><?= htmlspecialchars($row['title'] ?? 'Bez tytułu') ?></strong>
                                        <span class="queue__type queue__type--<?= htmlspecialchars(strtolower((string) $row['message_type'])) ?>"><?= htmlspecialchars($row['message_type']) ?></span>
                                    </div>
                                    <div class="queue__header-meta">
                                        <span class="queue__status queue__status--pending">Oczekuje na wyświetlenie</span>
                                        <time datetime="<?= htmlspecialchars((string) $row['created_at']) ?>"><?= htmlspecialchars((string) $row['created_at']) ?></time>
                                    </div>
                                </header>
                                <div class="queue__body">
                                    <p><?= nl2br(htmlspecialchars((string) $messageText)) ?></p>
                                    <dl class="queue__details">
                                        <div><dt>Warstwa</dt><dd><?= htmlspecialchars($layerLabel) ?></dd></div>
                                        <div><dt>Ekran</dt><dd><?= htmlspecialchars((string) $screenLabel) ?></dd></div>
                                        <div><dt>Rozmiar</dt><dd><?= htmlspecialchars($widthLabel ? $widthLabel . '×' . ($heightLabel ?: 'auto') : ($heightLabel ? 'auto×' . $heightLabel : 'auto')) ?></dd></div>
                                        <div><dt>Zamykalny</dt><dd><?= ((int) $row['closable']) ? 'Tak' : 'Nie' ?></dd></div>
                                        <?php if (!empty($payload['meta']['message_count'])): ?>
                                            <div><dt>Liczba komunikatów</dt><dd><?= (int) $payload['meta']['message_count'] ?></dd></div>
                                        <?php endif; ?>
                                        <?php if (!empty($payload['image'])): ?>
                                            <div><dt>Obraz</dt><dd><?= htmlspecialchars((string) $payload['image']) ?></dd></div>
                                        <?php endif; ?>
                                    </dl>
                                    <?php if ($buttons): ?>
                                        <div class="queue__buttons">
                                            <?php foreach ($buttons as $btn): ?>
                                                <?php
                                                $actionLabel = match ($btn['action'] ?? 'link') {
                                                    'dismiss' => 'zamyka powiadomienie',
                                                    'noop' => 'bez akcji',
                                                    'cmd' => 'polecenie: ' . ($btn['command'] ?? ''),
                                                    'shutdown' => 'wyłącza komputer',
                                                    default => !empty($btn['href']) ? 'link: ' . $btn['href'] : 'otwiera stronę',
                                                };
                                                ?>
                                                <span class="queue__button">
                                                    <?= htmlspecialchars($btn['label']) ?>
                                                    <small>(<?= htmlspecialchars($actionLabel) ?>)</small>
                                                </span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <footer class="queue__footer">
                                    <form method="post">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                                        <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                        <input type="hidden" name="form_action" value="send_close_command">
                                        <input type="hidden" name="message_id" value="<?= (int) $row['id'] ?>">
                                        <?php if ($manualKey): ?>
                                            <input type="hidden" name="control_key" value="<?= htmlspecialchars($manualKey) ?>">
                                        <?php endif; ?>
                                        <button type="submit" class="btn btn--ghost">📡 Zamknij zdalnie</button>
                                    </form>
                                </footer>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <div class="panel__resize-handle" data-resize-handle aria-hidden="true"></div>
            </section>
            <section class="panel panel--history" data-resizable data-panel-id="history">
                <header class="panel__header">
                    <h2>Historia wyświetleń</h2>
                    <p>Lista pięciu ostatnich komunikatów dostarczonych do użytkownika z możliwością usunięcia z archiwum.</p>
                </header>
                <?php if (!$deliveredMessages): ?>
                    <p class="empty-state">Brak wyświetlonych komunikatów.</p>
                <?php else: ?>
                    <ul class="queue queue--history" data-history-list>
                        <?php foreach ($deliveredMessages as $row): ?>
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
                            $buttons = [];
                            if (isset($payload['buttons']) && is_array($payload['buttons'])) {
                                foreach ($payload['buttons'] as $btn) {
                                    if (!is_array($btn)) {
                                        continue;
                                    }
                                    $action = $btn['action'] ?? ($btn['behavior'] ?? 'link');
                                    $style = $btn['style'] ?? 'primary';
                                    if (!in_array($style, ['primary', 'ghost', 'danger', 'info'], true)) {
                                        $style = 'primary';
                                    }
                                    $buttons[] = [
                                        'label' => $btn['label'] ?? 'Przycisk',
                                        'action' => $action,
                                        'href' => $btn['href'] ?? null,
                                        'command' => $btn['command'] ?? null,
                                        'style' => $style,
                                    ];
                                }
                            }
                            $appearance = isset($payload['appearance']) && is_array($payload['appearance']) ? $payload['appearance'] : [];
                            $behavior = isset($payload['behavior']) && is_array($payload['behavior']) ? $payload['behavior'] : [];
                            $meta = isset($payload['meta']) && is_array($payload['meta']) ? $payload['meta'] : [];
                            $layerValue = isset($appearance['layer']) ? (string) $appearance['layer'] : 'front';
                            $layerLabel = $layerValue === 'front' ? 'Nad aplikacjami' : 'Standardowa warstwa';
                            $screenValue = isset($appearance['screen']) ? (string) $appearance['screen'] : 'auto';
                            $screenLabel = $screenValue;
                            $monitorCounts = [];
                            if (isset($meta['monitor_message_counts']) && is_array($meta['monitor_message_counts'])) {
                                foreach ($meta['monitor_message_counts'] as $monitorId => $count) {
                                    $monitorKey = (string) $monitorId;
                                    $monitorCounts[$monitorKey] = max(0, (int) $count);
                                }
                            }
                            $gridLayout = [];
                            if (isset($appearance['grid_layout']) && is_array($appearance['grid_layout'])) {
                                foreach ($appearance['grid_layout'] as $monitorId => $entries) {
                                    if (!is_array($entries)) {
                                        continue;
                                    }
                                    $monitorKey = (string) $monitorId;
                                    $monitorLayout = [];
                                    foreach ($entries as $messageIndex => $entry) {
                                        if (!is_array($entry)) {
                                            continue;
                                        }
                                        $rowValue = isset($entry['row']) ? (int) $entry['row'] : null;
                                        $colValue = isset($entry['col']) ? (int) $entry['col'] : null;
                                        if ($rowValue === null || $colValue === null) {
                                            continue;
                                        }
                                        $monitorLayout[(string) $messageIndex] = [
                                            'row' => $rowValue,
                                            'col' => $colValue,
                                        ];
                                    }
                                    if ($monitorLayout) {
                                        $gridLayout[$monitorKey] = $monitorLayout;
                                    }
                                }
                            }
                            $messageCountMeta = isset($meta['message_count']) ? (int) $meta['message_count'] : 0;
                            $messageCountValue = $messageCountMeta > 0 ? $messageCountMeta : array_sum($monitorCounts);
                            if ($messageCountValue <= 0) {
                                $messageCountValue = 1;
                            }
                            $modeValue = isset($payload['mode']) ? strtolower((string) $payload['mode']) : 'custom';
                            $modeValue = $modeValue === 'windows' ? 'windows' : 'custom';
                            $themeValue = isset($appearance['theme']) ? (string) $appearance['theme'] : 'aurora';
                            $widthValue = isset($appearance['width']) && $appearance['width'] !== null ? (int) $appearance['width'] : null;
                            $heightValue = isset($appearance['height']) && $appearance['height'] !== null ? (int) $appearance['height'] : null;
                            $imageValue = isset($payload['image']) && is_string($payload['image']) && $payload['image'] !== ''
                                ? (string) $payload['image']
                                : null;
                            $customTheme = isset($appearance['custom_theme']) && is_array($appearance['custom_theme'])
                                ? $appearance['custom_theme']
                                : null;
                            $customThemeId = isset($meta['custom_theme_id']) && $meta['custom_theme_id'] !== ''
                                ? (string) $meta['custom_theme_id']
                                : null;
                            $closableFlag = isset($behavior['closable']) ? (bool) $behavior['closable'] : (bool) ($row['closable'] ?? false);
                            $templateData = [
                                'mode' => $modeValue,
                                'type' => (string) ($row['message_type'] ?? 'INFO'),
                                'title' => (string) ($row['title'] ?? ''),
                                'message' => (string) $messageText,
                                'closable' => $closableFlag,
                                'theme' => $themeValue,
                                'layer' => $layerValue,
                                'screen' => $screenValue,
                                'width' => $widthValue,
                                'height' => $heightValue,
                                'image' => $imageValue,
                                'image_data' => null,
                                'buttons' => $buttons,
                                'placements' => $gridLayout,
                                'monitor_counts' => $monitorCounts,
                                'message_count' => $messageCountValue,
                                'custom_theme' => $customTheme,
                                'custom_theme_id' => $customThemeId,
                            ];
                            $historyTemplateJson = '{}';
                            try {
                                $historyTemplateJson = json_encode($templateData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                            } catch (Throwable) {
                                $historyTemplateJson = '{}';
                            }
                            $deliveredAt = $row['delivered_at'] ?? null;
                            $deliveredTime = $deliveredAt ? format_datetime(parse_datetime((string) $deliveredAt), $computer['timezone'] ?? null) : null;
                            ?>
                            <li class="queue__item queue__item--history">
                                <header class="queue__header">
                                    <div>
                                        <span class="queue__id">#<?= (int) $row['id'] ?></span>
                                        <strong><?= htmlspecialchars($row['title'] ?? 'Bez tytułu') ?></strong>
                                        <span class="queue__type queue__type--<?= htmlspecialchars(strtolower((string) $row['message_type'])) ?>"><?= htmlspecialchars($row['message_type']) ?></span>
                                    </div>
                                    <div class="queue__header-meta">
                                        <span class="queue__status queue__status--delivered">Wyświetlono</span>
                                        <?php if ($deliveredTime): ?>
                                            <time datetime="<?= htmlspecialchars((string) $deliveredAt) ?>"><?= htmlspecialchars($deliveredTime) ?></time>
                                        <?php endif; ?>
                                    </div>
                                </header>
                                <div class="queue__body">
                                    <p><?= nl2br(htmlspecialchars((string) $messageText)) ?></p>
                                    <dl class="queue__details">
                                        <div><dt>Warstwa</dt><dd><?= htmlspecialchars($layerLabel) ?></dd></div>
                                        <div><dt>Ekran</dt><dd><?= htmlspecialchars((string) $screenLabel) ?></dd></div>
                                    </dl>
                                    <?php if ($buttons): ?>
                                        <div class="queue__buttons">
                                            <?php foreach ($buttons as $btn): ?>
                                                <?php
                                                $actionLabel = match ($btn['action'] ?? 'link') {
                                                    'dismiss' => 'zamyka powiadomienie',
                                                    'noop' => 'bez akcji',
                                                    'cmd' => 'polecenie: ' . ($btn['command'] ?? ''),
                                                    'shutdown' => 'wyłącza komputer',
                                                    default => !empty($btn['href']) ? 'link: ' . $btn['href'] : 'otwiera stronę',
                                                };
                                                ?>
                                                <span class="queue__button">
                                                    <?= htmlspecialchars($btn['label']) ?>
                                                    <small>(<?= htmlspecialchars($actionLabel) ?>)</small>
                                                </span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <footer class="queue__footer">
                                    <button
                                        type="button"
                                        class="btn btn--secondary"
                                        data-history-load="<?= htmlspecialchars($historyTemplateJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                                    >🔁 Wczytaj dane komunikatu</button>
                                    <form method="post">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                                        <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                        <input type="hidden" name="form_action" value="delete_history">
                                        <input type="hidden" name="message_id" value="<?= (int) $row['id'] ?>">
                                        <button type="submit" class="btn btn--ghost">🗑️ Usuń z historii</button>
                                    </form>
                                </footer>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <div class="panel__resize-handle" data-resize-handle aria-hidden="true"></div>
            </section>
            <section class="panel panel--screen" data-resizable data-panel-id="screen">
                <header class="panel__header panel__header--with-action">
                    <div>
                        <h2>Podgląd ekranu</h2>
                        <p>Obserwuj aktualny widok monitora, aby precyzyjnie ustawić komunikaty.</p>
                    </div>
                    <div class="panel__header-actions">
                        <a
                            class="btn btn--ghost"
                            href="<?= htmlspecialchars($fullViewUrl, ENT_QUOTES) ?>"
                            target="_blank"
                            rel="noopener"
                        >
                            🔍 Otwórz w nowej karcie
                        </a>
                    </div>
                </header>
                <?php if (!$streamAvailable): ?>
                    <div class="screen-placeholder">
                        <p>Strumień ekranu nie jest dostępny dla tego komputera.</p>
                        <p class="field__hint">Administrator wyłączył strefę multimediów lub komputer znajduje się w blokadzie.</p>
                    </div>
                <?php else: ?>
                    <div class="screen-preview">
                        <div class="screen-preview__viewer screen-viewer screen-viewer--embed">
                            <div
                                class="screen-viewer__content"
                                data-stream-container
                                data-stream-status="<?= htmlspecialchars($viewerStatusState, ENT_QUOTES) ?>"
                                data-stream-base="<?= htmlspecialchars($mediaEndpoint, ENT_QUOTES) ?>"
                                data-stream-signaling="<?= htmlspecialchars($signalingEndpoint, ENT_QUOTES) ?>"
                                data-stream-application="<?= htmlspecialchars($applicationId, ENT_QUOTES) ?>"
                                data-stream-full-url="<?= htmlspecialchars($fullViewUrl, ENT_QUOTES) ?>"
                                <?php if ($streamToken !== ''): ?>data-stream-token="<?= htmlspecialchars($streamToken, ENT_QUOTES) ?>"<?php endif; ?>
                            >
                                <section class="screen-viewer__player" data-stream-player>
                                    <div class="screen-viewer__status is-hidden" data-stream-status-message></div>
                                    <div class="screen-viewer__controls" data-stream-controls>
                                        <label class="screen-viewer__control">
                                            Monitor
                                            <select class="screen-viewer__select" data-stream-monitor aria-label="Wybierz monitor"></select>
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
                                            class="screen-viewer__fallback is-hidden"
                                            data-stream-fallback
                                            alt="Podgląd ekranu"
                                            decoding="async"
                                        />
                                    </div>
                                    <div class="screen-viewer__hint" data-stream-hint>
                                        <?php if ($isStreamOffline): ?>
                                            Komputer jest offline. Transmisja zostanie wznowiona automatycznie po ponownym połączeniu.
                                        <?php else: ?>
                                            Transmisja w jakości Full HD 60 FPS z automatyczną akceleracją GPU.
                                        <?php endif; ?>
                                    </div>
                                    <div class="screen-viewer__overlay is-hidden" data-stream-overlay role="status" aria-live="polite">
                                        <div class="stream-error" data-error-card>
                                            <div class="stream-error__icon" aria-hidden="true">
                                                <svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" focusable="false" aria-hidden="true">
                                                    <rect x="8" y="12" width="48" height="32" rx="4" ry="4"></rect>
                                                    <line x1="24" y1="52" x2="40" y2="52"></line>
                                                    <line x1="32" y1="44" x2="32" y2="52"></line>
                                                    <line x1="14" y1="18" x2="50" y2="38"></line>
                                                </svg>
                                            </div>
                                            <h2 class="stream-error__title" data-error-title>Brak podglądu</h2>
                                            <p class="stream-error__description" data-error-description>Trwa przygotowywanie informacji o stanie ekranu.</p>
                                            <a
                                                class="stream-error__action"
                                                data-error-action
                                                href="<?= htmlspecialchars($fullViewUrl, ENT_QUOTES) ?>"
                                                target="_blank"
                                                rel="noopener"
                                            >
                                                Otwórz pełny podgląd
                                            </a>
                                        </div>
                                    </div>
                                </section>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="panel__resize-handle" data-resize-handle aria-hidden="true"></div>
            </section>
        </div>
        <div class="modal" data-button-editor hidden>
            <div class="modal__backdrop" data-close-button-editor></div>
            <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="button-editor-title">
                <header class="modal__header">
                    <h2 id="button-editor-title">Edytor przycisków</h2>
                    <button type="button" class="modal__close" data-close-button-editor aria-label="Zamknij edytor">×</button>
                </header>
                <div class="modal__body">
                    <p class="modal__hint">Dodaj przyciski, aby wykonać polecenia, otworzyć stronę lub zamknąć komunikat. Zmiany zostaną zapisane po potwierdzeniu.</p>
                    <div class="button-editor" data-button-editor-list></div>
                    <template id="button-editor-template">
                        <div class="button-editor__row" data-editor-row>
                            <div class="button-editor__grid">
                                <label>Tekst przycisku
                                    <input type="text" data-editor-label placeholder="Nazwa przycisku">
                                </label>
                                <label>Wygląd
                                    <select data-editor-style>
                                        <option value="primary">Akcent</option>
                                        <option value="ghost">Subtelny</option>
                                        <option value="danger">Ostrzegawczy</option>
                                        <option value="info">Informacyjny</option>
                                    </select>
                                </label>
                                <label>Działanie
                                    <select data-editor-action>
                                        <option value="link">Otwórz stronę</option>
                                        <option value="dismiss">Zamknij komunikat</option>
                                        <option value="noop">Brak akcji</option>
                                        <option value="cmd">Polecenie CMD</option>
                                        <option value="shutdown">Wyłącz komputer</option>
                                    </select>
                                </label>
                                <label data-editor-url-field>Adres URL
                                    <input type="url" data-editor-url placeholder="https://...">
                                </label>
                                <label data-editor-command-field hidden>Polecenie
                                    <input type="text" data-editor-command placeholder="shutdown /s /t 0">
                                </label>
                            </div>
                            <div class="button-editor__actions">
                                <button type="button" class="btn btn--ghost" data-remove-editor-button>Usuń</button>
                            </div>
                        </div>
                    </template>
                    <div class="modal__actions">
                        <button type="button" class="btn btn--ghost" data-add-editor-button>➕ Dodaj przycisk</button>
                    </div>
                </div>
                <footer class="modal__footer">
                    <button type="button" class="btn btn--ghost" data-close-button-editor>Anuluj</button>
                    <button type="button" class="btn btn--primary" data-apply-button-editor>Zapisz konfigurację</button>
                </footer>
            </div>
        </div>
    <?php endif; ?>
</main>
<footer class="footer">
    <small>&copy; <?= date('Y') ?> RemoteAccesor. Wszelkie prawa zastrzeżone.</small>
</footer>
<script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
<script defer src="<?= htmlspecialchars(remoteaccesor_url('Ekran/viewer.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $screenScriptsVersion) ?>"></script>
<script defer src="app.js?v=<?= urlencode((string) $scriptVersion) ?>"></script>
</body>
</html>

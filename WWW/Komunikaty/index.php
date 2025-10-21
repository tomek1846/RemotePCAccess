<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/notification_themes.php';

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$errors = [];
$infoMessage = '';
$applicationId = '';
$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($requestMethod === 'POST') {
    $applicationId = isset($_POST['application_id']) ? trim((string) $_POST['application_id']) : '';
} else {
    $applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
}

$pdo = null;
$computer = null;
$agentId = null;
$accountId = (int) ($currentUser['id'] ?? 0);
$savedThemes = [];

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

try {
    $savedThemes = notifications_load_themes($accountId);
} catch (Throwable $themeError) {
    $savedThemes = [];
}
$savedThemesJson = '[]';
try {
    $savedThemesJson = json_encode($savedThemes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    $savedThemesJson = '[]';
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
        'radius' => 18,
        'shape' => 'rounded',
        'shadow' => 'medium',
        'border' => 'none',
    ],
    'saved_theme_id' => '',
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
$deliveredMessages = [];

$action = $_POST['form_action'] ?? 'create_message';
$csrfValid = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? '';
    $csrfValid = hash_equals($_SESSION['csrf'], $token);

    if (!$csrfValid) {
        http_response_code(403);
        $errors[] = 'Błędny token bezpieczeństwa (CSRF). Odśwież stronę i spróbuj ponownie.';
    }

    $actionsWithoutAgent = ['save_theme', 'delete_theme'];

    if ($csrfValid && !in_array($action, $actionsWithoutAgent, true)) {
        if ($applicationId === '') {
            $errors[] = 'Brakuje identyfikatora komputera. Wróć do listy i otwórz panel ponownie.';
        }

        if (!$pdo) {
            $errors[] = 'Brak połączenia z bazą danych. Spróbuj ponownie później.';
        }

        if ($applicationId !== '' && !$agentId && $pdo) {
            $errors[] = 'Nie znaleziono agenta powiązanego z tym komputerem.';
        }
    }

    if ($csrfValid && !$errors) {
        if ($action === 'save_theme') {
            $themeName = isset($_POST['saved_theme_name']) ? trim((string) $_POST['saved_theme_name']) : '';
            $themeInput = [
                'background' => isset($_POST['custom_theme_background']) ? trim((string) $_POST['custom_theme_background']) : ($formDefaults['custom_theme']['background'] ?? '#101b33'),
                'text' => isset($_POST['custom_theme_text']) ? trim((string) $_POST['custom_theme_text']) : ($formDefaults['custom_theme']['text'] ?? '#f8fafc'),
                'accent' => isset($_POST['custom_theme_accent']) ? trim((string) $_POST['custom_theme_accent']) : ($formDefaults['custom_theme']['accent'] ?? '#60a5fa'),
                'radius' => isset($_POST['custom_theme_radius']) ? (int) $_POST['custom_theme_radius'] : ($formDefaults['custom_theme']['radius'] ?? 18),
                'shape' => isset($_POST['custom_theme_shape']) ? trim((string) $_POST['custom_theme_shape']) : ($formDefaults['custom_theme']['shape'] ?? 'rounded'),
                'shadow' => isset($_POST['custom_theme_shadow']) ? trim((string) $_POST['custom_theme_shadow']) : ($formDefaults['custom_theme']['shadow'] ?? 'medium'),
                'border' => isset($_POST['custom_theme_border']) ? trim((string) $_POST['custom_theme_border']) : ($formDefaults['custom_theme']['border'] ?? 'none'),
            ];
            $customTheme = notifications_validate_custom_theme($themeInput);
            $formState['custom_theme'] = $customTheme;

            if ($themeName === '') {
                $errors[] = 'Podaj nazwę motywu, aby go zapisać.';
            } elseif ($accountId <= 0) {
                $errors[] = 'Brakuje informacji o użytkowniku – spróbuj ponownie.';
            } else {
                try {
                    $savedThemes = notifications_register_theme($accountId, $themeName, $customTheme);
                    $_SESSION['flash'] = '💾 Zapisano własny motyw graficzny.';
                    $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    header('Location: ' . $_SERVER['PHP_SELF'] . '?application_id=' . urlencode($applicationId));
                    exit;
                } catch (Throwable $e) {
                    $errors[] = 'Nie udało się zapisać motywu: ' . $e->getMessage();
                }
            }
        } elseif ($action === 'delete_theme') {
            $themeId = isset($_POST['theme_id']) ? trim((string) $_POST['theme_id']) : '';
            if ($themeId === '') {
                $errors[] = 'Nie wybrano motywu do usunięcia.';
            } else {
                try {
                    $savedThemes = notifications_delete_theme($accountId, $themeId);
                    $_SESSION['flash'] = '🗑️ Usunięto motyw.';
                    $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    header('Location: ' . $_SERVER['PHP_SELF'] . '?application_id=' . urlencode($applicationId));
                    exit;
                } catch (Throwable $e) {
                    $errors[] = 'Nie udało się usunąć motywu: ' . $e->getMessage();
                }
            }
        } elseif ($action === 'create_message') {
            $mode = isset($_POST['notification_mode']) ? trim((string) $_POST['notification_mode']) : 'custom';
            if (!in_array($mode, ['windows', 'custom'], true)) {
                $mode = 'custom';
            }

            $type = isset($_POST['type']) ? strtoupper(trim((string) $_POST['type'])) : 'INFO';
            $title = isset($_POST['title']) ? trim((string) $_POST['title']) : '';
            $message = isset($_POST['message']) ? trim((string) $_POST['message']) : '';
            $closable = isset($_POST['closable']);
            $themeRaw = isset($_POST['theme']) ? trim((string) $_POST['theme']) : 'aurora';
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

            $customThemeInput = [
                'background' => isset($_POST['custom_theme_background']) ? trim((string) $_POST['custom_theme_background']) : ($formDefaults['custom_theme']['background'] ?? '#101b33'),
                'text' => isset($_POST['custom_theme_text']) ? trim((string) $_POST['custom_theme_text']) : ($formDefaults['custom_theme']['text'] ?? '#f8fafc'),
                'accent' => isset($_POST['custom_theme_accent']) ? trim((string) $_POST['custom_theme_accent']) : ($formDefaults['custom_theme']['accent'] ?? '#60a5fa'),
                'radius' => isset($_POST['custom_theme_radius']) ? (int) $_POST['custom_theme_radius'] : ($formDefaults['custom_theme']['radius'] ?? 18),
                'shape' => isset($_POST['custom_theme_shape']) ? trim((string) $_POST['custom_theme_shape']) : ($formDefaults['custom_theme']['shape'] ?? 'rounded'),
                'shadow' => isset($_POST['custom_theme_shadow']) ? trim((string) $_POST['custom_theme_shadow']) : ($formDefaults['custom_theme']['shadow'] ?? 'medium'),
                'border' => isset($_POST['custom_theme_border']) ? trim((string) $_POST['custom_theme_border']) : ($formDefaults['custom_theme']['border'] ?? 'none'),
            ];
            $customTheme = notifications_validate_custom_theme($customThemeInput);
            $savedThemeId = '';
            $theme = $themeRaw;
            $allowedThemes = ['aurora', 'glass', 'terminal', 'sunset', 'midnight', 'neon', 'forest', 'custom'];

            if ($mode === 'windows') {
                $theme = 'windows-classic';
                $themeRaw = 'windows-classic';
                $layer = 'front';
                $width = '';
                $height = '';
                $imageUrl = '';
            } else {
                if (strpos($themeRaw, 'saved:') === 0) {
                    $savedThemeId = substr($themeRaw, 6) ?: '';
                    $matchingTheme = null;
                    foreach ($savedThemes as $candidate) {
                        if (($candidate['id'] ?? '') === $savedThemeId) {
                            $matchingTheme = $candidate;
                            break;
                        }
                    }
                    if ($matchingTheme === null) {
                        $errors[] = 'Wybrany motyw nie jest już dostępny.';
                        $savedThemeId = '';
                        $theme = 'custom';
                    } else {
                        $customTheme = notifications_validate_custom_theme($matchingTheme['data'] ?? []);
                        $theme = 'custom';
                    }
                } elseif (!in_array($themeRaw, $allowedThemes, true)) {
                    $theme = 'aurora';
                    $themeRaw = 'aurora';
                } else {
                    $theme = $themeRaw;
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

            $sanitizedPlacement = [];
            foreach ($placementConfig as $monitorId => $entries) {
                if (!is_array($entries)) {
                    continue;
                }
                $monitorKey = (string) $monitorId;
                foreach ($entries as $index => $coords) {
                    if (!is_array($coords)) {
                        continue;
                    }
                    $row = isset($coords['row']) ? (int) $coords['row'] : null;
                    $col = isset($coords['col']) ? (int) $coords['col'] : null;
                    if ($row === null || $col === null) {
                        continue;
                    }
                    if (!isset($sanitizedPlacement[$monitorKey])) {
                        $sanitizedPlacement[$monitorKey] = [];
                    }
                    $sanitizedPlacement[$monitorKey][(string) (int) $index] = [
                        'row' => max(1, $row),
                        'col' => max(1, $col),
                    ];
                }
            }
            $placementConfig = $sanitizedPlacement;

            if ($mode === 'custom' && $messageCount > 1) {
                $missingPlacements = [];
                for ($index = 1; $index <= $messageCount; $index++) {
                    $found = false;
                    foreach ($placementConfig as $entries) {
                        if (isset($entries[(string) $index])) {
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        $missingPlacements[] = $index;
                    }
                }
                if ($missingPlacements) {
                    $errors[] = 'Wskaż pozycję dla komunikatów: ' . implode(', ', $missingPlacements) . '.';
                }
            }

            $formState = [
                'mode' => $mode,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'closable' => $closable,
                'theme' => $savedThemeId !== '' ? 'saved:' . $savedThemeId : $themeRaw,
                'position' => $position,
                'layer' => $layer,
                'screen_target' => $screenTarget,
                'width' => $width,
                'height' => $height,
                'image_url' => $imageUrl,
                'buttons' => [],
                'message_count' => $messageCount,
                'custom_theme' => $customTheme,
                'saved_theme_id' => $savedThemeId,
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
                $widthValue = null;
                $heightValue = null;
            }

            $uploadedImage = $_FILES['image_upload'] ?? null;
            $storedImagePath = null;
            if (is_array($uploadedImage) && ($uploadedImage['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && ($uploadedImage['size'] ?? 0) > 0) {
                try {
                    $storedImagePath = notifications_store_image($accountId, $uploadedImage);
                    $imageUrl = remoteaccesor_url($storedImagePath);
                    $formState['image_url'] = $imageUrl;
                } catch (Throwable $e) {
                    $errors[] = 'Nie udało się zapisać obrazu: ' . $e->getMessage();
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
                    $commandValue = isset($buttonRow['command']) ? trim((string) $buttonRow['command']) : '';

                    if ($label === '') {
                        continue;
                    }

                    $normalizedBehavior = in_array($behavior, ['link', 'noop', 'dismiss', 'cmd', 'shutdown'], true) ? $behavior : 'link';
                    $buttonPayload = [
                        'label' => $label,
                        'behavior' => $normalizedBehavior,
                        'style' => in_array($styleName, ['primary', 'ghost', 'danger'], true) ? $styleName : 'primary',
                    ];

                    if ($normalizedBehavior === 'link' && $href !== '') {
                        $buttonPayload['href'] = $href;
                    } elseif ($normalizedBehavior === 'cmd') {
                        if ($commandValue === '') {
                            $errors[] = 'Podaj komendę CMD dla przycisku „' . $label . '”.';
                        } else {
                            $buttonPayload['command'] = $commandValue;
                        }
                    }

                    if ($normalizedBehavior === 'shutdown') {
                        $buttonPayload['power'] = 'shutdown';
                    }

                    $buttonsPayload[] = $buttonPayload;
                }
            }

            $formState['buttons'] = $buttonsPayload;

            if (!$errors && $pdo && $agentId) {
                try {
                    $controlKey = $closable ? null : bin2hex(random_bytes(10));
                    $metaDashboard = [
                        'status' => 'pending',
                        'updated_at' => gmdate('c'),
                        'updated_by' => 'dashboard-user',
                    ];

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
                            'dashboard_state' => $metaDashboard,
                            'custom_theme' => $savedThemeId !== '' ? ['type' => 'saved', 'id' => $savedThemeId] : ($theme === 'custom' ? ['type' => 'custom'] : ['type' => 'builtin', 'id' => $theme]),
                        ],
                    ];

                    if ($storedImagePath) {
                        $bodyPayload['meta']['stored_image'] = $storedImagePath;
                    }

                    if ($mode === 'custom' && $theme === 'custom') {
                        $themePayload = $customTheme;
                        if ($savedThemeId !== '') {
                            $themePayload['saved_theme_id'] = $savedThemeId;
                        }
                        $bodyPayload['appearance']['custom_theme'] = $themePayload;
                    }
                    if ($placementConfig) {
                        $bodyPayload['appearance']['grid_layout'] = $placementConfig;
                    }
                    if ($mode === 'windows') {
                        $bodyPayload['meta']['windows_variant'] = strtolower($type);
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
        } elseif ($action === 'mark_displayed' && $pdo && $agentId) {
            $messageId = isset($_POST['message_id']) ? (int) $_POST['message_id'] : 0;
            if ($messageId <= 0) {
                $errors[] = 'Nieprawidłowy identyfikator komunikatu.';
            } else {
                try {
                    $stmt = $pdo->prepare('SELECT body, delivered_at FROM agent_messages WHERE id = :id AND agent_id = :agent_id LIMIT 1');
                    $stmt->execute([
                        ':id' => $messageId,
                        ':agent_id' => $agentId,
                    ]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (!$row) {
                        $errors[] = 'Nie znaleziono komunikatu.';
                    } else {
                        $payload = notifications_decode_body($row['body'] ?? null) ?? [];
                        if (!isset($payload['meta']) || !is_array($payload['meta'])) {
                            $payload['meta'] = [];
                        }
                        $dashboardState = $payload['meta']['dashboard_state'] ?? [];
                        if (!is_array($dashboardState)) {
                            $dashboardState = [];
                        }
                        $dashboardState['status'] = 'displayed';
                        $dashboardState['updated_at'] = gmdate('c');
                        $dashboardState['updated_by'] = 'dashboard-user';
                        $payload['meta']['dashboard_state'] = $dashboardState;
                        $encodedBody = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                        $update = $pdo->prepare('UPDATE agent_messages SET body = :body, delivered_at = COALESCE(delivered_at, NOW()) WHERE id = :id AND agent_id = :agent_id');
                        $update->execute([
                            ':body' => $encodedBody,
                            ':id' => $messageId,
                            ':agent_id' => $agentId,
                        ]);
                        $_SESSION['flash'] = '👀 Oznaczono komunikat #' . $messageId . ' jako wyświetlony.';
                        $_SESSION['csrf'] = bin2hex(random_bytes(32));
                        header('Location: ' . $_SERVER['PHP_SELF'] . '?application_id=' . urlencode($applicationId));
                        exit;
                    }
                } catch (Throwable $e) {
                    $errors[] = 'Nie udało się zaktualizować komunikatu: ' . $e->getMessage();
                }
            }
        } elseif ($action === 'archive_message' && $pdo && $agentId) {
            $messageId = isset($_POST['message_id']) ? (int) $_POST['message_id'] : 0;
            if ($messageId <= 0) {
                $errors[] = 'Nieprawidłowy identyfikator komunikatu.';
            } else {
                try {
                    $stmt = $pdo->prepare('SELECT body, delivered_at FROM agent_messages WHERE id = :id AND agent_id = :agent_id LIMIT 1');
                    $stmt->execute([
                        ':id' => $messageId,
                        ':agent_id' => $agentId,
                    ]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (!$row) {
                        $errors[] = 'Nie znaleziono komunikatu.';
                    } elseif (empty($row['delivered_at'])) {
                        $errors[] = 'Komunikat nie został jeszcze wyświetlony.';
                    } else {
                        $payload = notifications_decode_body($row['body'] ?? null) ?? [];
                        $dashboardState = $payload['meta']['dashboard_state']['status'] ?? null;
                        if ($dashboardState !== 'displayed') {
                            $errors[] = 'Najpierw oznacz komunikat jako wyświetlony.';
                        } else {
                            $delete = $pdo->prepare('DELETE FROM agent_messages WHERE id = :id AND agent_id = :agent_id');
                            $delete->execute([
                                ':id' => $messageId,
                                ':agent_id' => $agentId,
                            ]);
                            $_SESSION['flash'] = '🗂️ Usunięto komunikat #' . $messageId . ' z historii.';
                            $_SESSION['csrf'] = bin2hex(random_bytes(32));
                            header('Location: ' . $_SERVER['PHP_SELF'] . '?application_id=' . urlencode($applicationId));
                            exit;
                        }
                    }
                } catch (Throwable $e) {
                    $errors[] = 'Nie udało się usunąć komunikatu: ' . $e->getMessage();
                }
            }
        }
    }
}

if (!function_exists('notifications_decode_body')) {
    function notifications_decode_body(?string $body): ?array
    {
        if (!is_string($body) || $body === '') {
            return null;
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : null;
        } catch (Throwable) {
            return null;
        }
    }
}

if ($pdo && $agentId) {
    $pendingStmt = $pdo->prepare('SELECT id, message_type, title, body, closable, created_at FROM agent_messages WHERE agent_id = :agent_id AND delivered_at IS NULL ORDER BY id DESC LIMIT 100');
    $pendingStmt->execute([':agent_id' => $agentId]);
    $pendingMessages = $pendingStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $historyStmt = $pdo->prepare('SELECT id, message_type, title, body, closable, created_at, delivered_at FROM agent_messages WHERE agent_id = :agent_id AND delivered_at IS NOT NULL ORDER BY delivered_at DESC, id DESC LIMIT 50');
    $historyStmt->execute([':agent_id' => $agentId]);
    $deliveredMessages = $historyStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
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
        <img class="topbar__logo" src="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="RemoteAccesor">
        <div class="topbar__heading">
            <h1>Panel komunikatów</h1>
            <p class="topbar__alias">Komputer: <?= htmlspecialchars($displayName) ?></p>
            <p class="topbar__meta">ID: <code><?= htmlspecialchars($applicationId ?: '–') ?></code></p>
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
    data-saved-themes='<?= htmlspecialchars($savedThemesJson, ENT_QUOTES) ?>'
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
            <input type="hidden" name="form_action" value="create_message" data-action-field>
            <input type="hidden" name="theme_id" value="" data-theme-id-field>
            <input type="hidden" name="position" value="<?= htmlspecialchars((string) $formState['position']) ?>" data-position-input>
            <input type="hidden" name="screen_target" value="<?= htmlspecialchars((string) $formState['screen_target']) ?>" data-screen-input>
            <input type="hidden" name="placement_config" value='<?= htmlspecialchars($placementConfigJson, ENT_QUOTES) ?>' data-placement-input>
            <div class="notifications-hub__grid notifications-hub__grid--main" data-resizable-grid>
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
                            <div class="pill-input">
                                <button type="button" class="pill-input__btn" data-count-decrement aria-label="Mniej komunikatów">−</button>
                                <input type="number" id="message-count" name="message_count" min="1" max="8" value="<?= (int) $formState['message_count'] ?>" data-message-count>
                                <button type="button" class="pill-input__btn" data-count-increment aria-label="Więcej komunikatów">+</button>
                            </div>
                            <p class="field__hint">Dla wielu komunikatów wskaż pozycję każdego z nich.</p>
                        </div>
                        <div class="location__presets" data-custom-only>
                            <p class="location__presets-label">Szybkie ustawienia rozmieszczenia</p>
                            <div class="location__presets-grid">
                                <button type="button" data-layout-preset="grid">Siatka</button>
                                <button type="button" data-layout-preset="vertical">Układ pionowy</button>
                                <button type="button" data-layout-preset="horizontal">Układ poziomy</button>
                                <button type="button" data-layout-preset="corner">Rogi ekranu</button>
                            </div>
                        </div>
                        <div class="location__canvas">
                            <div class="monitor-map" data-monitor-canvas aria-live="polite"></div>
                        </div>
                        <p class="location__legend">Siatka dopasowuje się do rozdzielczości monitora. Środkowa kratka oznacza centrum ekranu.</p>
                    </div>
                </section>
                <div class="grid-resize-handle" role="separator" aria-orientation="vertical" tabindex="0" data-resize-handle="main-left"></div>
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
                                    <option value="midnight" <?= $formState['theme'] === 'midnight' ? 'selected' : '' ?>>Północne niebo</option>
                                    <option value="neon" <?= $formState['theme'] === 'neon' ? 'selected' : '' ?>>Neonowa noc</option>
                                    <option value="forest" <?= $formState['theme'] === 'forest' ? 'selected' : '' ?>>Leśna mgła</option>
                                    <option value="custom" <?= $formState['theme'] === 'custom' ? 'selected' : '' ?>>Własny motyw</option>
                                    <?php if ($savedThemes): ?>
                                        <optgroup label="Zapisane motywy">
                                            <?php foreach ($savedThemes as $savedTheme): ?>
                                                <?php $savedValue = 'saved:' . ($savedTheme['id'] ?? ''); ?>
                                                <option value="<?= htmlspecialchars($savedValue) ?>" <?= $formState['theme'] === $savedValue ? 'selected' : '' ?>><?= htmlspecialchars($savedTheme['name'] ?? 'Motyw') ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endif; ?>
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
                                <div class="field field--range">
                                    <label for="custom-theme-radius">Zaokrąglenie narożników: <output data-radius-output><?= (int) ($formState['custom_theme']['radius'] ?? 18) ?></output> px</label>
                                    <input type="range" id="custom-theme-radius" name="custom_theme_radius" min="0" max="48" step="1" value="<?= (int) ($formState['custom_theme']['radius'] ?? 18) ?>">
                                </div>
                                <div class="field">
                                    <label for="custom-theme-shape">Kształt okna</label>
                                    <select id="custom-theme-shape" name="custom_theme_shape">
                                        <option value="rounded" <?= ($formState['custom_theme']['shape'] ?? 'rounded') === 'rounded' ? 'selected' : '' ?>>Zaokrąglone</option>
                                        <option value="pill" <?= ($formState['custom_theme']['shape'] ?? 'rounded') === 'pill' ? 'selected' : '' ?>>Tabletka</option>
                                        <option value="square" <?= ($formState['custom_theme']['shape'] ?? 'rounded') === 'square' ? 'selected' : '' ?>>Kwadrat</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="custom-theme-shadow">Cień</label>
                                    <select id="custom-theme-shadow" name="custom_theme_shadow">
                                        <option value="none" <?= ($formState['custom_theme']['shadow'] ?? 'medium') === 'none' ? 'selected' : '' ?>>Brak</option>
                                        <option value="soft" <?= ($formState['custom_theme']['shadow'] ?? 'medium') === 'soft' ? 'selected' : '' ?>>Delikatny</option>
                                        <option value="medium" <?= ($formState['custom_theme']['shadow'] ?? 'medium') === 'medium' ? 'selected' : '' ?>>Standard</option>
                                        <option value="deep" <?= ($formState['custom_theme']['shadow'] ?? 'medium') === 'deep' ? 'selected' : '' ?>>Mocny</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="custom-theme-border">Obramowanie</label>
                                    <select id="custom-theme-border" name="custom_theme_border">
                                        <option value="none" <?= ($formState['custom_theme']['border'] ?? 'none') === 'none' ? 'selected' : '' ?>>Brak</option>
                                        <option value="accent" <?= ($formState['custom_theme']['border'] ?? 'none') === 'accent' ? 'selected' : '' ?>>Akcent</option>
                                        <option value="glow" <?= ($formState['custom_theme']['border'] ?? 'none') === 'glow' ? 'selected' : '' ?>>Poświata</option>
                                    </select>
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
                            <div class="field field--split">
                                <div>
                                    <label for="image_url">Adres obrazu</label>
                                    <input type="url" id="image_url" name="image_url" value="<?= htmlspecialchars((string) $formState['image_url']) ?>" placeholder="https://...">
                                </div>
                                <div>
                                    <label for="image_upload">Załaduj obraz</label>
                                    <input type="file" id="image_upload" name="image_upload" accept="image/png,image/jpeg,image/webp">
                                </div>
                            </div>
                        </div>
                        <div class="field field--checkbox field--toggle">
                            <div class="toggle">
                                <input type="checkbox" class="toggle__input" id="closable" name="closable" <?= $formState['closable'] ? 'checked' : '' ?>>
                                <label class="toggle__track" for="closable"></label>
                            </div>
                            <div class="field__label">
                                <label for="closable">Zamykalność komunikatu przez użytkownika</label>
                                <p class="field__hint">Po wyłączeniu komunikat można zamknąć jedynie z panelu administracyjnego.</p>
                            </div>
                        </div>
                        <div class="field field--buttons">
                            <div class="field__label-row">
                                <label>Konfiguracja przycisków</label>
                                <button type="button" class="btn btn--outline" data-open-buttons>⚙️ Otwórz edytor</button>
                            </div>
                            <p class="field__hint">Podsumowanie aktualnych przycisków znajdziesz poniżej. Edycja odbywa się w dedykowanym oknie.</p>
                            <ul class="button-summary" data-button-summary>
                                <li class="button-summary__empty">Brak zdefiniowanych przycisków.</li>
                            </ul>
                            <div data-button-hidden></div>
                        </div>
                    </div>
                </section>
                <div class="grid-resize-handle" role="separator" aria-orientation="vertical" tabindex="0" data-resize-handle="primary"></div>
                <section class="panel panel--preview">
                    <header class="panel__header">
                        <h2>Podgląd powiadomienia</h2>
                        <p>Zobacz jak będzie wyglądał komunikat przed wysłaniem.</p>
                    </header>
                    <div class="preview">
                        <div class="preview__windows">
                            <div class="preview__window preview__window--aurora" data-preview-window data-preview-mode="custom">
                                <div class="preview__title-bar" data-preview-titlebar>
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
                            <div class="preview__window preview__window--windows" data-preview-window-windows data-preview-mode="windows" hidden>
                                <div class="preview__title-bar preview__title-bar--windows">
                                    <span class="preview__icon" data-preview-windows-icon aria-hidden="true">ℹ️</span>
                                    <h3 data-preview-windows-title>Komunikat systemowy</h3>
                                </div>
                                <div class="preview__body preview__body--windows">
                                    <div class="preview__image preview__image--windows" data-preview-windows-illustration>🪟</div>
                                    <div>
                                        <p data-preview-windows-message>Opis komunikatu w stylu Windows.</p>
                                        <div class="preview__buttons preview__buttons--windows" data-preview-windows-buttons>
                                            <button type="button">OK</button>
                                        </div>
                                    </div>
                                </div>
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
                <button type="submit" class="btn btn--primary btn--primary-strong">🚀 Wyślij komunikat</button>
                <button type="reset" class="btn btn--ghost">Wyczyść pola</button>
            </div>
        </form>
        <div class="notifications-hub__grid notifications-hub__grid--secondary" data-resizable-grid>
            <section class="panel panel--queue">
                <header class="panel__header">
                    <h2>Wyświetlane komunikaty</h2>
                    <p>Monitoruj status komunikatów oraz zdalnie zamykaj te, które nie są zamykalne.</p>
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
                            <li class="queue__item" data-message-status="pending">
                                <header class="queue__header">
                                    <div>
                                        <span class="queue__id">#<?= (int) $row['id'] ?></span>
                                        <strong><?= htmlspecialchars($row['title'] ?? 'Bez tytułu') ?></strong>
                                        <span class="queue__type queue__type--<?= htmlspecialchars(strtolower((string) $row['message_type'])) ?>"><?= htmlspecialchars($row['message_type']) ?></span>
                                    </div>
                                    <div class="queue__timestamps">
                                        <time datetime="<?= htmlspecialchars((string) $row['created_at']) ?>"><?= htmlspecialchars((string) $row['created_at']) ?></time>
                                        <span class="queue__state queue__state--waiting">Oczekuje na wyświetlenie</span>
                                    </div>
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
                                                    <?php endif; ?>
                                                </span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <footer class="queue__footer">
                                    <?php if (!$row['closable'] && $manualKey): ?>
                                        <form method="post" class="queue__action">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                                            <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                            <input type="hidden" name="form_action" value="send_close_command">
                                            <input type="hidden" name="message_id" value="<?= (int) $row['id'] ?>">
                                            <input type="hidden" name="control_key" value="<?= htmlspecialchars($manualKey) ?>">
                                            <button type="submit" class="btn btn--outline">📡 Zamknij zdalnie</button>
                                        </form>
                                    <?php endif; ?>
                                </footer>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
            <div class="grid-resize-handle" role="separator" aria-orientation="vertical" tabindex="0" data-resize-handle="secondary"></div>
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
            <div class="grid-resize-handle" role="separator" aria-orientation="vertical" tabindex="0" data-resize-handle="secondary-right"></div>
            <section class="panel panel--history">
                <header class="panel__header">
                    <h2>Historia komunikatów</h2>
                    <p>Sprawdź, które komunikaty zostały już wyświetlone i zarządzaj ich archiwizacją.</p>
                </header>
                <?php if (!$deliveredMessages): ?>
                    <p class="empty-state">Brak wyświetlonych komunikatów.</p>
                <?php else: ?>
                    <ul class="history" data-history>
                        <?php foreach ($deliveredMessages as $row): ?>
                            <?php
                            $payload = notifications_decode_body($row['body'] ?? null) ?? [];
                            $messageText = $payload['message']['text'] ?? ($payload['text'] ?? '');
                            $dashboardState = $payload['meta']['dashboard_state']['status'] ?? 'pending';
                            $displayedAt = $row['delivered_at'] ?? null;
                            $statusLabel = $dashboardState === 'displayed' ? 'Wyświetlony' : 'Oczekuje potwierdzenia';
                            $statusClass = $dashboardState === 'displayed' ? 'history__state--displayed' : 'history__state--pending';
                            ?>
                            <li class="history__item" data-message-status="<?= htmlspecialchars($dashboardState) ?>">
                                <header class="history__header">
                                    <div>
                                        <span class="history__id">#<?= (int) $row['id'] ?></span>
                                        <strong><?= htmlspecialchars($row['title'] ?? 'Bez tytułu') ?></strong>
                                    </div>
                                    <div class="history__timestamps">
                                        <?php if (!empty($row['created_at'])): ?>
                                            <time datetime="<?= htmlspecialchars((string) $row['created_at']) ?>"><?= htmlspecialchars((string) $row['created_at']) ?></time>
                                        <?php endif; ?>
                                        <?php if (!empty($displayedAt)): ?>
                                            <span class="history__delivered">Wyświetlono: <?= htmlspecialchars((string) $displayedAt) ?></span>
                                        <?php endif; ?>
                                        <span class="history__state <?= $statusClass ?>"><?= htmlspecialchars($statusLabel) ?></span>
                                    </div>
                                </header>
                                <p><?= nl2br(htmlspecialchars((string) $messageText)) ?></p>
                                <footer class="history__footer">
                                    <?php if ($dashboardState !== 'displayed'): ?>
                                        <form method="post" class="history__action">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                                            <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                            <input type="hidden" name="form_action" value="mark_displayed">
                                            <input type="hidden" name="message_id" value="<?= (int) $row['id'] ?>">
                                            <button type="submit" class="btn btn--outline">✅ Oznacz jako wyświetlony</button>
                                        </form>
                                    <?php else: ?>
                                        <form method="post" class="history__action">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                                            <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                            <input type="hidden" name="form_action" value="archive_message">
                                            <input type="hidden" name="message_id" value="<?= (int) $row['id'] ?>">
                                            <button type="submit" class="btn btn--danger">🗂️ Usuń z historii</button>
                                        </form>
                                    <?php endif; ?>
                                </footer>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        </div>
    <?php endif; ?>
</main>
<footer class="footer">
    <small>&copy; <?= date('Y') ?> RemoteAccesor. Wszelkie prawa zastrzeżone.</small>
</footer>
<div class="modal" data-buttons-modal hidden tabindex="-1">
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="buttons-modal-title">
        <header class="modal__header">
            <h2 id="buttons-modal-title">Edytor przycisków</h2>
            <button type="button" class="modal__close" data-close-buttons aria-label="Zamknij">×</button>
        </header>
        <div class="modal__body">
            <p>Dodaj przyciski otwierające link, wykonujące polecenie lub wyłączające komputer. Po zapisaniu otrzymasz podsumowanie na głównym formularzu.</p>
            <div class="buttons-builder" data-buttons-container></div>
            <template id="button-template">
                <div class="button-row" data-button-row>
                    <div class="button-row__main">
                        <label>Tekst przycisku
                            <input type="text" name="buttons[__INDEX__][label]" placeholder="Nazwa przycisku">
                        </label>
                        <label>Akcja
                            <select name="buttons[__INDEX__][behavior]" data-button-behavior>
                                <option value="link">Otwórz stronę</option>
                                <option value="noop">Nie rób nic</option>
                                <option value="dismiss">Zamknij komunikat</option>
                                <option value="cmd">Polecenie CMD</option>
                                <option value="shutdown">Wyłącz komputer</option>
                            </select>
                        </label>
                    </div>
                    <div class="button-row__details">
                        <label>Dodatkowe dane
                            <input type="url" name="buttons[__INDEX__][href]" placeholder="https://..." data-button-link>
                            <input type="text" name="buttons[__INDEX__][command]" placeholder="polecenie" data-button-command hidden>
                        </label>
                        <label>Styl
                            <select name="buttons[__INDEX__][style]">
                                <option value="primary">Akcent</option>
                                <option value="ghost">Subtelny</option>
                                <option value="danger">Ostrzegawczy</option>
                            </select>
                        </label>
                    </div>
                    <div class="button-row__actions">
                        <button type="button" class="btn btn--ghost" data-duplicate-button>Duplikuj</button>
                        <button type="button" class="btn btn--danger" data-remove-button>Usuń</button>
                    </div>
                </div>
            </template>
        </div>
        <footer class="modal__footer">
            <button type="button" class="btn btn--ghost" data-close-buttons>Anuluj</button>
            <button type="button" class="btn btn--primary" data-apply-buttons>Zapisz przyciski</button>
        </footer>
    </div>
</div>
<section class="theme-saver" data-theme-saver>
    <form method="post" class="theme-saver__form" data-theme-save-form>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
        <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
        <input type="hidden" name="form_action" value="save_theme">
        <label for="saved-theme-name">Zapisz własny motyw</label>
        <div class="theme-saver__row">
            <input type="text" id="saved-theme-name" name="saved_theme_name" placeholder="Nazwa motywu">
            <button type="submit" class="btn btn--outline">💾 Zapisz</button>
        </div>
    </form>
    <?php if ($savedThemes): ?>
        <div class="theme-saver__list" data-saved-theme-list>
            <h3>Zapisane motywy</h3>
            <ul>
                <?php foreach ($savedThemes as $savedTheme): ?>
                    <li data-theme-entry="<?= htmlspecialchars($savedTheme['id'] ?? '') ?>">
                        <span><?= htmlspecialchars($savedTheme['name'] ?? 'Motyw') ?></span>
                        <div class="theme-saver__actions">
                            <button type="button" class="btn btn--ghost" data-load-theme="<?= htmlspecialchars($savedTheme['id'] ?? '') ?>">Załaduj</button>
                            <form method="post">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                                <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                                <input type="hidden" name="form_action" value="delete_theme">
                                <input type="hidden" name="theme_id" value="<?= htmlspecialchars($savedTheme['id'] ?? '') ?>">
                                <button type="submit" class="btn btn--danger">Usuń</button>
                            </form>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
</section>
<script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
<script defer src="app.js?v=<?= urlencode((string) $scriptVersion) ?>"></script>
</body>
</html>

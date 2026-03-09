<?php
declare(strict_types=1);
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/lib/computers.php';
require_once __DIR__ . '/lib/utils.php';
require_once __DIR__ . '/lib/RemoteCommand.php';
require_once __DIR__ . '/lib/locks.php';
require_once __DIR__ . '/lib/lockscreen.php';
require_once __DIR__ . '/lib/agent_updates.php';
require_once __DIR__ . '/lib/computer_onboarding.php';

if (!function_exists('redirect_to_computer')) {
    function redirect_to_computer(string $applicationId, array $params = []): void
    {
        $query = array_merge(['application_id' => $applicationId], $params);
        header('Location: ' . remoteaccessor_url('computer.php') . '?' . http_build_query($query));
        exit;
    }
}

if (!function_exists('format_monitor_count_label')) {
    function format_monitor_count_label(int $count): string
    {
        if ($count === 1) {
            return '1 monitor';
        }

        $lastTwo = $count % 100;
        $last = $count % 10;

        if ($lastTwo >= 12 && $lastTwo <= 14) {
            return $count . ' monitorów';
        }

        if (in_array($last, [2, 3, 4], true)) {
            return $count . ' monitory';
        }

        return $count . ' monitorów';
    }
}

if (!function_exists('format_agent_badge')) {
    function format_agent_badge(?bool $value, string $trueLabel, string $falseLabel): array
    {
        if ($value === null) {
            return ['label' => 'Nieokreślono', 'class' => 'badge badge--muted'];
        }

        if ($value) {
            return ['label' => $trueLabel, 'class' => 'badge badge--success'];
        }

        return ['label' => $falseLabel, 'class' => 'badge badge--warning'];
    }
}

if (!function_exists('normalize_flag_bool')) {
    function normalize_flag_bool($value): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return ((int) $value) !== 0;
        }

        if (is_string($value)) {
            $normalized = trim($value);
            if ($normalized === '') {
                return null;
            }
            $lower = function_exists('mb_strtolower') ? mb_strtolower($normalized) : strtolower($normalized);
            if (in_array($lower, ['1', 'true', 'yes', 'tak', 'y', 'on', 'enabled'], true)) {
                return true;
            }
            if (in_array($lower, ['0', 'false', 'no', 'nie', 'n', 'off', 'disabled'], true)) {
                return false;
            }
        }

        return null;
    }
}

if (!function_exists('autostart_card_state_class')) {
    function autostart_card_state_class(string $card, string $currentState): string
    {
        $cardNormalized = strtolower($card);
        $currentNormalized = strtolower($currentState);
        $validStates = ['admin', 'user', 'disabled'];

        if (!in_array($cardNormalized, $validStates, true)) {
            return '';
        }

        if (!in_array($currentNormalized, $validStates, true)) {
            return 'is-unknown';
        }

        return $cardNormalized === $currentNormalized ? 'is-active' : 'is-inactive';
    }
}

if (!function_exists('autostart_card_state_label')) {
    function autostart_card_state_label(string $card, string $currentState): string
    {
        $cardNormalized = strtolower($card);
        $currentNormalized = strtolower($currentState);
        $validStates = ['admin', 'user', 'disabled'];

        if (!in_array($cardNormalized, $validStates, true) || !in_array($currentNormalized, $validStates, true)) {
            return 'Brak danych';
        }

        return $cardNormalized === $currentNormalized ? 'Aktywny' : 'Nieaktywny';
    }
}

if (!function_exists('parse_monitor_index_value')) {
    function parse_monitor_index_value($value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return (int) round($value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }

            if (is_numeric($trimmed)) {
                return (int) round((float) $trimmed);
            }

            if (preg_match('/(\d+)/', $trimmed, $matches)) {
                return (int) $matches[1];
            }
        }

        return null;
    }
}

if (!function_exists('format_monitor_display_label')) {
    function format_monitor_display_label(array $monitor, int $fallback): string
    {
        $candidates = [
                $monitor['display_number'] ?? null,
                $monitor['number'] ?? null,
                $monitor['index'] ?? null,
                $monitor['label'] ?? null,
                $monitor['name'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $parsed = parse_monitor_index_value($candidate);
            if ($parsed !== null) {
                return 'Ekran ' . $parsed;
            }
        }

        return 'Ekran ' . max(0, $fallback);
    }
}

if (!function_exists('summarize_monitors_for_hardware')) {
    function summarize_monitors_for_hardware(array $monitors, ?int $monitorCount): ?string
    {
        $normalized = array_values($monitors);
        $declaredCount = $monitorCount;
        if ($declaredCount === null) {
            $declaredCount = count($normalized);
        }

        $declaredCount = max(0, (int) $declaredCount);
        if ($declaredCount === 0 && !$normalized) {
            return null;
        }

        $details = [];
        foreach ($normalized as $index => $monitor) {
            if (!is_array($monitor)) {
                continue;
            }
            $label = format_monitor_display_label($monitor, $index);
            $meta = array_filter([
                    $monitor['resolution'] ?? null,
                    $monitor['size'] ?? null,
            ], static function ($value) {
                return $value !== null && $value !== '';
            });

            if ($meta) {
                $details[] = $label . ' (' . implode(', ', $meta) . ')';
            } else {
                $details[] = $label;
            }
        }

        if ($declaredCount > count($details)) {
            for ($i = count($details); $i < $declaredCount; $i++) {
                $details[] = 'Ekran ' . max(0, $i);
            }
        }

        $value = format_monitor_count_label($declaredCount);
        if ($details) {
            $value .= ': ' . implode('; ', $details);
        }

        return $value;
    }
}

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

$pdo = null;
try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    remoteaccessor_render_error(
            'Błąd bazy danych',
            'Nie udało się połączyć z bazą danych.',
            500,
            $exception,
            null,
            null,
            remoteaccessor_url()
    );
}

computer_onboarding_ensure_schema($pdo);
if (!computer_onboarding_is_configured($pdo, $applicationId)) {
    header('Location: ' . remoteaccessor_url('computer_setup.php') . '?application_id=' . urlencode($applicationId));
    exit;
}

$onboardingData = computer_onboarding_fetch($pdo, $applicationId);
$onboardingMode = $onboardingData['mode'] ?? null;
$onboardingModeLabel = $onboardingMode === 'cichy' ? 'Cichy' : 'Normalny';
$emergencyPasswordInfo = $onboardingData ? 'Ustawione (nie przechowujemy jawnie)' : 'Nie ustawiono';

$remoteCommands = RemoteCommand::defaultDashboardCommands();
$remoteCommandIndex = RemoteCommand::indexByFormValue($remoteCommands);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        remoteaccessor_render_error(
                'Błąd bazy danych',
                'Nie udało się obsłużyć żądania. Spróbuj ponownie później.',
                500,
                null,
                null,
                null,
                remoteaccessor_url('computer.php') . '?application_id=' . urlencode($applicationId)
        );
    }

    $formAction = $_POST['form_action'] ?? '';
    if ($formAction === 'save_custom_name') {
        $customName = isset($_POST['custom_display_name']) ? trim((string) $_POST['custom_display_name']) : null;
        if ($customName !== null && $customName !== '' && function_exists('mb_strlen') && mb_strlen($customName) > 120) {
            redirect_to_computer($applicationId, ['error' => 'name-too-long']);
        }

        try {
            save_custom_display_name($pdo, $applicationId, $customName);
            redirect_to_computer($applicationId, ['notice' => 'name-saved']);
        } catch (ComputerPermissionException $e) {
            redirect_to_computer($applicationId, ['error' => 'name-locked']);
        } catch (Throwable $e) {
            redirect_to_computer($applicationId, ['error' => 'name-save-failed']);
        }
    } elseif ($formAction === 'send_command') {
        $command = strtolower(trim((string) ($_POST['command'] ?? '')));
        if (!isset($remoteCommandIndex[$command])) {
            redirect_to_computer($applicationId, ['error' => 'invalid-command']);
        }

        $commandDefinition = $remoteCommandIndex[$command];
        if (!$commandDefinition->isQueueable()) {
            redirect_to_computer($applicationId, [
                    'notice' => 'command-preview',
                    'command' => $commandDefinition->getFormValue(),
            ]);
        }

        if ($command === 'logout-user') {
            try {
                $commandTarget = fetch_computer($pdo, $applicationId);
            } catch (Throwable $e) {
                redirect_to_computer($applicationId, ['error' => 'logout-failed']);
            }

            $threshold = max((int) ($commandTarget['status']['heartbeat_interval_seconds'] ?? 0), 7);
            $statusSummary = $commandTarget['status_summary'] ?? determine_status($commandTarget, $threshold);
            if (($statusSummary['state'] ?? null) !== 'online') {
                redirect_to_computer($applicationId, ['error' => 'logout-offline']);
            }
        }

        try {
            queue_remote_action(
                    $pdo,
                    $applicationId,
                    $commandDefinition->getActionType() ?? '',
                    array_merge(
                            [
                                    'source' => 'dashboard',
                                    'queued_at' => gmdate('c'),
                            ],
                            $commandDefinition->getPayload()
                    ),
                    'panel'
            );
            redirect_to_computer($applicationId, ['notice' => 'command-queued', 'command' => $command]);
        } catch (ComputerPermissionException $e) {
            redirect_to_computer($applicationId, ['error' => 'manage-locked', 'command' => $command]);
        } catch (Throwable $e) {
            redirect_to_computer($applicationId, ['error' => 'command-failed', 'command' => $command]);
        }
    } elseif ($formAction === 'login_user') {
        $loginUsername = isset($_POST['login_username']) ? trim((string) $_POST['login_username']) : '';
        if ($loginUsername === '') {
            $selectedUser = isset($_POST['login_user_select']) ? trim((string) $_POST['login_user_select']) : '';
            if ($selectedUser !== '' && $selectedUser !== '__manual__') {
                $loginUsername = $selectedUser;
            }
        }

        $loginSecret = isset($_POST['login_secret']) ? (string) $_POST['login_secret'] : '';
        $loginSecretTypeRaw = isset($_POST['login_secret_type']) ? trim((string) $_POST['login_secret_type']) : '';
        $loginSecretTypeNormalized = strtolower($loginSecretTypeRaw);
        if (!in_array($loginSecretTypeNormalized, ['pin', 'password', 'none'], true)) {
            $loginSecretTypeNormalized = 'password';
        }
        if ($loginSecretTypeNormalized === 'none') {
            $loginSecret = '';
        }

        if ($loginUsername === '' || ($loginSecretTypeNormalized !== 'none' && trim($loginSecret) === '')) {
            redirect_to_computer($applicationId, ['error' => 'login-missing-fields']);
        }

        try {
            $loginTarget = fetch_computer($pdo, $applicationId);
        } catch (Throwable $e) {
            redirect_to_computer($applicationId, ['error' => 'login-failed']);
        }

        $threshold = max((int) ($loginTarget['status']['heartbeat_interval_seconds'] ?? 0), 7);
        $statusSummary = $loginTarget['status_summary'] ?? determine_status($loginTarget, $threshold);
        if (($statusSummary['state'] ?? null) !== 'online') {
            redirect_to_computer($applicationId, ['error' => 'login-offline']);
        }

        try {
            queue_remote_action(
                    $pdo,
                    $applicationId,
                    'LOGIN_USER',
                    [
                            'source' => 'dashboard',
                            'queued_at' => gmdate('c'),
                            'panel_source' => true,
                            'username' => $loginUsername,
                            'credential' => $loginSecret,
                            'credential_type' => $loginSecretTypeNormalized,
                    ],
                    'panel'
            );
            redirect_to_computer($applicationId, ['notice' => 'login-queued']);
        } catch (ComputerPermissionException $e) {
            redirect_to_computer($applicationId, ['error' => 'manage-locked']);
        } catch (Throwable $e) {
            redirect_to_computer($applicationId, ['error' => 'login-failed']);
        }
    } elseif ($formAction === 'wake_computer') {
        try {
            $wakeTarget = fetch_computer($pdo, $applicationId);
        } catch (Throwable $e) {
            redirect_to_computer($applicationId, ['error' => 'wol-failed']);
        }

        $threshold = max((int) ($wakeTarget['status']['heartbeat_interval_seconds'] ?? 0), 7);
        $statusSummary = $wakeTarget['status_summary'] ?? determine_status($wakeTarget, $threshold);
        if (($statusSummary['state'] ?? null) !== 'offline') {
            redirect_to_computer($applicationId, ['error' => 'wol-online']);
        }

        try {
            $wakeContext = $wakeTarget['wake_on_lan'] ?? compute_wake_on_lan_context($pdo, $wakeTarget);
        } catch (Throwable $e) {
            $wakeContext = normalize_wake_on_lan_context(null);
        }

        $sources = is_array($wakeContext['sources'] ?? null) ? $wakeContext['sources'] : [];
        $panelAvailable = !empty($wakeContext['panel_source']);

        if (!$panelAvailable && empty($sources)) {
            redirect_to_computer($applicationId, ['error' => 'wol-no-sources']);
        }

        $queuedCount = 0;
        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }
            $sourceAppId = isset($source['application_id']) ? trim((string) $source['application_id']) : '';
            if ($sourceAppId === '') {
                continue;
            }

            try {
                queue_remote_action(
                        $pdo,
                        $sourceAppId,
                        'WAKE_REMOTE_COMPUTER',
                        [
                                'source' => 'dashboard',
                                'queued_at' => gmdate('c'),
                                'panel_source' => true,
                                'source_kind' => 'panel',
                                'target_application_id' => $applicationId,
                                'target_display_name' => $wakeContext['target']['display_name'] ?? null,
                                'target_public_ip' => $wakeContext['target']['public_ip'] ?? null,
                                'target_local_ip' => $wakeContext['target']['local_ip'] ?? null,
                                'target_local_ips' => $wakeContext['target']['local_ips'] ?? [],
                                'target_mac_addresses' => $wakeContext['target']['mac_addresses'] ?? [],
                        ],
                        'panel'
                );
                $queuedCount++;
            } catch (ComputerPermissionException $e) {
                continue;
            } catch (Throwable $e) {
                continue;
            }
        }

        $panelAttempted = false;
        $panelSucceeded = false;
        if ($panelAvailable) {
            $panelAttempted = true;
            try {
                $panelSucceeded = wake_on_lan_dispatch_from_panel($wakeContext);
            } catch (Throwable) {
                $panelSucceeded = false;
            }
        }

        if ($queuedCount === 0 && !$panelSucceeded) {
            if ($panelAttempted) {
                redirect_to_computer($applicationId, ['error' => 'wol-panel-failed']);
            }
            redirect_to_computer($applicationId, ['error' => 'wol-no-sources']);
        }

        if ($panelSucceeded && $queuedCount > 0) {
            redirect_to_computer($applicationId, ['notice' => 'wol-panel-agents']);
        }

        if ($panelSucceeded) {
            redirect_to_computer($applicationId, ['notice' => 'wol-panel']);
        }

        if ($panelAttempted && !$panelSucceeded && $queuedCount > 0) {
            redirect_to_computer($applicationId, ['notice' => 'wol-panel-partial']);
        }

        redirect_to_computer($applicationId, ['notice' => 'wol-queued']);
    } elseif ($formAction === 'toggle_mouse_lock') {
        $targetState = strtolower(trim((string) ($_POST['target_state'] ?? 'lock')));
        $desired = $targetState === 'unlock' ? 'unlock' : 'lock';
        $actionType = $desired === 'lock' ? 'LOCK_MOUSE' : 'UNLOCK_MOUSE';
        $agentId = null;
        try {
            $agentId = resolve_agent_id($pdo, $applicationId);
        } catch (Throwable) {
            $agentId = null;
        }

        try {
            queue_remote_action(
                    $pdo,
                    $applicationId,
                    $actionType,
                    [
                            'source' => 'dashboard',
                            'queued_at' => gmdate('c'),
                            'requested_state' => $desired,
                    ],
                    'panel'
            );
            if ($agentId !== null) {
                try {
                    locks_save_state($pdo, $agentId, ['mouse_locked' => $desired === 'lock'], null, null);
                } catch (Throwable) {
                    /* Ignore storage errors. */
                }
            }
            $noticeKey = $desired === 'lock' ? 'mouse-lock-queued' : 'mouse-unlock-queued';
            redirect_to_computer($applicationId, ['notice' => $noticeKey]);
        } catch (ComputerPermissionException $e) {
            redirect_to_computer($applicationId, ['error' => 'manage-locked']);
        } catch (Throwable $e) {
            $errorKey = $desired === 'lock' ? 'mouse-lock-failed' : 'mouse-unlock-failed';
            redirect_to_computer($applicationId, ['error' => $errorKey]);
        }
    } elseif ($formAction === 'toggle_keyboard_lock') {
        $targetState = strtolower(trim((string) ($_POST['target_state'] ?? 'lock')));
        $desired = $targetState === 'unlock' ? 'unlock' : 'lock';
        $actionType = $desired === 'lock' ? 'LOCK_KEYBOARD' : 'UNLOCK_KEYBOARD';
        $agentId = null;
        try {
            $agentId = resolve_agent_id($pdo, $applicationId);
        } catch (Throwable) {
            $agentId = null;
        }

        try {
            queue_remote_action(
                    $pdo,
                    $applicationId,
                    $actionType,
                    [
                            'source' => 'dashboard',
                            'queued_at' => gmdate('c'),
                            'requested_state' => $desired,
                    ],
                    'panel'
            );
            if ($agentId !== null) {
                try {
                    locks_save_state($pdo, $agentId, ['keyboard_locked' => $desired === 'lock'], null, null);
                } catch (Throwable) {
                    /* Ignore storage errors. */
                }
            }
            $noticeKey = $desired === 'lock' ? 'keyboard-lock-queued' : 'keyboard-unlock-queued';
            redirect_to_computer($applicationId, ['notice' => $noticeKey]);
        } catch (ComputerPermissionException $e) {
            redirect_to_computer($applicationId, ['error' => 'manage-locked']);
        } catch (Throwable $e) {
            $errorKey = $desired === 'lock' ? 'keyboard-lock-failed' : 'keyboard-unlock-failed';
            redirect_to_computer($applicationId, ['error' => $errorKey]);
        }
    } elseif ($formAction === 'lock_computer_apply') {
        $agentId = null;
        try {
            $agentId = resolve_agent_id($pdo, $applicationId);
        } catch (Throwable) {
            $agentId = null;
        }

        try {
            $configuration = lockscreen_build_configuration($_POST, $_FILES);
        } catch (Throwable $e) {
            redirect_to_computer($applicationId, ['error' => 'lock-config-invalid']);
        }

        try {
            queue_remote_action(
                    $pdo,
                    $applicationId,
                    'LOCK_COMPUTER',
                    [
                            'source' => 'dashboard',
                            'queued_at' => gmdate('c'),
                            'configuration' => $configuration,
                    ],
                    'panel'
            );
            if ($agentId !== null) {
                try {
                    locks_save_state($pdo, $agentId, ['computer_locked' => true], $configuration, null);
                } catch (Throwable) {
                    /* Ignore storage errors. */
                }
            }
            redirect_to_computer($applicationId, ['notice' => 'computer-lock-queued']);
        } catch (ComputerPermissionException $e) {
            redirect_to_computer($applicationId, ['error' => 'manage-locked']);
        } catch (Throwable $e) {
            redirect_to_computer($applicationId, ['error' => 'computer-lock-failed']);
        }
    } elseif ($formAction === 'unlock_computer_lock') {
        $agentId = null;
        try {
            $agentId = resolve_agent_id($pdo, $applicationId);
        } catch (Throwable) {
            $agentId = null;
        }
        try {
            queue_remote_action(
                    $pdo,
                    $applicationId,
                    'UNLOCK_COMPUTER',
                    [
                            'source' => 'dashboard',
                            'queued_at' => gmdate('c'),
                    ],
                    'panel'
            );
            if ($agentId !== null) {
                try {
                    locks_save_state($pdo, $agentId, ['computer_locked' => false], null, null);
                } catch (Throwable) {
                    /* Ignore storage errors. */
                }
            }
            redirect_to_computer($applicationId, ['notice' => 'computer-unlock-queued']);
        } catch (ComputerPermissionException $e) {
            redirect_to_computer($applicationId, ['error' => 'manage-locked']);
        } catch (Throwable $e) {
            redirect_to_computer($applicationId, ['error' => 'computer-unlock-failed']);
        }
    } elseif ($formAction === 'request_admin_privileges') {
        try {
            queue_remote_action(
                    $pdo,
                    $applicationId,
                    'REQUEST_ADMIN_PRIVILEGES',
                    [
                            'source' => 'dashboard',
                            'queued_at' => gmdate('c'),
                    ],
                    'panel'
            );
            redirect_to_computer($applicationId, ['notice' => 'admin-queued']);
        } catch (ComputerPermissionException $e) {
            redirect_to_computer($applicationId, ['error' => 'manage-locked']);
        } catch (Throwable $e) {
            redirect_to_computer($applicationId, ['error' => 'admin-command-failed']);
        }
    } else {
        redirect_to_computer($applicationId, ['error' => 'unknown-form']);
    }
}

$computer = null;
if ($pdo) {
    try {
        $computer = fetch_computer($pdo, $applicationId);
    } catch (Throwable $exception) {
        remoteaccessor_render_error(
                'Błąd bazy danych',
                'Nie udało się pobrać informacji o komputerze.',
                500,
                $exception,
                null,
                null,
                remoteaccessor_url()
        );
    }
}

if (!$computer) {
    $computer = [
            'application_id' => $applicationId,
            'computer_name' => 'Nieznany komputer',
            'status_summary' => [
                    'state' => 'unknown',
                    'label' => 'Brak danych',
                    'last_status' => null,
                    'last_heartbeat' => null,
                    'status_changed_at' => null,
                    'is_stale' => false,
                    'threshold' => 7,
            ],
            'permissions' => default_computer_permissions(),
    ];
}

$permissions = $computer['permissions'] ?? default_computer_permissions();
$isLockdown = !empty($permissions['global_lockdown']);
$canManage = (bool) ($permissions['can_manage'] ?? true);
$canRename = (bool) ($permissions['can_rename'] ?? true);
$canAccessHome = (bool) ($permissions['home_access'] ?? true);
$canManageAutostart = (bool) ($permissions['can_manage_autostart'] ?? true);
$canRequestAdmin = (bool) ($permissions['can_request_admin'] ?? true);
$showManagePanel = (bool) ($permissions['home_manage_panel_visible'] ?? true);
$showAutostartControl = (bool) ($permissions['home_autostart_visible'] ?? true);
$showAdminRequestControl = (bool) ($permissions['home_admin_request_visible'] ?? true);
$showRenameControl = (bool) ($permissions['home_rename_visible'] ?? true);
$allowAgentInfo = (bool) ($permissions['home_agent_info'] ?? true);
$showAgentInfoSection = (bool) ($permissions['home_agent_info_visible'] ?? true);
$allowCredentials = (bool) ($permissions['home_credentials'] ?? true);
$showCredentialsSection = (bool) ($permissions['home_credentials_visible'] ?? true);
$allowMetadata = (bool) ($permissions['home_metadata'] ?? true);
$showMetadataSection = (bool) ($permissions['home_metadata_visible'] ?? true);
$mediaZoneAllowed = (bool) ($permissions['home_media_zone'] ?? true);
$fileManagerAccess = (bool) ($permissions['file_manager_access'] ?? true);
$fileManagerDownload = (bool) ($permissions['file_manager_download'] ?? true);
$fileManagerUpload = (bool) ($permissions['file_manager_upload'] ?? true);
$fileManagerDelete = (bool) ($permissions['file_manager_delete'] ?? true);
$fileManagerRename = (bool) ($permissions['file_manager_rename'] ?? true);
$fileManagerCreate = (bool) ($permissions['file_manager_create'] ?? true);
$fileManagerOpenText = (bool) ($permissions['file_manager_open_text'] ?? true);
$fileManagerEditText = (bool) ($permissions['file_manager_edit_text'] ?? true);
$fileManagerOpenMedia = (bool) ($permissions['file_manager_open_media'] ?? true);

if ($isLockdown) {
    $canManage = false;
    $canRename = false;
    $canRequestAdmin = false;
    $fileManagerAccess = false;
    $fileManagerDownload = false;
    $fileManagerUpload = false;
    $fileManagerDelete = false;
    $fileManagerRename = false;
    $fileManagerCreate = false;
    $fileManagerOpenText = false;
    $fileManagerEditText = false;
    $fileManagerOpenMedia = false;
}

if (!$canAccessHome) {
    $canManage = false;
    $canRename = false;
    $canRequestAdmin = false;
    $showManagePanel = false;
    $showAutostartControl = false;
    $showAdminRequestControl = false;
    $showRenameControl = false;
    $showAgentInfoSection = false;
    $showCredentialsSection = false;
    $showMetadataSection = false;
    $allowAgentInfo = false;
    $allowCredentials = false;
    $allowMetadata = false;
    $mediaZoneAllowed = false;
    $fileManagerAccess = false;
    $fileManagerDownload = false;
    $fileManagerUpload = false;
    $fileManagerDelete = false;
    $fileManagerRename = false;
    $fileManagerCreate = false;
    $fileManagerOpenText = false;
    $fileManagerEditText = false;
    $fileManagerOpenMedia = false;
}

$lockState = [];
if (isset($computer['locks']) && is_array($computer['locks'])) {
    $lockState = $computer['locks'];
}
$mouseLocked = (bool) ($lockState['mouse_locked'] ?? false);
$keyboardLocked = (bool) ($lockState['keyboard_locked'] ?? false);
$computerLocked = (bool) ($lockState['computer_locked'] ?? false);
$lockMessageDefault = '';
$lockLines = [];
$lockTextColor = '#111827';
$lockBackgroundMode = 'solid';
$lockBackgroundColor = '#0f172a';
$lockGradientType = 'linear';
$lockGradientStart = '#0f172a';
$lockGradientEnd = '#1e293b';
$lockGradientAngle = 135;
$lockImageMode = 'none';
$lockImageUrl = '';
$showGradientControls = false;
$lockMessageFontSize = 42;
$lockLineFontSize = 24;

try {
    $lockOverlayJson = htmlspecialchars(json_encode(new stdClass(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES);
} catch (Throwable) {
    $lockOverlayJson = '{}';
}

try {
    $lockLinesJson = htmlspecialchars(json_encode([], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES);
} catch (Throwable) {
    $lockLinesJson = '[]';
}

$canUseTerminal = $canManage && !$isLockdown && $canAccessHome;
$canUseFileManager = !$isLockdown && $canAccessHome && $fileManagerAccess;
$canUseInternet = !$isLockdown && $canAccessHome;

$status = $computer['status_summary'];
$timezone = $computer['display_timezone'] ?? $computer['timezone'] ?? null;
$lastHeartbeat = format_datetime($status['last_heartbeat'], $timezone);
$lastHeartbeatAgo = diff_for_humans($status['last_heartbeat']);
$lastHeartbeatIso = isset($status['last_heartbeat']) && $status['last_heartbeat'] instanceof DateTimeImmutable
        ? $status['last_heartbeat']->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)
        : null;
$statusChangedAt = format_datetime($status['status_changed_at'], $timezone);
$statusChangedAtIso = isset($status['status_changed_at']) && $status['status_changed_at'] instanceof DateTimeImmutable
        ? $status['status_changed_at']->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)
        : null;
$statusChangedAgo = diff_for_humans($status['status_changed_at']);
[$lat, $lng] = explode_loc($computer['loc'] ?? $computer['location'] ?? null);
$ipAddress = $computer['ip'] ?? $computer['ip_address'] ?? $computer['public_ip'] ?? null;
$geoApprox = null;

if ((!$lat || !$lng) && $ipAddress) {
    $geoApprox = approximate_location_from_ip($ipAddress);
    if ($geoApprox) {
        $lat = $lat ?: ($geoApprox['latitude'] ?? null);
        $lng = $lng ?: ($geoApprox['longitude'] ?? null);
    }
}

$locationParts = array_filter([
        $computer['city'] ?? null,
        $computer['region'] ?? null,
        $computer['country'] ?? null,
]);

if (!$locationParts && $geoApprox) {
    $locationParts = array_filter([
            $geoApprox['city'] ?? null,
            $geoApprox['region'] ?? null,
            $geoApprox['country'] ?? null,
    ]);
}

$locationLabel = $locationParts ? implode(', ', $locationParts) : null;
$mapBaseUrl = ($lat && $lng) ? 'https://www.google.com/maps?q=' . rawurlencode($lat . ',' . $lng) : null;

$preferredTimezone = $computer['display_timezone'] ?? $computer['timezone'] ?? null;

$hardware = [
    'System operacyjny' => 'Brak danych',
    'Procesor' => 'Brak danych',
    'Grafika' => 'Brak danych',
    'RAM' => 'Brak danych',
    'Monitory' => 'Brak danych',
];

$cpuName = $computer['cpu_name'] ?? $computer['cpu'] ?? null;
if (!empty($cpuName)) {
    $hardware['Procesor'] = $cpuName;
}
$gpuName = $computer['gpu_name'] ?? $computer['gpu'] ?? null;
if (!empty($gpuName)) {
    $hardware['Grafika'] = $gpuName;
}
$ramLabel = format_ram_mb($computer['ram_mb'] ?? null);
if ($ramLabel) {
    $hardware['RAM'] = $ramLabel;
}
$osParts = array_filter([
        $computer['os_name'] ?? null,
        $computer['os_version'] ?? null,
]);
if ($osParts) {
    $hardware['System operacyjny'] = implode(' ', $osParts);
}

$monitors = normalize_monitor_payload($computer['monitors'] ?? null);
$monitorCount = $computer['monitor_count'] ?? null;
$monitorSummary = summarize_monitors_for_hardware($monitors, $monitorCount);
if ($monitorSummary !== null) {
    $hardware['Monitory'] = $monitorSummary;
}

$exposedMeta = $computer;
unset($exposedMeta['status'], $exposedMeta['status_summary'], $exposedMeta['search_index'], $exposedMeta['permissions']);

$metaRows = [];
$skipMetaKeys = [
        'token','id','custom_display_name','computer_name','application_id','status','status_summary',
        'loc','location','latitude','longitude','city','region','country',
        'ip','ip_address','public_ip','local_ip','local_ip_addresses','local_ips_json','timezone','display_timezone',
        'cpu','cpu_name','gpu','gpu_name','ram_mb','os','os_name','os_version','agent_version','agent_is_admin','agent_autostart','agent_autostart_enabled','map_url','current_user','local_users','local_users_json',
        'gps','gps_location','gps_latitude','gps_longitude','gps_accuracy','gps_accuracy_m','gps_captured_at','gps_updated_at','gps_module','gps_module_name','gps_city','gps_region','gps_country','gps_location_json','gps_supported',
];
$skipMetaLabels = array_map('mb_strtolower', [
        'Lokalizacja','Strefa czasowa','Współrzędne','Adres IP',
        'cpu','cpu_name','gpu','gpu_name','ram','ram_mb','os','os_name','os_version','agent_version','agent_is_admin','agent_autostart','agent_autostart_enabled','map_url','hardware_collected_at','collected_at','readme','gps','gps module','gps_module','gps_module_name','gps location','gps_location','gps supported',
]);

$addMetaRow = static function (string $label, string $value) use (&$metaRows, $skipMetaLabels): void {
    $label = trim($label);
    $value = trim($value);
    if ($label === '' || $value === '') {
        return;
    }
    $normalized = mb_strtolower($label);
    if (in_array($normalized, $skipMetaLabels, true)) {
        return;
    }
    foreach ($metaRows as $row) {
        if (mb_strtolower((string) $row['label']) === $normalized) {
            return;
        }
    }
    $metaRows[] = ['label' => $label, 'value' => $value];
};

$publicIpMeta = $computer['public_ip'] ?? $computer['ip_address'] ?? null;
if ($publicIpMeta) {
    $addMetaRow('Adres IP (publiczny)', (string) $publicIpMeta);
}

$localIpMeta = $computer['local_ip'] ?? null;
if ($localIpMeta) {
    $addMetaRow('Adres IP (lokalny)', (string) $localIpMeta);
}

if (!empty($computer['local_ip_addresses']) && is_array($computer['local_ip_addresses'])) {
    $localIps = [];
    foreach ($computer['local_ip_addresses'] as $candidate) {
        $trimmed = trim((string) $candidate);
        if ($trimmed !== '' && !in_array($trimmed, $localIps, true)) {
            $localIps[] = $trimmed;
        }
    }
    if ($localIps) {
        $label = count($localIps) > 1 ? 'Adresy IP (lokalne)' : 'Adres IP (lokalny)';
        if (count($localIps) > 1 || empty($localIpMeta) || $localIps[0] !== $localIpMeta) {
            $addMetaRow($label, implode(', ', $localIps));
        }
    }
}

foreach ($exposedMeta as $key => $value) {
    if (in_array($key, $skipMetaKeys, true)) {
        continue;
    }

    if (is_string($key) && str_ends_with($key, '_json') && is_string($value)) {
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $decoded = null;
        }
        if (is_array($decoded)) {
            foreach (flatten_metadata_array($decoded) as $label => $flatValue) {
                if (in_array(mb_strtolower($label), $skipMetaLabels, true)) {
                    continue;
                }
                $addMetaRow(ucwords((string) $label), (string) $flatValue);
            }
        }
        continue;
    }

    if (is_array($value)) {
        foreach (flatten_metadata_array($value) as $label => $flatValue) {
            $addMetaRow(ucwords((string) $label), (string) $flatValue);
        }
        continue;
    }

    if ($value === null || $value === '') {
        continue;
    }

    $addMetaRow(ucwords(str_replace(['_', '-'], ' ', (string) $key)), (string) $value);
}

$customName = $computer['custom_display_name'] ?? null;
$baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Komputer';
$displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;

$agentInstalledAt = isset($computer['created_at']) ? parse_datetime((string) $computer['created_at']) : null;
$agentInstalledIso = $agentInstalledAt ? $agentInstalledAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM) : null;
$preferredTz = $computer['display_timezone'] ?? $computer['timezone'] ?? null;
$agentInstalledLabel = $agentInstalledAt ? format_datetime($agentInstalledAt, $preferredTz) : null;
$agentIsAdmin = array_key_exists('agent_is_admin', $computer) ? (bool) $computer['agent_is_admin'] : null;
$agentAutostart = array_key_exists('agent_autostart_enabled', $computer) ? (bool) $computer['agent_autostart_enabled'] : null;
$normalizedStatus = strtolower((string) ($status['state'] ?? ''));
$isOffline = $normalizedStatus === 'offline';
$offlineReasonLabel = remoteaccessor_format_offline_reason($status['offline_reason'] ?? null);
$offlineHeartbeatLabel = $lastHeartbeat ?: null;
$offlineHeartbeatMessage = $offlineHeartbeatLabel
        ? 'Ostatni heartbeat: ' . $offlineHeartbeatLabel . '.'
        : 'Brak danych o ostatnim heartbeat.';
$agentInfo = [
        'version' => $computer['agent_version'] ?? null,
        'installed_at' => $agentInstalledAt,
        'installed_iso' => $agentInstalledIso,
        'installed_label' => $agentInstalledLabel,
        'is_admin' => $agentIsAdmin,
        'autostart_enabled' => $agentAutostart,
];

$currentUserName = '';
if ($status['state'] === 'online' && $status['last_heartbeat'] instanceof DateTimeImmutable) {
    $currentUserName = isset($computer['current_user']) ? trim((string) $computer['current_user']) : '';
}

$currentUserNormalized = $currentUserName !== ''
        ? ((function_exists('mb_strtolower') ? mb_strtolower($currentUserName) : strtolower($currentUserName)))
        : '';
$currentUserKnown = $currentUserName !== '' && !in_array($currentUserNormalized, ['nieokreślono', 'unknown'], true);
$currentUserLabel = $currentUserKnown ? $currentUserName : 'Nieokreślono';

$localUsersList = [];
if (!empty($computer['local_users']) && is_array($computer['local_users'])) {
    $localUserMap = [];
    foreach ($computer['local_users'] as $candidate) {
        $normalized = trim((string) $candidate);
        if ($normalized === '') {
            continue;
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($normalized) : strtolower($normalized);
        if (!array_key_exists($key, $localUserMap)) {
            $localUserMap[$key] = $normalized;
        }
    }
    if ($localUserMap) {
        ksort($localUserMap, SORT_NATURAL | SORT_FLAG_CASE);
        $localUsersList = array_values($localUserMap);
    }
}

$wakeContext = normalize_wake_on_lan_context($computer['wake_on_lan'] ?? null);
$wakeSourceCount = isset($wakeContext['source_count']) ? (int) $wakeContext['source_count'] : count($wakeContext['sources'] ?? []);
$wakeAgentSourcesAvailable = !empty($wakeContext['agent_sources_available']) && $wakeSourceCount > 0;
$wakePanelAvailable = !empty($wakeContext['panel_source']);
$wakeButtonEnabled = $canManage && $isOffline && ($wakeAgentSourcesAvailable || $wakePanelAvailable);
$wakeSummaryEmpty = 'Brak aktywnych komputerów w tej sieci, które mogłyby wysłać sygnał Wake-on-LAN.';
$wakeSummarySingle = 'Dostępny 1 komputer w tej sieci może wysłać sygnał Wake-on-LAN.';
$wakeSummaryMultiTemplate = 'Dostępne komputery w tej sieci: %d.';
$wakeSummaryPanelAndPeers = 'Panel oraz dostępne komputery w tej sieci: %d.';
if ($wakePanelAvailable && $wakeAgentSourcesAvailable) {
    $wakeSummaryText = sprintf($wakeSummaryPanelAndPeers, $wakeSourceCount);
} elseif ($wakeAgentSourcesAvailable) {
    if ($wakeSourceCount === 1) {
        $wakeSummaryText = $wakeSummarySingle;
    } elseif ($wakeSourceCount > 1) {
        $wakeSummaryText = sprintf($wakeSummaryMultiTemplate, $wakeSourceCount);
    } else {
        $wakeSummaryText = $wakeSummaryEmpty;
    }
} else {
    $wakeSummaryText = $wakeSummaryEmpty;
}
$wakeDisabledOfflineMessage = 'W sieci agentów brak komputera, który mógłby wysłać sygnał Wake-on-LAN.';
$wakeDisabledOnlineMessage = 'Wake-on-LAN jest dostępne tylko, gdy komputer jest offline.';
$wakeDisabledGenericMessage = 'Sygnał Wake-on-LAN jest obecnie niedostępny.';

try {
    $wakeClientData = json_encode($wakeContext, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable) {
    $wakeClientData = json_encode(normalize_wake_on_lan_context(null));
}

$agentAutostartMode = null;
$agentAutostartState = 'unknown';
$agentAutostartLabel = 'Brak danych o autostarcie.';
$canUseAdminAutostart = $agentIsAdmin === true;

$updateStatus = $pdo ? agent_updates_compute_status($pdo, $agentInfo['version'] ?? null) : [
        'is_latest' => true,
        'requires_attention' => false,
        'latest' => null,
        'recommended' => null,
        'pending' => [],
];
$latestAgentUpdate = serialize_agent_update_entry($updateStatus['latest'] ?? null);
$recommendedAgentUpdate = serialize_agent_update_entry($updateStatus['recommended'] ?? null);
$pendingAgentUpdatesRaw = is_array($updateStatus['pending'] ?? null) ? $updateStatus['pending'] : [];
$pendingAgentUpdates = [];
foreach ($pendingAgentUpdatesRaw as $update) {
    $formatted = serialize_agent_update_entry($update);
    if ($formatted) {
        $pendingAgentUpdates[] = $formatted;
    }
}
$agentHasLatestVersion = !empty($updateStatus['is_latest']);
$agentUpdateRequiresAttention = !empty($updateStatus['requires_attention']);
$agentUpdateIndicatorClass = $agentHasLatestVersion
        ? 'agent-version-status-button--ok'
        : 'agent-version-status-button--outdated';
$agentUpdateIndicatorTitle = $agentHasLatestVersion
        ? 'Agent posiada najnowszą dostępną wersję.'
        : 'Dostępna jest nowsza wersja agenta.';
$agentUpdateIndicatorText = $agentHasLatestVersion
        ? 'Wersja aktualna'
        : 'Wymaga aktualizacji';

$modalUpdates = $pendingAgentUpdates;

$targetAgentUpdate = $recommendedAgentUpdate ?: $latestAgentUpdate;
$agentUpdateTargetVersion = null;
$agentUpdateTargetReleasedLabel = null;
if ($targetAgentUpdate) {
    $targetVersionRaw = isset($targetAgentUpdate['version']) ? trim((string) $targetAgentUpdate['version']) : '';
    $agentUpdateTargetVersion = $targetVersionRaw !== '' ? $targetVersionRaw : null;
    $targetReleaseRaw = isset($targetAgentUpdate['released_label']) ? trim((string) $targetAgentUpdate['released_label']) : '';
    $agentUpdateTargetReleasedLabel = $targetReleaseRaw !== '' ? $targetReleaseRaw : null;
}
if (!$targetAgentUpdate && $pendingAgentUpdates) {
    $firstPending = reset($pendingAgentUpdates);
    if (is_array($firstPending)) {
        if (!$agentUpdateTargetVersion && isset($firstPending['version'])) {
            $pendingVersion = trim((string) $firstPending['version']);
            $agentUpdateTargetVersion = $pendingVersion !== '' ? $pendingVersion : $agentUpdateTargetVersion;
        }
        if (!$agentUpdateTargetReleasedLabel && isset($firstPending['released_label'])) {
            $pendingRelease = trim((string) $firstPending['released_label']);
            $agentUpdateTargetReleasedLabel = $pendingRelease !== '' ? $pendingRelease : $agentUpdateTargetReleasedLabel;
        }
    }
}

if ($agentUpdateRequiresAttention && $recommendedAgentUpdate) {
    $recommendedVersion = trim((string) ($recommendedAgentUpdate['version'] ?? ''));
    if ($recommendedVersion !== '') {
        $agentVersionMessage = 'Aktualizacja do wersji ' . $recommendedVersion . ' została oznaczona jako wymagana.';
    } else {
        $agentVersionMessage = 'Aktualizacja została oznaczona jako wymagana przez administratora.';
    }
} elseif (!$agentHasLatestVersion && $agentUpdateTargetVersion) {
    $agentVersionMessage = 'Dostępna jest aktualizacja do wersji ' . $agentUpdateTargetVersion . '.';
} else {
    $agentVersionMessage = 'Agent posiada najnowszą wersję.';
}

try {
    $updateClientData = json_encode([
            'is_latest' => $agentHasLatestVersion,
            'requires_attention' => $agentUpdateRequiresAttention,
            'latest' => $latestAgentUpdate,
            'recommended' => $recommendedAgentUpdate,
            'pending' => $pendingAgentUpdates,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable) {
    $updateClientData = json_encode([
            'is_latest' => true,
            'requires_attention' => false,
            'latest' => null,
            'recommended' => null,
            'pending' => [],
    ]);
}

$recommendedReleaseLabel = $recommendedAgentUpdate['released_label'] ?? null;
$latestReleaseLabel = $latestAgentUpdate['released_label'] ?? null;


if ($agentAutostart === true && $agentIsAdmin === true) {
    $agentAutostartMode = 'admin';
    $agentAutostartState = 'admin';
    $agentAutostartLabel = 'Tryb „Autostart Admin” jest włączony – agent działa jako usługa systemowa i startuje nawet bez zalogowanego użytkownika.';
} elseif ($agentAutostart === true) {
    $agentAutostartMode = 'user';
    $agentAutostartState = 'user';
    $agentAutostartLabel = 'Tryb „Autostart Non-Admin” jest włączony – agent uruchomi się po zalogowaniu standardowego użytkownika.';
} elseif ($agentAutostart === false) {
    $agentAutostartMode = 'disabled';
    $agentAutostartState = 'disabled';
    $agentAutostartLabel = 'Brak autostartu. Wybierz preferowany tryb i zapisz ustawienia.';
}

$agentInfo['autostart_mode'] = $agentAutostartMode;

if ($isOffline) {
    $agentInfo['is_admin'] = null;
}

$agentAdminBadge = format_agent_badge($agentInfo['is_admin'], 'Uruchomiony jako administrator', 'Brak uprawnień administratora');
$agentAutostartBadge = format_agent_badge($agentInfo['autostart_enabled'], 'Autostart włączony', 'Autostart wyłączony');

$adminControlState = 'ready';
if ($isOffline) {
    $adminControlState = 'offline';
} elseif ($agentInfo['is_admin'] === true) {
    $adminControlState = 'already-admin';
}

if (!$canManage || !$canRequestAdmin) {
    $adminControlState = 'blocked';
}

$adminButtonClasses = 'btn btn--ghost btn--small';
if ($adminControlState !== 'ready') {
    $adminButtonClasses .= ' is-disabled';
}

if (!$canManage && strpos($adminButtonClasses, 'is-disabled') === false) {
    $adminButtonClasses .= ' is-disabled';
}

$noticeKey = $_GET['notice'] ?? null;
$errorKey = $_GET['error'] ?? null;
$flash = null;

if ($noticeKey) {
    switch ($noticeKey) {
        case 'name-saved':
            $flash = ['type' => 'success', 'message' => 'Zapisano własną nazwę komputera.'];
            break;
        case 'command-queued':
            $command = isset($_GET['command']) ? strtolower((string) $_GET['command']) : '';
            $commandDefinition = $remoteCommandIndex[$command] ?? null;
            $message = $commandDefinition?->getSuccessMessage()
                    ?? 'Polecenie zostało wysłane. Agent wykona je po odebraniu.';
            $flash = ['type' => 'success', 'message' => $message];
            break;
        case 'login-queued':
            $flash = ['type' => 'success', 'message' => 'Polecenie zalogowania użytkownika zostało wysłane do agenta.'];
            break;
        case 'logout-queued':
            $flash = ['type' => 'success', 'message' => 'Polecenie natychmiastowego wylogowania zostało wysłane do agenta.'];
            break;
        case 'wol-queued':
            $flash = ['type' => 'success', 'message' => 'Sygnał Wake-on-LAN został przekazany do dostępnych komputerów w tej sieci.'];
            break;
        case 'wol-panel':
            $flash = ['type' => 'success', 'message' => 'Sygnał Wake-on-LAN został wysłany z panelu.'];
            break;
        case 'wol-panel-agents':
            $flash = ['type' => 'success', 'message' => 'Sygnał Wake-on-LAN został wysłany z panelu i przekazany do dostępnych komputerów w tej sieci.'];
            break;
        case 'wol-panel-partial':
            $flash = ['type' => 'info', 'message' => 'Sygnał Wake-on-LAN przekazano do dostępnych komputerów w sieci. Panel nie mógł wysłać własnego sygnału.'];
            break;
        case 'command-preview':
            $command = isset($_GET['command']) ? strtolower((string) $_GET['command']) : '';
            $commandDefinition = $remoteCommandIndex[$command] ?? null;
            $message = $commandDefinition?->getPreviewMessage()
                    ?? 'Ta funkcja będzie dostępna wkrótce.';
            $flash = ['type' => 'info', 'message' => $message];
            break;
        case 'admin-queued':
            $flash = ['type' => 'success', 'message' => 'Polecenie podniesienia uprawnień zostało wysłane do agenta.'];
            break;
        case 'mouse-lock-queued':
            $flash = ['type' => 'success', 'message' => 'Polecenie zablokowania myszy zostało dodane do kolejki.'];
            break;
        case 'mouse-unlock-queued':
            $flash = ['type' => 'success', 'message' => 'Polecenie odblokowania myszy zostało dodane do kolejki.'];
            break;
        case 'keyboard-lock-queued':
            $flash = ['type' => 'success', 'message' => 'Polecenie zablokowania klawiatury zostało dodane do kolejki.'];
            break;
        case 'keyboard-unlock-queued':
            $flash = ['type' => 'success', 'message' => 'Polecenie odblokowania klawiatury zostało dodane do kolejki.'];
            break;
        case 'computer-lock-queued':
            $flash = ['type' => 'success', 'message' => 'Konfiguracja blokady komputera została wysłana do agenta.'];
            break;
        case 'computer-unlock-queued':
            $flash = ['type' => 'success', 'message' => 'Polecenie odblokowania komputera zostało dodane do kolejki.'];
            break;
    }
}

if ($errorKey) {
    switch ($errorKey) {
        case 'db':
            $flash = ['type' => 'error', 'message' => 'Brak połączenia z bazą danych. Spróbuj ponownie później.'];
            break;
        case 'name-too-long':
            $flash = ['type' => 'error', 'message' => 'Własna nazwa może mieć maksymalnie 120 znaków.'];
            break;
        case 'name-save-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się zapisać własnej nazwy.'];
            break;
        case 'invalid-command':
            $flash = ['type' => 'error', 'message' => 'Nieprawidłowe polecenie.'];
            break;
        case 'command-failed':
            $command = isset($_GET['command']) ? strtolower((string) $_GET['command']) : '';
            $commandDefinition = $remoteCommandIndex[$command] ?? null;
            $label = $commandDefinition?->getLabel();
            $message = $label
                    ? 'Nie udało się dodać polecenia „' . $label . '” do kolejki.'
                    : 'Nie udało się dodać polecenia do kolejki.';
            $flash = ['type' => 'error', 'message' => $message];
            break;
        case 'login-missing-fields':
            $flash = ['type' => 'error', 'message' => 'Podaj nazwę użytkownika oraz hasło lub PIN.'];
            break;
        case 'login-offline':
            $flash = ['type' => 'error', 'message' => 'Agent jest offline. Logowanie użytkownika wymaga aktywnego połączenia.'];
            break;
        case 'login-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się wysłać polecenia logowania użytkownika. Spróbuj ponownie.'];
            break;
        case 'logout-offline':
            $flash = ['type' => 'error', 'message' => 'Agent jest offline. Wylogowanie użytkownika wymaga aktywnego połączenia.'];
            break;
        case 'logout-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się wysłać polecenia wylogowania użytkownika. Spróbuj ponownie.'];
            break;
        case 'wol-online':
            $flash = ['type' => 'info', 'message' => 'Komputer jest już online. Wake-on-LAN dostępne jest tylko dla komputerów offline.'];
            break;
        case 'wol-no-sources':
            $flash = ['type' => 'error', 'message' => 'W sieci agentów brak komputera, który mógłby wysłać sygnał Wake-on-LAN.'];
            break;
        case 'wol-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się wysłać sygnału Wake-on-LAN. Spróbuj ponownie później.'];
            break;
        case 'wol-panel-failed':
            $flash = ['type' => 'error', 'message' => 'Panel nie mógł wysłać sygnału Wake-on-LAN. Spróbuj ponownie później.'];
            break;
        case 'admin-command-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się wysłać polecenia podniesienia uprawnień.'];
            break;
        case 'name-locked':
            $flash = ['type' => 'info', 'message' => 'Zmiana nazwy została zablokowana przez administratora.'];
            break;
        case 'manage-locked':
            $flash = ['type' => 'info', 'message' => 'Zarządzanie tym komputerem jest obecnie zablokowane przez administratora.'];
            break;
        case 'mouse-lock-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się zablokować myszy. Spróbuj ponownie.'];
            break;
        case 'mouse-unlock-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się odblokować myszy.'];
            break;
        case 'keyboard-lock-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się zablokować klawiatury. Spróbuj ponownie.'];
            break;
        case 'keyboard-unlock-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się odblokować klawiatury.'];
            break;
        case 'computer-lock-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się wysłać blokady komputera.'];
            break;
        case 'computer-unlock-failed':
            $flash = ['type' => 'error', 'message' => 'Nie udało się wysłać polecenia odblokowania komputera.'];
            break;
        case 'lock-config-invalid':
            $flash = ['type' => 'error', 'message' => 'Konfiguracja ekranu blokady jest nieprawidłowa. Sprawdź wprowadzone dane.'];
            break;
        default:
            $flash = ['type' => 'error', 'message' => 'Wystąpił nieoczekiwany błąd.'];
            break;
    };
}

$stylesVersion = @filemtime(__DIR__ . '/assets/styles.css') ?: time();
$appScriptsVersion = @filemtime(__DIR__ . '/assets/app.js') ?: time();
$detailsVersion = @filemtime(__DIR__ . '/assets/details.js') ?: time();
$generatedAt = new DateTimeImmutable('now');
$basePath = remoteaccessor_base_path();
$defaultIconPng = remoteaccessor_asset('img/logo.png');
$defaultIconIco = remoteaccessor_asset('img/logo.ico');
$computerIconUrl = $defaultIconPng;
$computerIconIco = $defaultIconIco;
if ($onboardingData) {
    if (!empty($onboardingData['icon_path'])) {
        $computerIconUrl = remoteaccessor_asset((string) $onboardingData['icon_path']);
        $computerIconIco = $computerIconUrl;
    } elseif (!empty($onboardingData['icon_link'])) {
        $computerIconUrl = (string) $onboardingData['icon_link'];
        $computerIconIco = $computerIconUrl;
    }
}
$applicationIdQuery = urlencode($computer['application_id']);
$panelUrl = remoteaccessor_url('index.php');
$notificationsUrl = remoteaccessor_url('Komunikaty/index.php') . '?application_id=' . $applicationIdQuery;
$terminalUrl = remoteaccessor_url('Terminal/index.php') . '?application_id=' . $applicationIdQuery;
$performanceUrl = remoteaccessor_url('Performance/index.php') . '?application_id=' . $applicationIdQuery;
$fileManagerUrl = remoteaccessor_url('FileManager/index.php') . '?application_id=' . $applicationIdQuery;
$internetUrl = remoteaccessor_url('Internet/index.php') . '?application_id=' . $applicationIdQuery;
$logErrorsUrl = remoteaccessor_url('LogErrors/index.php') . '?application_id=' . $applicationIdQuery;
$pageCsrf = auth_generate_csrf();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars($computerIconIco, ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars($computerIconUrl, ENT_QUOTES) ?>">
    <title><?= htmlspecialchars($displayName) ?> – RemoteAccessor</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccessor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptsVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(remoteaccessor_asset('details.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $detailsVersion) ?>"></script>
</head>
<body class="layout layout--details<?= $isPanelApp ? ' layout--panel-app' : '' ?>"
      data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>"
      data-csrf="<?= htmlspecialchars($pageCsrf, ENT_QUOTES) ?>"
      data-application-id="<?= htmlspecialchars($computer['application_id']) ?>"
      data-refresh-url="<?= htmlspecialchars(remoteaccessor_url('API/inventory.php'), ENT_QUOTES) ?>?application_id=<?= urlencode($computer['application_id']) ?>"
      data-admin-request-url="<?= htmlspecialchars(remoteaccessor_url('API/request_admin_privileges.php'), ENT_QUOTES) ?>"
      data-autostart-url="<?= htmlspecialchars(remoteaccessor_url('API/autostart.php'), ENT_QUOTES) ?>"
      data-agent-update-url="<?= htmlspecialchars(remoteaccessor_url('API/agent_update.php'), ENT_QUOTES) ?>"
      data-status-state="<?= htmlspecialchars(strtolower((string) ($status['state'] ?? 'unknown'))) ?>"
      data-home-access="<?= $canAccessHome ? 'true' : 'false' ?>"
      data-can-manage="<?= $canManage ? 'true' : 'false' ?>"
      data-agent-autostart-enabled="<?= $agentAutostart === null ? '' : ($agentAutostart ? 'true' : 'false') ?>"
      data-agent-autostart-admin="<?= $agentIsAdmin === null ? '' : ($agentIsAdmin ? 'true' : 'false') ?>"
      data-update-info='<?= htmlspecialchars((string) $updateClientData, ENT_QUOTES) ?>'
      data-agent-update-required="<?= $agentUpdateRequiresAttention ? 'true' : 'false' ?>"
      data-wol='<?= htmlspecialchars((string) $wakeClientData, ENT_QUOTES) ?>'
      data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
<?php remoteaccessor_render_block_notice(); ?>
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo topbar__logo--image">
            <img src="<?= htmlspecialchars($computerIconUrl, ENT_QUOTES) ?>" alt="RemoteAccessor" loading="lazy" />
        </div>
        <div>
            <h1 data-display-name><?= htmlspecialchars($displayName) ?></h1>
            <p>ID: <span data-application-id><?= htmlspecialchars($computer['application_id']) ?></span></p>
            <p class="topbar__alias<?= $customName ? '' : ' is-hidden' ?>" data-system-name>
                <?= $customName ? 'Nazwa systemowa: ' . htmlspecialchars($baseName) : '' ?>
            </p>
        </div>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Godzina i Data: <strong data-live-clock><?= htmlspecialchars($generatedAt->format('d.m.Y H:i:s')) ?></strong></span>
    </div>
    <nav class="topbar__actions">
        <a class="btn btn--ghost" href="<?= htmlspecialchars($panelUrl, ENT_QUOTES) ?>">&larr; Powrót do listy</a>
        <?php if ($isLockdown || !$canAccessHome): ?>
            <span class="btn is-disabled" aria-disabled="true">Panel komunikatów</span>
            <span class="btn is-disabled" aria-disabled="true">Terminal</span>
            <span class="btn is-disabled" aria-disabled="true">Menedżer plików</span>
            <span class="btn is-disabled" aria-disabled="true">Internet</span>
            <span class="btn is-disabled" aria-disabled="true">Logi/Błędy</span>
            <span class="btn is-disabled" aria-disabled="true">Obciążenie</span>
        <?php else: ?>
            <a class="btn" href="<?= htmlspecialchars($notificationsUrl, ENT_QUOTES) ?>">Panel komunikatów</a>
            <?php if ($canUseTerminal): ?>
                <a class="btn" href="<?= htmlspecialchars($terminalUrl, ENT_QUOTES) ?>">Terminal</a>
            <?php else: ?>
                <span class="btn is-disabled" aria-disabled="true">Terminal</span>
            <?php endif; ?>
            <?php if ($canUseFileManager): ?>
                <a class="btn" href="<?= htmlspecialchars($fileManagerUrl, ENT_QUOTES) ?>">Menedżer plików</a>
            <?php else: ?>
                <span class="btn is-disabled" aria-disabled="true">Menedżer plików</span>
            <?php endif; ?>
            <?php if ($canUseInternet): ?>
                <a class="btn" href="<?= htmlspecialchars($internetUrl, ENT_QUOTES) ?>">Internet</a>
            <?php else: ?>
                <span class="btn is-disabled" aria-disabled="true">Internet</span>
            <?php endif; ?>
            <a class="btn" href="<?= htmlspecialchars($logErrorsUrl, ENT_QUOTES) ?>">Logi/Błędy</a>
            <a class="btn" href="<?= htmlspecialchars($performanceUrl, ENT_QUOTES) ?>">Obciążenie</a>
        <?php endif; ?>
    </nav>
</header>
<main class="details">
    <?php if ($flash): ?>
        <div
                class="alert alert--<?= htmlspecialchars($flash['type']) ?>"
                data-auto-dismiss="5000"
                data-flash-alert
                role="status"
        >
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endif; ?>
    <div data-alert-stack></div>
    <?php if ($isLockdown): ?>
        <section class="panel panel--lockdown">
            <header class="panel__header">
                <h2>Dostęp zablokowany</h2>
            </header>
            <div class="panel__body panel__body--lockdown">
                <p>Ten komputer jest obecnie całkowicie zablokowany przez administratora. Użytkownik zobaczy jedynie komunikat o blokadzie do czasu przywrócenia dostępu.</p>
                <p class="muted">Skontaktuj się z administratorem, aby ponownie włączyć uprawnienia lub zdjąć blokadę.</p>
            </div>
        </section>
    <?php elseif (!$canAccessHome): ?>
        <section class="panel panel--lockdown">
            <header class="panel__header">
                <h2>Dostęp wyłączony</h2>
            </header>
            <div class="panel__body panel__body--lockdown">
                <p>Dostęp do strony głównej tego komputera został wyłączony przez administratora.</p>
                <p class="muted">Skontaktuj się z administratorem, aby ponownie przyznać uprawnienia.</p>
            </div>
        </section>
    <?php else: ?>
        <section class="details__primary">
            <article class="panel" data-status-card>
                <details class="panel__drawer" data-panel-drawer open>
                    <summary class="panel__header panel__header--collapsible">
                        <h2 class="panel__drawer-title">Status systemu</h2>
                        <div class="panel__header-actions" data-stop-drawer-toggle>
                            <span class="status-chip status-chip--<?= htmlspecialchars($status['state']) ?>" data-status-chip><?= htmlspecialchars($status['label']) ?></span>
                            <button type="button" class="btn btn--ghost btn--small" data-refresh-status<?= $canManage ? '' : ' disabled aria-disabled="true"' ?>>Odśwież status</button>
                        </div>
                        <span class="drawer__chevron" aria-hidden="true"></span>
                    </summary>
                    <div class="panel__body panel__body--grid">
                        <div>
                            <span class="panel__label">Ostatni heartbeat</span>
                            <p class="panel__value" data-status-heartbeat>
                        <span data-status-heartbeat-value class="<?= $lastHeartbeat ? '' : 'is-hidden' ?>">
                            <?= $lastHeartbeat ? htmlspecialchars($lastHeartbeat) : '' ?>
                        </span>
                                <span class="muted <?= ($lastHeartbeat && $lastHeartbeatAgo) ? '' : 'is-hidden' ?>" data-status-heartbeat-diff<?= $lastHeartbeatIso ? ' data-relative="' . htmlspecialchars($lastHeartbeatIso) . '" data-relative-prefix=" " data-relative-suffix=" temu"' : '' ?>>
                            <?= ($lastHeartbeat && $lastHeartbeatAgo) ? htmlspecialchars($lastHeartbeatAgo) . ' temu' : '' ?>
                        </span>
                                <span class="muted <?= $lastHeartbeat ? 'is-hidden' : '' ?>" data-status-heartbeat-empty>brak danych</span>
                            </p>
                        </div>
                        <div>
                            <span class="panel__label">Zmiana statusu</span>
                            <p class="panel__value" data-status-changed>
                        <span data-status-changed-value class="<?= $statusChangedAt ? '' : 'is-hidden' ?>">
                            <?= $statusChangedAt ? htmlspecialchars($statusChangedAt) : '' ?>
                        </span>
                                <span class="muted <?= $statusChangedAt ? 'is-hidden' : '' ?>" data-status-changed-empty>brak danych</span>
                            </p>
                        </div>
                        <div>
                            <span class="panel__label">Próg offline</span>
                            <p class="panel__value"><?= (int) $status['threshold'] ?> s</p>
                        </div>
                        <div>
                            <span class="panel__label">Zalogowany użytkownik</span>
                            <p class="panel__value" data-status-user>
                                <span data-status-user-value><?= htmlspecialchars($currentUserLabel) ?></span>
                            </p>
                        </div>
                    </div>
                </details>
            </article>

            <article class="panel" data-location-panel>
                <details class="panel__drawer" data-panel-drawer open>
                    <summary class="panel__header panel__header--collapsible">
                        <h2 class="panel__drawer-title">Informacje o lokalizacji</h2>
                        <div class="panel__header-actions" data-stop-drawer-toggle>
                            <button type="button" class="btn btn--ghost btn--small" data-refresh-location<?= $canManage ? '' : ' disabled aria-disabled="true"' ?>>Odśwież lokalizację</button>
                        </div>
                        <span class="drawer__chevron" aria-hidden="true"></span>
                    </summary>

                    <div class="panel__body panel__body--grid">
                        <div>
                            <span class="panel__label">Lokalizacja</span>
                            <p class="panel__value" data-location-field="label" data-location-source="ip">
                                <span data-location-value class="<?= $locationLabel ? '' : 'is-hidden' ?>"><?= $locationLabel ? htmlspecialchars($locationLabel) : '' ?></span>
                                <span class="muted <?= $locationLabel ? 'is-hidden' : '' ?>" data-location-empty>brak danych</span>
                            </p>
                        </div>
                        <div>
                            <span class="panel__label">Strefa czasowa</span>
                            <p class="panel__value" data-location-field="timezone" data-location-source="ip">
                                <span data-location-value class="<?= $timezone ? '' : 'is-hidden' ?>"><?= $timezone ? htmlspecialchars($timezone) : '' ?></span>
                                <span class="muted <?= $timezone ? 'is-hidden' : '' ?>" data-location-empty>brak danych</span>
                            </p>
                        </div>
                        <div>
                            <span class="panel__label">Współrzędne</span>
                            <p class="panel__value" data-location-field="coordinates" data-location-source="ip">
                                <span data-location-value class="<?= ($lat && $lng) ? '' : 'is-hidden' ?>"><?= ($lat && $lng) ? htmlspecialchars((string) $lat) . ', ' . htmlspecialchars((string) $lng) : '' ?></span>
                                <span class="muted <?= ($lat && $lng) ? 'is-hidden' : '' ?>" data-location-empty>brak danych</span>
                            </p>
                        </div>
                        <div>
                            <span class="panel__label">Adres IP</span>
                            <p class="panel__value" data-location-field="ip" data-location-source="ip">
                                <span data-location-value class="<?= $ipAddress ? '' : 'is-hidden' ?>"><?= $ipAddress ? htmlspecialchars($ipAddress) : '' ?></span>
                                <span class="muted <?= $ipAddress ? 'is-hidden' : '' ?>" data-location-empty>brak danych</span>
                            </p>
                        </div>
                    </div>

                    <?php $initialMapUrl = $mapBaseUrl; ?>
                    <div
                            class="panel__map"
                            data-map
                            data-map-active-source="ip"
                            data-map-ip-url="<?= $mapBaseUrl ? htmlspecialchars($mapBaseUrl) : '' ?>"
                    >
                        <?php if ($initialMapUrl): ?>
                            <div class="panel__map-frame">
                                <iframe
                                        src="<?= htmlspecialchars($initialMapUrl . '&output=embed') ?>"
                                        loading="lazy"
                                        allowfullscreen
                                        referrerpolicy="no-referrer-when-downgrade"
                                        data-map-frame
                                        data-map-src="<?= htmlspecialchars($initialMapUrl . '&output=embed') ?>"
                                ></iframe>
                            </div>
                            <div class="panel__map-footer">
                                <p data-map-description>
                                    <strong data-map-title>Przybliżona lokalizacja</strong>
                                    <span data-map-context>
                                    <span data-map-context-ip class="<?= $ipAddress ? '' : 'is-hidden' ?>">
                                        na podstawie adresu IP <span data-map-ip><?= $ipAddress ? htmlspecialchars($ipAddress) : '' ?></span>
                                    </span>
                                </span>.
                                </p>
                                <a class="btn btn--ghost btn--small" href="<?= htmlspecialchars($initialMapUrl) ?>" target="_blank" rel="noopener" data-map-link>Otwórz w Mapach Google</a>
                            </div>
                        <?php else: ?>
                            <div class="panel__map-placeholder">
                                <div class="panel__map-grid">
                                    <div class="panel__map-cta">
                                        <h3>Brak danych lokalizacyjnych</h3>
                                        <p>Gdy agent przekaże publiczny adres IP, w tym miejscu pojawi się mapa.</p>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                    </div>
                </details>
            </article>

            <?php if ($showManagePanel): ?>
                <article class="panel panel--actions">
                    <details class="panel__drawer" data-panel-drawer open>
                        <summary class="panel__header panel__header--collapsible">
                            <h2 class="panel__drawer-title">Zarządzanie urządzeniem</h2>
                            <span class="drawer__chevron" aria-hidden="true"></span>
                        </summary>
                        <div class="panel__body panel__body--stack">
                            <?php if (!$canManage): ?>
                                <div class="alert alert--info">Zarządzanie tym komputerem jest wyłączone. Dostępne polecenia są zablokowane.</div>
                            <?php endif; ?>
                            <form
                                    method="post"
                                    class="form form--inline"
                                    data-remote-actions
                                    data-disabled-message="Agent jest niepołączony lub komputer jest wyłączony. Polecenia będą dostępne dopiero, gdy urządzenie wróci online."
                            >
                                <input type="hidden" name="form_action" value="send_command">
                                <p class="form__label">Polecenia zdalne</p>
                                <div class="form__actions form__actions--grid">
                                    <?php foreach ($remoteCommands as $remoteCommand): ?>
                                        <?php
                                        $label = null;
                                        $normalizedLabel = null;
                                        if (is_object($remoteCommand) && method_exists($remoteCommand, 'getLabel')) {
                                            $label = (string) $remoteCommand->getLabel();
                                            if ($label !== '') {
                                                $normalizedLabel = function_exists('mb_strtolower')
                                                        ? mb_strtolower($label)
                                                        : strtolower($label);
                                            }
                                        }

                                        if ($normalizedLabel !== null && strpos($normalizedLabel, 'powershell') !== false) {
                                            continue;
                                        }
                                        $requiresAdmin = false;
                                        $adminRequirementMessage = 'Aby wykonać tę akcję, agent musi działać z uprawnieniami administratora.';
                                        if (is_object($remoteCommand)) {
                                            if (method_exists($remoteCommand, 'requiresAdmin') && $remoteCommand->requiresAdmin()) {
                                                $requiresAdmin = true;
                                                if (method_exists($remoteCommand, 'getAdminRequirementMessage')) {
                                                    $customMessage = (string) $remoteCommand->getAdminRequirementMessage();
                                                    if ($customMessage !== '') {
                                                        $adminRequirementMessage = $customMessage;
                                                    }
                                                }
                                            } else {
                                                if ($normalizedLabel === null) {
                                                    $label = (string) $remoteCommand->getLabel();
                                                    $normalizedLabel = function_exists('mb_strtolower')
                                                            ? mb_strtolower($label)
                                                            : strtolower($label);
                                                }
                                                if ($normalizedLabel !== null) {
                                                    if (strpos($normalizedLabel, 'blokad') !== false || strpos($normalizedLabel, 'lock') !== false
                                                            || strpos($normalizedLabel, 'zabij system') !== false) {
                                                        $requiresAdmin = true;
                                                    }
                                                }
                                            }
                                        }
                                        ?>
                                        <button
                                                type="submit"
                                                name="command"
                                                value="<?= htmlspecialchars($remoteCommand->getFormValue()) ?>"
                                                class="<?= htmlspecialchars($remoteCommand->getButtonClasses()) ?>"
                                                <?= $requiresAdmin ? 'data-requires-admin data-admin-message="' . htmlspecialchars($adminRequirementMessage) . '"' : '' ?>
                                                <?php if ($remoteCommand->getConfirmMessage()): ?>data-confirm="<?= htmlspecialchars($remoteCommand->getConfirmMessage()) ?>"<?php endif; ?>
                                                <?= $canManage ? '' : 'disabled' ?>
                                        >
                                            <span class="form__icon" aria-hidden="true"><?= $remoteCommand->getIconHtml() ?></span>
                                            <?= htmlspecialchars($label ?? $remoteCommand->getLabel()) ?>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                            </form>
                            <div class="form__actions form__actions--grid form__actions--secondary">
                                <button
                                        type="button"
                                        class="btn btn--success<?= $canManage ? '' : ' is-disabled' ?>"
                                        data-login-modal-open
                                        <?= $canManage ? '' : 'disabled aria-disabled="true"' ?>
                                >
                                    Zaloguj użytkownika
                                </button>
                                <form
                                        method="post"
                                        class="form form--inline"
                                        data-wol-form
                                        data-wol-disabled-message-offline="<?= htmlspecialchars($wakeDisabledOfflineMessage, ENT_QUOTES) ?>"
                                        data-wol-disabled-message-online="<?= htmlspecialchars($wakeDisabledOnlineMessage, ENT_QUOTES) ?>"
                                        data-wol-disabled-message-generic="<?= htmlspecialchars($wakeDisabledGenericMessage, ENT_QUOTES) ?>"
                                        data-wol-summary-empty="<?= htmlspecialchars($wakeSummaryEmpty, ENT_QUOTES) ?>"
                                        data-wol-summary-single="<?= htmlspecialchars($wakeSummarySingle, ENT_QUOTES) ?>"
                                        data-wol-summary-multi="<?= htmlspecialchars($wakeSummaryMultiTemplate, ENT_QUOTES) ?>"
                                        data-wol-summary-panel-agents="<?= htmlspecialchars($wakeSummaryPanelAndPeers, ENT_QUOTES) ?>"
                                >
                                    <input type="hidden" name="form_action" value="wake_computer">
                                    <div class="form__actions form__actions--grid">
                                        <button
                                                type="submit"
                                                class="btn btn--success<?= $wakeButtonEnabled ? '' : ' is-disabled' ?>"
                                                data-wol-trigger
                                                <?= $wakeButtonEnabled ? '' : 'aria-disabled="true"' ?>
                                        >Uruchom komputer</button>
                                    </div>
                                    <p class="form__hint" data-wol-summary><?= htmlspecialchars($wakeSummaryText) ?></p>
                                </form>
                            </div>
                            <div class="form__actions form__actions--grid form__actions--secondary" data-lock-controls>
                                <form method="post" class="lock-control" data-lock-mouse-form>
                                    <input type="hidden" name="form_action" value="toggle_mouse_lock">
                                    <input type="hidden" name="target_state" value="<?= $mouseLocked ? 'unlock' : 'lock' ?>">
                                    <button type="submit" class="btn btn--secondary" <?= $canManage ? '' : 'disabled' ?>>
                                        <?= $mouseLocked ? 'Odblokuj myszkę' : 'Zablokuj myszkę' ?>
                                    </button>
                                </form>
                                <form method="post" class="lock-control" data-lock-keyboard-form>
                                    <input type="hidden" name="form_action" value="toggle_keyboard_lock">
                                    <input type="hidden" name="target_state" value="<?= $keyboardLocked ? 'unlock' : 'lock' ?>">
                                    <button type="submit" class="btn btn--secondary" <?= $canManage ? '' : 'disabled' ?>>
                                        <?= $keyboardLocked ? 'Odblokuj klawiaturę' : 'Zablokuj klawiaturę' ?>
                                    </button>
                                </form>
                                <?php if ($computerLocked): ?>
                                    <form method="post" class="lock-control" data-lock-computer-unlock>
                                        <input type="hidden" name="form_action" value="unlock_computer_lock">
                                        <button type="submit" class="btn btn--danger" <?= $canManage ? '' : 'disabled' ?>>Odblokuj komputer</button>
                                    </form>
                                <?php else: ?>
                                    <div class="lock-control" data-lock-computer-form>
                                        <button type="button" class="btn btn--secondary" data-lock-modal-open <?= $canManage ? '' : 'disabled' ?>>Zablokuj komputer</button>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <p class="form__hint">Polecenia są dodawane do kolejki i zostaną wykonane po odebraniu przez agenta. Większość przycisków jest dostępna tylko, gdy komputer jest online<?php if (!$canManage): ?> i gdy zarządzanie nie jest zablokowane<?php endif; ?>.</p>
                        </div>
                    </details>
                </article>
            <?php endif; ?>

            <?php if ($showRenameControl): ?>
                <article class="panel">
                    <details class="panel__drawer" data-panel-drawer open>
                        <summary class="panel__header panel__header--collapsible">
                            <h2 class="panel__drawer-title">Nazwa urządzenia</h2>
                            <span class="drawer__chevron" aria-hidden="true"></span>
                        </summary>
                        <div class="panel__body panel__body--stack">
                            <?php if (!$canRename): ?>
                                <div class="alert alert--info">Zmiana nazwy tego komputera została zablokowana.</div>
                            <?php endif; ?>
                            <form method="post" class="form">
                                <input type="hidden" name="form_action" value="save_custom_name">
                                <label class="form__label" for="custom_display_name">Własna nazwa komputera</label>
                                <input type="text" id="custom_display_name" name="custom_display_name" maxlength="120" value="<?= htmlspecialchars($customName ?? '') ?>" placeholder="Podaj nazwę widoczną w panelu" <?= $canRename ? '' : 'disabled' ?> />
                                <p class="form__hint">Zostaw puste pole, aby usunąć własną nazwę. Bieżąca nazwa systemowa: <?= htmlspecialchars($baseName) ?>.</p>
                                <div class="form__actions">
                                    <button type="submit" class="btn" <?= $canRename ? '' : 'disabled' ?>>Zapisz nazwę</button>
                                </div>
                            </form>
                        </div>
                    </details>
                </article>
            <?php endif; ?>

            <article class="panel" data-hardware-panel>
                <details class="panel__drawer" data-panel-drawer open>
                    <summary class="panel__header panel__header--collapsible">
                        <h2 class="panel__drawer-title">Sprzęt i oprogramowanie</h2>
                        <div class="panel__header-actions" data-stop-drawer-toggle>
                            <button type="button" class="btn btn--ghost btn--small" data-refresh-hardware<?= $canManage ? '' : ' disabled aria-disabled="true"' ?>>Odśwież sprzęt</button>
                        </div>
                        <span class="drawer__chevron" aria-hidden="true"></span>
                    </summary>
                    <div class="panel__body panel__body--grid" data-hardware-body>
                        <?php if ($hardware): ?>
                            <?php foreach ($hardware as $label => $value): ?>
                                <div data-hardware-item>
                                    <span class="panel__label" data-hardware-item-label><?= htmlspecialchars($label) ?></span>
                                    <p class="panel__value" data-hardware-item-value><?= htmlspecialchars($value) ?></p>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <p class="muted<?= $hardware ? ' is-hidden' : '' ?>" data-hardware-empty>Brak szczegółów sprzętowych.</p>
                </details>
            </article>
        </section>

        <aside class="details__sidebar">
            <article class="panel">
                <details class="panel__drawer" data-panel-drawer open>
                    <summary class="panel__header panel__header--collapsible">
                        <h2 class="panel__drawer-title">Strefa multimediów</h2>
                        <span class="drawer__chevron" aria-hidden="true"></span>
                    </summary>
                    <div class="panel__body panel__body--compact">
                        <?php if ($mediaZoneAllowed && $canAccessHome): ?>
                            <?php
                            $streamPageUrl = remoteaccessor_url('Ekran/index.php') . '?application_id=' . rawurlencode($computer['application_id']);
                            $streamEmbedUrl = $streamPageUrl . '&view=embed';
                            ?>
                            <div class="media-stream media-stream--embed">
                                <div class="media-stream__viewer media-stream__viewer--iframe">
                                    <iframe
                                            class="media-stream__iframe"
                                            src="<?= htmlspecialchars($streamEmbedUrl, ENT_QUOTES) ?>"
                                            title="Podgląd ekranu"
                                            loading="lazy"
                                            allow="autoplay; fullscreen"
                                            allowfullscreen
                                            style="width: 100%; aspect-ratio: 16 / 9; border: 0;"
                                    ></iframe>
                                </div>
                                <div class="media-stream__actions">
                                    <a class="btn btn--ghost btn--small" href="<?= htmlspecialchars($streamPageUrl, ENT_QUOTES) ?>">
                                        Przejdź na stronę podglądu
                                    </a>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="media-stream media-stream--restricted">
                                <div class="media-stream__offline" aria-hidden="false" role="status">
                                    <div class="media-stream__offline-card">
                                        <div class="media-stream__offline-illustration" aria-hidden="true">
                                            <div class="media-stream__offline-monitor">
                                                <span class="media-stream__offline-monitor-frame"></span>
                                                <span class="media-stream__offline-monitor-stand"></span>
                                                <span class="media-stream__offline-monitor-cross"></span>
                                                <span class="media-stream__offline-monitor-glow"></span>
                                            </div>
                                        </div>
                                        <div class="media-stream__offline-body">
                                            <h3 class="media-stream__offline-title">Brak dostępu</h3>
                                            <p class="media-stream__offline-description">Strefa multimediów została wyłączona przez administratora.</p>
                                            <p class="media-stream__offline-hint">Skontaktuj się z administratorem, aby przywrócić podgląd ekranu.</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </details>
            </article>

            <article class="panel">
                <details class="panel__drawer" data-panel-drawer open>
                    <summary class="panel__header panel__header--collapsible">
                        <h2 class="panel__drawer-title">Panel Komputera</h2>
                        <span class="drawer__chevron" aria-hidden="true"></span>
                    </summary>
                    <div class="panel__body panel__body--compact">
                        <p>Przydatne skróty do zarządzania komputerem. Część modułów jest w przygotowaniu.</p>
                        <div class="panel__actions-grid">
                            <?php if ($canAccessHome): ?>
                                <a class="btn btn--full" href="<?= htmlspecialchars($notificationsUrl, ENT_QUOTES) ?>">Panel komunikatów</a>
                            <?php else: ?>
                                <span class="btn btn--full is-disabled" aria-disabled="true">Panel komunikatów</span>
                            <?php endif; ?>
                            <?php if ($canUseTerminal): ?>
                                <a class="btn btn--full" href="<?= htmlspecialchars($terminalUrl, ENT_QUOTES) ?>">Terminal</a>
                            <?php else: ?>
                                <span class="btn btn--full is-disabled" aria-disabled="true">Terminal</span>
                            <?php endif; ?>
                            <?php if ($canAccessHome): ?>
                                <a class="btn btn--full" href="<?= htmlspecialchars($logErrorsUrl, ENT_QUOTES) ?>">Logi/Błędy</a>
                            <?php else: ?>
                                <span class="btn btn--full is-disabled" aria-disabled="true">Logi/Błędy</span>
                            <?php endif; ?>
                            <?php if ($canAccessHome): ?>
                                <a class="btn btn--full" href="<?= htmlspecialchars($performanceUrl, ENT_QUOTES) ?>">Obciążenie</a>
                            <?php else: ?>
                                <span class="btn btn--full is-disabled" aria-disabled="true">Obciążenie</span>
                            <?php endif; ?>
                            <?php if ($canUseFileManager): ?>
                                <a class="btn btn--full" href="<?= htmlspecialchars($fileManagerUrl, ENT_QUOTES) ?>">Menedżer plików</a>
                            <?php else: ?>
                                <span class="btn btn--full is-disabled" aria-disabled="true">Menedżer plików</span>
                            <?php endif; ?>
                            <?php if ($canUseInternet): ?>
                                <a class="btn btn--full" href="<?= htmlspecialchars($internetUrl, ENT_QUOTES) ?>">Internet</a>
                            <?php else: ?>
                                <span class="btn btn--full is-disabled" aria-disabled="true">Internet</span>
                            <?php endif; ?>
                            <button type="button" class="btn btn--full" disabled>Ustawienia</button>
                        </div>
                    </div>
                </details>
            </article>

            <?php if ($showAgentInfoSection || $showCredentialsSection || $showMetadataSection): ?>
                <article class="panel panel--accordion" data-info-accordion>
                    <details class="panel__drawer" data-panel-drawer open>
                        <summary class="panel__header panel__header--collapsible">
                            <h2 class="panel__drawer-title">Szczegóły agenta</h2>
                            <span class="drawer__chevron" aria-hidden="true"></span>
                        </summary>
                        <div class="panel__body panel__body--accordion" data-info-accordion-body>
                            <?php if ($showAgentInfoSection): ?>
                                <details class="drawer is-open" data-info-section open>
                                    <summary>
                                        <span>Informacje o Agencie</span>
                                        <span class="drawer__chevron" aria-hidden="true"></span>
                                    </summary>
                                    <div class="drawer__content">
                                        <?php if ($allowAgentInfo): ?>
                                            <div class="drawer__grid">
                                                <div class="drawer__row">
                                                    <span class="panel__label">Ostatnie połączenie</span>
                                                    <p class="panel__value">
                                                        <span data-agent-last-heartbeat><?= $lastHeartbeat ? htmlspecialchars($lastHeartbeat) : 'brak danych' ?></span>
                                                        <?php if ($lastHeartbeatAgo): ?>
                                                            <span class="muted" data-agent-last-heartbeat-ago><?= htmlspecialchars($lastHeartbeatAgo) ?></span>
                                                        <?php endif; ?>
                                                    </p>
                                                </div>
                                                <div class="drawer__row">
                                                    <span class="panel__label">Tryb działania</span>
                                                    <p class="panel__value">
                                                        <?= htmlspecialchars($onboardingModeLabel) ?>
                                                    </p>
                                                </div>
                                                <div class="drawer__row">
                                                    <span class="panel__label">Hasło awaryjne</span>
                                                    <p class="panel__value"><?= htmlspecialchars($emergencyPasswordInfo) ?></p>
                                                </div>
                                                <div class="drawer__row">
                                                    <span class="panel__label">Uprawnienia agenta</span>
                                                    <div class="drawer__value">
                                                        <span class="<?= htmlspecialchars($agentAdminBadge['class']) ?>" data-agent-admin-badge><?= htmlspecialchars($agentAdminBadge['label']) ?></span>
                                                        <?php if ($showAdminRequestControl): ?>
                                                            <form method="post" class="drawer__action-form" data-agent-admin-form>
                                                                <input type="hidden" name="form_action" value="request_admin_privileges">
                                                                <button type="submit"
                                                                        class="<?= htmlspecialchars($adminButtonClasses) ?>"
                                                                        data-agent-request-admin
                                                                        data-agent-admin-state="<?= htmlspecialchars($adminControlState) ?>"
                                                                        data-agent-initial-is-admin="<?= $agentInfo['is_admin'] === null ? '' : ($agentInfo['is_admin'] ? 'true' : 'false') ?>"
                                                                        aria-disabled="<?= $adminControlState !== 'ready' ? 'true' : 'false' ?>"
                                                                        data-remote-action<?= ($canRequestAdmin && !$isLockdown && $canAccessHome) ? '' : ' disabled' ?>>Wymuś uprawnienia administratora</button>
                                                            </form>
                                                            <?php if (!$canRequestAdmin || $isLockdown): ?>
                                                                <p class="muted">Wysyłanie próśb o podniesienie uprawnień zostało zablokowane.</p>
                                                            <?php endif; ?>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                                <?php if ($showAutostartControl): ?>
                                                    <div class="drawer__row">
                                                        <span class="panel__label">Autostart agenta</span>
                                                        <div class="drawer__value">
                                                            <span class="<?= htmlspecialchars($agentAutostartBadge['class']) ?>" data-agent-autostart-badge><?= htmlspecialchars($agentAutostartBadge['label']) ?></span>
                                                            <?php if ($canManageAutostart && !$isLockdown && $canAccessHome): ?>
                                                                <button type="button"
                                                                        class="btn btn--ghost btn--small"
                                                                        data-agent-autostart-toggle
                                                                        title="Zarządzaj ustawieniami autostartu">Zarządzaj</button>
                                                            <?php else: ?>
                                                                <button type="button"
                                                                        class="btn btn--ghost btn--small is-disabled"
                                                                        disabled
                                                                        title="Funkcja niedostępna w tych uprawnieniach">Zarządzaj</button>
                                                            <?php endif; ?>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        <?php else: ?>
                                            <p class="muted">Brak dostępu do informacji o agencie.</p>
                                        <?php endif; ?>
                                    </div>
                                </details>
                                <details class="drawer" data-info-section>
                                    <summary>
                                        <span>Informacje o wersji Agenta</span>
                                        <span class="drawer__chevron" aria-hidden="true"></span>
                                    </summary>
                                    <div class="drawer__content">
                                        <?php if ($allowAgentInfo): ?>
                                            <div class="drawer__grid">
                                                <div class="drawer__row" data-agent-update-section>
                                                    <span class="panel__label">Status wersji agenta</span>
                                                    <div class="drawer__value">
                                                        <article class="agent-version-card" data-agent-update-card>
                                                            <header class="agent-version-card__header">
                                                                <div class="agent-version-card__status" data-agent-version>
                                                                    <div class="agent-version-card__status-info">
                                                                        <span class="agent-version-card__title">Wersja agenta</span>
                                                                        <div class="agent-version-card__version">
                                                                            <span class="agent-version-card__value<?= $agentInfo['version'] ? '' : ' is-hidden' ?>" data-agent-version-value><?= $agentInfo['version'] ? htmlspecialchars($agentInfo['version']) : '' ?></span>
                                                                            <span class="agent-version-card__empty muted<?= $agentInfo['version'] ? ' is-hidden' : '' ?>" data-agent-version-empty>brak danych</span>
                                                                        </div>
                                                                        <?php if ($latestAgentUpdate && !$agentHasLatestVersion): ?>
                                                                            <span class="agent-version-card__meta agent-version-latest" data-agent-version-latest>
                                                                            Najnowsza: <?= htmlspecialchars($latestAgentUpdate['version'] ?? '') ?>
                                                                        </span>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                </div>
                                                                <div class="agent-version-card__latest" data-agent-update-target-row<?= $agentUpdateTargetVersion ? '' : ' hidden' ?>>
                                                                    <span class="agent-version-card__latest-label">Najnowsza wersja</span>
                                                                    <div class="agent-version-card__latest-value">
                                                                        <span class="agent-version-card__value" data-agent-update-target><?= $agentUpdateTargetVersion ? htmlspecialchars($agentUpdateTargetVersion) : '' ?></span>
                                                                        <span class="agent-version-card__meta<?= $agentUpdateTargetReleasedLabel ? '' : ' is-hidden' ?>" data-agent-update-target-date>
                                                                        <?= $agentUpdateTargetReleasedLabel ? 'Wydana ' . htmlspecialchars($agentUpdateTargetReleasedLabel) : '' ?>
                                                                    </span>
                                                                    </div>
                                                                </div>
                                                            </header>
                                                            <div class="agent-version-card__body">
                                                                <div class="agent-version-card__stat">
                                                                    <span class="agent-version-card__stat-label">Aktualna wersja</span>
                                                                    <span class="agent-version-card__stat-value" data-agent-update-current>
                                                                    <?= $agentInfo['version'] ? htmlspecialchars($agentInfo['version']) : 'brak danych' ?>
                                                                </span>
                                                                </div>
                                                                <p class="agent-version-card__message" data-agent-update-message><?= htmlspecialchars($agentVersionMessage) ?></p>
                                                            </div>
                                                            <footer class="agent-version-card__actions">
                                                                <button type="button"
                                                                        class="btn btn--ghost btn--small<?= $agentUpdateTargetVersion ? '' : ' is-disabled' ?>"
                                                                        data-agent-update-open<?= $agentUpdateTargetVersion ? '' : ' disabled' ?> <?= $agentUpdateTargetVersion ? '' : 'hidden' ?>>Lista zmian</button>
                                                                <button type="button"
                                                                        class="btn btn--primary btn--small<?= (!$agentHasLatestVersion && $agentUpdateTargetVersion) ? '' : ' is-disabled' ?>"
                                                                        data-agent-update-trigger<?= (!$agentHasLatestVersion && $agentUpdateTargetVersion) ? '' : ' disabled' ?>>Zaktualizuj do najnowszej wersji</button>
                                                            </footer>
                                                        </article>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php else: ?>
                                            <p class="muted">Brak dostępu do informacji o wersji agenta.</p>
                                        <?php endif; ?>
                                    </div>
                                </details>
                            <?php endif; ?>
                            <?php if ($showCredentialsSection): ?>
                                <details class="drawer" data-info-section>
                                    <summary>
                                        <span>Dane uwierzytelniające</span>
                                        <span class="drawer__chevron" aria-hidden="true"></span>
                                    </summary>
                                    <div class="drawer__content">
                                        <?php if ($allowCredentials): ?>
                                            <div class="drawer__grid">
                                                <?php $applicationIdMask = str_repeat('•', max(8, min(32, strlen((string) $computer['application_id'])))); ?>
                                                <div class="drawer__row">
                                                    <span class="panel__label">Identyfikator aplikacji</span>
                                                    <div class="drawer__value">
                                                        <div class="credential" data-credential>
                                                            <code class="credential__code" data-credential-mask><?= htmlspecialchars($applicationIdMask) ?></code>
                                                            <code class="credential__code credential__code--secret is-hidden" data-credential-value><?= htmlspecialchars($computer['application_id']) ?></code>
                                                            <div class="credential__actions">
                                                                <button type="button" class="btn btn--ghost btn--small" data-credential-toggle aria-expanded="false">Pokaż</button>
                                                                <button type="button" class="btn btn--ghost btn--small" data-copy-text="<?= htmlspecialchars($computer['application_id']) ?>">Skopiuj</button>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                                <?php if (!empty($computer['token'])): ?>
                                                    <?php $tokenMask = str_repeat('•', max(8, min(32, strlen((string) $computer['token'])))); ?>
                                                    <div class="drawer__row">
                                                        <span class="panel__label">Token dostępu</span>
                                                        <div class="drawer__value">
                                                            <div class="credential" data-credential>
                                                                <code class="credential__code" data-credential-mask><?= htmlspecialchars($tokenMask) ?></code>
                                                                <code class="credential__code credential__code--secret is-hidden" data-credential-value><?= htmlspecialchars($computer['token']) ?></code>
                                                                <div class="credential__actions">
                                                                    <button type="button" class="btn btn--ghost btn--small" data-copy-text="<?= htmlspecialchars($computer['token']) ?>">Skopiuj</button>
                                                                    <button type="button" class="btn btn--ghost btn--small" data-credential-toggle aria-expanded="false">Pokaż</button>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            <?php if (empty($computer['token'])): ?>
                                                <p class="muted">Brak tokena do wyświetlenia.</p>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <p class="muted">Brak dostępu do danych uwierzytelniających.</p>
                                        <?php endif; ?>
                                    </div>
                                </details>
                            <?php endif; ?>

                            <?php if ($showMetadataSection): ?>
                                <details class="drawer" data-info-section>
                                    <summary>
                                        <span>Metadane</span>
                                        <span class="drawer__chevron" aria-hidden="true"></span>
                                    </summary>
                                    <div class="drawer__content">
                                        <?php if ($allowMetadata): ?>
                                            <?php if ($metaRows): ?>
                                                <div class="drawer__grid">
                                                    <?php foreach ($metaRows as $row): ?>
                                                        <div class="drawer__row">
                                                            <span class="panel__label"><?= htmlspecialchars($row['label']) ?></span>
                                                            <p class="panel__value"><?= htmlspecialchars((string) $row['value']) ?></p>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php else: ?>
                                                <p class="muted">Brak dodatkowych metadanych.</p>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <p class="muted">Brak dostępu do metadanych.</p>
                                        <?php endif; ?>
                                    </div>
                                </details>
                            <?php endif; ?>
                        </div>
                    </details>
                </article>
            <?php endif; ?>
        </aside>
    <?php endif; ?>
</main>
<div class="modal" data-login-modal hidden>
    <div class="modal__overlay" data-login-modal-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="login-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-login-modal-close></button>
        <header class="modal__header">
            <h2 id="login-modal-title">Zaloguj użytkownika</h2>
            <p>Wprowadź dane logowania, aby zdalnie zalogować użytkownika.</p>
        </header>
        <section class="modal__body">
            <form class="modal__form" method="post" data-login-modal-form>
                <input type="hidden" name="form_action" value="login_user">
                <div class="modal__section">
                    <label class="modal__label" for="login_modal_user_select">Wybierz użytkownika</label>
                    <?php if ($localUsersList): ?>
                        <select id="login_modal_user_select" name="login_user_select" data-login-user-select required>
                            <option value="" disabled selected>Wybierz użytkownika...</option>
                            <?php foreach ($localUsersList as $localUser): ?>
                                <option value="<?= htmlspecialchars($localUser) ?>"><?= htmlspecialchars($localUser) ?></option>
                            <?php endforeach; ?>
                            <option value="__manual__">Inny użytkownik...</option>
                        </select>
                    <?php else: ?>
                        <p class="modal__hint">Brak listy lokalnych kont. Wpisz nazwę użytkownika ręcznie.</p>
                    <?php endif; ?>
                </div>
                <div class="modal__section<?= $localUsersList ? ' is-hidden' : '' ?>" data-login-user-manual>
                    <label class="modal__label" for="login_modal_username">Nazwa użytkownika</label>
                    <input
                            type="text"
                            id="login_modal_username"
                            name="login_username"
                            maxlength="190"
                            autocomplete="username"
                            <?= $localUsersList ? '' : 'required' ?>
                    >
                </div>
                <div class="modal__section">
                    <label class="modal__label" for="login_modal_secret">Hasło lub PIN</label>
                    <input type="password" id="login_modal_secret" name="login_secret" autocomplete="current-password">
                </div>
                <div class="modal__section">
                    <span class="modal__label">Rodzaj danych logowania</span>
                    <div class="modal__options">
                        <label class="modal__option"><input type="radio" name="login_secret_type" value="password" checked> Hasło</label>
                        <label class="modal__option"><input type="radio" name="login_secret_type" value="pin"> PIN</label>
                        <label class="modal__option"><input type="radio" name="login_secret_type" value="none"> Brak hasła</label>
                    </div>
                </div>
                <div class="modal__actions">
                    <button type="button" class="btn btn--ghost" data-login-modal-close>Anuluj</button>
                    <button type="submit" class="btn btn--primary" data-login-modal-submit>Zaloguj użytkownika</button>
                </div>
            </form>
        </section>
    </div>
</div>
<div class="modal" data-update-modal hidden data-update-required="<?= $agentUpdateRequiresAttention ? 'true' : 'false' ?>">
    <div class="modal__overlay" data-update-modal-close></div>
    <div class="modal__dialog modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="update-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-update-modal-close></button>
        <header class="modal__header" data-update-modal-status>
            <h2 id="update-modal-title">Status aktualizacji agenta</h2>
            <p class="modal__feedback <?= $agentUpdateRequiresAttention ? 'modal__feedback--warning' : 'modal__feedback--success' ?>"
               data-update-modal-status-message>
                <?= $agentUpdateRequiresAttention
                        ? 'Na tym komputerze dostępna jest nowsza wersja agenta.'
                        : 'Agent korzysta z najnowszej wersji.' ?>
            </p>
        </header>
        <section class="modal__body" data-update-modal-body>
            <div class="modal__section" data-update-modal-recommended <?= ($recommendedAgentUpdate && !$agentHasLatestVersion) ? '' : 'hidden' ?>>
                <h3 class="modal__section-title">Zalecana wersja</h3>
                <p data-update-modal-recommended-text>
                    <?php if ($recommendedAgentUpdate && !$agentHasLatestVersion): ?>
                        Wersja <strong><?= htmlspecialchars($recommendedAgentUpdate['version'] ?? '') ?></strong>
                        <?= $recommendedReleaseLabel ? '(wydana ' . htmlspecialchars($recommendedReleaseLabel) . ')' : '' ?>
                        została oznaczona jako wymagana przez administratora.
                    <?php else: ?>
                        Brak wymuszonej aktualizacji.
                    <?php endif; ?>
                </p>
                <ul class="modal__list" data-update-modal-recommended-list <?= (!empty($recommendedAgentUpdate['changelog']) && !$agentHasLatestVersion) ? '' : 'hidden' ?>>
                    <?php if ($recommendedAgentUpdate && !$agentHasLatestVersion): ?>
                        <?php foreach ($recommendedAgentUpdate['changelog'] as $line): ?>
                            <li><?= htmlspecialchars($line) ?></li>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </ul>
            </div>
            <div class="modal__section">
                <h3 class="modal__section-title">Lista zmian</h3>
                <div class="modal-update-list" data-update-modal-list <?= $modalUpdates ? '' : 'hidden' ?>>
                    <?php foreach ($modalUpdates as $entry): ?>
                        <article class="modal-update-card">
                            <header class="modal-update-card__header">
                                <h4 class="modal-update-card__title">Wersja <?= htmlspecialchars($entry['version'] ?? '—') ?></h4>
                                <?php if (!empty($entry['released_label'])): ?>
                                    <time class="modal-update-card__meta" datetime="<?= htmlspecialchars($entry['released_at'] ?? '') ?>">
                                        <?= htmlspecialchars($entry['released_label']) ?>
                                    </time>
                                <?php endif; ?>
                            </header>
                            <?php if (!empty($entry['changelog'])): ?>
                                <ul class="modal-update-card__list">
                                    <?php foreach ($entry['changelog'] as $line): ?>
                                        <li><?= htmlspecialchars($line) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <p class="muted">Brak szczegółów zmian.</p>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
                <p class="muted" data-update-modal-empty <?= $modalUpdates ? 'hidden' : '' ?>>Agent korzysta z najnowszej wersji. Brak dodatkowych aktualizacji.</p>
            </div>
        </section>
    </div>
</div>
<?php if ($showAutostartControl): ?>
    <div class="modal" data-autostart-modal hidden
         data-autostart-enabled="<?= $agentAutostart === null ? '' : ($agentAutostart ? 'true' : 'false') ?>"
         data-autostart-admin="<?= $agentIsAdmin === null ? '' : ($agentIsAdmin ? 'true' : 'false') ?>"
         data-autostart-state="<?= htmlspecialchars($agentAutostartState) ?>">
        <div class="modal__overlay" data-autostart-close></div>
        <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="autostart-modal-title">
            <button type="button" class="modal__close" aria-label="Zamknij" data-autostart-close></button>
            <header class="modal__header">
                <h2 id="autostart-modal-title">Autostart agenta</h2>
                <p>Zarządzaj sposobem uruchamiania aplikacji agenta po zalogowaniu do systemu Windows.</p>
            </header>
            <section class="modal__body" data-autostart-body>
                <form class="modal__form" data-autostart-form>
                    <fieldset class="modal__fieldset">
                        <legend>Wybierz tryb autostartu</legend>
                        <label class="modal-option" data-autostart-option="disabled">
                            <input type="radio" name="autostart_mode" value="disabled" <?= $agentAutostartMode === 'disabled' ? 'checked' : '' ?>>
                            <span>
                                <span class="modal-option__title">Autostart wyłączony</span>
                                <span class="modal-option__description">Usuwa agenta z autostartu systemu Windows.</span>
                            </span>
                        </label>
                        <label class="modal-option" data-autostart-option="user">
                            <input type="radio" name="autostart_mode" value="user" <?= $agentAutostartMode === 'user' || $agentAutostartMode === null ? 'checked' : '' ?>>
                            <span>
                                <span class="modal-option__title">Autostart standardowy</span>
                                <span class="modal-option__description">Uruchamia agenta po zalogowaniu bez uprawnień administratora.</span>
                            </span>
                        </label>
                        <label class="modal-option<?= $canUseAdminAutostart ? '' : ' modal-option--disabled' ?>"
                               data-autostart-option="admin"
                               data-autostart-admin-option<?= $canUseAdminAutostart ? '' : ' aria-disabled="true"' ?>>
                            <input type="radio"
                                   name="autostart_mode"
                                   value="admin"
                                   data-autostart-admin-input<?= $canUseAdminAutostart ? '' : ' disabled' ?> <?= $agentAutostartMode === 'admin' ? 'checked' : '' ?>>
                            <span>
                                <span class="modal-option__title">Autostart z uprawnieniami administratora</span>
                                <span class="modal-option__description">Uruchamia agenta jako usługę systemową (konto SYSTEM), automatycznie wznawia działanie po zatrzymaniu i wymaga jednorazowej zgody UAC podczas konfiguracji.</span>
                            </span>
                        </label>
                    </fieldset>
                </form>
                <p class="modal__hint">Aby włączyć autostart z uprawnieniami administratora, agent musi być uruchomiony jako administrator na docelowym komputerze. W tym trybie startuje razem z systemem, nawet gdy nikt nie jest zalogowany.</p>
                <div class="modal__actions">
                    <button type="button" class="btn btn--ghost" data-autostart-check>Sprawdź status</button>
                    <button type="button" class="btn btn--primary" data-autostart-submit>Zapisz ustawienia</button>
                </div>
                <p class="modal__feedback is-hidden" data-autostart-feedback></p>
                <div class="modal__section">
                    <h3 class="modal__section-title">Status autostartu</h3>
                    <p class="modal__feedback modal__feedback--info"
                       data-autostart-status
                       data-autostart-status-state="<?= htmlspecialchars($agentAutostartState) ?>">
                        <?= htmlspecialchars($agentAutostartLabel) ?>
                    </p>
                    <div class="modal__status-grid" data-autostart-status-grid>
                        <article class="modal-status-card <?= htmlspecialchars(autostart_card_state_class('admin', $agentAutostartState)) ?>" data-autostart-card="admin">
                            <div class="modal-status-card__header">
                                <div>
                                    <h3 class="modal-status-card__title">Autostart (administrator)</h3>
                                    <p class="modal-status-card__subtitle">Tryb „Autostart Admin”</p>
                                </div>
                                <span class="modal-status-card__chip" data-autostart-card-status><?= htmlspecialchars(autostart_card_state_label('admin', $agentAutostartState)) ?></span>
                            </div>
                            <p class="modal-status-card__description">Tryb „Autostart Admin” działa jako usługa systemowa – startuje przy uruchomieniu systemu, działa bez zalogowanego użytkownika i przywraca proces po próbie zakończenia.</p>
                        </article>
                        <article class="modal-status-card <?= htmlspecialchars(autostart_card_state_class('user', $agentAutostartState)) ?>" data-autostart-card="user">
                            <div class="modal-status-card__header">
                                <div>
                                    <h3 class="modal-status-card__title">Autostart standardowy</h3>
                                    <p class="modal-status-card__subtitle">Tryb „Autostart Non-Admin”</p>
                                </div>
                                <span class="modal-status-card__chip" data-autostart-card-status><?= htmlspecialchars(autostart_card_state_label('user', $agentAutostartState)) ?></span>
                            </div>
                            <p class="modal-status-card__description">Tryb „Autostart Non-Admin” pozwala uruchomić agenta po zalogowaniu użytkownika bez podwyższonych uprawnień.</p>
                        </article>
                        <article class="modal-status-card <?= htmlspecialchars(autostart_card_state_class('disabled', $agentAutostartState)) ?>" data-autostart-card="disabled">
                            <div class="modal-status-card__header">
                                <div>
                                    <h3 class="modal-status-card__title">Brak autostartu</h3>
                                    <p class="modal-status-card__subtitle">Agent poza autostartem</p>
                                </div>
                                <span class="modal-status-card__chip" data-autostart-card-status><?= htmlspecialchars(autostart_card_state_label('disabled', $agentAutostartState)) ?></span>
                            </div>
                            <p class="modal-status-card__description">Agent nie jest dodany do autostartu. Włącz wybrany tryb, aby aplikacja startowała automatycznie.</p>
                        </article>
                    </div>
                </div>
            </section>
        </div>
    </div>
<?php endif; ?>
<div
        class="modal"
        data-lock-modal
        hidden
        data-lock-initial-overlay="<?= $lockOverlayJson ?>"
        data-lock-initial-lines="<?= $lockLinesJson ?>"
>
    <div class="modal__overlay" data-lock-modal-close></div>
    <div class="modal__dialog modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="lock-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-lock-modal-close></button>
        <header class="modal__header">
            <h2 id="lock-modal-title">Blokada komputera</h2>
            <p>Skonfiguruj ekran blokady wyświetlany na wszystkich monitorach.</p>
        </header>
        <section class="modal__body">
            <form class="modal__form lock-modal__form" method="post" enctype="multipart/form-data" data-lock-modal-form>
                <input type="hidden" name="form_action" value="lock_computer_apply">
                <div class="modal__section">
                    <label for="lock_message">Główny komunikat</label>
                    <input
                            type="text"
                            id="lock_message"
                            name="lock_message"
                            maxlength="240"
                            value="<?= htmlspecialchars($lockMessageDefault) ?>"
                            placeholder="Komputer został zablokowany przez Administratora"
                            required
                    >
                    <p class="modal__hint">Krótki komunikat wyświetlany na środku ekranu.</p>
                </div>
                <div class="modal__section lock-modal__section" data-lock-lines-container>
                    <label>Dodatkowe komunikaty</label>
                    <div class="lock-modal__lines" data-lock-lines>
                        <?php if ($lockLines): ?>
                            <?php foreach ($lockLines as $line): ?>
                                <div class="lock-modal__line" data-lock-line>
                                    <input type="text" name="lock_extra_text[]" value="<?= htmlspecialchars($line) ?>" maxlength="200" placeholder="Dodaj dodatkowy komunikat">
                                    <button type="button" class="btn btn--ghost btn--small" data-lock-remove-line aria-label="Usuń">&times;</button>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="lock-modal__line" data-lock-line>
                                <input type="text" name="lock_extra_text[]" value="" maxlength="200" placeholder="Dodaj dodatkowy komunikat">
                                <button type="button" class="btn btn--ghost btn--small" data-lock-remove-line aria-label="Usuń">&times;</button>
                            </div>
                        <?php endif; ?>
                    </div>
                    <button type="button" class="btn btn--ghost btn--small" data-lock-add-line>Dodaj wiersz</button>
                    <p class="modal__hint">Możesz dodać do 6 dodatkowych komunikatów.</p>
                </div>
                <div class="modal__section lock-modal__grid">
                    <div>
                        <label for="lock_text_color">Kolor tekstu</label>
                        <input type="color" id="lock_text_color" name="lock_text_color" value="<?= htmlspecialchars($lockTextColor) ?>" data-lock-text-color>
                    </div>
                    <div>
                        <label for="lock_message_font_size">Rozmiar głównego komunikatu</label>
                        <input
                                type="number"
                                id="lock_message_font_size"
                                name="lock_message_font_size"
                                min="16"
                                max="120"
                                step="1"
                                value="<?= (int) $lockMessageFontSize ?>"
                                data-lock-message-font-size
                        >
                    </div>
                    <div>
                        <label for="lock_line_font_size">Rozmiar dodatkowych komunikatów</label>
                        <input
                                type="number"
                                id="lock_line_font_size"
                                name="lock_line_font_size"
                                min="10"
                                max="72"
                                step="1"
                                value="<?= (int) $lockLineFontSize ?>"
                                data-lock-line-font-size
                        >
                    </div>
                    <div data-lock-background-settings <?= $lockImageMode === 'none' ? '' : 'hidden' ?>>
                        <label for="lock_background_mode">Tło</label>
                        <select id="lock_background_mode" name="lock_background_mode" data-lock-background-mode>
                            <option value="solid" <?= $lockBackgroundMode === 'solid' ? 'selected' : '' ?>>Kolor jednolity</option>
                            <option value="gradient" <?= $lockBackgroundMode === 'gradient' ? 'selected' : '' ?>>Gradient</option>
                        </select>
                    </div>
                    <div data-lock-solid-color <?= $lockBackgroundMode === 'gradient' || $lockImageMode !== 'none' ? 'hidden' : '' ?>>
                        <label for="lock_background_color">Kolor tła</label>
                        <input type="color" id="lock_background_color" name="lock_background_color" value="<?= htmlspecialchars($lockBackgroundColor) ?>" data-lock-background-color>
                    </div>
                </div>
                <p class="modal__hint" data-lock-background-disabled <?= $lockImageMode === 'none' ? 'hidden' : '' ?>>Ustawienia tła i gradientu są niedostępne, gdy wybrano obraz.</p>
                <div class="modal__section lock-modal__gradient" data-lock-gradient-section <?= ($showGradientControls && $lockImageMode === 'none') ? '' : 'hidden' ?>>
                    <div>
                        <label for="lock_gradient_type">Typ gradientu</label>
                        <select id="lock_gradient_type" name="lock_gradient_type" data-lock-gradient-type>
                            <option value="linear" <?= $lockGradientType === 'linear' ? 'selected' : '' ?>>Liniowy</option>
                            <option value="radial" <?= $lockGradientType === 'radial' ? 'selected' : '' ?>>Radialny</option>
                        </select>
                    </div>
                    <div>
                        <label for="lock_gradient_start">Kolor początkowy</label>
                        <input type="color" id="lock_gradient_start" name="lock_gradient_start" value="<?= htmlspecialchars($lockGradientStart) ?>" data-lock-gradient-start>
                    </div>
                    <div>
                        <label for="lock_gradient_end">Kolor końcowy</label>
                        <input type="color" id="lock_gradient_end" name="lock_gradient_end" value="<?= htmlspecialchars($lockGradientEnd) ?>" data-lock-gradient-end>
                    </div>
                    <div>
                        <label for="lock_gradient_angle">Kąt (°)</label>
                        <input type="number" id="lock_gradient_angle" name="lock_gradient_angle" min="0" max="360" value="<?= (int) $lockGradientAngle ?>" data-lock-gradient-angle>
                    </div>
                </div>
                <div class="modal__section lock-modal__image">
                    <span>Obraz</span>
                    <div class="lock-modal__image-options">
                        <label class="lock-modal__radio"><input type="radio" name="lock_image_mode" value="none" <?= $lockImageMode === 'none' ? 'checked' : '' ?> data-lock-image-option="none">Bez obrazu</label>
                        <label class="lock-modal__radio"><input type="radio" name="lock_image_mode" value="upload" <?= $lockImageMode === 'upload' ? 'checked' : '' ?> data-lock-image-option="upload">Prześlij plik</label>
                        <label class="lock-modal__radio"><input type="radio" name="lock_image_mode" value="url" <?= $lockImageMode === 'url' ? 'checked' : '' ?> data-lock-image-option="url">Adres URL</label>
                    </div>
                    <div class="lock-modal__upload" data-lock-image-upload <?= $lockImageMode === 'upload' ? '' : 'hidden' ?>>
                        <input type="file" name="lock_image_file" accept="image/png,image/jpeg,image/webp,image/gif">
                        <p class="modal__hint">Obsługiwane formaty: PNG, JPG, GIF, WebP. Maksymalnie 6 MB.</p>
                    </div>
                    <div class="lock-modal__url" data-lock-image-url <?= $lockImageMode === 'url' ? '' : 'hidden' ?>>
                        <input type="url" name="lock_image_url" value="<?= htmlspecialchars($lockImageUrl) ?>" placeholder="https://example.com/obraz.png">
                    </div>
                </div>
                <div class="modal__section lock-modal__preview" data-lock-preview>
                    <div class="lock-preview" data-lock-preview-target>
                        <div class="lock-preview__image" data-lock-preview-image <?= $lockImageMode === 'none' ? 'hidden' : '' ?>></div>
                        <div class="lock-preview__overlay" data-lock-preview-overlay></div>
                        <div class="lock-preview__content">
                            <h3 class="lock-preview__message" data-lock-preview-message><?= htmlspecialchars($lockMessageDefault) ?></h3>
                            <ul class="lock-preview__list" data-lock-preview-lines>
                                <?php foreach ($lockLines as $line): ?>
                                    <li><?= htmlspecialchars($line) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                    <p class="modal__hint">Podgląd blokady aktualizuje się automatycznie podczas edycji ustawień.</p>
                </div>
                <div class="modal__actions">
                    <button type="submit" class="btn btn--primary" <?= $canManage ? '' : 'disabled' ?>>Zastosuj blokadę</button>
                    <button type="button" class="btn btn--ghost" data-lock-modal-close>Anuluj</button>
                </div>
            </form>
        </section>
    </div>
</div>
<footer class="footer">
    <small>&copy; <?= date('Y') ?> RemoteAccessor. Wszelkie prawa zastrzeżone.</small>
</footer>
</body>
</html>

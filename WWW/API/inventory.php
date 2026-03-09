<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/computer_categories.php';
require_once __DIR__ . '/../lib/utils.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$applicationIdParam = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
$numericIdParam = isset($_GET['id']) ? trim((string) $_GET['id']) : '';

auth_start_session();
$currentUser = auth_current_user();
$isAuthenticated = $currentUser !== null;

if ($applicationIdParam === '' && $numericIdParam !== '' && ctype_digit($numericIdParam)) {
    $stmt = $pdo->prepare('SELECT application_id FROM agents WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => (int) $numericIdParam]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && isset($row['application_id'])) {
        $applicationIdParam = (string) $row['application_id'];
    }
}

$applicationId = $applicationIdParam;

if (!$isAuthenticated) {
    if ($applicationId === '') {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'unauthorized',
            'message' => 'Sesja wygasła. Zaloguj się ponownie.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $stmt = $pdo->prepare('SELECT application_id FROM agents WHERE application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $exists = (bool) $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$exists) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'agent_not_found',
            'message' => 'Agent nie został odnaleziony.',
        ], JSON_THROW_ON_ERROR);
        return;
    }

    echo json_encode([
        'success' => true,
        'agent' => [
            'application_id' => $applicationId,
        ],
    ], JSON_THROW_ON_ERROR);
    return;
}

$currentUser = auth_require_user_for_api();
$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];
$accountId = (int) ($currentUser['id'] ?? 0);

$categoryData = [
    'items' => [],
    'map' => [],
    'assignments' => [],
    'states' => [],
];

if ($accountId > 0) {
    try {
        $categoryData = account_categories_load($pdo, $accountId);
    } catch (Throwable) {
        $categoryData = [
            'items' => [],
            'map' => [],
            'assignments' => [],
            'states' => [],
        ];
    }
}

$generatedAt = gmdate(DATE_ATOM);

if ($applicationId !== '') {
    try {
        $agentId = resolve_agent_id($pdo, $applicationId);
        if ($agentId === null) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'error' => 'agent_not_found',
                'message' => 'Agent nie został odnaleziony.',
            ], JSON_THROW_ON_ERROR);
            return;
        }

        $computer = fetch_computer($pdo, $applicationId);
        if (!$isAdmin) {
            $allowedSet = array_flip(array_map('strval', $accessibleAgents));
            if (!isset($allowedSet[$applicationId])) {
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'error' => 'forbidden',
                    'message' => 'Brak uprawnień do tego komputera.',
                ], JSON_THROW_ON_ERROR);
                return;
            }
        }
        if (($computer['permissions']['is_visible'] ?? true) === false) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'suspended',
                'message' => 'Dostęp do tego komputera został zawieszony przez administratora.',
            ], JSON_THROW_ON_ERROR);
            return;
        }

        $single = [$computer];
        account_categories_assign_computers($single, $categoryData);
        $computer = $single[0];

        $payload = serialize_computer_payload($computer, $computer['display_timezone'] ?? null);

        echo json_encode([
            'success' => true,
            'computer' => $payload,
            'status' => $payload['status'] ?? null,
            'generated_at' => $generatedAt,
        ], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'fetch_failed',
            'message' => $e->getMessage(),
        ], JSON_THROW_ON_ERROR);
    }
    return;
}

try {
    $computers = fetch_computers($pdo);
    if (!$isAdmin) {
        $allowedSet = array_flip(array_map('strval', $accessibleAgents));
        $computers = array_filter($computers, static function (array $computer) use ($allowedSet): bool {
            $appId = (string) ($computer['application_id'] ?? '');
            return $appId !== '' && isset($allowedSet[$appId]);
        });
    }
    $computers = array_values(array_filter($computers, static function (array $computer): bool {
        return ($computer['permissions']['is_visible'] ?? true) !== false;
    }));
    account_categories_assign_computers($computers, $categoryData);
    $summary = summarize_statuses($computers);
    $serialized = array_map(static function (array $computer) {
        return serialize_computer_payload($computer, $computer['display_timezone'] ?? null);
    }, $computers);

    echo json_encode([
        'success' => true,
        'computers' => $serialized,
        'summary' => $summary,
        'generated_at' => $generatedAt,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'fetch_failed',
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
}
<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../api_guard.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/computer_categories.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'database_unavailable',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$accountId = (int) ($currentUser['id'] ?? 0);
$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];

if ($accountId <= 0) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'forbidden',
        'message' => 'Brak dostępu.',
    ], JSON_THROW_ON_ERROR);
    return;
}

if ($method === 'GET') {
    try {
        $categoryData = account_categories_load($pdo, $accountId);
    } catch (Throwable $exception) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'categories_fetch_failed',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $assignments = [];
    if ($categoryData['assignments']) {
        $agentIds = array_keys($categoryData['assignments']);
        $placeholders = implode(', ', array_fill(0, count($agentIds), '?'));
        try {
            $stmt = $pdo->prepare('SELECT id, application_id FROM agents WHERE id IN (' . $placeholders . ')');
            $stmt->execute($agentIds);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $agentId = (int) ($row['id'] ?? 0);
                $applicationId = (string) ($row['application_id'] ?? '');
                if (!$agentId || $applicationId === '') {
                    continue;
                }
                $categoryId = $categoryData['assignments'][$agentId] ?? null;
                if ($categoryId === null) {
                    continue;
                }
                $assignments[$applicationId] = [
                    'category_id' => $categoryId,
                    'category_key' => account_categories_key((int) $categoryId),
                ];
            }
        } catch (Throwable) {
            $assignments = [];
        }
    }

    echo json_encode([
        'success' => true,
        'categories' => $categoryData['items'],
        'states' => $categoryData['states'],
        'assignments' => $assignments,
    ], JSON_THROW_ON_ERROR);
    return;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
        'message' => 'Nieobsługiwana metoda.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$raw = file_get_contents('php://input');
try {
    $payload = json_decode($raw ?: '{}', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Nieprawidłowy format danych.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$action = isset($payload['action']) ? trim((string) $payload['action']) : '';
if ($action === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_action',
        'message' => 'Nieznana operacja.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$csrfToken = (string) ($payload['csrf'] ?? '');
if ($csrfToken === '' || !auth_validate_csrf($csrfToken)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_csrf',
        'message' => 'Nieprawidłowy token bezpieczeństwa.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    switch ($action) {
        case 'create':
            $name = (string) ($payload['name'] ?? '');
            $category = account_categories_create($pdo, $accountId, $name);
            echo json_encode([
                'success' => true,
                'category' => $category,
                'csrf' => auth_generate_csrf(),
            ], JSON_THROW_ON_ERROR);
            return;

        case 'rename':
            $categoryId = isset($payload['category_id']) ? (int) $payload['category_id'] : 0;
            $name = (string) ($payload['name'] ?? '');
            if ($categoryId <= 0) {
                throw new InvalidArgumentException('Wybierz kategorię.');
            }
            $category = account_categories_update($pdo, $accountId, $categoryId, $name);
            echo json_encode([
                'success' => true,
                'category' => $category,
                'csrf' => auth_generate_csrf(),
            ], JSON_THROW_ON_ERROR);
            return;

        case 'delete':
            $categoryId = isset($payload['category_id']) ? (int) $payload['category_id'] : 0;
            if ($categoryId <= 0) {
                throw new InvalidArgumentException('Wybierz kategorię.');
            }
            $category = account_categories_delete($pdo, $accountId, $categoryId);
            echo json_encode([
                'success' => true,
                'category' => $category,
                'csrf' => auth_generate_csrf(),
            ], JSON_THROW_ON_ERROR);
            return;

        case 'assign':
            $applicationId = isset($payload['application_id']) ? trim((string) $payload['application_id']) : '';
            if ($applicationId === '') {
                throw new InvalidArgumentException('Wskaż komputer.');
            }
            $categoryId = array_key_exists('category_id', $payload) && $payload['category_id'] !== null
                ? (int) $payload['category_id']
                : null;

            $agentId = resolve_agent_id($pdo, $applicationId);
            if ($agentId === null) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'error' => 'agent_not_found',
                    'message' => 'Komputer nie został odnaleziony.',
                    'csrf' => auth_generate_csrf(),
                ], JSON_THROW_ON_ERROR);
                return;
            }

            if (!$isAdmin) {
                $allowedSet = array_flip(array_map('strval', $accessibleAgents));
                if (!isset($allowedSet[$applicationId])) {
                    http_response_code(403);
                    echo json_encode([
                        'success' => false,
                        'error' => 'forbidden',
                        'message' => 'Brak uprawnień do tego komputera.',
                        'csrf' => auth_generate_csrf(),
                    ], JSON_THROW_ON_ERROR);
                    return;
                }
            }

            $category = null;
            if ($categoryId !== null) {
                $category = account_categories_find($pdo, $accountId, $categoryId);
                if ($category === null) {
                    http_response_code(404);
                    echo json_encode([
                        'success' => false,
                        'error' => 'category_not_found',
                        'message' => 'Wybrana kategoria nie istnieje.',
                        'csrf' => auth_generate_csrf(),
                    ], JSON_THROW_ON_ERROR);
                    return;
                }
            }

            account_categories_assign($pdo, $accountId, $agentId, $categoryId);

            echo json_encode([
                'success' => true,
                'assignment' => [
                    'application_id' => $applicationId,
                    'category_id' => $categoryId,
                    'category_key' => $categoryId !== null ? account_categories_key($categoryId) : account_categories_uncategorized_key(),
                    'category_name' => $category['name'] ?? null,
                    'category_sort_order' => $category['sort_order'] ?? null,
                    'category' => $category,
                ],
                'csrf' => auth_generate_csrf(),
            ], JSON_THROW_ON_ERROR);
            return;

        case 'state':
            $categoryKey = isset($payload['category_key']) ? trim((string) $payload['category_key']) : '';
            if ($categoryKey === '') {
                throw new InvalidArgumentException('Nieprawidłowa sekcja.');
            }
            $expandedRaw = $payload['expanded'] ?? null;
            $expanded = is_bool($expandedRaw) ? $expandedRaw : filter_var($expandedRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $expanded = $expanded !== null ? $expanded : false;
            account_categories_set_state($pdo, $accountId, $categoryKey, $expanded);
            echo json_encode([
                'success' => true,
                'state' => [
                    'category_key' => $categoryKey,
                    'expanded' => (bool) $expanded,
                ],
                'csrf' => auth_generate_csrf(),
            ], JSON_THROW_ON_ERROR);
            return;

        default:
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'invalid_action',
                'message' => 'Nieznana operacja.',
                'csrf' => auth_generate_csrf(),
            ], JSON_THROW_ON_ERROR);
            return;
    }
} catch (InvalidArgumentException $exception) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'validation_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (RuntimeException $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'operation_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'operation_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

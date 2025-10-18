<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api_guard.php';
require_once __DIR__ . '/../../lib/account_profile.php';

header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
try {
    $payload = json_decode($raw ?: '[]', true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_payload',
        'message' => 'Nieprawidłowy format danych wejściowych.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$csrf = (string) ($payload['csrf'] ?? '');
if ($csrf === '' || !auth_validate_csrf($csrf)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_csrf',
        'message' => 'Nieprawidłowy token bezpieczeństwa.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

$nickname = isset($payload['nickname']) ? trim((string) $payload['nickname']) : null;
$firstName = account_profile_normalize_string($payload['first_name'] ?? null, 80);
$lastName = account_profile_normalize_string($payload['last_name'] ?? null, 80);
$discord = account_profile_normalize_string($payload['discord'] ?? null, 80);
$bio = account_profile_normalize_string($payload['bio'] ?? null, 2000);
$websiteInput = $payload['website'] ?? null;
$website = null;
if ($websiteInput !== null && $websiteInput !== '') {
    $website = account_profile_normalize_website((string) $websiteInput);
    if ($website === null) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'invalid_website',
            'message' => 'Podaj prawidłowy adres strony internetowej (https://example.com).',
            'csrf' => auth_generate_csrf(),
        ], JSON_THROW_ON_ERROR);
        return;
    }
}

try {
    $pdo = systeminfo_pdo();
    $pdo->beginTransaction();

    $accountId = (int) $currentUser['id'];
    $account = auth_fetch_account_by_id($pdo, $accountId);
    if (!$account) {
        throw new RuntimeException('Nie znaleziono konta.');
    }

    $profileBefore = account_profile_fetch($pdo, $accountId);
    $changes = [];

    if ($nickname !== null && $nickname !== '' && $nickname !== (string) ($account['nickname'] ?? '')) {
        auth_update_nickname($pdo, $accountId, $nickname);
        $changes['nickname'] = [
            'old' => $account['nickname'],
            'new' => $nickname,
        ];
        $account['nickname'] = $nickname;
    }

    $updateFields = [];
    if ($firstName !== $profileBefore['first_name']) {
        $updateFields['first_name'] = $firstName;
    }
    if ($lastName !== $profileBefore['last_name']) {
        $updateFields['last_name'] = $lastName;
    }
    if ($discord !== $profileBefore['discord']) {
        $updateFields['discord'] = $discord;
    }
    if ($website !== $profileBefore['website']) {
        $updateFields['website'] = $website;
    }
    if ($bio !== $profileBefore['bio']) {
        $updateFields['bio'] = $bio;
    }

    if ($updateFields) {
        $profileAfter = account_profile_upsert($pdo, $accountId, $updateFields);
        $delta = [];
        foreach ($updateFields as $key => $value) {
            $delta[$key] = [
                'old' => $profileBefore[$key] ?? null,
                'new' => $profileAfter[$key] ?? null,
            ];
        }
        $changes['profile_fields'] = $delta;
    } else {
        $profileAfter = $profileBefore;
    }

    if ($changes) {
        account_profile_record_event($pdo, $accountId, 'profile_updated', $changes);
    }

    $pdo->commit();

    $csrfToken = auth_generate_csrf();

    echo json_encode([
        'success' => true,
        'account' => [
            'nickname' => $account['nickname'],
        ],
        'profile' => [
            'first_name' => $profileAfter['first_name'],
            'last_name' => $profileAfter['last_name'],
            'discord' => $profileAfter['discord'],
            'website' => $profileAfter['website'],
            'bio' => $profileAfter['bio'],
        ],
        'csrf' => $csrfToken,
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    $pdo?->rollBack();
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'validation_error',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    $pdo?->rollBack();
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'profile_update_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

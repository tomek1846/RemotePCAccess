<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api_guard.php';
require_once __DIR__ . '/../../lib/account_profile.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_method',
        'message' => 'Obsługiwane są tylko żądania POST.',
    ], JSON_THROW_ON_ERROR);
    return;
}

$csrf = (string) ($_POST['csrf'] ?? '');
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

if (!isset($_FILES['avatar'])) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'missing_file',
        'message' => 'Nie przesłano pliku.',
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
    return;
}

try {
    $pdo = systeminfo_pdo();
    $accountId = (int) $currentUser['id'];
    $profile = account_profile_store_avatar($pdo, $accountId, $_FILES['avatar']);
    $avatarUrl = account_profile_avatar_url($profile['avatar_path']);

    echo json_encode([
        'success' => true,
        'profile' => $profile,
        'avatar_url' => $avatarUrl,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'avatar_upload_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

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

$emailInput = isset($payload['email']) ? trim((string) $payload['email']) : '';
$password = isset($payload['password']) ? (string) $payload['password'] : '';
$credential = $payload['credential'] ?? null;

try {
    $pdo = systeminfo_pdo();
    $accountId = (int) $currentUser['id'];
    $account = auth_fetch_account_by_id($pdo, $accountId);
    if (!$account) {
        throw new RuntimeException('Nie znaleziono konta.');
    }

    $normalizedEmail = '';
    if ($emailInput !== '') {
        $normalizedEmail = auth_normalize_email($emailInput);
        if (!filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            throw new AuthException('Podaj prawidłowy adres e-mail.');
        }
        if (auth_email_exists($pdo, $normalizedEmail, $accountId)) {
            throw new AuthException('Adres e-mail jest już przypisany do innego konta.');
        }
    }

    $currentEmail = (string) ($account['email'] ?? '');
    if ($normalizedEmail === $currentEmail) {
        echo json_encode([
            'success' => true,
            'email' => $currentEmail,
            'csrf' => auth_generate_csrf(),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    $verified = false;
    if ($password !== '' && auth_verify_password($pdo, $accountId, $password)) {
        $verified = true;
    }

    if (!$verified && is_array($credential)) {
        auth_verify_webauthn_for_account($pdo, $accountId, $credential);
        $verified = true;
    }

    if (!$verified) {
        throw new AuthException('Aby zmienić e-mail, potwierdź tożsamość hasłem lub kluczem bezpieczeństwa.');
    }

    $stmt = $pdo->prepare('UPDATE accounts SET email = :email WHERE id = :id');
    $emailValue = $normalizedEmail !== '' ? $normalizedEmail : null;
    if ($emailValue === null) {
        $stmt->bindValue(':email', null, PDO::PARAM_NULL);
    } else {
        $stmt->bindValue(':email', $emailValue, PDO::PARAM_STR);
    }
    $stmt->bindValue(':id', $accountId, PDO::PARAM_INT);
    $stmt->execute();

    account_profile_record_event($pdo, $accountId, 'email_updated', [
        'old' => $currentEmail ?: null,
        'new' => $emailValue,
    ]);

    echo json_encode([
        'success' => true,
        'email' => $emailValue,
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (AuthException $exception) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => 'validation_error',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'email_update_failed',
        'message' => $exception->getMessage(),
        'csrf' => auth_generate_csrf(),
    ], JSON_THROW_ON_ERROR);
}

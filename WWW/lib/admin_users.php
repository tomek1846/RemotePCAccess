<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/account_profile.php';
require_once __DIR__ . '/utils.php';

const ADMIN_PASSKEY_ACCOUNT_SESSION = 'admin_webauthn_account';

function admin_users_search(PDO $pdo, string $query, int $limit = 50): array
{
    admin_users_ensure_schema($pdo);

    $normalized = trim($query);
    $normalizedLower = function_exists('mb_strtolower') ? mb_strtolower($normalized) : strtolower($normalized);
    $like = '%' . $normalizedLower . '%';

    $sql = <<<SQL
        SELECT
            a.id,
            a.user_id,
            a.nickname,
            a.email,
            a.is_admin,
            a.created_at,
            a.updated_at,
            a.FristloginIP,
            a.LastloginIP,
            a.is_blocked,
            MAX(s.last_seen_at) AS last_seen_at,
            MAX(s.created_at) AS last_login_at,
            SUM(CASE WHEN s.is_active = 1 THEN 1 ELSE 0 END) AS active_sessions
        FROM accounts a
        LEFT JOIN account_sessions s ON s.account_id = a.id
        WHERE (:search = ''
            OR LOWER(a.user_id) LIKE :like_user_id
            OR LOWER(a.nickname) LIKE :like_nickname
            OR LOWER(a.email) LIKE :like_email
            OR LOWER(a.FristloginIP) LIKE :like_first_ip
            OR LOWER(a.LastloginIP) LIKE :like_last_ip
            OR LOWER(s.ip_address) LIKE :like_session_ip)
        GROUP BY a.id, a.user_id, a.nickname, a.email, a.is_admin, a.created_at, a.updated_at, a.FristloginIP, a.LastloginIP, a.is_blocked
        ORDER BY (last_seen_at IS NULL), last_seen_at DESC, a.created_at DESC
        LIMIT :limit
    SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':search', $normalizedLower);
    $stmt->bindValue(':like_user_id', $like);
    $stmt->bindValue(':like_nickname', $like);
    $stmt->bindValue(':like_email', $like);
    $stmt->bindValue(':like_first_ip', $like);
    $stmt->bindValue(':like_last_ip', $like);
    $stmt->bindValue(':like_session_ip', $like);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $results = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $row['id'] = (int) ($row['id'] ?? 0);
        $row['is_admin'] = !empty($row['is_admin']);
        $row['is_blocked'] = !empty($row['is_blocked']);
        $row['active_sessions'] = (int) ($row['active_sessions'] ?? 0);
        $row['last_seen_at'] = parse_datetime($row['last_seen_at'] ?? $row['last_login_at'] ?? null);
        $row['created_at'] = parse_datetime($row['created_at'] ?? null);
        $row['updated_at'] = parse_datetime($row['updated_at'] ?? null);
        $row['FristloginIP'] = $row['FristloginIP'] ?: null;
        $row['LastloginIP'] = $row['LastloginIP'] ?: null;
        $results[] = $row;
    }

    return $results;
}

function admin_users_fetch_sessions(PDO $pdo, int $accountId): array
{
    $sql = 'SELECT id, ip_address, user_agent, created_at, last_seen_at, is_active FROM account_sessions WHERE account_id = :account ORDER BY last_seen_at DESC, created_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':account' => $accountId]);

    $sessions = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $sessions[] = [
            'id' => (int) ($row['id'] ?? 0),
            'ip_address' => $row['ip_address'] ?: null,
            'user_agent' => $row['user_agent'] ?: null,
            'created_at' => parse_datetime($row['created_at'] ?? null),
            'last_seen_at' => parse_datetime($row['last_seen_at'] ?? null),
            'is_active' => !empty($row['is_active']),
        ];
    }

    return $sessions;
}

function admin_users_fetch_audit_logs(PDO $pdo, int $accountId, int $limit = 20): array
{
    account_profile_ensure_schema($pdo);

    $stmt = $pdo->prepare('SELECT id, action, details_json, ip_address, user_agent, created_at FROM account_audit_logs WHERE account_id = :account ORDER BY created_at DESC LIMIT :limit');
    $stmt->bindValue(':account', $accountId, PDO::PARAM_INT);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $logs = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $details = [];
        if (!empty($row['details_json'])) {
            try {
                $decoded = json_decode($row['details_json'], true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable $exception) {
                $decoded = null;
            }
            if (is_array($decoded)) {
                $details = $decoded;
            }
        }
        $logs[] = [
            'id' => (int) ($row['id'] ?? 0),
            'action' => $row['action'] ?? null,
            'details' => $details,
            'ip_address' => $row['ip_address'] ?? null,
            'user_agent' => $row['user_agent'] ?? null,
            'created_at' => parse_datetime($row['created_at'] ?? null),
        ];
    }

    return $logs;
}

function admin_users_format_session_ip(array $session): ?string
{
    $ip = $session['ip_address'] ?? null;
    if (!$ip) {
        return null;
    }

    return trim($ip) !== '' ? $ip : null;
}

function admin_users_ensure_schema(PDO $pdo): void
{
    auth_ensure_user_id_column($pdo);
    auth_ensure_block_columns($pdo);
}

function admin_users_assign_agent(PDO $pdo, int $accountId, string $identifier): array
{
    $token = trim($identifier);
    if ($token === '') {
        throw new InvalidArgumentException('Podaj identyfikator aplikacji lub token agenta.');
    }

    $stmt = $pdo->prepare('SELECT id, application_id, computer_name, hostname FROM agents WHERE application_id = :identifier OR token = :identifier LIMIT 1');
    $stmt->execute([':identifier' => $token]);
    $agent = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$agent) {
        throw new AuthException('Nie znaleziono agenta o podanym identyfikatorze ani tokenie.');
    }

    $link = $pdo->prepare('INSERT IGNORE INTO account_agent_access (account_id, agent_id) VALUES (:account_id, :agent_id)');
    $link->execute([
        ':account_id' => $accountId,
        ':agent_id' => (int) $agent['id'],
    ]);

    return [
        'granted' => $link->rowCount() > 0,
        'agent' => [
            'application_id' => $agent['application_id'] ?? null,
            'computer_name' => $agent['computer_name'] ?? null,
            'hostname' => $agent['hostname'] ?? null,
        ],
    ];
}

function admin_users_revoke_session(PDO $pdo, int $accountId, int $sessionId): bool
{
    $stmt = $pdo->prepare('UPDATE account_sessions SET is_active = 0 WHERE id = :id AND account_id = :account');
    $stmt->execute([
        ':id' => $sessionId,
        ':account' => $accountId,
    ]);

    return $stmt->rowCount() > 0;
}

function admin_users_logout_everywhere(PDO $pdo, int $accountId): int
{
    $stmt = $pdo->prepare('UPDATE account_sessions SET is_active = 0 WHERE account_id = :account');
    $stmt->execute([':account' => $accountId]);

    return (int) $stmt->rowCount();
}

function admin_users_remove_passkey(PDO $pdo, int $accountId, int $credentialId): bool
{
    $stmt = $pdo->prepare('DELETE FROM account_webauthn_credentials WHERE id = :id AND account_id = :account');
    $stmt->execute([
        ':id' => $credentialId,
        ':account' => $accountId,
    ]);

    return $stmt->rowCount() > 0;
}

function admin_users_rename_passkey(PDO $pdo, int $accountId, int $credentialId, string $label): bool
{
    $normalized = trim($label);
    if ($normalized !== '' && function_exists('mb_strlen') && mb_strlen($normalized) > 191) {
        $normalized = mb_substr($normalized, 0, 191);
    } elseif ($normalized !== '' && strlen($normalized) > 191) {
        $normalized = substr($normalized, 0, 191);
    }

    $stmt = $pdo->prepare('UPDATE account_webauthn_credentials SET name = :name WHERE id = :id AND account_id = :account');
    $stmt->execute([
        ':name' => $normalized !== '' ? $normalized : null,
        ':id' => $credentialId,
        ':account' => $accountId,
    ]);

    return $stmt->rowCount() > 0;
}

function admin_users_start_passkey_registration(PDO $pdo, array $account): array
{
    auth_start_session();

    $accountId = (int) ($account['id'] ?? 0);
    if ($accountId <= 0) {
        throw new InvalidArgumentException('Brak identyfikatora konta.');
    }

    $userId = auth_assign_user_id($pdo, $accountId, $account['user_id'] ?? null);
    $displayName = trim((string) ($account['nickname'] ?? ''));
    if ($displayName === '') {
        $displayName = $userId;
    }

    [$rpId, $rpName, $origin] = auth_webauthn_context();
    $challenge = remoteaccessor_webauthn_generate_challenge();
    $userHandle = remoteaccessor_webauthn_generate_challenge(32);
    $excludeCredentials = auth_fetch_webauthn_credentials($pdo, $accountId);

    $_SESSION['webauthn_challenge'] = $challenge;
    $_SESSION['webauthn_user_handle'] = $userHandle;
    $_SESSION['webauthn_expected_origin'] = $origin;
    $_SESSION['webauthn_expected_rp'] = $rpId;
    $_SESSION['webauthn_expected_user_id'] = $userId;
    $_SESSION[ADMIN_PASSKEY_ACCOUNT_SESSION] = $accountId;

    return remoteaccessor_webauthn_registration_options(
        $rpId,
        $rpName,
        $challenge,
        $userHandle,
        $excludeCredentials,
        [
            'name' => $userId,
            'displayName' => $displayName,
        ]
    );
}

function admin_users_finish_passkey_registration(PDO $pdo, array $account, array $payload, ?string $label = null): array
{
    auth_start_session();

    $accountId = (int) ($account['id'] ?? 0);
    if ($accountId <= 0) {
        throw new InvalidArgumentException('Brak identyfikatora konta.');
    }

    $expectedAccount = (int) ($_SESSION[ADMIN_PASSKEY_ACCOUNT_SESSION] ?? 0);
    if ($expectedAccount !== $accountId) {
        throw new AuthException('Brak aktywnej rejestracji PassKey dla tego konta.');
    }

    try {
        $result = auth_finish_webauthn_registration($pdo, $payload);
    } finally {
        unset($_SESSION[ADMIN_PASSKEY_ACCOUNT_SESSION]);
    }

    $name = $label !== null ? trim($label) : '';
    if ($name === '') {
        $name = $payload['name'] ?? ($account['nickname'] ?? null);
        if (is_array($payload) && isset($payload['name'])) {
            $name = trim((string) $payload['name']);
        }
        if ($name === '' || $name === null) {
            $name = 'PassKey ' . date('Y-m-d H:i');
        }
    }

    auth_store_webauthn_credential($pdo, $accountId, $result, $name);

    return [
        'id' => remoteaccessor_base64url_encode($result->credentialId),
        'name' => $name,
        'counter' => $result->signatureCounter,
    ];
}

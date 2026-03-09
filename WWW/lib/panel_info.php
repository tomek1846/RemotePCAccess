<?php

declare(strict_types=1);

function panel_info_ensure_schema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS panel_client_info (
            account_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            token_preview VARCHAR(16) NOT NULL,
            client_label VARCHAR(32) NOT NULL,
            panel_version VARCHAR(64) NOT NULL,
            computer_name VARCHAR(255) NULL,
            os_name VARCHAR(128) NULL,
            os_version VARCHAR(128) NULL,
            os_arch VARCHAR(64) NULL,
            local_ip VARCHAR(64) NULL,
            public_ip VARCHAR(64) NULL,
            libraries_json LONGTEXT NULL,
            environment_json LONGTEXT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (account_id),
            UNIQUE KEY idx_panel_token_hash (token_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function panel_info_hash_token(string $token): string
{
    return hash('sha256', $token);
}

function panel_info_normalize_ip(?string $ip): ?string
{
    if (!is_string($ip)) {
        return null;
    }
    $trimmed = trim($ip);
    if ($trimmed === '') {
        return null;
    }

    if (!filter_var($trimmed, FILTER_VALIDATE_IP)) {
        return null;
    }

    return $trimmed;
}

function panel_info_extract_environment(array $context): array
{
    $environment = $context['environment'] ?? [];
    if (!is_array($environment)) {
        $environment = [];
    }

    return $environment;
}

function panel_info_encode_json($value): ?string
{
    if ($value === null) {
        return null;
    }

    try {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        return null;
    }
}

function panel_info_store(PDO $pdo, int $accountId, string $token, array $context): void
{
    if ($accountId <= 0 || $token === '') {
        return;
    }

    panel_info_ensure_schema($pdo);

    $environment = panel_info_extract_environment($context);
    $system = isset($environment['system']) && is_array($environment['system']) ? $environment['system'] : [];
    $librariesRaw = isset($environment['libraries']) && is_array($environment['libraries']) ? $environment['libraries'] : [];
    $libraries = [];
    foreach ($librariesRaw as $libraryName => $libraryVersion) {
        $name = trim((string) $libraryName);
        if ($name === '') {
            continue;
        }
        $version = is_scalar($libraryVersion) ? trim((string) $libraryVersion) : '';
        $libraries[$name] = $version !== '' ? $version : 'n/d';
    }

    $panelVersion = (string) ($context['version'] ?? ($environment['panel_version'] ?? ''));
    $panelVersion = trim($panelVersion);
    $panelVersion = $panelVersion !== '' ? $panelVersion : 'n/d';
    $clientLabel = trim((string) ($context['client_label'] ?? 'desktop'));
    if ($clientLabel === '') {
        $clientLabel = 'desktop';
    }

    $localIp = panel_info_normalize_ip($context['local_ip'] ?? ($environment['local_ip'] ?? null));
    $publicIp = panel_info_normalize_ip($context['public_ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? null));

    $computerName = isset($environment['computer_name']) ? trim((string) $environment['computer_name']) : '';
    $osName = isset($system['os_name']) ? trim((string) $system['os_name']) : '';
    $osVersion = isset($system['os_version']) ? trim((string) $system['os_version']) : '';
    $osArch = isset($system['os_arch']) ? trim((string) $system['os_arch']) : '';

    if (empty($libraries)) {
        $libraries = [
            'PHP' => PHP_VERSION,
        ];
        if (defined('OPENSSL_VERSION_TEXT')) {
            $libraries['OpenSSL'] = OPENSSL_VERSION_TEXT;
        }
    }

    $tokenHash = panel_info_hash_token($token);
    $tokenPreview = substr($token, 0, 8);

    $librariesJson = panel_info_encode_json($libraries);
    $environmentJson = panel_info_encode_json($environment);

    $stmt = $pdo->prepare(
        'INSERT INTO panel_client_info (
            account_id, token_hash, token_preview, client_label, panel_version,
            computer_name, os_name, os_version, os_arch, local_ip, public_ip,
            libraries_json, environment_json
        ) VALUES (
            :account_id, :token_hash, :token_preview, :client_label, :panel_version,
            :computer_name, :os_name, :os_version, :os_arch, :local_ip, :public_ip,
            :libraries_json, :environment_json
        ) ON DUPLICATE KEY UPDATE
            token_hash = VALUES(token_hash),
            token_preview = VALUES(token_preview),
            client_label = VALUES(client_label),
            panel_version = VALUES(panel_version),
            computer_name = VALUES(computer_name),
            os_name = VALUES(os_name),
            os_version = VALUES(os_version),
            os_arch = VALUES(os_arch),
            local_ip = VALUES(local_ip),
            public_ip = VALUES(public_ip),
            libraries_json = VALUES(libraries_json),
            environment_json = VALUES(environment_json),
            updated_at = CURRENT_TIMESTAMP'
    );

    $stmt->execute([
        ':account_id' => $accountId,
        ':token_hash' => $tokenHash,
        ':token_preview' => $tokenPreview,
        ':client_label' => $clientLabel,
        ':panel_version' => $panelVersion,
        ':computer_name' => $computerName !== '' ? $computerName : null,
        ':os_name' => $osName !== '' ? $osName : null,
        ':os_version' => $osVersion !== '' ? $osVersion : null,
        ':os_arch' => $osArch !== '' ? $osArch : null,
        ':local_ip' => $localIp,
        ':public_ip' => $publicIp,
        ':libraries_json' => $librariesJson,
        ':environment_json' => $environmentJson,
    ]);

    error_log(sprintf(
        '[RemoteAccessor][Panel] Zaktualizowano dane panelu: account=%d token_prefix=%s panel=%s client=%s public_ip=%s local_ip=%s',
        $accountId,
        $tokenPreview,
        $panelVersion,
        $clientLabel,
        $publicIp ?? 'brak',
        $localIp ?? 'brak'
    ));
}

function panel_info_fetch(PDO $pdo, int $accountId): ?array
{
    if ($accountId <= 0) {
        return null;
    }

    panel_info_ensure_schema($pdo);

    $stmt = $pdo->prepare('SELECT * FROM panel_client_info WHERE account_id = :account LIMIT 1');
    $stmt->execute([':account' => $accountId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    $libraries = [];
    if (!empty($row['libraries_json'])) {
        try {
            $decoded = json_decode((string) $row['libraries_json'], true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $libraries = $decoded;
            }
        } catch (Throwable) {
            $libraries = [];
        }
    }

    $environment = [];
    if (!empty($row['environment_json'])) {
        try {
            $decoded = json_decode((string) $row['environment_json'], true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $environment = $decoded;
            }
        } catch (Throwable) {
            $environment = [];
        }
    }

    return [
        'account_id' => (int) $row['account_id'],
        'token_preview' => trim((string) $row['token_preview']),
        'panel_version' => trim((string) $row['panel_version']),
        'client_label' => trim((string) $row['client_label']),
        'local_ip' => $row['local_ip'] ? trim((string) $row['local_ip']) : null,
        'public_ip' => $row['public_ip'] ? trim((string) $row['public_ip']) : null,
        'computer_name' => $row['computer_name'] ? trim((string) $row['computer_name']) : null,
        'os_name' => $row['os_name'] ? trim((string) $row['os_name']) : null,
        'os_version' => $row['os_version'] ? trim((string) $row['os_version']) : null,
        'os_arch' => $row['os_arch'] ? trim((string) $row['os_arch']) : null,
        'libraries' => $libraries,
        'environment' => $environment,
        'updated_at' => $row['updated_at'] ?? null,
        'created_at' => $row['created_at'] ?? null,
    ];
}

function panel_info_clear_by_token(PDO $pdo, string $token): void
{
    if ($token === '') {
        return;
    }

    panel_info_ensure_schema($pdo);
    $hash = panel_info_hash_token($token);
    $stmt = $pdo->prepare('DELETE FROM panel_client_info WHERE token_hash = :hash');
    $stmt->execute([':hash' => $hash]);

    error_log(sprintf('[RemoteAccessor][Panel] Wyczyszczono dane panelu dla tokenu o prefiksie %s', substr($token, 0, 8)));
}


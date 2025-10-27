<?php

declare(strict_types=1);

function tls_certificates_ensure_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS agent_tls_certificates (
            agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            certificate_pem LONGTEXT NOT NULL,
            fingerprint_sha256 VARCHAR(128) NOT NULL,
            subject_common_name VARCHAR(255) DEFAULT NULL,
            issuer_common_name VARCHAR(255) DEFAULT NULL,
            valid_from DATETIME DEFAULT NULL,
            valid_to DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_agent_tls_certificates_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS agent_tls_certificates (
            agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            certificate_pem LONGTEXT NOT NULL,
            fingerprint_sha256 VARCHAR(128) NOT NULL,
            subject_common_name VARCHAR(255) DEFAULT NULL,
            issuer_common_name VARCHAR(255) DEFAULT NULL,
            valid_from DATETIME DEFAULT NULL,
            valid_to DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_agent_tls_certificates_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    $ensured = true;
}

function tls_certificate_normalize_label($value): ?string
{
    if ($value === null) {
        return null;
    }

    $string = trim((string) $value);
    if ($string === '') {
        return null;
    }

    if (function_exists('mb_substr')) {
        $string = mb_substr($string, 0, 255);
    } else {
        $string = substr($string, 0, 255);
    }

    return $string !== '' ? $string : null;
}

function tls_certificate_normalize_pem(string $pem): string
{
    $trimmed = trim($pem);
    if ($trimmed === '') {
        throw new InvalidArgumentException('Pusty certyfikat TLS.');
    }

    if (!str_contains($trimmed, '-----BEGIN CERTIFICATE-----')) {
        $base64 = base64_encode($trimmed);
        $trimmed = "-----BEGIN CERTIFICATE-----\n" . chunk_split($base64, 64, "\n")
            . "-----END CERTIFICATE-----\n";
    } elseif (!str_ends_with($trimmed, "\n")) {
        $trimmed .= "\n";
    }

    return $trimmed;
}

function tls_certificate_extract_der(string $pem): string
{
    $body = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/i', '', $pem);
    if ($body === null || $body === '') {
        throw new InvalidArgumentException('Nie udało się odczytać treści certyfikatu TLS.');
    }

    $der = base64_decode($body, true);
    if ($der === false) {
        throw new InvalidArgumentException('Nie udało się zdekodować certyfikatu TLS.');
    }

    return $der;
}

function tls_certificate_extract_common_name($subject): ?string
{
    if (!is_array($subject)) {
        return null;
    }

    foreach (['CN', 'cn', 'commonName'] as $key) {
        if (!empty($subject[$key])) {
            return (string) $subject[$key];
        }
    }

    if (!empty($subject['name']) && is_string($subject['name'])) {
        return trim((string) $subject['name']);
    }

    return null;
}

function tls_certificate_format_fingerprint(string $hash): string
{
    $normalized = preg_replace('/[^0-9a-fA-F]/', '', $hash);
    if ($normalized === null || $normalized === '') {
        $normalized = $hash;
    }
    $upper = strtoupper($normalized);
    $chunks = str_split($upper, 2);
    return implode(':', $chunks);
}

function tls_certificate_store_for_agent(PDO $pdo, int $agentId, string $certificatePem): array
{
    tls_certificates_ensure_table($pdo);

    $normalizedPem = tls_certificate_normalize_pem($certificatePem);
    $resource = @openssl_x509_read($normalizedPem);
    if ($resource === false) {
        throw new InvalidArgumentException('Nieprawidłowy certyfikat TLS.');
    }

    try {
        $details = openssl_x509_parse($resource);
        if (!is_array($details)) {
            throw new InvalidArgumentException('Nie udało się odczytać szczegółów certyfikatu TLS.');
        }

        $exported = '';
        if (!openssl_x509_export($resource, $exported)) {
            throw new InvalidArgumentException('Nie udało się wyeksportować certyfikatu TLS.');
        }
        $exported = tls_certificate_normalize_pem($exported);
        if (strlen($exported) > 500_000) {
            throw new InvalidArgumentException('Certyfikat TLS jest zbyt duży.');
        }

        $der = tls_certificate_extract_der($exported);
        $fingerprint = hash('sha256', $der);

        $subject = tls_certificate_normalize_label(tls_certificate_extract_common_name($details['subject'] ?? null));
        $issuer = tls_certificate_normalize_label(tls_certificate_extract_common_name($details['issuer'] ?? null));
        $validFrom = isset($details['validFrom_time_t'])
            ? gmdate('Y-m-d H:i:s', (int) $details['validFrom_time_t'])
            : null;
        $validTo = isset($details['validTo_time_t'])
            ? gmdate('Y-m-d H:i:s', (int) $details['validTo_time_t'])
            : null;

        $select = $pdo->prepare('SELECT fingerprint_sha256 FROM agent_tls_certificates WHERE agent_id = :id LIMIT 1');
        $select->execute([':id' => $agentId]);
        $existing = $select->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($existing && isset($existing['fingerprint_sha256'])
            && hash_equals((string) $existing['fingerprint_sha256'], $fingerprint)) {
            $touch = $pdo->prepare('UPDATE agent_tls_certificates SET updated_at = NOW() WHERE agent_id = :id');
            $touch->execute([':id' => $agentId]);
        } elseif ($existing) {
            $update = $pdo->prepare('UPDATE agent_tls_certificates
                SET certificate_pem = :pem,
                    fingerprint_sha256 = :fingerprint,
                    subject_common_name = :subject,
                    issuer_common_name = :issuer,
                    valid_from = :valid_from,
                    valid_to = :valid_to,
                    updated_at = NOW()
                WHERE agent_id = :id');
            $update->execute([
                ':pem' => $exported,
                ':fingerprint' => $fingerprint,
                ':subject' => $subject,
                ':issuer' => $issuer,
                ':valid_from' => $validFrom,
                ':valid_to' => $validTo,
                ':id' => $agentId,
            ]);
        } else {
            $insert = $pdo->prepare('INSERT INTO agent_tls_certificates
                (agent_id, certificate_pem, fingerprint_sha256, subject_common_name, issuer_common_name, valid_from, valid_to)
                VALUES (:id, :pem, :fingerprint, :subject, :issuer, :valid_from, :valid_to)');
            $insert->execute([
                ':id' => $agentId,
                ':pem' => $exported,
                ':fingerprint' => $fingerprint,
                ':subject' => $subject,
                ':issuer' => $issuer,
                ':valid_from' => $validFrom,
                ':valid_to' => $validTo,
            ]);
        }

        return [
            'certificate_pem' => $exported,
            'fingerprint_sha256' => $fingerprint,
            'subject_common_name' => $subject,
            'issuer_common_name' => $issuer,
            'valid_from' => $validFrom,
            'valid_to' => $validTo,
        ];
    } finally {
        if (is_resource($resource)) {
            openssl_x509_free($resource);
        }
    }
}

function tls_certificate_fetch(PDO $pdo, int $agentId): ?array
{
    tls_certificates_ensure_table($pdo);

    $stmt = $pdo->prepare('SELECT certificate_pem, fingerprint_sha256, subject_common_name, issuer_common_name, valid_from, valid_to
        FROM agent_tls_certificates WHERE agent_id = :id LIMIT 1');
    $stmt->execute([':id' => $agentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$row) {
        return null;
    }

    return $row;
}

function tls_certificate_fetch_by_application(PDO $pdo, string $applicationId): ?array
{
    tls_certificates_ensure_table($pdo);

    $stmt = $pdo->prepare('SELECT c.certificate_pem, c.fingerprint_sha256, c.subject_common_name, c.issuer_common_name,
            c.valid_from, c.valid_to
        FROM agent_tls_certificates c
        INNER JOIN agents a ON a.id = c.agent_id
        WHERE a.application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    return $row ?: null;
}

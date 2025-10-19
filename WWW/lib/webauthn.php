<?php

declare(strict_types=1);

require_once __DIR__ . '/utils.php';

class WebAuthnException extends AuthException
{
}

function systeminfo_webauthn_generate_challenge(int $length = 32): string
{
    if ($length < 16) {
        $length = 16;
    }

    return systeminfo_base64url_encode(random_bytes($length));
}

function systeminfo_webauthn_registration_options(
    string $rpId,
    string $rpName,
    string $challenge,
    string $userHandle,
    array $excludeCredentials = [],
    ?array $user = null
): array
{
    $userName = null;
    $userDisplayName = null;
    if (is_array($user)) {
        $userName = isset($user['name']) ? trim((string) $user['name']) : null;
        $userDisplayName = isset($user['displayName']) ? trim((string) $user['displayName']) : null;
    }

    if ($userName === null || $userName === '') {
        $userName = 'systeminfo-user';
    }

    if ($userDisplayName === null || $userDisplayName === '') {
        $userDisplayName = $userName !== '' ? $userName : 'Systeminfo User';
    }

    $publicKey = [
        'challenge' => $challenge,
        'rp' => [
            'id' => $rpId,
            'name' => $rpName,
        ],
        'user' => [
            'id' => $userHandle,
            'name' => $userName,
            'displayName' => $userDisplayName,
        ],
        'attestation' => 'none',
        'pubKeyCredParams' => [
            ['type' => 'public-key', 'alg' => -7],
            ['type' => 'public-key', 'alg' => -257],
        ],
        'authenticatorSelection' => [
            'residentKey' => 'preferred',
            'userVerification' => 'preferred',
        ],
        'timeout' => 60000,
    ];

    if ($excludeCredentials) {
        $normalized = [];
        foreach ($excludeCredentials as $credential) {
            $id = null;
            if (is_array($credential) && isset($credential['credential_id'])) {
                $id = $credential['credential_id'];
            } elseif (is_string($credential)) {
                $id = $credential;
            }
            if (is_string($id) && $id !== '') {
                $normalized[] = [
                    'type' => 'public-key',
                    'id' => systeminfo_base64url_encode($id),
                ];
            }
        }
        if ($normalized) {
            $publicKey['excludeCredentials'] = $normalized;
        }
    }

    return ['publicKey' => $publicKey];
}

function systeminfo_webauthn_authentication_options(string $rpId, string $challenge, array $allowCredentials = []): array
{
    $publicKey = [
        'challenge' => $challenge,
        'rpId' => $rpId,
        'timeout' => 60000,
        'userVerification' => 'preferred',
    ];

    $normalized = [];
    foreach ($allowCredentials as $credential) {
        if (!is_array($credential)) {
            continue;
        }
        $id = $credential['id'] ?? ($credential['credential_id'] ?? null);
        if (!is_string($id) || $id === '') {
            continue;
        }
        $entry = [
            'type' => 'public-key',
            'id' => systeminfo_base64url_encode($id),
        ];
        if (!empty($credential['transports'])) {
            $transports = $credential['transports'];
            if (is_string($transports)) {
                $decoded = json_decode($transports, true);
                if (is_array($decoded)) {
                    $transports = $decoded;
                }
            }
            if (is_array($transports)) {
                $entry['transports'] = array_values(array_filter(array_map('strval', $transports)));
                if (!$entry['transports']) {
                    unset($entry['transports']);
                }
            }
        }
        $normalized[] = $entry;
    }

    if ($normalized) {
        $publicKey['allowCredentials'] = $normalized;
    }

    return ['publicKey' => $publicKey];
}

function systeminfo_webauthn_cbor_decode(string $binary, int $offset = 0): array
{
    [$value, $newOffset] = systeminfo_webauthn_cbor_decode_value($binary, $offset);

    return [$value, $newOffset];
}

function systeminfo_webauthn_cbor_decode_value(string $binary, int $offset = 0): array
{
    $length = strlen($binary);
    if ($offset >= $length) {
        throw new WebAuthnException('Nieoczekiwany koniec danych CBOR.');
    }

    $initial = ord($binary[$offset]);
    $offset += 1;
    $majorType = $initial >> 5;
    $additional = $initial & 0x1F;
    [$valueLength, $offset] = systeminfo_webauthn_cbor_length($binary, $offset, $additional);

    return match ($majorType) {
        0 => [$valueLength, $offset],
        1 => [(-1 - $valueLength), $offset],
        2 => systeminfo_webauthn_cbor_read_bytes($binary, $offset, $valueLength),
        3 => systeminfo_webauthn_cbor_read_text($binary, $offset, $valueLength),
        4 => systeminfo_webauthn_cbor_read_array($binary, $offset, $valueLength),
        5 => systeminfo_webauthn_cbor_read_map($binary, $offset, $valueLength),
        6 => systeminfo_webauthn_cbor_decode_value($binary, $offset),
        7 => systeminfo_webauthn_cbor_simple($additional, $binary, $offset),
        default => throw new WebAuthnException('Nieobsługiwany typ CBOR.'),
    };
}

function systeminfo_webauthn_cbor_length(string $binary, int $offset, int $additional): array
{
    if ($additional < 24) {
        return [$additional, $offset];
    }

    return match ($additional) {
        24 => [ord(systeminfo_webauthn_expect_bytes($binary, $offset, 1)), $offset + 1],
        25 => [systeminfo_webauthn_unpack('n', $binary, $offset, 2), $offset + 2],
        26 => [systeminfo_webauthn_unpack('N', $binary, $offset, 4), $offset + 4],
        27 => [systeminfo_webauthn_unpack64($binary, $offset), $offset + 8],
        31 => throw new WebAuthnException('CBOR o nieokreślonej długości nie jest wspierany.'),
        default => throw new WebAuthnException('Nieobsługiwany format CBOR.'),
    };
}

function systeminfo_webauthn_expect_bytes(string $binary, int $offset, int $length): string
{
    $slice = substr($binary, $offset, $length);
    if (strlen($slice) !== $length) {
        throw new WebAuthnException('Nieoczekiwany koniec danych CBOR.');
    }

    return $slice;
}

function systeminfo_webauthn_unpack(string $format, string $binary, int $offset, int $length): int
{
    $slice = systeminfo_webauthn_expect_bytes($binary, $offset, $length);
    $value = unpack($format, $slice);

    return (int) ($value[1] ?? 0);
}

function systeminfo_webauthn_unpack64(string $binary, int $offset): int
{
    $slice = systeminfo_webauthn_expect_bytes($binary, $offset, 8);
    $parts = unpack('N2', $slice);

    return (int) (($parts[1] << 32) | $parts[2]);
}

function systeminfo_webauthn_cbor_read_bytes(string $binary, int $offset, int $length): array
{
    $slice = systeminfo_webauthn_expect_bytes($binary, $offset, $length);

    return [$slice, $offset + $length];
}

function systeminfo_webauthn_cbor_read_text(string $binary, int $offset, int $length): array
{
    $slice = systeminfo_webauthn_expect_bytes($binary, $offset, $length);

    return [$slice, $offset + $length];
}

function systeminfo_webauthn_cbor_read_array(string $binary, int $offset, int $length): array
{
    $values = [];
    for ($i = 0; $i < $length; $i++) {
        [$value, $offset] = systeminfo_webauthn_cbor_decode_value($binary, $offset);
        $values[] = $value;
    }

    return [$values, $offset];
}

function systeminfo_webauthn_cbor_read_map(string $binary, int $offset, int $length): array
{
    $map = [];
    for ($i = 0; $i < $length; $i++) {
        [$key, $offset] = systeminfo_webauthn_cbor_decode_value($binary, $offset);
        [$value, $offset] = systeminfo_webauthn_cbor_decode_value($binary, $offset);
        $map[$key] = $value;
    }

    return [$map, $offset];
}

function systeminfo_webauthn_cbor_simple(int $additional, string $binary, int $offset): array
{
    return match ($additional) {
        20 => [false, $offset],
        21 => [true, $offset],
        22 => [null, $offset],
        23 => [null, $offset],
        24 => [ord(systeminfo_webauthn_expect_bytes($binary, $offset, 1)), $offset + 1],
        25 => [systeminfo_webauthn_unpack('n', $binary, $offset, 2), $offset + 2],
        26 => [systeminfo_webauthn_unpack('N', $binary, $offset, 4), $offset + 4],
        27 => [systeminfo_webauthn_unpack64($binary, $offset), $offset + 8],
        default => throw new WebAuthnException('Nieobsługiwany prosty typ CBOR.'),
    };
}

function systeminfo_webauthn_parse_authenticator_data(string $binary, bool $expectAttested = false): array
{
    if (strlen($binary) < 37) {
        throw new WebAuthnException('Niepoprawne dane authenticatora.');
    }

    $offset = 0;
    $rpIdHash = substr($binary, $offset, 32);
    $offset += 32;
    $flags = ord($binary[$offset]);
    $offset += 1;
    $signCount = systeminfo_webauthn_unpack('N', $binary, $offset, 4);
    $offset += 4;

    $result = [
        'rpIdHash' => $rpIdHash,
        'flags' => $flags,
        'signCount' => $signCount,
        'raw' => $binary,
    ];

    $hasAttestedData = ($flags & 0x40) !== 0;
    if ($hasAttestedData) {
        if (strlen($binary) < $offset + 18) {
            throw new WebAuthnException('Brak danych poświadczenia.');
        }
        $result['aaguid'] = substr($binary, $offset, 16);
        $offset += 16;
        $credentialLength = systeminfo_webauthn_unpack('n', $binary, $offset, 2);
        $offset += 2;
        if (strlen($binary) < $offset + $credentialLength) {
            throw new WebAuthnException('Niepoprawna długość identyfikatora klucza.');
        }
        $result['credentialId'] = substr($binary, $offset, $credentialLength);
        $offset += $credentialLength;
        [$publicKey, $offset] = systeminfo_webauthn_cbor_decode($binary, $offset);
        $result['credentialPublicKey'] = $publicKey;
    } elseif ($expectAttested) {
        throw new WebAuthnException('Brak danych rejestracyjnych w authData.');
    }

    if (($flags & 0x80) !== 0) {
        [$extensions, $offset] = systeminfo_webauthn_cbor_decode($binary, $offset);
        $result['extensions'] = $extensions;
    }

    return $result;
}

function systeminfo_webauthn_validate_attestation_fido_u2f(array $attestation, string $clientDataHash): void
{
    $attStmt = $attestation['attStmt'] ?? [];
    $sig = $attStmt['sig'] ?? null;
    $x5c = $attStmt['x5c'] ?? null;
    if (!is_string($sig) || !is_array($x5c) || !isset($x5c[0]) || !is_string($x5c[0])) {
        throw new WebAuthnException('Niepoprawne dane attestation fido-u2f.');
    }

    $certificatePem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($x5c[0]), 64, "\n") . "-----END CERTIFICATE-----\n";
    $publicKey = openssl_pkey_get_public($certificatePem);
    if (!$publicKey) {
        throw new WebAuthnException('Nie udało się wczytać certyfikatu attestation.');
    }

    $u2fKey = $attestation['publicKeyU2f'] ?? null;
    if (!is_string($u2fKey)) {
        throw new WebAuthnException('Nieobsługiwany klucz publiczny dla fido-u2f.');
    }

    $verificationData = "\x00" . $attestation['rpIdHash'] . $clientDataHash . $attestation['credentialId'] . $u2fKey;
    $verified = openssl_verify($verificationData, $sig, $publicKey, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        throw new WebAuthnException('Podpis attestation jest nieprawidłowy.');
    }
}

function systeminfo_webauthn_cose_key_info($publicKey): array
{
    if (!is_array($publicKey)) {
        throw new WebAuthnException('Niepoprawny klucz publiczny.');
    }

    $kty = $publicKey[1] ?? $publicKey['kty'] ?? null;
    $alg = $publicKey[3] ?? $publicKey['alg'] ?? null;

    if ($kty === 2) {
        $curve = $publicKey[-1] ?? $publicKey['crv'] ?? null;
        $x = $publicKey[-2] ?? $publicKey['x'] ?? null;
        $y = $publicKey[-3] ?? $publicKey['y'] ?? null;
        if ($curve !== 1 || !is_string($x) || !is_string($y)) {
            throw new WebAuthnException('Obsługiwany jest tylko algorytm ES256.');
        }
        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw new WebAuthnException('Niepoprawny rozmiar klucza publicznego.');
        }

        $uncompressed = "\x04" . $x . $y;

        $algOid = "\x2A\x86\x48\xCE\x3D\x02\x01"; // id-ecPublicKey
        $curveOid = "\x2A\x86\x48\xCE\x3D\x03\x01\x07"; // prime256v1

        $algorithmIdentifier = "\x30" . systeminfo_webauthn_asn1_length(strlen($algOid) + strlen($curveOid)) .
            "\x06" . systeminfo_webauthn_asn1_length(strlen($algOid)) . $algOid .
            "\x06" . systeminfo_webauthn_asn1_length(strlen($curveOid)) . $curveOid;

        $subjectPublicKey = "\x03" . systeminfo_webauthn_asn1_length(strlen($uncompressed) + 1) . "\x00" . $uncompressed;

        $der = "\x30" . systeminfo_webauthn_asn1_length(strlen($algorithmIdentifier) + strlen($subjectPublicKey)) .
            $algorithmIdentifier . $subjectPublicKey;

        $pem = chunk_split(base64_encode($der), 64, "\n");

        return [
            'type' => 'ec2',
            'algorithm' => $alg ?? -7,
            'pem' => "-----BEGIN PUBLIC KEY-----\n{$pem}-----END PUBLIC KEY-----\n",
            'u2fKey' => $uncompressed,
        ];
    }

    if ($kty === 3) {
        if ($alg !== null && $alg !== -257) {
            throw new WebAuthnException('Obsługiwany jest tylko algorytm RS256 dla kluczy RSA.');
        }

        $n = $publicKey[-1] ?? $publicKey['n'] ?? null;
        $e = $publicKey[-2] ?? $publicKey['e'] ?? null;
        if (!is_string($n) || !is_string($e)) {
            throw new WebAuthnException('Niepoprawny klucz RSA.');
        }

        $modulus = systeminfo_webauthn_asn1_prepare_integer($n);
        $exponent = systeminfo_webauthn_asn1_prepare_integer($e);

        $modulusInteger = "\x02" . systeminfo_webauthn_asn1_length(strlen($modulus)) . $modulus;
        $exponentInteger = "\x02" . systeminfo_webauthn_asn1_length(strlen($exponent)) . $exponent;

        $rsaPublicKey = "\x30" . systeminfo_webauthn_asn1_length(strlen($modulusInteger) + strlen($exponentInteger)) .
            $modulusInteger . $exponentInteger;

        $oid = "\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01"; // rsaEncryption
        $algIdentifier = "\x30" . systeminfo_webauthn_asn1_length(strlen($oid) + 2) .
            "\x06" . systeminfo_webauthn_asn1_length(strlen($oid)) . $oid .
            "\x05\x00";

        $subjectPublicKey = "\x03" . systeminfo_webauthn_asn1_length(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;

        $der = "\x30" . systeminfo_webauthn_asn1_length(strlen($algIdentifier) + strlen($subjectPublicKey)) .
            $algIdentifier . $subjectPublicKey;

        $pem = chunk_split(base64_encode($der), 64, "\n");

        return [
            'type' => 'rsa',
            'algorithm' => $alg ?? -257,
            'pem' => "-----BEGIN PUBLIC KEY-----\n{$pem}-----END PUBLIC KEY-----\n",
            'u2fKey' => null,
        ];
    }

    throw new WebAuthnException('Nieobsługiwany typ klucza publicznego.');
}

function systeminfo_webauthn_cose_key_to_pem($publicKey): string
{
    $info = systeminfo_webauthn_cose_key_info($publicKey);

    return $info['pem'];
}

function systeminfo_webauthn_normalize_public_key(string $stored): string
{
    $candidates = [];
    $pushCandidate = static function ($value) use (&$candidates): void {
        if (!is_string($value)) {
            return;
        }

        $normalized = trim($value);
        if ($normalized === '') {
            return;
        }

        if (!in_array($normalized, $candidates, true)) {
            $candidates[] = $normalized;
        }
    };

    $pushCandidate($stored);
    if (strpbrk($stored, "\0") === false) {
        $stripped = preg_replace('/\s+/', '', $stored);
        if (is_string($stripped)) {
            $pushCandidate($stripped);
        }
    }

    $initial = $candidates;
    foreach ($initial as $candidate) {
        $base64 = base64_decode($candidate, true);
        if ($base64 !== false && $base64 !== '') {
            $pushCandidate($base64);
        }

        $normalized = strtr($candidate, '-_', '+/');
        if ($normalized !== $candidate) {
            $base64url = base64_decode($normalized, true);
            if ($base64url !== false && $base64url !== '') {
                $pushCandidate($base64url);
            }
        }
    }

    foreach ($candidates as $candidate) {
        $pem = systeminfo_webauthn_normalize_public_key_from_pem($candidate);
        if ($pem !== null) {
            return $pem;
        }

        if ($candidate !== '' && $candidate[0] === "\x30") {
            return systeminfo_webauthn_format_public_key_pem($candidate);
        }

        if ($candidate !== '' && ($candidate[0] === '{' || $candidate[0] === '[')) {
            $pem = systeminfo_webauthn_normalize_public_key_from_json($candidate);
            if ($pem !== null) {
                return $pem;
            }
        }

        try {
            [$decoded] = systeminfo_webauthn_cbor_decode($candidate, 0);
        } catch (Throwable $exception) {
            $decoded = null;
        }

        if (is_array($decoded)) {
            try {
                return systeminfo_webauthn_cose_key_to_pem($decoded);
            } catch (Throwable $exception) {
                // Ignoruj i spróbuj z następnym wariantem.
            }
        }
    }

    return $stored;
}

function systeminfo_webauthn_format_public_key_pem(string $der): string
{
    $base64 = chunk_split(base64_encode($der), 64, "\n");

    return "-----BEGIN PUBLIC KEY-----\n{$base64}-----END PUBLIC KEY-----\n";
}

function systeminfo_webauthn_normalize_public_key_from_pem(string $candidate): ?string
{
    if (!preg_match('/-----BEGIN ([^-]+)-----/i', $candidate, $match)) {
        return null;
    }

    $label = strtoupper(trim((string) ($match[1] ?? '')));
    $body = preg_replace('/-----BEGIN [^-]+-----|-----END [^-]+-----/i', '', $candidate);
    if (!is_string($body)) {
        return null;
    }

    $body = preg_replace('/\s+/', '', $body);
    if (!is_string($body) || $body === '') {
        return null;
    }

    $der = base64_decode($body, true);
    if ($der === false || $der === '') {
        return null;
    }

    if ($label === 'PUBLIC KEY') {
        return systeminfo_webauthn_format_public_key_pem($der);
    }

    if ($label === 'EC PUBLIC KEY') {
        return systeminfo_webauthn_format_public_key_pem($der);
    }

    return null;
}

function systeminfo_webauthn_normalize_public_key_from_json(string $candidate): ?string
{
    try {
        $decoded = json_decode($candidate, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        return null;
    }

    if (!is_array($decoded)) {
        return null;
    }

    $tryConvert = static function ($value): ?string {
        if (!is_array($value)) {
            return null;
        }

        if (isset($value['kty'])) {
            return systeminfo_webauthn_jwk_to_pem($value);
        }

        return null;
    };

    $pem = $tryConvert($decoded);
    if ($pem !== null) {
        return $pem;
    }

    if (isset($decoded['keys']) && is_array($decoded['keys'])) {
        foreach ($decoded['keys'] as $entry) {
            $pem = $tryConvert(is_array($entry) ? $entry : null);
            if ($pem !== null) {
                return $pem;
            }
        }
    }

    if (systeminfo_webauthn_is_list_array($decoded)) {
        foreach ($decoded as $entry) {
            $pem = $tryConvert(is_array($entry) ? $entry : null);
            if ($pem !== null) {
                return $pem;
            }
        }
    }

    return null;
}

function systeminfo_webauthn_is_list_array(array $array): bool
{
    $expected = 0;
    foreach ($array as $key => $_) {
        if ($key !== $expected) {
            return false;
        }
        $expected++;
    }

    return true;
}

function systeminfo_webauthn_jwk_to_pem(array $jwk): ?string
{
    $kty = strtoupper(trim((string) ($jwk['kty'] ?? '')));
    if ($kty === '') {
        return null;
    }

    if ($kty === 'EC' || $kty === 'EC2') {
        $curve = strtoupper(trim((string) ($jwk['crv'] ?? '')));
        if ($curve === 'P-256' || $curve === 'SECP256R1' || $curve === 'PRIME256V1') {
            $x = systeminfo_webauthn_decode_jwk_value($jwk['x'] ?? null);
            $y = systeminfo_webauthn_decode_jwk_value($jwk['y'] ?? null);
            if ($x !== null && $y !== null) {
                $cose = [
                    1 => 2,
                    3 => -7,
                    -1 => 1,
                    -2 => $x,
                    -3 => $y,
                ];

                try {
                    return systeminfo_webauthn_cose_key_to_pem($cose);
                } catch (Throwable $exception) {
                    return null;
                }
            }
        }

        return null;
    }

    if ($kty === 'RSA') {
        $n = systeminfo_webauthn_decode_jwk_value($jwk['n'] ?? null);
        $e = systeminfo_webauthn_decode_jwk_value($jwk['e'] ?? null);
        if ($n === null || $e === null) {
            return null;
        }

        $cose = [
            1 => 3,
            3 => -257,
            -1 => $n,
            -2 => $e,
        ];

        try {
            return systeminfo_webauthn_cose_key_to_pem($cose);
        } catch (Throwable $exception) {
            return null;
        }
    }

    return null;
}

function systeminfo_webauthn_decode_jwk_value($value): ?string
{
    if (!is_string($value)) {
        return null;
    }

    $trimmed = trim($value);
    if ($trimmed === '') {
        return null;
    }

    $decoded = systeminfo_base64url_decode($trimmed);
    if ($decoded !== false) {
        return $decoded;
    }

    $decoded = base64_decode($trimmed, true);
    if ($decoded !== false) {
        return $decoded;
    }

    return null;
}

function systeminfo_webauthn_asn1_length(int $length): string
{
    if ($length < 0x80) {
        return chr($length);
    }

    $bytes = '';
    while ($length > 0) {
        $bytes = chr($length & 0xFF) . $bytes;
        $length >>= 8;
    }

    return chr(0x80 | strlen($bytes)) . $bytes;
}

function systeminfo_webauthn_asn1_prepare_integer(string $value): string
{
    $value = ltrim($value, "\x00");
    if ($value === '') {
        $value = "\x00";
    }

    if ((ord($value[0]) & 0x80) !== 0) {
        $value = "\x00" . $value;
    }

    return $value;
}

function systeminfo_webauthn_parse_attestation(string $attestationObject): array
{
    [$decoded] = systeminfo_webauthn_cbor_decode($attestationObject, 0);
    if (!is_array($decoded)) {
        throw new WebAuthnException('Niepoprawny format attestation.');
    }

    $fmt = $decoded['fmt'] ?? null;
    $authData = $decoded['authData'] ?? null;
    $attStmt = $decoded['attStmt'] ?? [];

    if (!is_string($authData)) {
        throw new WebAuthnException('Brak danych authenticatora w attestation.');
    }

    $parsed = systeminfo_webauthn_parse_authenticator_data($authData, true);
    $publicKeyInfo = systeminfo_webauthn_cose_key_info($parsed['credentialPublicKey'] ?? null);
    $publicKeyPem = $publicKeyInfo['pem'];

    return [
        'fmt' => $fmt,
        'authData' => $authData,
        'attStmt' => is_array($attStmt) ? $attStmt : [],
        'rpIdHash' => $parsed['rpIdHash'],
        'flags' => $parsed['flags'],
        'signCount' => $parsed['signCount'],
        'credentialId' => $parsed['credentialId'],
        'credentialPublicKey' => $parsed['credentialPublicKey'] ?? null,
        'publicKeyPem' => $publicKeyPem,
        'publicKeyU2f' => $publicKeyInfo['u2fKey'],
        'publicKeyAlg' => $publicKeyInfo['algorithm'],
    ];
}

function systeminfo_webauthn_validate_attestation(array $attestation, string $clientDataHash): void
{
    $fmt = $attestation['fmt'] ?? null;
    if ($fmt === 'none' || $fmt === null) {
        return;
    }

    if ($fmt === 'fido-u2f') {
        systeminfo_webauthn_validate_attestation_fido_u2f($attestation, $clientDataHash);
        return;
    }

    if ($fmt !== 'packed') {
        throw new WebAuthnException('Nieobsługiwany format attestation.');
    }

    $attStmt = $attestation['attStmt'] ?? [];
    $sig = $attStmt['sig'] ?? null;
    $alg = $attStmt['alg'] ?? null;
    if (!is_string($sig) || !is_int($alg) || !in_array($alg, [-7, -257], true)) {
        throw new WebAuthnException('Nieobsługiwany algorytm attestation.');
    }

    $dataToVerify = $attestation['authData'] . $clientDataHash;
    $publicKey = null;

    if (!empty($attStmt['x5c']) && is_array($attStmt['x5c'])) {
        $certificate = $attStmt['x5c'][0] ?? null;
        if (is_string($certificate)) {
            $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($certificate), 64, "\n") . "-----END CERTIFICATE-----\n";
            $publicKey = openssl_pkey_get_public($pem);
        }
    }

    if (!$publicKey) {
        $publicKey = openssl_pkey_get_public($attestation['publicKeyPem']);
    }

    if (!$publicKey) {
        throw new WebAuthnException('Nie udało się wczytać klucza attestation.');
    }

    $verified = openssl_verify($dataToVerify, $sig, $publicKey, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        throw new WebAuthnException('Podpis attestation jest nieprawidłowy.');
    }
}

function systeminfo_webauthn_verify_assertion(
    string $rpId,
    string $expectedOrigin,
    string $expectedChallenge,
    string $clientDataJSON,
    string $authenticatorData,
    string $signature,
    string $publicKey,
    ?int $previousSignCount = null,
    bool $requireUserVerification = false
): array {
    try {
        $clientData = json_decode($clientDataJSON, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        throw new WebAuthnException('Niepoprawne dane klienta.');
    }

    if (($clientData['type'] ?? '') !== 'webauthn.get') {
        throw new WebAuthnException('Niepoprawny typ żądania logowania.');
    }

    if (!hash_equals($expectedChallenge, (string) ($clientData['challenge'] ?? ''))) {
        throw new WebAuthnException('Wyzwanie logowania wygasło.');
    }

    if (!hash_equals($expectedOrigin, (string) ($clientData['origin'] ?? ''))) {
        throw new WebAuthnException('Niepoprawne źródło żądania logowania.');
    }

    $parsed = systeminfo_webauthn_parse_authenticator_data($authenticatorData, false);

    if (!hash_equals(hash('sha256', $rpId, true), $parsed['rpIdHash'])) {
        throw new WebAuthnException('Niepoprawny identyfikator RP.');
    }

    if (($parsed['flags'] & 0x01) === 0) {
        throw new WebAuthnException('Użytkownik musi potwierdzić obecność.');
    }

    if ($requireUserVerification && ($parsed['flags'] & 0x04) === 0) {
        throw new WebAuthnException('Wymagane jest potwierdzenie tożsamości przez użytkownika.');
    }

    $clientHash = hash('sha256', $clientDataJSON, true);
    $verificationData = $authenticatorData . $clientHash;
    $normalizedKey = systeminfo_webauthn_normalize_public_key($publicKey);
    $key = openssl_pkey_get_public($normalizedKey);
    if (!$key) {
        throw new WebAuthnException('Nie udało się wczytać klucza publicznego użytkownika.');
    }

    $verified = openssl_verify($verificationData, $signature, $key, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        throw new WebAuthnException('Podpis logowania jest nieprawidłowy.');
    }

    if ($previousSignCount !== null && $previousSignCount > 0 && $parsed['signCount'] <= $previousSignCount) {
        throw new WebAuthnException('Wykryto potencjalnie sklonowany klucz bezpieczeństwa.');
    }

    return ['signCount' => $parsed['signCount']];
}

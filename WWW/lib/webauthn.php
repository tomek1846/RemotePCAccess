<?php

declare(strict_types=1);

require_once __DIR__ . '/utils.php';

class WebAuthnException extends AuthException
{
}

function remoteaccessor_webauthn_generate_challenge(int $length = 32): string
{
    if ($length < 16) {
        $length = 16;
    }

    return remoteaccessor_base64url_encode(random_bytes($length));
}

function remoteaccessor_webauthn_registration_options(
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
        $userName = 'remoteaccessor-user';
    }

    if ($userDisplayName === null || $userDisplayName === '') {
        $userDisplayName = $userName !== '' ? $userName : 'RemoteAccessor User';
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
                    'id' => remoteaccessor_base64url_encode($id),
                ];
            }
        }
        if ($normalized) {
            $publicKey['excludeCredentials'] = $normalized;
        }
    }

    return ['publicKey' => $publicKey];
}

function remoteaccessor_webauthn_authentication_options(string $rpId, string $challenge, array $allowCredentials = []): array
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
            'id' => remoteaccessor_base64url_encode($id),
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

function remoteaccessor_webauthn_cbor_decode(string $binary, int $offset = 0): array
{
    [$value, $newOffset] = remoteaccessor_webauthn_cbor_decode_value($binary, $offset);

    return [$value, $newOffset];
}

function remoteaccessor_webauthn_cbor_decode_value(string $binary, int $offset = 0): array
{
    $length = strlen($binary);
    if ($offset >= $length) {
        throw new WebAuthnException('Nieoczekiwany koniec danych CBOR.');
    }

    $initial = ord($binary[$offset]);
    $offset += 1;
    $majorType = $initial >> 5;
    $additional = $initial & 0x1F;
    [$valueLength, $offset] = remoteaccessor_webauthn_cbor_length($binary, $offset, $additional);

    return match ($majorType) {
        0 => [$valueLength, $offset],
        1 => [(-1 - $valueLength), $offset],
        2 => remoteaccessor_webauthn_cbor_read_bytes($binary, $offset, $valueLength),
        3 => remoteaccessor_webauthn_cbor_read_text($binary, $offset, $valueLength),
        4 => remoteaccessor_webauthn_cbor_read_array($binary, $offset, $valueLength),
        5 => remoteaccessor_webauthn_cbor_read_map($binary, $offset, $valueLength),
        6 => remoteaccessor_webauthn_cbor_decode_value($binary, $offset),
        7 => remoteaccessor_webauthn_cbor_simple($additional, $binary, $offset),
        default => throw new WebAuthnException('Nieobsługiwany typ CBOR.'),
    };
}

function remoteaccessor_webauthn_cbor_length(string $binary, int $offset, int $additional): array
{
    if ($additional < 24) {
        return [$additional, $offset];
    }

    return match ($additional) {
        24 => [ord(remoteaccessor_webauthn_expect_bytes($binary, $offset, 1)), $offset + 1],
        25 => [remoteaccessor_webauthn_unpack('n', $binary, $offset, 2), $offset + 2],
        26 => [remoteaccessor_webauthn_unpack('N', $binary, $offset, 4), $offset + 4],
        27 => [remoteaccessor_webauthn_unpack64($binary, $offset), $offset + 8],
        31 => throw new WebAuthnException('CBOR o nieokreślonej długości nie jest wspierany.'),
        default => throw new WebAuthnException('Nieobsługiwany format CBOR.'),
    };
}

function remoteaccessor_webauthn_expect_bytes(string $binary, int $offset, int $length): string
{
    $slice = substr($binary, $offset, $length);
    if (strlen($slice) !== $length) {
        throw new WebAuthnException('Nieoczekiwany koniec danych CBOR.');
    }

    return $slice;
}

function remoteaccessor_webauthn_unpack(string $format, string $binary, int $offset, int $length): int
{
    $slice = remoteaccessor_webauthn_expect_bytes($binary, $offset, $length);
    $value = unpack($format, $slice);

    return (int) ($value[1] ?? 0);
}

function remoteaccessor_webauthn_unpack64(string $binary, int $offset): int
{
    $slice = remoteaccessor_webauthn_expect_bytes($binary, $offset, 8);
    $parts = unpack('N2', $slice);

    return (int) (($parts[1] << 32) | $parts[2]);
}

function remoteaccessor_webauthn_cbor_read_bytes(string $binary, int $offset, int $length): array
{
    $slice = remoteaccessor_webauthn_expect_bytes($binary, $offset, $length);

    return [$slice, $offset + $length];
}

function remoteaccessor_webauthn_cbor_read_text(string $binary, int $offset, int $length): array
{
    $slice = remoteaccessor_webauthn_expect_bytes($binary, $offset, $length);

    return [$slice, $offset + $length];
}

function remoteaccessor_webauthn_cbor_read_array(string $binary, int $offset, int $length): array
{
    $values = [];
    for ($i = 0; $i < $length; $i++) {
        [$value, $offset] = remoteaccessor_webauthn_cbor_decode_value($binary, $offset);
        $values[] = $value;
    }

    return [$values, $offset];
}

function remoteaccessor_webauthn_cbor_read_map(string $binary, int $offset, int $length): array
{
    $map = [];
    for ($i = 0; $i < $length; $i++) {
        [$key, $offset] = remoteaccessor_webauthn_cbor_decode_value($binary, $offset);
        [$value, $offset] = remoteaccessor_webauthn_cbor_decode_value($binary, $offset);
        $map[$key] = $value;
    }

    return [$map, $offset];
}

function remoteaccessor_webauthn_cbor_simple(int $additional, string $binary, int $offset): array
{
    return match ($additional) {
        20 => [false, $offset],
        21 => [true, $offset],
        22 => [null, $offset],
        23 => [null, $offset],
        24 => [ord(remoteaccessor_webauthn_expect_bytes($binary, $offset, 1)), $offset + 1],
        25 => [remoteaccessor_webauthn_unpack('n', $binary, $offset, 2), $offset + 2],
        26 => [remoteaccessor_webauthn_unpack('N', $binary, $offset, 4), $offset + 4],
        27 => [remoteaccessor_webauthn_unpack64($binary, $offset), $offset + 8],
        default => throw new WebAuthnException('Nieobsługiwany prosty typ CBOR.'),
    };
}

function remoteaccessor_webauthn_parse_authenticator_data(string $binary, bool $expectAttested = false): array
{
    if (strlen($binary) < 37) {
        throw new WebAuthnException('Niepoprawne dane authenticatora.');
    }

    $offset = 0;
    $rpIdHash = substr($binary, $offset, 32);
    $offset += 32;
    $flags = ord($binary[$offset]);
    $offset += 1;
    $signCount = remoteaccessor_webauthn_unpack('N', $binary, $offset, 4);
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
        $credentialLength = remoteaccessor_webauthn_unpack('n', $binary, $offset, 2);
        $offset += 2;
        if (strlen($binary) < $offset + $credentialLength) {
            throw new WebAuthnException('Niepoprawna długość identyfikatora klucza.');
        }
        $result['credentialId'] = substr($binary, $offset, $credentialLength);
        $offset += $credentialLength;
        [$publicKey, $offset] = remoteaccessor_webauthn_cbor_decode($binary, $offset);
        $result['credentialPublicKey'] = $publicKey;
    } elseif ($expectAttested) {
        throw new WebAuthnException('Brak danych rejestracyjnych w authData.');
    }

    if (($flags & 0x80) !== 0) {
        [$extensions, $offset] = remoteaccessor_webauthn_cbor_decode($binary, $offset);
        $result['extensions'] = $extensions;
    }

    return $result;
}

function remoteaccessor_webauthn_validate_attestation_fido_u2f(array $attestation, string $clientDataHash): void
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

function remoteaccessor_webauthn_cose_key_info($publicKey): array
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
        $der = remoteaccessor_webauthn_build_ec_subject_public_key_info($uncompressed);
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

        $der = remoteaccessor_webauthn_build_rsa_subject_public_key_info($n, $e);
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

function remoteaccessor_webauthn_cose_key_to_pem($publicKey): string
{
    $info = remoteaccessor_webauthn_cose_key_info($publicKey);

    return $info['pem'];
}

function remoteaccessor_webauthn_build_ec_subject_public_key_info(
    string $uncompressedKey,
    string $curveOid = "\x2A\x86\x48\xCE\x3D\x03\x01\x07"
): string {
    if ($uncompressedKey === '' || $uncompressedKey[0] !== "\x04" || strlen($uncompressedKey) !== 65) {
        throw new WebAuthnException('Niepoprawny klucz publiczny ECDSA.');
    }

    $algOid = "\x2A\x86\x48\xCE\x3D\x02\x01"; /* id-ecPublicKey */

    $algorithmOid = "\x06" . remoteaccessor_webauthn_asn1_length(strlen($algOid)) . $algOid;
    $curveParameters = "\x06" . remoteaccessor_webauthn_asn1_length(strlen($curveOid)) . $curveOid;
    $algorithmIdentifier = "\x30" . remoteaccessor_webauthn_asn1_length(strlen($algorithmOid) + strlen($curveParameters))
        . $algorithmOid . $curveParameters;

    $subjectPublicKey = "\x03" . remoteaccessor_webauthn_asn1_length(strlen($uncompressedKey) + 1)
        . "\x00" . $uncompressedKey;

    return "\x30" . remoteaccessor_webauthn_asn1_length(strlen($algorithmIdentifier) + strlen($subjectPublicKey))
        . $algorithmIdentifier . $subjectPublicKey;
}

function remoteaccessor_webauthn_build_rsa_subject_public_key_info(string $modulus, string $exponent): string
{
    $preparedModulus = remoteaccessor_webauthn_asn1_prepare_integer($modulus);
    $preparedExponent = remoteaccessor_webauthn_asn1_prepare_integer($exponent);

    $modulusInteger = "\x02" . remoteaccessor_webauthn_asn1_length(strlen($preparedModulus)) . $preparedModulus;
    $exponentInteger = "\x02" . remoteaccessor_webauthn_asn1_length(strlen($preparedExponent)) . $preparedExponent;

    $rsaPublicKey = "\x30" . remoteaccessor_webauthn_asn1_length(strlen($modulusInteger) + strlen($exponentInteger))
        . $modulusInteger . $exponentInteger;

    $oid = "\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01"; /* rsaEncryption */
    $algorithmOid = "\x06" . remoteaccessor_webauthn_asn1_length(strlen($oid)) . $oid;
    $nullParameters = "\x05\x00";
    $algorithmIdentifier = "\x30" . remoteaccessor_webauthn_asn1_length(strlen($algorithmOid) + strlen($nullParameters))
        . $algorithmOid . $nullParameters;

    $subjectPublicKey = "\x03" . remoteaccessor_webauthn_asn1_length(strlen($rsaPublicKey) + 1)
        . "\x00" . $rsaPublicKey;

    return "\x30" . remoteaccessor_webauthn_asn1_length(strlen($algorithmIdentifier) + strlen($subjectPublicKey))
        . $algorithmIdentifier . $subjectPublicKey;
}

function remoteaccessor_webauthn_repair_public_key_der(string $der): ?string
{
    $bitStringOffset = strpos($der, "\x03\x42\x00");
    if ($bitStringOffset === false) {
        return null;
    }

    $start = $bitStringOffset + 3;
    if (strlen($der) < $start + 65) {
        return null;
    }

    $uncompressed = substr($der, $start, 65);
    if (!is_string($uncompressed) || strlen($uncompressed) !== 65 || $uncompressed[0] !== "\x04") {
        return null;
    }

    try {
        return remoteaccessor_webauthn_build_ec_subject_public_key_info($uncompressed);
    } catch (Throwable $exception) {
        return null;
    }
}

function remoteaccessor_webauthn_normalize_public_key(string $stored): string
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

    $originalStored = $stored;
    $stored = trim($stored);

    if ($stored !== '' && strpos($stored, '-----BEGIN') !== 0 && isset($stored[0]) && $stored[0] === "\x30") {
        $formatted = remoteaccessor_webauthn_format_public_key_pem($stored);
        if (function_exists('openssl_pkey_get_public') && openssl_pkey_get_public($formatted) !== false) {
            return $formatted;
        }
    }

    $pushCandidate($stored);
    if ($originalStored !== $stored) {
        $pushCandidate($originalStored);
    }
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
        $pem = remoteaccessor_webauthn_normalize_public_key_from_pem($candidate);
        if ($pem !== null) {
            return $pem;
        }

        if ($candidate !== '' && $candidate[0] === "\x30") {
            $pem = remoteaccessor_webauthn_format_public_key_pem($candidate);
            if (function_exists('openssl_pkey_get_public') && openssl_pkey_get_public($pem) !== false) {
                return $pem;
            }

            $converted = remoteaccessor_webauthn_convert_pkcs1_public_key_to_spki($candidate);
            if ($converted !== null) {
                return $converted;
            }

            return $pem;
        }

        if ($candidate !== '' && ($candidate[0] === '{' || $candidate[0] === '[')) {
            $pem = remoteaccessor_webauthn_normalize_public_key_from_json($candidate);
            if ($pem !== null) {
                return $pem;
            }
        }

        try {
            [$decoded] = remoteaccessor_webauthn_cbor_decode($candidate, 0);
        } catch (Throwable $exception) {
            $decoded = null;
        }

        if (is_array($decoded)) {
            try {
                return remoteaccessor_webauthn_cose_key_to_pem($decoded);
            } catch (Throwable $exception) {
                /* Ignoruj i spróbuj z następnym wariantem. */
            }
        }
    }

    return $stored;
}

function remoteaccessor_webauthn_format_public_key_pem(string $der): string
{
    $base64 = chunk_split(base64_encode($der), 64, "\n");

    return "-----BEGIN PUBLIC KEY-----\n{$base64}-----END PUBLIC KEY-----\n";
}

function remoteaccessor_webauthn_convert_pkcs1_public_key_to_spki(string $der): ?string
{
    $offset = 0;

    try {
        [$seqTag, $sequence] = remoteaccessor_webauthn_asn1_read_element($der, $offset);
    } catch (Throwable $exception) {
        return null;
    }

    if ($seqTag !== 0x30 || $offset !== strlen($der)) {
        return null;
    }

    $seqOffset = 0;

    try {
        [$modulusTag, $modulus] = remoteaccessor_webauthn_asn1_read_element($sequence, $seqOffset);
        [$exponentTag, $exponent] = remoteaccessor_webauthn_asn1_read_element($sequence, $seqOffset);
    } catch (Throwable $exception) {
        return null;
    }

    if ($modulusTag !== 0x02 || $exponentTag !== 0x02) {
        return null;
    }

    if ($seqOffset !== strlen($sequence)) {
        return null;
    }

    $spki = remoteaccessor_webauthn_build_rsa_subject_public_key_info($modulus, $exponent);

    return remoteaccessor_webauthn_format_public_key_pem($spki);
}

function remoteaccessor_webauthn_normalize_public_key_from_pem(string $candidate): ?string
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

    $originalBody = $body;
    $der = base64_decode($body, true);
    if ($der === false || $der === '') {
        $lengthMod = strlen($body) % 4;
        if ($lengthMod !== 0) {
            $body .= str_repeat('=', 4 - $lengthMod);
            $der = base64_decode($body, true);
        }
        if ($der === false || $der === '') {
            $der = base64_decode($originalBody, false);
        }
        if ($der === false || $der === '') {
            return null;
        }
    }

    $pem = remoteaccessor_webauthn_format_public_key_pem($der);
    try {
        remoteaccessor_webauthn_parse_subject_public_key_info($pem);
        return $pem;
    } catch (Throwable $exception) {
        /* Spróbuj dodatkowych metod naprawy. */
    }

    if ($label === 'RSA PUBLIC KEY') {
        $converted = remoteaccessor_webauthn_convert_pkcs1_public_key_to_spki($der);
        if ($converted !== null) {
            return $converted;
        }
    }

    $repaired = remoteaccessor_webauthn_repair_public_key_der($der);
    if ($repaired !== null) {
        return remoteaccessor_webauthn_format_public_key_pem($repaired);
    }

    return null;
}

function remoteaccessor_webauthn_normalize_public_key_from_json(string $candidate): ?string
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
            return remoteaccessor_webauthn_jwk_to_pem($value);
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

    if (remoteaccessor_webauthn_is_list_array($decoded)) {
        foreach ($decoded as $entry) {
            $pem = $tryConvert(is_array($entry) ? $entry : null);
            if ($pem !== null) {
                return $pem;
            }
        }
    }

    return null;
}

function remoteaccessor_webauthn_verify_assertion_without_openssl(string $verificationData, string $signature, string $pem): bool
{
    try {
        $details = remoteaccessor_webauthn_parse_subject_public_key_info($pem);
    } catch (WebAuthnException $exception) {
        throw $exception;
    } catch (Throwable $exception) {
        throw new WebAuthnException('Nie udało się wczytać klucza publicznego użytkownika.', 0, $exception);
    }

    if ($details['type'] === 'ec') {
        return remoteaccessor_webauthn_verify_ecdsa_p256($verificationData, $signature, $details);
    }

    if ($details['type'] === 'rsa') {
        return remoteaccessor_webauthn_verify_rs256($verificationData, $signature, $details);
    }

    throw new WebAuthnException('Nie udało się wczytać klucza publicznego użytkownika.');
}

function remoteaccessor_webauthn_parse_subject_public_key_info(string $pem): array
{
    if (!preg_match('/-----BEGIN [^-]+-----([^-]+)-----END [^-]+-----/s', $pem, $matches)) {
        throw new WebAuthnException('Niepoprawny format klucza publicznego.');
    }

    $body = preg_replace('/[^A-Za-z0-9+\/=]/', '', (string) ($matches[1] ?? ''));
    if ($body === '') {
        throw new WebAuthnException('Niepoprawny format klucza publicznego.');
    }

    $der = base64_decode($body, true);
    if ($der === false) {
        throw new WebAuthnException('Niepoprawny format klucza publicznego.');
    }

    $offset = 0;
    [$tag, $sequence] = remoteaccessor_webauthn_asn1_read_element($der, $offset);
    if ($tag !== 0x30) {
        throw new WebAuthnException('Niepoprawny format klucza publicznego.');
    }

    $seqOffset = 0;
    [$algTag, $algSequence] = remoteaccessor_webauthn_asn1_read_element($sequence, $seqOffset);
    if ($algTag !== 0x30) {
        throw new WebAuthnException('Niepoprawny identyfikator algorytmu klucza publicznego.');
    }

    $algOffset = 0;
    [$oidTag, $oidValue] = remoteaccessor_webauthn_asn1_read_element($algSequence, $algOffset);
    if ($oidTag !== 0x06) {
        throw new WebAuthnException('Niepoprawny identyfikator algorytmu klucza publicznego.');
    }

    $algorithmOid = remoteaccessor_webauthn_asn1_oid_to_string($oidValue);
    $parametersOid = null;
    if ($algOffset < strlen($algSequence)) {
        [$paramTag, $paramValue] = remoteaccessor_webauthn_asn1_read_element($algSequence, $algOffset);
        if ($paramTag === 0x06) {
            $parametersOid = remoteaccessor_webauthn_asn1_oid_to_string($paramValue);
        }
    }

    [$bitTag, $bitString] = remoteaccessor_webauthn_asn1_read_element($sequence, $seqOffset);
    if ($bitTag !== 0x03 || $bitString === '') {
        throw new WebAuthnException('Niepoprawny klucz publiczny.');
    }

    $unusedBits = ord($bitString[0]);
    if ($unusedBits !== 0) {
        throw new WebAuthnException('Nieobsługiwany format klucza publicznego.');
    }

    $publicKey = substr($bitString, 1);

    if ($algorithmOid === '1.2.840.10045.2.1') {
        if ($parametersOid !== '1.2.840.10045.3.1.7') {
            throw new WebAuthnException('Obsługiwana jest wyłącznie krzywa P-256 dla kluczy ECDSA.');
        }

        if ($publicKey === '' || $publicKey[0] !== "\x04" || strlen($publicKey) !== 65) {
            throw new WebAuthnException('Niepoprawny klucz publiczny ECDSA.');
        }

        $x = substr($publicKey, 1, 32);
        $y = substr($publicKey, 33, 32);

        return [
            'type' => 'ec',
            'curve' => $parametersOid,
            'x' => remoteaccessor_webauthn_bin2bc($x),
            'y' => remoteaccessor_webauthn_bin2bc($y),
        ];
    }

    if ($algorithmOid === '1.2.840.113549.1.1.1') {
        $pkOffset = 0;
        [$pkTag, $pkSequence] = remoteaccessor_webauthn_asn1_read_element($publicKey, $pkOffset);
        if ($pkTag !== 0x30) {
            throw new WebAuthnException('Niepoprawny klucz publiczny RSA.');
        }

        $pkSeqOffset = 0;
        [$modTag, $modulusValue] = remoteaccessor_webauthn_asn1_read_element($pkSequence, $pkSeqOffset);
        [$expTag, $exponentValue] = remoteaccessor_webauthn_asn1_read_element($pkSequence, $pkSeqOffset);
        if ($modTag !== 0x02 || $expTag !== 0x02) {
            throw new WebAuthnException('Niepoprawny klucz publiczny RSA.');
        }

        $modulus = ltrim($modulusValue, "\x00");
        $exponent = ltrim($exponentValue, "\x00");

        if ($modulus === '' || $exponent === '') {
            throw new WebAuthnException('Niepoprawny klucz publiczny RSA.');
        }

        return [
            'type' => 'rsa',
            'modulus' => $modulus,
            'modulusLength' => strlen($modulus),
            'exponent' => $exponent,
        ];
    }

    throw new WebAuthnException('Nieobsługiwany algorytm klucza publicznego.');
}

function remoteaccessor_webauthn_asn1_read_element(string $binary, int &$offset): array
{
    if ($offset >= strlen($binary)) {
        throw new WebAuthnException('Niepoprawne dane ASN.1.');
    }

    $tag = ord($binary[$offset]);
    $offset++;

    if ($offset >= strlen($binary)) {
        throw new WebAuthnException('Niepoprawne dane ASN.1.');
    }

    $lengthByte = ord($binary[$offset]);
    $offset++;

    if (($lengthByte & 0x80) === 0) {
        $length = $lengthByte;
    } else {
        $numBytes = $lengthByte & 0x7F;
        if ($numBytes === 0 || $offset + $numBytes > strlen($binary)) {
            throw new WebAuthnException('Niepoprawne dane ASN.1.');
        }

        $length = 0;
        for ($i = 0; $i < $numBytes; $i++) {
            $length = ($length << 8) | ord($binary[$offset + $i]);
        }
        $offset += $numBytes;
    }

    if ($offset + $length > strlen($binary)) {
        throw new WebAuthnException('Niepoprawne dane ASN.1.');
    }

    $value = substr($binary, $offset, $length);
    $offset += $length;

    return [$tag, $value];
}

function remoteaccessor_webauthn_asn1_oid_to_string(string $binary): string
{
    if ($binary === '') {
        throw new WebAuthnException('Niepoprawny identyfikator OID.');
    }

    $first = ord($binary[0]);
    $parts = [intdiv($first, 40), $first % 40];
    $value = 0;
    $length = strlen($binary);
    for ($i = 1; $i < $length; $i++) {
        $byte = ord($binary[$i]);
        $value = ($value << 7) | ($byte & 0x7F);
        if (($byte & 0x80) === 0) {
            $parts[] = $value;
            $value = 0;
        }
    }

    if ($value !== 0) {
        throw new WebAuthnException('Niepoprawny identyfikator OID.');
    }

    return implode('.', $parts);
}

function remoteaccessor_webauthn_verify_ecdsa_p256(string $verificationData, string $signature, array $details): bool
{
    if (!function_exists('bcadd')) {
        throw new WebAuthnException('Weryfikacja klucza bezpieczeństwa wymaga rozszerzenia BCMath.');
    }

    $signatureComponents = remoteaccessor_webauthn_parse_ecdsa_der_signature($signature);
    if ($signatureComponents === null) {
        throw new WebAuthnException('Niepoprawny podpis logowania.');
    }

    [$r, $s] = $signatureComponents;

    $n = '115792089210356248762697446949407573529996955224135760342422259061068512044369';
    if (bccomp($r, '1') < 0 || bccomp($r, $n) >= 0 || bccomp($s, '1') < 0 || bccomp($s, $n) >= 0) {
        return false;
    }

    $hash = hash('sha256', $verificationData, true);
    $e = remoteaccessor_webauthn_bin2bc($hash);

    $originalScale = bcscale(0);
    try {
        $w = remoteaccessor_webauthn_mod_inv($s, $n);
        $u1 = remoteaccessor_webauthn_mod_mul($e, $w, $n);
        $u2 = remoteaccessor_webauthn_mod_mul($r, $w, $n);

        $gx = '48439561293906451759052585252797914202762949526041747995844080717082404635286';
        $gy = '36134250956749795798585127919587881956611106672985015071877198253568414405109';

        $g = ['x' => $gx, 'y' => $gy];
        $q = ['x' => $details['x'], 'y' => $details['y']];

        $point1 = remoteaccessor_webauthn_ec_scalar_mul($u1, $g);
        $point2 = remoteaccessor_webauthn_ec_scalar_mul($u2, $q);

        $sum = remoteaccessor_webauthn_ec_add($point1, $point2);
    } finally {
        bcscale($originalScale);
    }

    if ($sum === null) {
        return false;
    }

    $x = remoteaccessor_webauthn_mod($sum['x'], $n);

    return bccomp($x, $r) === 0;
}

function remoteaccessor_webauthn_verify_rs256(string $verificationData, string $signature, array $details): bool
{
    if (!function_exists('bcpowmod')) {
        throw new WebAuthnException('Weryfikacja klucza bezpieczeństwa wymaga rozszerzenia BCMath.');
    }

    $modulusBinary = $details['modulus'] ?? '';
    $exponentBinary = $details['exponent'] ?? '';
    $modulusLength = (int) ($details['modulusLength'] ?? strlen($modulusBinary));

    if ($modulusBinary === '' || $exponentBinary === '' || $modulusLength <= 0) {
        throw new WebAuthnException('Niepoprawny klucz publiczny RSA.');
    }

    $modulus = remoteaccessor_webauthn_bin2bc($modulusBinary);
    $exponent = remoteaccessor_webauthn_bin2bc($exponentBinary);

    if (bccomp($modulus, '0') <= 0 || bccomp($exponent, '0') <= 0) {
        throw new WebAuthnException('Niepoprawny klucz publiczny RSA.');
    }

    $signatureInt = remoteaccessor_webauthn_bin2bc($signature);

    $originalScale = bcscale(0);
    try {
        if (bccomp($signatureInt, '0') < 0 || bccomp($signatureInt, $modulus) >= 0) {
            return false;
        }

        $decodedInt = bcpowmod($signatureInt, $exponent, $modulus);
    } finally {
        bcscale($originalScale);
    }

    $em = remoteaccessor_webauthn_bc2bin($decodedInt, $modulusLength);

    $hash = hash('sha256', $verificationData, true);
    $digestInfo = hex2bin('3031300d060960864801650304020105000420');
    if ($digestInfo === false) {
        throw new WebAuthnException('Nie udało się zweryfikować podpisu RSA.');
    }

    $expected = $digestInfo . $hash;

    if ($modulusLength < strlen($expected) + 11) {
        return false;
    }

    if (!isset($em[0], $em[1]) || $em[0] !== "\x00" || $em[1] !== "\x01") {
        return false;
    }

    $separator = strpos($em, "\x00", 2);
    if ($separator === false) {
        return false;
    }

    $padding = substr($em, 2, $separator - 2);
    if ($padding === false || strlen($padding) < 8) {
        return false;
    }

    if (strspn($padding, "\xFF") !== strlen($padding)) {
        return false;
    }

    $trailer = substr($em, $separator + 1);

    return hash_equals($expected, $trailer);
}

function remoteaccessor_webauthn_parse_ecdsa_der_signature(string $signature): ?array
{
    $offset = 0;
    try {
        [$tag, $sequence] = remoteaccessor_webauthn_asn1_read_element($signature, $offset);
        if ($tag !== 0x30) {
            return null;
        }

        $seqOffset = 0;
        [$rTag, $rValue] = remoteaccessor_webauthn_asn1_read_element($sequence, $seqOffset);
        [$sTag, $sValue] = remoteaccessor_webauthn_asn1_read_element($sequence, $seqOffset);
        if ($rTag !== 0x02 || $sTag !== 0x02) {
            return null;
        }

        return [remoteaccessor_webauthn_bin2bc($rValue), remoteaccessor_webauthn_bin2bc($sValue)];
    } catch (Throwable $exception) {
        return null;
    }
}

function remoteaccessor_webauthn_bin2bc(string $binary): string
{
    $previousScale = bcscale(0);
    $value = '0';
    $length = strlen($binary);
    for ($i = 0; $i < $length; $i++) {
        $value = bcmul($value, '256');
        $value = bcadd($value, (string) ord($binary[$i]));
    }

    bcscale($previousScale);

    return $value;
}

function remoteaccessor_webauthn_bc2bin(string $value, int $length): string
{
    if ($length <= 0) {
        return '';
    }

    $normalized = ltrim($value, '+');
    if ($normalized === '' || $normalized === '0') {
        return str_repeat("\x00", $length);
    }

    $originalScale = bcscale(0);
    $bytes = '';
    try {
        while (bccomp($normalized, '0') > 0) {
            $byte = (int) bcmod($normalized, '256');
            $bytes = chr($byte) . $bytes;
            $normalized = bcdiv($normalized, '256', 0);
        }
    } finally {
        bcscale($originalScale);
    }

    if (strlen($bytes) > $length) {
        $bytes = substr($bytes, -$length);
    }

    return str_pad($bytes, $length, "\x00", STR_PAD_LEFT);
}

function remoteaccessor_webauthn_mod(string $value, string $mod): string
{
    $result = bcmod($value, $mod);
    if ($result[0] === '-') {
        $result = bcadd($result, $mod);
    }

    return $result;
}

function remoteaccessor_webauthn_mod_add(string $a, string $b, string $mod): string
{
    return remoteaccessor_webauthn_mod(bcadd($a, $b), $mod);
}

function remoteaccessor_webauthn_mod_sub(string $a, string $b, string $mod): string
{
    return remoteaccessor_webauthn_mod(bcsub($a, $b), $mod);
}

function remoteaccessor_webauthn_mod_mul(string $a, string $b, string $mod): string
{
    return remoteaccessor_webauthn_mod(bcmul($a, $b), $mod);
}

function remoteaccessor_webauthn_mod_inv(string $value, string $mod): string
{
    $value = remoteaccessor_webauthn_mod($value, $mod);
    if ($value === '0') {
        throw new WebAuthnException('Brak odwrotności modulo.');
    }

    $t = '0';
    $newT = '1';
    $r = $mod;
    $newR = $value;

    while ($newR !== '0') {
        $quotient = bcdiv($r, $newR, 0);
        $tempT = remoteaccessor_webauthn_mod_sub($t, bcmul($quotient, $newT), $mod);
        $t = $newT;
        $newT = $tempT;

        $tempR = bcsub($r, bcmul($quotient, $newR));
        $r = $newR;
        $newR = $tempR;
    }

    if ($r !== '1') {
        throw new WebAuthnException('Brak odwrotności modulo.');
    }

    return remoteaccessor_webauthn_mod($t, $mod);
}

function remoteaccessor_webauthn_ec_add(?array $p, ?array $q): ?array
{
    $pValue = '115792089210356248762697446949407573530086143415290314195533631308867097853951';

    if ($p === null) {
        return $q;
    }

    if ($q === null) {
        return $p;
    }

    if (bccomp($p['x'], $q['x']) === 0) {
        if (bccomp(remoteaccessor_webauthn_mod_add($p['y'], $q['y'], $pValue), '0') === 0) {
            return null;
        }

        return remoteaccessor_webauthn_ec_double($p);
    }

    $lambda = remoteaccessor_webauthn_mod_mul(
        remoteaccessor_webauthn_mod_sub($q['y'], $p['y'], $pValue),
        remoteaccessor_webauthn_mod_inv(remoteaccessor_webauthn_mod_sub($q['x'], $p['x'], $pValue), $pValue),
        $pValue
    );

    $x = remoteaccessor_webauthn_mod_sub(
        remoteaccessor_webauthn_mod_sub(remoteaccessor_webauthn_mod_mul($lambda, $lambda, $pValue), $p['x'], $pValue),
        $q['x'],
        $pValue
    );

    $y = remoteaccessor_webauthn_mod_sub(
        remoteaccessor_webauthn_mod_mul($lambda, remoteaccessor_webauthn_mod_sub($p['x'], $x, $pValue), $pValue),
        $p['y'],
        $pValue
    );

    return ['x' => $x, 'y' => $y];
}

function remoteaccessor_webauthn_ec_double(array $p): ?array
{
    $pValue = '115792089210356248762697446949407573530086143415290314195533631308867097853951';
    if (bccomp($p['y'], '0') === 0) {
        return null;
    }

    $a = '115792089210356248762697446949407573530086143415290314195533631308867097853948';

    $lambda = remoteaccessor_webauthn_mod_mul(
        remoteaccessor_webauthn_mod_add(
            remoteaccessor_webauthn_mod_mul('3', remoteaccessor_webauthn_mod_mul($p['x'], $p['x'], $pValue), $pValue),
            $a,
            $pValue
        ),
        remoteaccessor_webauthn_mod_inv(remoteaccessor_webauthn_mod_mul('2', $p['y'], $pValue), $pValue),
        $pValue
    );

    $x = remoteaccessor_webauthn_mod_sub(
        remoteaccessor_webauthn_mod_mul($lambda, $lambda, $pValue),
        remoteaccessor_webauthn_mod_mul('2', $p['x'], $pValue),
        $pValue
    );

    $y = remoteaccessor_webauthn_mod_sub(
        remoteaccessor_webauthn_mod_mul($lambda, remoteaccessor_webauthn_mod_sub($p['x'], $x, $pValue), $pValue),
        $p['y'],
        $pValue
    );

    return ['x' => $x, 'y' => $y];
}

function remoteaccessor_webauthn_ec_scalar_mul(string $k, array $point): ?array
{
    $result = null;
    $addend = $point;

    while (bccomp($k, '0') > 0) {
        if (bccomp(bcmod($k, '2'), '0') !== 0) {
            $result = remoteaccessor_webauthn_ec_add($result, $addend);
        }

        $addend = remoteaccessor_webauthn_ec_add($addend, $addend);
        $k = bcdiv($k, '2', 0);
    }

    return $result;
}

function remoteaccessor_webauthn_is_list_array(array $array): bool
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

function remoteaccessor_webauthn_jwk_to_pem(array $jwk): ?string
{
    $kty = strtoupper(trim((string) ($jwk['kty'] ?? '')));
    if ($kty === '') {
        return null;
    }

    if ($kty === 'EC' || $kty === 'EC2') {
        $curve = strtoupper(trim((string) ($jwk['crv'] ?? '')));
        if ($curve === 'P-256' || $curve === 'SECP256R1' || $curve === 'PRIME256V1') {
            $x = remoteaccessor_webauthn_decode_jwk_value($jwk['x'] ?? null);
            $y = remoteaccessor_webauthn_decode_jwk_value($jwk['y'] ?? null);
            if ($x !== null && $y !== null) {
                $cose = [
                    1 => 2,
                    3 => -7,
                    -1 => 1,
                    -2 => $x,
                    -3 => $y,
                ];

                try {
                    return remoteaccessor_webauthn_cose_key_to_pem($cose);
                } catch (Throwable $exception) {
                    return null;
                }
            }
        }

        return null;
    }

    if ($kty === 'RSA') {
        $n = remoteaccessor_webauthn_decode_jwk_value($jwk['n'] ?? null);
        $e = remoteaccessor_webauthn_decode_jwk_value($jwk['e'] ?? null);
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
            return remoteaccessor_webauthn_cose_key_to_pem($cose);
        } catch (Throwable $exception) {
            return null;
        }
    }

    return null;
}

function remoteaccessor_webauthn_decode_jwk_value($value): ?string
{
    if (!is_string($value)) {
        return null;
    }

    $trimmed = trim($value);
    if ($trimmed === '') {
        return null;
    }

    $decoded = remoteaccessor_base64url_decode($trimmed);
    if ($decoded !== false) {
        return $decoded;
    }

    $decoded = base64_decode($trimmed, true);
    if ($decoded !== false) {
        return $decoded;
    }

    return null;
}

function remoteaccessor_webauthn_asn1_length(int $length): string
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

function remoteaccessor_webauthn_asn1_prepare_integer(string $value): string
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

function remoteaccessor_webauthn_parse_attestation(string $attestationObject): array
{
    [$decoded] = remoteaccessor_webauthn_cbor_decode($attestationObject, 0);
    if (!is_array($decoded)) {
        throw new WebAuthnException('Niepoprawny format attestation.');
    }

    $fmt = $decoded['fmt'] ?? null;
    $authData = $decoded['authData'] ?? null;
    $attStmt = $decoded['attStmt'] ?? [];

    if (!is_string($authData)) {
        throw new WebAuthnException('Brak danych authenticatora w attestation.');
    }

    $parsed = remoteaccessor_webauthn_parse_authenticator_data($authData, true);
    $publicKeyInfo = remoteaccessor_webauthn_cose_key_info($parsed['credentialPublicKey'] ?? null);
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

function remoteaccessor_webauthn_validate_attestation(array $attestation, string $clientDataHash): void
{
    $fmt = $attestation['fmt'] ?? null;
    if ($fmt === 'none' || $fmt === null) {
        return;
    }

    if ($fmt === 'fido-u2f') {
        remoteaccessor_webauthn_validate_attestation_fido_u2f($attestation, $clientDataHash);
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

function remoteaccessor_webauthn_verify_assertion(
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

    $parsed = remoteaccessor_webauthn_parse_authenticator_data($authenticatorData, false);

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
    $normalizedKey = remoteaccessor_webauthn_normalize_public_key($publicKey);
    $key = openssl_pkey_get_public($normalizedKey);
    if ($key) {
        $verified = openssl_verify($verificationData, $signature, $key, OPENSSL_ALGO_SHA256);
    } else {
        $verified = remoteaccessor_webauthn_verify_assertion_without_openssl($verificationData, $signature, $normalizedKey)
            ? 1
            : 0;
    }

    if ($verified !== 1) {
        throw new WebAuthnException('Podpis logowania jest nieprawidłowy.');
    }

    if ($previousSignCount !== null && $previousSignCount > 0 && $parsed['signCount'] <= $previousSignCount) {
        throw new WebAuthnException('Wykryto potencjalnie sklonowany klucz bezpieczeństwa.');
    }

    return ['signCount' => $parsed['signCount']];
}

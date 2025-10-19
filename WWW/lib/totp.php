<?php

declare(strict_types=1);

class TotpException extends RuntimeException
{
}

function totp_base32_alphabet(): array
{
    return str_split('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567');
}

function totp_base32_encode(string $binary): string
{
    if ($binary === '') {
        return '';
    }

    $alphabet = totp_base32_alphabet();
    $output = '';
    $buffer = 0;
    $bitsLeft = 0;

    for ($i = 0, $length = strlen($binary); $i < $length; $i += 1) {
        $buffer = ($buffer << 8) | ord($binary[$i]);
        $bitsLeft += 8;

        while ($bitsLeft >= 5) {
            $bitsLeft -= 5;
            $index = ($buffer >> $bitsLeft) & 0x1F;
            $output .= $alphabet[$index];
        }
    }

    if ($bitsLeft > 0) {
        $buffer <<= (5 - $bitsLeft);
        $index = $buffer & 0x1F;
        $output .= $alphabet[$index];
    }

    while (strlen($output) % 8 !== 0) {
        $output .= '=';
    }

    return $output;
}

function totp_base32_decode(string $encoded): string
{
    $normalized = strtoupper(preg_replace('/\s+/', '', $encoded));
    $normalized = rtrim($normalized, '=');
    if ($normalized === '') {
        return '';
    }

    $alphabet = array_flip(totp_base32_alphabet());
    $buffer = 0;
    $bitsLeft = 0;
    $output = '';

    $length = strlen($normalized);
    for ($i = 0; $i < $length; $i += 1) {
        $char = $normalized[$i];
        if (!isset($alphabet[$char])) {
            throw new TotpException('Nieprawidłowy znak w kluczu TOTP.');
        }
        $buffer = ($buffer << 5) | $alphabet[$char];
        $bitsLeft += 5;

        if ($bitsLeft >= 8) {
            $bitsLeft -= 8;
            $output .= chr(($buffer >> $bitsLeft) & 0xFF);
        }
    }

    return $output;
}

function totp_generate_secret(int $length = 32): string
{
    if ($length < 16) {
        $length = 16;
    }

    return totp_base32_encode(random_bytes($length));
}

function totp_truncate(string $hmac, int $digits = 6): string
{
    $offset = ord(substr($hmac, -1)) & 0x0F;
    $slice = substr($hmac, $offset, 4);
    if ($slice === false || strlen($slice) !== 4) {
        throw new TotpException('Nie można obliczyć kodu TOTP.');
    }

    $value = unpack('N', $slice)[1];
    $value &= 0x7FFFFFFF;
    $mod = 10 ** $digits;

    return str_pad((string) ($value % $mod), $digits, '0', STR_PAD_LEFT);
}

function totp_time_counter(int $timestamp, int $period): int
{
    return (int) floor($timestamp / $period);
}

function totp_generate_code(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6, string $algorithm = 'sha1'): string
{
    if ($timestamp === null) {
        $timestamp = time();
    }

    $decoded = totp_base32_decode($secret);
    $counter = totp_time_counter($timestamp, $period);
    $high = intdiv($counter, 0x100000000);
    $low = $counter & 0xFFFFFFFF;
    $binaryCounter = pack('N2', $high, $low);

    $hmac = hash_hmac($algorithm, $binaryCounter, $decoded, true);

    return totp_truncate($hmac, $digits);
}

function totp_verify_code(string $secret, string $code, int $window = 1, int $period = 30, int $digits = 6, string $algorithm = 'sha1'): bool
{
    $code = preg_replace('/\s+/', '', $code);
    if (!preg_match('/^\d{'.$digits.'}$/', $code)) {
        return false;
    }

    $timestamp = time();
    for ($i = -$window; $i <= $window; $i += 1) {
        $generated = totp_generate_code($secret, $timestamp + ($i * $period), $period, $digits, $algorithm);
        if (hash_equals($generated, $code)) {
            return true;
        }
    }

    return false;
}

function totp_build_otpauth_uri(string $secret, string $accountName, string $issuer, array $parameters = []): string
{
    $encodedIssuer = rawurlencode($issuer);
    $encodedAccount = rawurlencode($accountName);
    $label = $encodedAccount;
    if ($encodedIssuer !== '') {
        $label = $encodedIssuer . ':' . $encodedAccount;
    }
    $query = array_merge([
        'secret' => $secret,
        'issuer' => $issuer,
        'algorithm' => 'SHA1',
        'digits' => 6,
        'period' => 30,
    ], $parameters);

    $pairs = [];
    foreach ($query as $key => $value) {
        $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
    }

    return 'otpauth://totp/' . $label . '?' . implode('&', $pairs);
}

function totp_generate_recovery_codes(int $count = 8): array
{
    if ($count < 1) {
        $count = 1;
    }

    $codes = [];
    for ($i = 0; $i < $count; $i += 1) {
        $bytes = random_bytes(8);
        $codes[] = strtoupper(bin2hex($bytes));
    }

    return $codes;
}

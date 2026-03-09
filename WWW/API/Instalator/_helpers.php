<?php

declare(strict_types=1);

if (!function_exists('installer_api_response')) {
    function installer_api_response(int $status, array $payload, array $headers = []): void
    {
        http_response_code($status);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

if (!function_exists('installer_api_error')) {
    function installer_api_error(int $status, string $message, string $error): void
    {
        installer_api_response($status, [
            'success' => false,
            'error' => $error,
            'message' => $message,
        ], [
            'X-RemoteAccessor-Message' => $message,
        ]);
        exit;
    }
}

if (!function_exists('installer_read_json_payload')) {
    function installer_read_json_payload(): array
    {
        $raw = file_get_contents('php://input');
        try {
            $decoded = json_decode($raw ?: '{}', true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            installer_api_error(400, 'Nieprawidłowy format danych wejściowych.', 'invalid_payload');
        }

        return is_array($decoded) ? $decoded : [];
    }
}

<?php

declare(strict_types=1);

const PANEL_CLIENT_CONTEXT_KEY = 'remoteaccessor_panel_context';
const PANEL_CLIENT_SESSION_KEY = 'remoteaccessor_panel_session';

function panel_client_context(): array
{
    if (isset($GLOBALS[PANEL_CLIENT_CONTEXT_KEY]) && is_array($GLOBALS[PANEL_CLIENT_CONTEXT_KEY])) {
        return $GLOBALS[PANEL_CLIENT_CONTEXT_KEY];
    }

    $token = isset($_SERVER['HTTP_X_REMOTEACCESOR_APP_LOGIN'])
        ? trim((string) $_SERVER['HTTP_X_REMOTEACCESOR_APP_LOGIN'])
        : '';
    $clientLabelHeader = isset($_SERVER['HTTP_X_REMOTEACCESOR_PANEL_CLIENT'])
        ? trim((string) $_SERVER['HTTP_X_REMOTEACCESOR_PANEL_CLIENT'])
        : '';

    $context = [
        'type' => 'browser',
        'token' => null,
        'token_prefix' => null,
        'timestamp' => null,
        'nonce' => null,
        'signature' => null,
        'version' => null,
        'client_label' => null,
        'account_id' => null,
        'signature_valid' => false,
        'local_ip' => null,
        'public_ip' => isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : null,
        'environment' => null,
    ];

    if ($token !== '') {
        $context['type'] = 'panel_app';
        $context['token'] = $token;
        $context['token_prefix'] = substr($token, 0, 8);
        $context['timestamp'] = isset($_SERVER['HTTP_X_REMOTEACCESOR_PANEL_TIMESTAMP'])
            ? (int) $_SERVER['HTTP_X_REMOTEACCESOR_PANEL_TIMESTAMP']
            : null;
        $context['nonce'] = trim((string) ($_SERVER['HTTP_X_REMOTEACCESOR_PANEL_NONCE'] ?? '')) ?: null;
        $context['signature'] = trim((string) ($_SERVER['HTTP_X_REMOTEACCESOR_PANEL_SIGNATURE'] ?? '')) ?: null;
        $context['version'] = trim((string) ($_SERVER['HTTP_X_REMOTEACCESOR_PANEL_VERSION'] ?? '')) ?: null;
        $context['client_label'] = $clientLabelHeader !== '' ? $clientLabelHeader : 'desktop';
        $context['local_ip'] = trim((string) ($_SERVER['HTTP_X_REMOTEACCESOR_PANEL_LOCAL_IP'] ?? '')) ?: null;
        $encodedEnv = trim((string) ($_SERVER['HTTP_X_REMOTEACCESOR_PANEL_ENV'] ?? ''));
        if ($encodedEnv !== '') {
            $decoded = base64_decode($encodedEnv, true);
            if ($decoded !== false) {
                try {
                    $environment = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($environment)) {
                        $context['environment'] = $environment;
                        if (empty($context['local_ip']) && !empty($environment['local_ip'])) {
                            $context['local_ip'] = (string) $environment['local_ip'];
                        }
                    }
                } catch (Throwable) {
                    // Ignore invalid payloads, rely on explicit headers only.
                }
            }
        }
    } elseif ($clientLabelHeader !== '') {
        $context['type'] = 'panel_app';
        $context['client_label'] = $clientLabelHeader;
        $context['version'] = trim((string) ($_SERVER['HTTP_X_REMOTEACCESOR_PANEL_VERSION'] ?? '')) ?: null;
        $encodedEnv = trim((string) ($_SERVER['HTTP_X_REMOTEACCESOR_PANEL_ENV'] ?? ''));
        if ($encodedEnv !== '') {
            $decoded = base64_decode($encodedEnv, true);
            if ($decoded !== false) {
                try {
                    $environment = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($environment)) {
                        $context['environment'] = $environment;
                    }
                } catch (Throwable) {
                    // Ignore invalid payloads.
                }
            }
        }
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $stored = $_SESSION[PANEL_CLIENT_SESSION_KEY] ?? null;
        if (is_array($stored)) {
            if (!empty($stored['token'])) {
                if ($context['token'] === null) {
                    $context['token'] = (string) $stored['token'];
                    $context['token_prefix'] = substr((string) $stored['token'], 0, 8);
                }
                if ($context['type'] !== 'panel_app') {
                    $context['type'] = 'panel_app';
                }
            }
            if (!empty($stored['signature_valid'])) {
                $context['signature_valid'] = true;
            }
            foreach (['account_id', 'client_label', 'version', 'local_ip', 'public_ip'] as $key) {
                if (empty($context[$key]) && isset($stored[$key])) {
                    $context[$key] = $stored[$key];
                }
            }
            if (empty($context['environment']) && isset($stored['environment']) && is_array($stored['environment'])) {
                $context['environment'] = $stored['environment'];
            }
        }
    }

    $GLOBALS[PANEL_CLIENT_CONTEXT_KEY] = $context;

    return $context;
}

function panel_client_set_context(array $context): void
{
    $GLOBALS[PANEL_CLIENT_CONTEXT_KEY] = $context;

    if (session_status() === PHP_SESSION_ACTIVE) {
        if (($context['type'] ?? '') === 'panel_app' && !empty($context['signature_valid']) && !empty($context['token'])) {
            $_SESSION[PANEL_CLIENT_SESSION_KEY] = [
                'token' => $context['token'],
                'token_prefix' => $context['token_prefix'] ?? substr((string) $context['token'], 0, 8),
                'account_id' => isset($context['account_id']) ? (int) $context['account_id'] : null,
                'signature_valid' => true,
                'client_label' => $context['client_label'] ?? null,
                'version' => $context['version'] ?? null,
                'local_ip' => $context['local_ip'] ?? null,
                'public_ip' => $context['public_ip'] ?? null,
                'environment' => $context['environment'] ?? null,
            ];
        } else {
            unset($_SESSION[PANEL_CLIENT_SESSION_KEY]);
        }
    }
}

function panel_client_is_app(): bool
{
    $context = panel_client_context();
    return $context['type'] === 'panel_app' && !empty($context['signature_valid']);
}

function panel_client_mark_authenticated(int $accountId): void
{
    $context = panel_client_context();
    $context['account_id'] = $accountId;
    $context['signature_valid'] = true;
    panel_client_set_context($context);
}

function panel_client_token_preview(): ?string
{
    $context = panel_client_context();
    return $context['token_prefix'] ?? null;
}

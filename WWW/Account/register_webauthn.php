<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
if ($currentAccount !== null) {
    header('Location: ' . systeminfo_url('index.php'));
    exit;
}

$csrfToken = auth_generate_csrf();
$basePath = systeminfo_base_path();
$accountStylesVersion = @filemtime(__DIR__ . '/account.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – rejestracja Windows Hello</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/account.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $accountStylesVersion) ?>">
</head>
<body class="account account--register" data-page="register-webauthn" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-theme="dark">
    <main class="account-shell">
        <section class="account-card account-card--progress" data-register-progress>
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                </div>
                <div>
                    <h1>RemoteAccesor</h1>
                    <p>Trwa rejestracja przy użyciu Windows Hello</p>
                </div>
            </header>
            <div class="account-card__body">
                <div class="account-progress" data-register-status>
                    <span class="account-progress__spinner" aria-hidden="true"></span>
                    <strong>Trwa rejestracja Windows Hello…</strong>
                    <p>Potwierdź rejestrację w oknie systemowym. Po zakończeniu przejdziesz do konfiguracji profilu.</p>
                </div>
                <div class="account-alert account-alert--error is-hidden" data-register-error></div>
            </div>
            <footer class="account-card__footer account-card__footer--actions">
                <button type="button" class="account-button account-button--primary account-button--block" data-register-retry>
                    Spróbuj ponownie
                </button>
                <a class="account-link" href="<?= htmlspecialchars(systeminfo_url('Account/account_entry.php?view=register'), ENT_QUOTES) ?>">Wróć do wyboru metody</a>
            </footer>
        </section>
    </main>
    <footer class="account-meta" role="contentinfo">
        <div class="account-meta__info">
            <span class="account-meta__brand">RemoteAccesor © 2025 TomekF1846</span>
            <span class="account-meta__version" data-version-display>v2.5.0</span>
        </div>
        <button type="button" class="account-theme-toggle" data-theme-toggle aria-pressed="false">
            <span class="account-theme-toggle__icon" data-theme-icon aria-hidden="true">🌙</span>
            <span class="account-theme-toggle__label" data-theme-label>Włącz jasny tryb</span>
        </button>
    </footer>
    <script defer src="<?= htmlspecialchars(systeminfo_url('Account/theme-toggle.js'), ENT_QUOTES) ?>"></script>
    <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

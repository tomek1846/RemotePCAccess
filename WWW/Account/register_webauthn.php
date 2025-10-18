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
<body class="account account--register" data-page="register-webauthn" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <main class="account-shell">
        <section class="account-card account-card--progress account-card--luminous">
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                </div>
                <div>
                    <h1>RemoteAccesor</h1>
                    <p>Gotowy na rejestrację przez Windows Hello</p>
                </div>
            </header>
            <div class="account-card__body">
                <div class="account-progress" data-register-status>
                    <span class="account-progress__spinner is-hidden" aria-hidden="true"></span>
                    <strong>Przygotuj się do rejestracji Windows Hello…</strong>
                    <p>Po kliknięciu przycisku niżej wyświetli się okno systemowe, w którym potwierdzisz tworzenie klucza bezpieczeństwa.</p>
                </div>
                <div class="account-alert account-alert--error is-hidden" data-register-error></div>
            </div>
            <footer class="account-card__footer account-card__footer--actions">
                <button type="button" class="account-button account-button--primary account-button--block account-button--pulse" data-register-start data-start-label="Rozpocznij rejestrację" data-retry-label="Spróbuj ponownie">
                    Rozpocznij rejestrację
                </button>
                <a class="account-link" href="<?= htmlspecialchars(systeminfo_url('Account/account_entry.php?view=register'), ENT_QUOTES) ?>">Wróć do wyboru metody</a>
            </footer>
        </section>
    </main>
    <footer class="account-meta" role="contentinfo">
        <div class="account-meta__info">
            <span class="account-meta__brand">RemoteAccesor © 2025 TomekF1846</span>
            <span class="account-meta__version">Wersja 2.5.0</span>
        </div>
        <button type="button" class="account-meta__toggle" data-theme-toggle aria-live="polite">
            <span class="account-meta__icon account-meta__icon--dark" aria-hidden="true">🌙</span>
            <span class="account-meta__icon account-meta__icon--light" aria-hidden="true">☀️</span>
            <span class="sr-only">Przełącz tryb jasny/ciemny</span>
        </button>
    </footer>
    <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

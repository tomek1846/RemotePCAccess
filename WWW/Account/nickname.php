<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
$pendingAccount = $_SESSION['pending_profile_account'] ?? null;

if (!$pendingAccount) {
    if ($currentAccount !== null) {
        header('Location: ' . systeminfo_url('index.php'));
        exit;
    }
    header('Location: ' . systeminfo_url('Account/login.php'));
    exit;
}

$basePath = systeminfo_base_path();
$baseStylesVersion = @filemtime(__DIR__ . '/base.css') ?: time();
$formStylesVersion = @filemtime(__DIR__ . '/forms.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
$csrfToken = auth_generate_csrf();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – ustaw swój nick</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/base.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $baseStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/forms.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $formStylesVersion) ?>">
</head>
<body class="account account--nickname" data-page="nickname" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <div class="account-aurora" aria-hidden="true">
        <span></span>
        <span></span>
        <span></span>
    </div>
    <main class="account-shell">
        <a class="account-back" href="<?= htmlspecialchars(systeminfo_url('Account/register.php'), ENT_QUOTES) ?>" data-account-back data-back-fallback="<?= htmlspecialchars(systeminfo_url('Account/register.php'), ENT_QUOTES) ?>" aria-label="Wróć do poprzedniego kroku">
            <span class="account-back__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" focusable="false"><path d="M15.78 4.47a.75.75 0 0 1 0 1.06L10.31 11l5.47 5.47a.75.75 0 1 1-1.06 1.06l-6-6a.75.75 0 0 1 0-1.06l6-6a.75.75 0 0 1 1.06 0Z" /></svg>
            </span>
            <span class="sr-only">Powrót</span>
        </a>
        <section class="account-card">
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                </div>
                <div>
                    <h1>RemoteAccesor</h1>
                    <p>Ustaw widoczny nick dla swojego konta</p>
                </div>
            </header>
            <div class="account-card__body">
                <p class="account-description">Nick będzie widoczny dla innych administratorów. Możesz go później zmienić w ustawieniach konta.</p>
                <form class="account-form" data-nickname-form novalidate>
                    <label for="nickname">Nick</label>
                    <input type="text" id="nickname" name="nickname" maxlength="32" autocomplete="nickname" placeholder="Np. Zespół Helpdesk" required />
                    <p class="account-form__hint">Dozwolone są litery, cyfry, spacje oraz znaki _ . -</p>
                    <button type="submit" class="account-button account-button--primary account-button--block" data-action="save-nickname">Zapisz i kontynuuj</button>
                </form>
                <div class="account-alert account-alert--error is-hidden" data-nickname-error></div>
            </div>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

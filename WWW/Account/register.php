<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
if ($currentAccount !== null) {
    header('Location: ' . systeminfo_url('index.php'));
    exit;
}

$basePath = systeminfo_base_path();
$baseStylesVersion = @filemtime(__DIR__ . '/base.css') ?: time();
$formStylesVersion = @filemtime(__DIR__ . '/forms.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – rejestracja</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/base.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $baseStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/forms.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $formStylesVersion) ?>">
</head>
<body class="account account--register" data-page="register" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <div class="account-aurora" aria-hidden="true">
        <span></span>
        <span></span>
        <span></span>
    </div>
    <a class="account-back" href="<?= htmlspecialchars(systeminfo_url('Account/login.php'), ENT_QUOTES) ?>" data-account-back data-back-fallback="<?= htmlspecialchars(systeminfo_url('Account/login.php'), ENT_QUOTES) ?>" aria-label="Wróć do poprzedniego kroku">
        <span class="account-back__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false"><path d="M15.78 4.47a.75.75 0 0 1 0 1.06L10.31 11l5.47 5.47a.75.75 0 1 1-1.06 1.06l-6-6a.75.75 0 0 1 0-1.06l6-6a.75.75 0 0 1 1.06 0Z" /></svg>
        </span>
        <span class="sr-only">Powrót</span>
    </a>
    <main class="account-shell">
        <a class="account-back" href="<?= htmlspecialchars(systeminfo_url('Account/login.php'), ENT_QUOTES) ?>" data-account-back data-back-fallback="<?= htmlspecialchars(systeminfo_url('Account/login.php'), ENT_QUOTES) ?>" aria-label="Wróć do poprzedniego kroku">
            <span class="account-back__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" focusable="false"><path d="M15.78 4.47a.75.75 0 0 1 0 1.06L10.31 11l5.47 5.47a.75.75 0 1 1-1.06 1.06l-6-6a.75.75 0 0 1 0-1.06l6-6a.75.75 0 0 1 1.06 0Z" /></svg>
            </span>
            <span class="sr-only">Powrót</span>
        </a>
        <section class="account-card account-card--progress">
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                </div>
                <div>
                    <h1>RemoteAccesor</h1>
                    <p>Rozpocznij futurystyczną rejestrację z Windows Hello</p>
                </div>
            </header>
            <div class="account-card__body">
                <div class="account-progress" data-register-status>
                    <span class="account-progress__spinner" aria-hidden="true"></span>
                    <strong>Trwa autoryzacja Windows Hello…</strong>
                    <p>Potwierdź operację w wyświetlonym oknie systemowym. Po zakończeniu przejdziesz do personalizowanego kokpitu RemoteAccesor.</p>
                </div>
                <div class="account-alert account-alert--error is-hidden" data-register-error></div>
            </div>
            <footer class="account-card__footer account-card__footer--actions">
                <button type="button" class="account-button account-button--primary account-button--block" data-register-retry>
                    Spróbuj ponownie
                </button>
                <a class="account-link" href="<?= htmlspecialchars(systeminfo_url('Account/signin.php'), ENT_QUOTES) ?>">Mam już konto</a>
            </footer>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>"></script>
</body>
</html>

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
    <a class="account-back" href="<?= htmlspecialchars(systeminfo_url('Account/login.php'), ENT_QUOTES) ?>" onclick="if (history.length > 1) { history.back(); return false; }" aria-label="Wróć">
        <svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M15.75 4.5a1 1 0 0 1 0 1.5L10.06 12l5.69 6a1 1 0 1 1-1.5 1.32l-6.38-6.73a1.5 1.5 0 0 1 0-2.1l6.38-6.73a1 1 0 0 1 1.5 0z"/></svg>
        <span>Powrót</span>
    </a>
    <main class="account-shell">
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

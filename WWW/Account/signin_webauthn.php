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
$baseStylesVersion = @filemtime(__DIR__ . '/../assets/account/base.css') ?: time();
$formStylesVersion = @filemtime(__DIR__ . '/../assets/account/forms.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/../assets/account/auth-flow.js') ?: time();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Systeminfo – logowanie Windows Hello</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('account/base.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $baseStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('account/forms.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $formStylesVersion) ?>">
</head>
<body class="account account--signin" data-page="signin-webauthn" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <main class="account-shell">
        <section class="account-card account-card--progress">
            <header class="account-card__header">
                <div class="account-logo">SI</div>
                <div>
                    <h1>Systeminfo</h1>
                    <p>Trwa logowanie przez Windows Hello</p>
                </div>
            </header>
            <div class="account-card__body">
                <div class="account-progress" data-signin-status>
                    <span class="account-progress__spinner" aria-hidden="true"></span>
                    <strong>Trwa logowanie Windows Hello…</strong>
                    <p>Potwierdź logowanie w oknie systemowym. Za chwilę zostaniesz przekierowany do panelu.</p>
                </div>
                <div class="account-alert account-alert--error is-hidden" data-signin-error></div>
            </div>
            <footer class="account-card__footer account-card__footer--actions">
                <button type="button" class="account-button account-button--primary account-button--block" data-signin-retry>
                    Spróbuj ponownie
                </button>
                <a class="account-link" href="<?= htmlspecialchars(systeminfo_url('Account/signin.php'), ENT_QUOTES) ?>">Wróć do ekranu logowania</a>
            </footer>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(systeminfo_asset('account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

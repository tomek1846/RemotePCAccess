<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
if ($currentAccount !== null) {
    header('Location: ' . remoteaccessor_url('index.php'));
    exit;
}

$csrfToken = auth_generate_csrf();
$basePath = remoteaccessor_base_path();
$accountStylesVersion = @filemtime(__DIR__ . '/account.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
$isPanelApp = panel_client_is_app();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>RemoteAccessor – logowanie PassKey Login</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_url('Account/account.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $accountStylesVersion) ?>">
</head>
<body class="account account--signin<?= $isPanelApp ? ' layout--panel-app' : '' ?>" data-page="signin-webauthn" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
    <main class="account-shell">
        <section class="account-card account-card--progress">
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccessor" loading="lazy" />
                </div>
                <div>
                    <h1>RemoteAccessor</h1>
                    <p>Trwa logowanie przez PassKey Login</p>
                </div>
            </header>
            <div class="account-card__body">
                <div class="account-progress" data-signin-status>
                    <span class="account-progress__spinner" aria-hidden="true"></span>
                    <strong>Trwa logowanie PassKey Login…</strong>
                    <p>Potwierdź logowanie w oknie systemowym. Za chwilę zostaniesz przekierowany do panelu.</p>
                </div>
                <div class="account-alert account-alert--error is-hidden" data-signin-error></div>
            </div>
            <footer class="account-card__footer account-card__footer--actions">
                <button type="button" class="account-button account-button--primary account-button--block" data-signin-retry>
                    Spróbuj ponownie
                </button>
                <a class="account-link" href="<?= htmlspecialchars(remoteaccessor_url('Account/account_entry.php?view=signin'), ENT_QUOTES) ?>">Wróć do ekranu logowania</a>
            </footer>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(remoteaccessor_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

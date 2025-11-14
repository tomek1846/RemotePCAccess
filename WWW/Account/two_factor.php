<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
if ($currentAccount !== null) {
    header('Location: ' . remoteaccesor_url('index.php'));
    exit;
}

$token = (string) ($_GET['token'] ?? '');
if ($token === '') {
    header('Location: ' . remoteaccesor_url('Account/account_entry.php?view=signin'));
    exit;
}

try {
    $context = auth_get_two_factor_context($token);
} catch (AuthException $exception) {
    header('Location: ' . remoteaccesor_url('Account/account_entry.php?view=signin'));
    exit;
}

$method = (string) ($context['method'] ?? '');
$methodLabel = match ($method) {
    'password' => 'hasłem',
    'webauthn' => 'PassKey Login',
    'access_code' => 'kodem dostępu',
    default => 'wybraną metodą',
};

$basePath = remoteaccesor_base_path();
$accountStylesVersion = @filemtime(__DIR__ . '/account.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
$csrfToken = auth_generate_csrf();
$isPanelApp = panel_client_is_app();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>RemoteAccesor – weryfikacja dwuetapowa</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_url('Account/account.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $accountStylesVersion) ?>">
</head>
<body class="account account--two-factor<?= $isPanelApp ? ' layout--panel-app' : '' ?>" data-page="two-factor" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-two-factor-token="<?= htmlspecialchars($token, ENT_QUOTES) ?>" data-two-factor-method="<?= htmlspecialchars($method, ENT_QUOTES) ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
    <main class="account-shell">
        <section class="account-card account-card--luminous account-card--progress account-card--two-factor" data-two-factor-card data-card-state="neutral">
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                </div>
                <div>
                    <h1>Weryfikacja dwuetapowa</h1>
                    <p>Dokończ logowanie <?= htmlspecialchars($methodLabel, ENT_QUOTES) ?>.</p>
                </div>
            </header>
            <div class="account-card__body">
                <div class="account-progress account-progress--inline" data-two-factor-status>
                    <span class="account-progress__icon" aria-hidden="true">🔐</span>
                    <strong>Potwierdź logowanie</strong>
                    <p>Wprowadź kod z aplikacji 2FA lub kod zapasowy, aby potwierdzić dostęp.</p>
                </div>
                <form class="account-form" data-two-factor-form novalidate>
                    <label for="two_factor_code">Kod weryfikacyjny</label>
                    <input type="text" id="two_factor_code" name="code" autocomplete="one-time-code" placeholder="np. 123 456" required maxlength="32" data-two-factor-input />
                    <p class="account-form__hint">Możesz również wprowadzić jednorazowy kod zapasowy.</p>
                    <button type="submit" class="account-button account-button--primary account-button--block" data-two-factor-submit>
                        <span class="account-button__icon" aria-hidden="true">✅</span>
                        <span>Potwierdź i kontynuuj</span>
                    </button>
                </form>
                <div class="account-alert account-alert--info is-hidden" data-two-factor-info></div>
                <div class="account-alert account-alert--error is-hidden" data-two-factor-error></div>
            </div>
            <footer class="account-card__footer account-card__footer--actions">
                <a class="account-link" href="<?= htmlspecialchars(remoteaccesor_url('Account/account_entry.php?view=signin'), ENT_QUOTES) ?>">Anuluj i wróć do logowania</a>
            </footer>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(remoteaccesor_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/block_notice.php';

auth_start_session();
$currentAccount = auth_current_user();
$pendingAccount = $_SESSION[AUTH_PENDING_PROFILE_ACCOUNT] ?? null;
$activeBlockNotice = auth_get_block_notice();
remoteaccessor_set_block_notice($activeBlockNotice);

$viewParam = (string) ($_GET['view'] ?? '');
$validViews = ['nickname', 'complete'];
if (!in_array($viewParam, $validViews, true)) {
    $view = $pendingAccount ? 'nickname' : 'complete';
} else {
    $view = $viewParam;
}

$basePath = remoteaccessor_base_path();
$accountStylesVersion = @filemtime(__DIR__ . '/account.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
$isPanelApp = panel_client_is_app();

if ($view === 'nickname') {
    if (!$pendingAccount) {
        if ($currentAccount !== null) {
            header('Location: ' . remoteaccessor_url('index.php'));
            exit;
        }
        header('Location: ' . remoteaccessor_url('Account/account_entry.php'));
        exit;
    }

    $pendingAccountId = (int) $pendingAccount;
    $tokenFromRequest = (string) ($_GET['token'] ?? '');
    if (!auth_validate_profile_completion_token($tokenFromRequest, $pendingAccountId)) {
        $freshToken = auth_ensure_profile_completion_token($pendingAccountId, true);
        $location = remoteaccessor_url('Account/account_profile.php?view=nickname');
        if ($freshToken !== '') {
            $location .= (str_contains($location, '?') ? '&' : '?') . 'token=' . urlencode($freshToken);
        }
        header('Location: ' . $location);
        exit;
    }

    $profileToken = auth_ensure_profile_completion_token($pendingAccountId);
    $csrfToken = auth_generate_csrf();
    ?>
    <!DOCTYPE html>
    <html lang="pl">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <meta name="author" content="tomekf1846" />
        <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.ico'), ENT_QUOTES) ?>">
        <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>">
        <title>RemoteAccessor – ustaw swój nick</title>
        <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_url('Account/account.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $accountStylesVersion) ?>">
    </head>
    <body class="account account--nickname<?= $isPanelApp ? ' layout--panel-app' : '' ?>" data-page="nickname" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-profile-token="<?= htmlspecialchars($profileToken, ENT_QUOTES) ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
        <?php remoteaccessor_render_block_notice(); ?>
        <main class="account-shell">
            <section class="account-card">
                <header class="account-card__header">
                    <div class="account-logo">
                        <img src="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccessor" loading="lazy" />
                    </div>
                    <div>
                        <h1>RemoteAccessor</h1>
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
        <script defer src="<?= htmlspecialchars(remoteaccessor_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
    </body>
    </html>
    <?php
    return;
}

if ($currentAccount === null) {
    header('Location: ' . remoteaccessor_url('Account/account_entry.php'));
    exit;
}

if (empty($currentAccount['nickname'])) {
    $token = auth_ensure_profile_completion_token((int) $currentAccount['id']);
    $location = remoteaccessor_url('Account/account_profile.php?view=nickname');
    if ($token !== '') {
        $location .= (str_contains($location, '?') ? '&' : '?') . 'token=' . urlencode($token);
    }

    header('Location: ' . $location);
    exit;
}

$accessCode = $_SESSION['pending_profile_code'] ?? null;
$profileToken = auth_ensure_profile_completion_token((int) $currentAccount['id']);
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>RemoteAccessor – konfiguracja konta</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_url('Account/account.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $accountStylesVersion) ?>">
</head>
<body class="account account--complete<?= $isPanelApp ? ' layout--panel-app' : '' ?>" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-page="complete" data-profile-token="<?= htmlspecialchars($profileToken, ENT_QUOTES) ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
    <?php remoteaccessor_render_block_notice(); ?>
    <main class="account-shell">
        <section class="account-card">
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccessor" loading="lazy" />
                </div>
                <div>
                    <h1>Już prawie gotowe!</h1>
                    <p>Witaj w RemoteAccessor – platformie do bezpiecznej administracji na odległość.</p>
                </div>
            </header>
            <div class="account-card__body">
                <p class="account-description">Skonfiguruj agenty i poznaj panel, aby w pełni korzystać z możliwości programu.</p>
                <ul class="account-checklist">
                    <li>Przejdź do panelu, aby dodać urządzenia i nadać im uprawnienia.</li>
                    <li>Pobierz aplikację agenta dla nowych komputerów i połącz je z kontem.</li>
                    <li>W centrum profilu znajdziesz wszystkie ustawienia bezpieczeństwa i dostępności.</li>
                </ul>
            </div>
            <footer class="account-card__footer account-card__footer--actions">
                <a class="account-button account-button--primary account-button--block" href="https://remoteaccessor.tomekf1846.pl/Download" target="_blank" rel="noopener">Pobierz agenta</a>
                <a class="account-link" href="<?= htmlspecialchars(remoteaccessor_url('index.php'), ENT_QUOTES) ?>">Przejdź do panelu</a>
            </footer>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(remoteaccessor_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>"></script>
</body>
</html>

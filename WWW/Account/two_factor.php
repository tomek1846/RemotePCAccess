<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
if ($currentAccount !== null) {
    header('Location: ' . systeminfo_url('index.php'));
    exit;
}

$token = (string) ($_GET['token'] ?? '');
if ($token === '') {
    header('Location: ' . systeminfo_url('Account/account_entry.php?view=signin'));
    exit;
}

try {
    $context = auth_get_two_factor_context($token);
} catch (AuthException $exception) {
    header('Location: ' . systeminfo_url('Account/account_entry.php?view=signin'));
    exit;
}

$display = is_array($context['display'] ?? null) ? $context['display'] : [];
$nickname = $display['nickname'] ?? null;
$email = $display['email'] ?? null;
$userId = $display['user_id'] ?? null;

$identifierParts = [];
if ($nickname) {
    $identifierParts[] = '@' . $nickname;
}
if ($email) {
    $identifierParts[] = $email;
}
if ($userId) {
    $identifierParts[] = 'ID: ' . $userId;
}
$accountLabel = $identifierParts ? implode(' • ', $identifierParts) : 'Twoje konto';

$method = (string) ($context['method'] ?? '');
$methodLabel = match ($method) {
    'password' => 'hasłem',
    'webauthn' => 'Windows Hello',
    'access_code' => 'kodem dostępu',
    default => 'wybraną metodą',
};

$basePath = systeminfo_base_path();
$accountStylesVersion = @filemtime(__DIR__ . '/account.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
$csrfToken = auth_generate_csrf();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – weryfikacja dwuetapowa</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/account.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $accountStylesVersion) ?>">
</head>
<body class="account account--two-factor" data-page="two-factor" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-two-factor-token="<?= htmlspecialchars($token, ENT_QUOTES) ?>" data-two-factor-method="<?= htmlspecialchars($method, ENT_QUOTES) ?>">
    <main class="account-shell">
        <section class="account-card account-card--luminous account-card--progress account-card--two-factor" data-two-factor-card data-card-state="neutral">
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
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
                <div class="account-two-factor-summary">
                    <p class="account-two-factor-summary__label">Logujesz się na:</p>
                    <p class="account-two-factor-summary__value"><?= htmlspecialchars($accountLabel, ENT_QUOTES) ?></p>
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
                <a class="account-link" href="<?= htmlspecialchars(systeminfo_url('Account/account_entry.php?view=signin'), ENT_QUOTES) ?>">Anuluj i wróć do logowania</a>
            </footer>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

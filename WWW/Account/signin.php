<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
if ($currentAccount !== null) {
    header('Location: ' . systeminfo_url('index.php'));
    exit;
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string) ($_POST['csrf'] ?? '');
    if (!auth_validate_csrf($csrf)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Spróbuj ponownie.';
    } else {
        $code = trim((string) ($_POST['access_code'] ?? ''));
        if ($code === '') {
            $errors[] = 'Wprowadź kod dostępu.';
        } else {
            try {
                $pdo = systeminfo_pdo();
                auth_login_with_code($pdo, $code);
                header('Location: ' . systeminfo_url('index.php'));
                exit;
            } catch (AuthException $e) {
                $errors[] = $e->getMessage();
            } catch (Throwable $e) {
                $errors[] = 'Nie udało się zalogować: ' . $e->getMessage();
            }
        }
    }
}

$csrfToken = auth_generate_csrf();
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
    <title>RemoteAccesor – logowanie</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/base.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $baseStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/forms.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $formStylesVersion) ?>">
</head>
<body class="account account--signin" data-page="signin" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <div class="account-aurora" aria-hidden="true">
        <span></span>
        <span></span>
        <span></span>
    </div>
    <a class="account-back" href="<?= htmlspecialchars(systeminfo_url('Account/login.php'), ENT_QUOTES) ?>" data-account-back data-action="signin-back" data-back-fallback="<?= htmlspecialchars(systeminfo_url('Account/login.php'), ENT_QUOTES) ?>" aria-label="Wróć do poprzedniego kroku">
        <span class="account-back__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false"><path d="M15.78 4.47a.75.75 0 0 1 0 1.06L10.31 11l5.47 5.47a.75.75 0 1 1-1.06 1.06l-6-6a.75.75 0 0 1 0-1.06l6-6a.75.75 0 0 1 1.06 0Z" /></svg>
        </span>
        <span class="sr-only">Powrót</span>
    </a>
    <main class="account-shell">
        <a class="account-back" href="<?= htmlspecialchars(systeminfo_url('Account/login.php'), ENT_QUOTES) ?>" data-account-back data-action="signin-back" data-back-fallback="<?= htmlspecialchars(systeminfo_url('Account/login.php'), ENT_QUOTES) ?>" aria-label="Wróć do poprzedniego kroku">
            <span class="account-back__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" focusable="false"><path d="M15.78 4.47a.75.75 0 0 1 0 1.06L10.31 11l5.47 5.47a.75.75 0 1 1-1.06 1.06l-6-6a.75.75 0 0 1 0-1.06l6-6a.75.75 0 0 1 1.06 0Z" /></svg>
            </span>
            <span class="sr-only">Powrót</span>
        </a>
        <section class="account-card account-card--luminous">
            <div class="account-card__aura" aria-hidden="true">
                <span class="account-card__beam account-card__beam--primary"></span>
                <span class="account-card__beam account-card__beam--accent"></span>
                <span class="account-card__beam account-card__beam--flare"></span>
            </div>
            <div class="account-card__sparkles" aria-hidden="true">
                <span></span>
                <span></span>
                <span></span>
            </div>
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                </div>
                <div>
                    <h1>RemoteAccesor</h1>
                    <p>Wejdź do swojego dowodzenia flotą</p>
                </div>
            </header>
            <div class="account-card__body">
                <?php if ($errors): ?>
                    <div class="account-alert account-alert--error">
                        <strong>Nie udało się zalogować.</strong>
                        <ul>
                            <?php foreach ($errors as $error): ?>
                                <li><?= htmlspecialchars($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <form method="post" class="account-form" novalidate>
                    <label for="access_code">Kod dostępu</label>
                    <div class="account-input-group" data-access-code-panel>
                        <input type="text" id="access_code" name="access_code" autocomplete="one-time-code" placeholder="Wpisz kod" required maxlength="64" data-access-code-input />
                    </div>
                    <p class="account-input-feedback" data-code-feedback aria-live="polite"></p>
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <button type="submit" class="account-button account-button--primary account-button--block">Zaloguj się</button>
                </form>
                <div class="account-divider" role="presentation"><span>lub</span></div>
                <a class="account-button account-button--secondary account-button--block" data-action="signin-webauthn" href="<?= htmlspecialchars(systeminfo_url('Account/signin_webauthn.php'), ENT_QUOTES) ?>">
                    Zaloguj się przez Windows Hello
                </a>
                <div class="account-alert account-alert--info is-hidden" data-signin-message></div>
            </div>
            <footer class="account-card__footer">
                <p>Nie masz konta? <a href="<?= htmlspecialchars(systeminfo_url('Account/register.php'), ENT_QUOTES) ?>">Zarejestruj się w RemoteAccesor</a></p>
            </footer>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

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
$accountStylesVersion = @filemtime(__DIR__ . '/account.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – logowanie</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/account.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $accountStylesVersion) ?>">
</head>
<body class="account account--signin" data-page="signin" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-default-signin-method="<?= htmlspecialchars($errors ? 'code' : '', ENT_QUOTES) ?>">
    <main class="account-shell">
        <section class="account-card account-card--luminous account-card--choice" data-signin-shell>
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                </div>
                <div>
                    <h1>RemoteAccesor</h1>
                    <p>Zaloguj się ulubioną metodą</p>
                </div>
            </header>
            <div class="account-card__body">
                <div class="account-methods-block" data-signin-methods-wrapper>
                    <p class="account-methods__title">Wybierz metodę logowania</p>
                    <div class="account-methods" data-signin-methods>
                    <button type="button" class="account-method" data-signin-method="webauthn" aria-pressed="false">
                        <span class="account-method__title">Windows Hello</span>
                        <span class="account-method__badge">Zalecane</span>
                        <span class="account-method__description">Natychmiastowe logowanie z biometrią i kluczami bezpieczeństwa.</span>
                    </button>
                    <button type="button" class="account-method" data-signin-method="classic" aria-pressed="false">
                        <span class="account-method__title">Klasyczne logowanie</span>
                        <span class="account-method__description">Użyj nicku lub adresu e-mail wraz z hasłem.</span>
                    </button>
                    <button type="button" class="account-method" data-signin-method="code" aria-pressed="false">
                        <span class="account-method__title">Kod dostępu</span>
                        <span class="account-method__description">Użyj jednorazowego kodu autoryzacyjnego.</span>
                    </button>
                    <button type="button" class="account-method account-method--disabled" disabled>
                        <span class="account-method__title">Konto-tomekf1846</span>
                        <span class="account-method__description">Tymczasowo wyłączone</span>
                    </button>
                    </div>
                </div>
                <div class="account-card__section account-card__section--placeholder" data-signin-placeholder>
                    <p>Skorzystaj z jednej z metod powyżej, aby kontynuować.</p>
                </div>
                <div class="account-card__section is-hidden" data-signin-panel="webauthn">
                    <p>Uwierzytelnij się przy pomocy Windows Hello lub kompatybilnego klucza bezpieczeństwa.</p>
                    <a class="account-button account-button--primary account-button--block" data-action="signin-webauthn" href="<?= htmlspecialchars(systeminfo_url('Account/signin_webauthn.php'), ENT_QUOTES) ?>">
                        Zaloguj się przez Windows Hello
                    </a>
                    <div class="account-alert account-alert--info is-hidden" data-signin-message></div>
                </div>
                <div class="account-card__section is-hidden" data-signin-panel="classic">
                    <form class="account-form" data-signin-password-form novalidate>
                        <label for="signin_identifier">Nick lub adres e-mail</label>
                        <input type="text" id="signin_identifier" name="identifier" autocomplete="username" placeholder="np. kapitan@firma.pl" required maxlength="255" />
                        <label for="signin_password">Hasło</label>
                        <input type="password" id="signin_password" name="password" autocomplete="current-password" placeholder="Twoje hasło" required minlength="8" />
                        <button type="submit" class="account-button account-button--primary account-button--block" data-signin-password-submit>Zaloguj się</button>
                    </form>
                    <div class="account-alert account-alert--error is-hidden" data-signin-password-error></div>
                </div>
                <div class="account-card__section is-hidden" data-signin-panel="code">
                    <?php if ($errors): ?>
                        <div class="account-alert account-alert--error">
                            <strong>Nie udało się zalogować kodem.</strong>
                            <ul>
                                <?php foreach ($errors as $error): ?>
                                    <li><?= htmlspecialchars($error) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <form method="post" class="account-form" novalidate data-access-code-form>
                        <label for="access_code">Kod dostępu</label>
                        <div class="account-input-group" data-access-code-panel>
                            <input type="text" id="access_code" name="access_code" autocomplete="one-time-code" placeholder="Wpisz kod" required maxlength="64" data-access-code-input />
                        </div>
                        <p class="account-input-feedback" data-code-feedback aria-live="polite"></p>
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                        <button type="submit" class="account-button account-button--secondary account-button--block">Zaloguj się kodem</button>
                    </form>
                </div>
            </div>
            <footer class="account-card__footer">
                <div class="account-footer__links">
                    <div class="account-footer__group">
                        <span class="account-footer__prompt">Nie masz konta?</span>
                        <a class="account-footer__action account-footer__action--primary" href="<?= htmlspecialchars(systeminfo_url('Account/register.php'), ENT_QUOTES) ?>">
                            Utwórz konto
                        </a>
                    </div>
                    <div class="account-footer__group account-footer__change is-hidden" data-signin-change-container hidden>
                        <button type="button" class="account-footer__action account-footer__action--ghost" data-signin-change-method>
                            Zmień metodę
                        </button>
                    </div>
                </div>
            </footer>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

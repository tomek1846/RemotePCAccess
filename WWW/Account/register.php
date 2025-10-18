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
$accountStylesVersion = @filemtime(__DIR__ . '/account.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
$csrfToken = auth_generate_csrf();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – rejestracja</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/account.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $accountStylesVersion) ?>">
</head>
<body class="account account--register" data-page="register" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <main class="account-shell">
        <section class="account-card account-card--progress account-card--choice" data-register-shell>
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                </div>
                <div>
                    <h1>RemoteAccesor</h1>
                    <p>Wybierz ulubioną metodę tworzenia konta</p>
                </div>
            </header>
            <div class="account-card__body">
                <div class="account-methods-block" data-register-methods-wrapper>
                    <p class="account-methods__title">Wybierz metodę logowania</p>
                    <div class="account-methods" data-register-methods>
                    <button type="button" class="account-method" data-register-method="webauthn" aria-pressed="false">
                        <span class="account-method__title">Windows Hello</span>
                        <span class="account-method__badge">Zalecane</span>
                        <span class="account-method__description">Najszybsza droga bez hasła i z pełnym wsparciem biometrii.</span>
                    </button>
                    <button type="button" class="account-method" data-register-method="classic" aria-pressed="false">
                        <span class="account-method__title">Klasyczna rejestracja</span>
                        <span class="account-method__description">Utwórz konto przy pomocy adresu e-mail i hasła.</span>
                    </button>
                    <button type="button" class="account-method account-method--disabled" disabled>
                        <span class="account-method__title">Konto-tomekf1846</span>
                        <span class="account-method__description">Tymczasowo wyłączone</span>
                    </button>
                    </div>
                </div>
                <div class="account-card__section account-card__section--placeholder" data-register-placeholder>
                    <p>Skorzystaj z jednej z metod powyżej, aby rozpocząć.</p>
                </div>
                <div class="account-card__section is-hidden" data-register-panel="webauthn">
                    <div class="account-progress" data-register-status>
                        <span class="account-progress__spinner" aria-hidden="true"></span>
                        <strong>Trwa autoryzacja Windows Hello…</strong>
                        <p>Potwierdź operację w wyświetlonym oknie systemowym. Po zakończeniu przejdziesz do personalizowanego kokpitu RemoteAccesor.</p>
                    </div>
                    <div class="account-alert account-alert--error is-hidden" data-register-error></div>
                    <div class="account-info" data-register-webauthn-info>
                        <p>Preferujesz klasykę? Wybierz „Klasyczna rejestracja” i załóż konto z hasłem.</p>
                    </div>
                </div>
                <div class="account-card__section is-hidden" data-register-panel="classic">
                    <form class="account-form" data-register-classic-form novalidate>
                        <label for="register_email">Adres e-mail</label>
                        <input type="email" id="register_email" name="email" autocomplete="email" placeholder="np. admin@firma.pl" required maxlength="255" />
                        <label for="register_password">Hasło</label>
                        <input type="password" id="register_password" name="password" autocomplete="new-password" placeholder="Wybierz silne hasło" required minlength="8" />
                        <p class="account-form__hint">Hasło powinno mieć co najmniej 8 znaków.</p>
                        <button type="submit" class="account-button account-button--primary account-button--block" data-register-classic-submit>Utwórz konto</button>
                    </form>
                    <div class="account-alert account-alert--error is-hidden" data-register-classic-error></div>
                </div>
            </div>
            <footer class="account-card__footer account-card__footer--actions">
                <button type="button" class="account-button account-button--primary account-button--block is-hidden" data-register-retry hidden>
                    Spróbuj ponownie
                </button>
                <div class="account-footer__links">
                    <div class="account-footer__group">
                        <span class="account-footer__prompt">Masz już konto?</span>
                        <a class="account-footer__action account-footer__action--ghost" href="<?= htmlspecialchars(systeminfo_url('Account/signin.php'), ENT_QUOTES) ?>">
                            Zaloguj się
                        </a>
                    </div>
                    <div class="account-footer__group account-footer__change is-hidden" data-register-change-container hidden>
                        <button type="button" class="account-footer__action account-footer__action--ghost" data-register-change-method>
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

<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
if ($currentAccount !== null) {
    header('Location: ' . systeminfo_url('index.php'));
    exit;
}

$view = (string) ($_GET['view'] ?? 'landing');
$validViews = ['landing', 'signin', 'register'];
if (!in_array($view, $validViews, true)) {
    $view = 'landing';
}

$basePath = systeminfo_base_path();
$accountStylesVersion = @filemtime(__DIR__ . '/account.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();

if ($view === 'landing') {
    ?>
    <!DOCTYPE html>
    <html lang="pl">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <title>RemoteAccesor – dostęp do konta</title>
        <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/account.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $accountStylesVersion) ?>">
    </head>
    <body class="account account--landing" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-page="landing">
        <main class="account-shell">
            <section class="account-panel account-panel--intro">
                <div class="account-branding">
                    <div class="account-logo">
                        <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                    </div>
                    <h1 class="account-title">RemoteAccesor</h1>
                    <p class="account-tagline">Zaawansowana platforma do zdalnego dostępu i administracji Twoją infrastrukturą.</p>
                </div>
                <div class="account-actions">
                    <h2>Witaj!</h2>
                    <p class="account-subtagline">Bezpieczny dostęp. Inteligentne zarządzanie.</p>
                    <p>Zbuduj bezpieczne środowisko pracy, zarządzaj urządzeniami w czasie rzeczywistym i reaguj błyskawicznie na potrzeby zespołu.</p>
                    <div class="account-actions__buttons">
                        <a class="account-button account-button--gradient account-button--pulse" href="<?= htmlspecialchars(systeminfo_url('Account/account_entry.php?view=register'), ENT_QUOTES) ?>">
                            <span class="account-button__icon" aria-hidden="true">👤</span>
                            <span>Zarejestruj się</span>
                        </a>
                        <a class="account-button account-button--secondary" href="<?= htmlspecialchars(systeminfo_url('Account/account_entry.php?view=signin'), ENT_QUOTES) ?>">
                            <span class="account-button__icon" aria-hidden="true">🔑</span>
                            <span>Zaloguj się</span>
                        </a>
                    </div>
                </div>
            </section>
            <aside class="account-panel account-panel--details">
                <h2>Dlaczego warto?</h2>
                <ul class="account-benefits">
                    <li>
                        <span class="account-benefit__icon" aria-hidden="true">🔍</span>
                        <span class="account-benefit__text">Spektakularne wizualizacje stanu floty i inteligentne alerty w czasie rzeczywistym.</span>
                    </li>
                    <li>
                        <span class="account-benefit__icon" aria-hidden="true">🔐</span>
                        <span class="account-benefit__text">Natychmiastowe logowanie z Windows Hello, kodem dostępu i kluczami bezpieczeństwa.</span>
                    </li>
                    <li>
                        <span class="account-benefit__icon" aria-hidden="true">⚙️</span>
                        <span class="account-benefit__text">Zwinne zarządzanie agentami i automatyczne wdrożenia na nowych urządzeniach.</span>
                    </li>
                    <li>
                        <span class="account-benefit__icon" aria-hidden="true">💡</span>
                        <span class="account-benefit__text">Wbudowane podpowiedzi i analityka pomagają szybciej reagować na potrzeby zespołu.</span>
                    </li>
                </ul>
                <p class="account-disclaimer">Zaufaj architekturze zero-trust i najnowszym metodom uwierzytelniania Windows Hello.</p>
            </aside>
        </main>
        <footer class="account-footer-global">
            <p class="account-footer-global__brand">RemoteAccesor © 2025 TomekF1846 · <span class="account-footer-global__version">v2025.1</span></p>
            <button type="button" class="account-theme-toggle" data-theme-toggle>
                <span aria-hidden="true" data-theme-icon>🌙</span>
                <span class="sr-only">Przełącz tryb jasny/ciemny</span>
            </button>
        </footer>
        <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>"></script>
    </body>
    </html>
    <?php
    return;
}

$csrfToken = auth_generate_csrf();

if ($view === 'signin') {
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
    $signinCardState = $errors ? 'error' : 'neutral';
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
            <section class="account-card account-card--luminous account-card--choice account-card--state-<?= htmlspecialchars($signinCardState, ENT_QUOTES) ?>" data-signin-shell data-account-card data-card-state="<?= htmlspecialchars($signinCardState, ENT_QUOTES) ?>">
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
                        <a class="account-button account-button--gradient account-button--block account-button--pulse" data-action="signin-webauthn" href="<?= htmlspecialchars(systeminfo_url('Account/signin_webauthn.php'), ENT_QUOTES) ?>">
                            <span class="account-button__icon" aria-hidden="true">🔐</span>
                            <span>Zaloguj się przez Windows Hello</span>
                        </a>
                        <div class="account-alert account-alert--info is-hidden" data-signin-message></div>
                    </div>
                    <div class="account-card__section is-hidden" data-signin-panel="classic">
                        <form class="account-form" data-signin-password-form novalidate>
                            <label for="signin_identifier">Nick lub adres e-mail</label>
                            <input type="text" id="signin_identifier" name="identifier" autocomplete="username" placeholder="np. kapitan@firma.pl" required maxlength="255" />
                            <label for="signin_password">Hasło</label>
                            <input type="password" id="signin_password" name="password" autocomplete="current-password" placeholder="Twoje hasło" required minlength="8" />
                            <button type="submit" class="account-button account-button--gradient account-button--block" data-signin-password-submit>
                                <span class="account-button__icon" aria-hidden="true">🔒</span>
                                <span>Zaloguj się</span>
                            </button>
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
                            <button type="submit" class="account-button account-button--secondary account-button--block">
                                <span class="account-button__icon" aria-hidden="true">🧾</span>
                                <span>Zaloguj się kodem</span>
                            </button>
                        </form>
                    </div>
                </div>
                <footer class="account-card__footer">
                    <div class="account-footer__links">
                        <div class="account-footer__cta">
                            <span class="account-footer__cta-label">Nie masz konta?</span>
                            <a class="account-footer__cta-link" href="<?= htmlspecialchars(systeminfo_url('Account/account_entry.php?view=register'), ENT_QUOTES) ?>">Zarejestruj się w RemoteAccesor</a>
                        </div>
                        <span class="account-footer__change is-hidden" data-signin-change-container hidden>
                            <button type="button" class="account-link account-link--button account-link--pill" data-signin-change-method>Zmień metodę</button>
                        </span>
                    </div>
                </footer>
            </section>
        </main>
        <footer class="account-footer-global">
            <p class="account-footer-global__brand">RemoteAccesor © 2025 TomekF1846 · <span class="account-footer-global__version">v2025.1</span></p>
            <button type="button" class="account-theme-toggle" data-theme-toggle>
                <span aria-hidden="true" data-theme-icon>🌙</span>
                <span class="sr-only">Przełącz tryb jasny/ciemny</span>
            </button>
        </footer>
        <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
    </body>
    </html>
    <?php
    return;
}

// register view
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
            <section class="account-card account-card--progress account-card--choice account-card--luminous account-card--state-neutral" data-register-shell data-account-card data-card-state="neutral">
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
                        <div class="account-info account-info--spotlight">
                            <p>Skonfiguruj konto bez hasła. Przygotuj Windows Hello lub kompatybilny klucz bezpieczeństwa, a następnie rozpocznij proces w nowym oknie.</p>
                            <p class="account-info__note">W dodatkowym oknie kliknij przycisk „Rozpocznij rejestrację”, aby uruchomić logowanie Windows Hello, dokładnie tak jak podczas logowania.</p>
                        </div>
                        <a class="account-button account-button--gradient account-button--block account-button--pulse" data-action="register-webauthn" href="<?= htmlspecialchars(systeminfo_url('Account/register_webauthn.php'), ENT_QUOTES) ?>">
                            <span class="account-button__icon" aria-hidden="true">👤</span>
                            <span>Rozpocznij rejestrację Windows Hello</span>
                        </a>
                        <div class="account-alert account-alert--info is-hidden" data-register-message></div>
                        <p class="account-info__footer">Preferujesz klasykę? Wybierz „Klasyczna rejestracja” i załóż konto z hasłem.</p>
                    </div>
                    <div class="account-card__section is-hidden" data-register-panel="classic">
                        <form class="account-form" data-register-classic-form novalidate>
                            <label for="register_email">Adres e-mail</label>
                            <input type="email" id="register_email" name="email" autocomplete="email" placeholder="np. admin@firma.pl" required maxlength="255" />
                            <label for="register_password">Hasło</label>
                            <input type="password" id="register_password" name="password" autocomplete="new-password" placeholder="Wybierz silne hasło" required minlength="8" />
                            <p class="account-form__hint">Hasło powinno mieć co najmniej 8 znaków.</p>
                            <button type="submit" class="account-button account-button--gradient account-button--block" data-register-classic-submit>
                                <span class="account-button__icon" aria-hidden="true">✨</span>
                                <span>Utwórz konto</span>
                            </button>
                        </form>
                        <div class="account-alert account-alert--error is-hidden" data-register-classic-error></div>
                    </div>
                </div>
                <footer class="account-card__footer">
                    <div class="account-footer__links">
                        <a class="account-link" href="<?= htmlspecialchars(systeminfo_url('Account/account_entry.php?view=signin'), ENT_QUOTES) ?>">Mam już konto</a>
                        <span class="account-footer__change is-hidden" data-register-change-container hidden>
                            <span aria-hidden="true">•</span>
                            <button type="button" class="account-link account-link--button" data-register-change-method>Zmień metodę</button>
                        </span>
                    </div>
                </footer>
            </section>
        </main>
        <footer class="account-footer-global">
            <p class="account-footer-global__brand">RemoteAccesor © 2025 TomekF1846 · <span class="account-footer-global__version">v2025.1</span></p>
            <button type="button" class="account-theme-toggle" data-theme-toggle>
                <span aria-hidden="true" data-theme-icon>🌙</span>
                <span class="sr-only">Przełącz tryb jasny/ciemny</span>
            </button>
        </footer>
        <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
    </body>
    </html>

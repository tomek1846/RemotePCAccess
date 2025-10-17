<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
if ($currentAccount !== null) {
    header('Location: ' . systeminfo_url('index.php'));
    exit;
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf'] ?? '';
    if (!auth_validate_csrf((string) $csrf)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Spróbuj ponownie.';
    } else {
        $code = trim((string) ($_POST['access_code'] ?? ''));
        if ($code === '') {
            $errors[] = 'Wprowadź kod dostępu.';
        } else {
            try {
                $pdo = systeminfo_pdo();
                $account = auth_login_with_code($pdo, $code);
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
$stylesVersion = @filemtime(__DIR__ . '/assets/styles.css') ?: time();
$authScriptVersion = @filemtime(__DIR__ . '/assets/auth.js') ?: time();
$basePath = systeminfo_base_path();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Systeminfo – logowanie</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(systeminfo_asset('auth.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $authScriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>"></script>
</head>
<body class="layout layout--auth" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <main class="auth">
        <section class="auth__panel">
            <div class="auth__branding">
                <div class="auth__logo">SI</div>
                <h1>Systeminfo</h1>
                <p>Bezpieczne centrum dowodzenia flotą komputerów</p>
            </div>
            <div class="auth__forms">
                <?php if ($errors): ?>
                    <div class="alert alert--error">
                        <strong>Nie udało się zalogować.</strong>
                        <ul>
                            <?php foreach ($errors as $error): ?>
                                <li><?= htmlspecialchars($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <section class="auth-card">
                    <header>
                        <h2>Logowanie kodem dostępu</h2>
                        <p>Jeśli posiadasz już wygenerowany kod, wprowadź go poniżej.</p>
                    </header>
                    <form method="post" class="auth-form">
                        <label for="access_code" class="auth-form__label">Kod dostępu</label>
                        <input type="text" id="access_code" name="access_code" autocomplete="one-time-code" placeholder="Wpisz kod" required maxlength="64" />
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                        <button type="submit" class="btn btn--primary btn--block">Zaloguj się</button>
                    </form>
                </section>

                <section class="auth-card" data-webauthn-panel>
                    <header>
                        <h2>Windows Hello / Klucz bezpieczeństwa</h2>
                        <p>Użyj Windows Hello, aby utworzyć nowe konto lub zalogować się bez kodu.</p>
                    </header>
                    <div class="auth-card__body" data-webauthn-body>
                        <button type="button" class="btn btn--primary btn--block" data-webauthn-register>Rozpocznij rejestrację</button>
                        <button type="button" class="btn btn--ghost btn--block" data-webauthn-login>Zaloguj się przez Windows Hello</button>
                    </div>
                    <form class="auth-form auth-form--nickname is-hidden" data-nickname-form>
                        <label class="auth-form__label" for="nickname">Ustaw widoczny nick</label>
                        <input type="text" id="nickname" name="nickname" maxlength="32" autocomplete="nickname" placeholder="Np. Zespół Helpdesk" />
                        <button type="button" class="btn btn--primary btn--block" data-save-nickname>Zapisz nick i pobierz kod</button>
                    </form>
                    <div class="auth-card__result is-hidden" data-registration-result>
                        <p>Twój nowy kod dostępu:</p>
                        <code data-access-code></code>
                        <p>Możesz go używać, aby logować się na innych urządzeniach.</p>
                        <button type="button" class="btn btn--ghost btn--block" data-finish-registration>Przejdź do panelu</button>
                    </div>
                </section>

                <section class="auth-card auth-card--info is-hidden" data-token-onboarding hidden>
                    <header>
                        <h2>Dodaj tokeny komputerów</h2>
                    </header>
                    <p>Wpisz tokeny komputerów, do których chcesz uzyskać dostęp. Możesz pominąć ten krok i dodać tokeny później.</p>
                    <form class="auth-form auth-form--inline" data-token-form>
                        <input type="text" name="token" placeholder="Token komputera" autocomplete="off" />
                        <button type="button" class="btn btn--primary" data-add-token>Dodaj</button>
                        <button type="button" class="btn btn--ghost" data-skip-tokens>Pomiń</button>
                    </form>
                    <p class="auth-token-status is-hidden" data-token-status></p>
                    <ul class="auth-token-list" data-token-list></ul>
                </section>
            </div>
        </section>
        <section class="auth__aside">
            <h2>Jak to działa?</h2>
            <ol>
                <li>Zaloguj się przez Windows Hello lub użyj wcześniej wygenerowanego kodu.</li>
                <li>Po pierwszym logowaniu ustaw swój nick i zapisz wygenerowany kod dostępu.</li>
                <li>Dodaj tokeny komputerów, aby zarządzać swoją flotą.</li>
            </ol>
            <p class="muted">Dostęp administratora pozwala przeglądać wszystkie komputery oraz otwiera panel administracyjny.</p>
        </section>
    </main>
</body>
</html>

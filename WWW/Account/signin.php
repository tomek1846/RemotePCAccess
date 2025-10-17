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
$baseStylesVersion = @filemtime(__DIR__ . '/../assets/account/base.css') ?: time();
$formStylesVersion = @filemtime(__DIR__ . '/../assets/account/forms.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/../assets/account/auth-flow.js') ?: time();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Systeminfo – logowanie</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('account/base.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $baseStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('account/forms.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $formStylesVersion) ?>">
</head>
<body class="account account--signin" data-page="signin" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <main class="account-shell">
        <section class="account-card">
            <header class="account-card__header">
                <div class="account-logo">SI</div>
                <div>
                    <h1>Systeminfo</h1>
                    <p>Zaloguj się, aby kontynuować</p>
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
                    <input type="text" id="access_code" name="access_code" autocomplete="one-time-code" placeholder="Wpisz kod" required maxlength="64" />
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
                <p>Nie masz konta? <a href="<?= htmlspecialchars(systeminfo_url('Account/register.php'), ENT_QUOTES) ?>">Zarejestruj się</a></p>
            </footer>
        </section>
    </main>
    <script defer src="<?= htmlspecialchars(systeminfo_asset('account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</body>
</html>

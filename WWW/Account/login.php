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
$baseStylesVersion = @filemtime(__DIR__ . '/../assets/account/base.css') ?: time();
$landingStylesVersion = @filemtime(__DIR__ . '/../assets/account/landing.css') ?: time();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Systeminfo – dostęp do konta</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('account/base.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $baseStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('account/landing.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $landingStylesVersion) ?>">
</head>
<body class="account account--landing" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <main class="account-shell">
        <section class="account-panel account-panel--intro">
            <div class="account-branding">
                <div class="account-logo">SI</div>
                <h1 class="account-title">Systeminfo</h1>
                <p class="account-tagline">Bezpieczne centrum dowodzenia Twoją flotą komputerów</p>
            </div>
            <div class="account-actions">
                <h2>Witaj!</h2>
                <p>Utwórz nowe konto lub zaloguj się, aby zarządzać komputerami z dowolnego miejsca.</p>
                <div class="account-actions__buttons">
                    <a class="account-button account-button--primary" href="<?= htmlspecialchars(systeminfo_url('Account/register.php'), ENT_QUOTES) ?>">Zarejestruj się</a>
                    <a class="account-button account-button--secondary" href="<?= htmlspecialchars(systeminfo_url('Account/signin.php'), ENT_QUOTES) ?>">Zaloguj się</a>
                </div>
            </div>
        </section>
        <aside class="account-panel account-panel--details">
            <h2>Dlaczego warto?</h2>
            <ul class="account-benefits">
                <li>Zdalna administracja i wsparcie dla całej organizacji.</li>
                <li>Szybkie logowanie z Windows Hello lub kodem dostępu.</li>
                <li>Łatwe zarządzanie agentami i komputerami.</li>
            </ul>
            <p class="account-disclaimer">Logowanie odbywa się z wykorzystaniem bezpiecznych metod uwierzytelniania Windows Hello.</p>
        </aside>
    </main>
</body>
</html>

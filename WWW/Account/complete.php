<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';

auth_start_session();
$currentAccount = auth_current_user();
if ($currentAccount === null) {
    header('Location: ' . systeminfo_url('Account/login.php'));
    exit;
}

$accessCode = $_SESSION['pending_profile_code'] ?? null;
$basePath = systeminfo_base_path();
$baseStylesVersion = @filemtime(__DIR__ . '/../assets/account/base.css') ?: time();
$formStylesVersion = @filemtime(__DIR__ . '/../assets/account/forms.css') ?: time();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Systeminfo – konfiguracja konta</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('account/base.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $baseStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('account/forms.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $formStylesVersion) ?>">
</head>
<body class="account account--complete" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <main class="account-shell">
        <section class="account-card">
            <header class="account-card__header">
                <div class="account-logo">SI</div>
                <div>
                    <h1>Już prawie gotowe!</h1>
                    <p>Dodaj istniejące agenty i pobierz aplikację agenta.</p>
                </div>
            </header>
            <div class="account-card__body">
                <?php if ($accessCode): ?>
                    <div class="account-highlight">
                        <p>Twój kod dostępu</p>
                        <strong class="account-highlight__code"><?= htmlspecialchars((string) $accessCode, ENT_QUOTES) ?></strong>
                        <p>Zachowaj go, aby logować się na innych urządzeniach lub udostępnić innym administratorom.</p>
                    </div>
                <?php endif; ?>
                <p class="account-description">Aby korzystać z Systeminfo, przypisz agentów do swojego konta lub zainstaluj nowego agenta na komputerach.</p>
                <ul class="account-checklist">
                    <li>Dodaj istniejące tokeny agentów w panelu po zalogowaniu.</li>
                    <li>Pobierz aplikację agenta i zainstaluj ją na nowych urządzeniach.</li>
                    <li>Wróć do panelu, aby monitorować i zarządzać komputerami.</li>
                </ul>
            </div>
            <footer class="account-card__footer account-card__footer--actions">
                <a class="account-button account-button--primary account-button--block" href="https://api.tomekf1846.com.pl/Systeminfo/Download" target="_blank" rel="noopener">Pobierz agenta</a>
                <a class="account-link" href="<?= htmlspecialchars(systeminfo_url('index.php'), ENT_QUOTES) ?>">Przejdź do panelu</a>
            </footer>
        </section>
    </main>
</body>
</html>

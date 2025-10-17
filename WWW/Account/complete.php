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
$baseStylesVersion = @filemtime(__DIR__ . '/base.css') ?: time();
$formStylesVersion = @filemtime(__DIR__ . '/forms.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/auth-flow.js') ?: time();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – konfiguracja konta</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/base.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $baseStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/forms.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $formStylesVersion) ?>">
</head>
<body class="account account--complete" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-page="complete">
    <div class="account-aurora" aria-hidden="true">
        <span></span>
        <span></span>
        <span></span>
    </div>
    <main class="account-shell">
        <a class="account-back" href="<?= htmlspecialchars(systeminfo_url('Account/nickname.php'), ENT_QUOTES) ?>" data-account-back data-back-fallback="<?= htmlspecialchars(systeminfo_url('Account/nickname.php'), ENT_QUOTES) ?>" aria-label="Wróć do poprzedniego kroku">
            <span class="account-back__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" focusable="false"><path d="M15.78 4.47a.75.75 0 0 1 0 1.06L10.31 11l5.47 5.47a.75.75 0 1 1-1.06 1.06l-6-6a.75.75 0 0 1 0-1.06l6-6a.75.75 0 0 1 1.06 0Z" /></svg>
            </span>
            <span class="sr-only">Powrót</span>
        </a>
        <section class="account-card">
            <header class="account-card__header">
                <div class="account-logo">
                    <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
                </div>
                <div>
                    <h1>Już prawie gotowe!</h1>
                    <p>Dodaj istniejące agenty i pobierz aplikację agenta.</p>
                </div>
            </header>
            <div class="account-card__body">
                <?php if ($accessCode): ?>
                    <div class="account-highlight" data-code-container data-code-value="<?= htmlspecialchars((string) $accessCode, ENT_QUOTES) ?>">
                        <p>Twój kod dostępu</p>
                        <strong class="account-highlight__code" data-code-text><?= htmlspecialchars((string) $accessCode, ENT_QUOTES) ?></strong>
                        <div class="account-code-actions">
                            <button type="button" class="account-icon-button account-icon-button--halo" data-code-action="copy">
                                <span aria-hidden="true">📋</span>
                                <span class="sr-only">Skopiuj kod</span>
                            </button>
                            <button type="button" class="account-icon-button account-icon-button--halo" data-code-action="download">
                                <span aria-hidden="true">💾</span>
                                <span class="sr-only">Pobierz kod</span>
                            </button>
                        </div>
                        <p class="account-code-feedback" data-code-feedback aria-live="polite"></p>
                        <p>Zachowaj go, aby logować się na innych urządzeniach lub udostępnić innym administratorom.</p>
                    </div>
                <?php endif; ?>
                <p class="account-description">Aby korzystać z RemoteAccesor, przypisz agentów do swojego konta lub zainstaluj nowego agenta na komputerach.</p>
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
    <script defer src="<?= htmlspecialchars(systeminfo_url('Account/auth-flow.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptVersion) ?>"></script>
</body>
</html>

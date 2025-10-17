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
$baseStylesVersion = @filemtime(__DIR__ . '/base.css') ?: time();
$landingStylesVersion = @filemtime(__DIR__ . '/landing.css') ?: time();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – dostęp do konta</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/base.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $baseStylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_url('Account/landing.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $landingStylesVersion) ?>">
</head>
<body class="account account--landing" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>">
    <div class="account-aurora" aria-hidden="true">
        <span></span>
        <span></span>
        <span></span>
    </div>
    <a class="account-back" href="<?= htmlspecialchars(systeminfo_url('index.php'), ENT_QUOTES) ?>" onclick="if (history.length > 1) { history.back(); return false; }" aria-label="Wróć">
        <svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M15.75 4.5a1 1 0 0 1 0 1.5L10.06 12l5.69 6a1 1 0 1 1-1.5 1.32l-6.38-6.73a1.5 1.5 0 0 1 0-2.1l6.38-6.73a1 1 0 0 1 1.5 0z"/></svg>
        <span>Powrót</span>
    </a>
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
                <p>Zbuduj bezpieczne środowisko pracy, zarządzaj urządzeniami w czasie rzeczywistym i reaguj błyskawicznie na potrzeby zespołu.</p>
                <div class="account-actions__buttons">
                    <a class="account-button account-button--primary" href="<?= htmlspecialchars(systeminfo_url('Account/register.php'), ENT_QUOTES) ?>">Zarejestruj się</a>
                    <a class="account-button account-button--secondary" href="<?= htmlspecialchars(systeminfo_url('Account/signin.php'), ENT_QUOTES) ?>">Zaloguj się</a>
                </div>
            </div>
        </section>
        <aside class="account-panel account-panel--details">
            <h2>Dlaczego warto?</h2>
            <ul class="account-benefits">
                <li>Spektakularne wizualizacje stanu floty i inteligentne alerty w czasie rzeczywistym.</li>
                <li>Natychmiastowe logowanie z Windows Hello, kodem dostępu i kluczami bezpieczeństwa.</li>
                <li>Zwinne zarządzanie agentami i automatyczne wdrożenia na nowych urządzeniach.</li>
            </ul>
            <p class="account-disclaimer">Zaufaj architekturze zero-trust i najnowszym metodom uwierzytelniania Windows Hello.</p>
        </aside>
    </main>
</body>
</html>

<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/lib/utils.php';
require_once __DIR__ . '/lib/computers.php';
require_once __DIR__ . '/lib/account_profile.php';
require_once __DIR__ . '/partials/account_menu.php';

$pdoError = null;
$profile = null;
$credentials = [];
$computers = [];
$hasPassword = auth_account_has_password($currentUser);
$keyCount = 0;
$totpEnabled = false;
$avatarUrl = null;
$totpLabel = null;
$totpEnabledAt = null;
$initial = $currentUser['nickname'] ?? 'U';
if (function_exists('mb_substr')) {
    $initial = mb_substr($initial, 0, 1);
} else {
    $initial = substr($initial, 0, 1);
}

try {
    $pdo = systeminfo_pdo();
    $profile = account_profile_fetch($pdo, (int) $currentUser['id']);
    $credentials = auth_fetch_webauthn_credentials($pdo, (int) $currentUser['id']);
    $keyCount = count($credentials);
    $totpEnabled = !empty($profile['totp_secret']);
    $totpLabel = $profile['totp_label'] ?: null;
    $totpEnabledAt = $profile['totp_enabled_at'] ?: null;
    $avatarUrl = account_profile_avatar_url($profile['avatar_path']);

    $allComputers = fetch_computers($pdo);
    $isAdmin = !empty($currentUser['is_admin']);
    if ($isAdmin) {
        $computers = array_values($allComputers);
    } else {
        $accessibleAgents = $currentUser['agents'] ?? [];
        $allowedSet = array_flip(array_map('strval', $accessibleAgents));
        $computers = array_values(array_filter($allComputers, static function (array $computer) use ($allowedSet): bool {
            $appId = (string) ($computer['application_id'] ?? '');
            if ($appId === '' || !isset($allowedSet[$appId])) {
                return false;
            }

            return ($computer['permissions']['is_visible'] ?? true) !== false;
        }));
    }
} catch (Throwable $exception) {
    $pdoError = $exception;
}

$now = new DateTimeImmutable('now');
$stylesVersion = @filemtime(__DIR__ . '/assets/styles.css') ?: time();
$profileScriptVersion = @filemtime(__DIR__ . '/assets/profile.js') ?: time();
$basePath = systeminfo_base_path();
$csrfToken = auth_generate_csrf();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – Mój profil</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(systeminfo_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) @filemtime(__DIR__ . '/assets/app.js') ?: time()) ?>"></script>
    <script defer src="<?= htmlspecialchars(systeminfo_asset('profile.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $profileScriptVersion) ?>"></script>
</head>
<body class="layout profile-page" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" data-has-password="<?= $hasPassword ? '1' : '0' ?>" data-key-count="<?= (int) $keyCount ?>" data-totp-enabled="<?= $totpEnabled ? '1' : '0' ?>" data-initial="<?= htmlspecialchars($initial) ?>">
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo">
            <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" loading="lazy" />
        </div>
        <div class="topbar__brand-text">
            <h1>RemoteAccesor</h1>
            <p>Zarządzaj swoim kontem i bezpieczeństwem</p>
        </div>
    </div>
    <div class="topbar__meta">
        <?php render_account_menu($currentUser, $now); ?>
    </div>
</header>
<main class="profile">
    <aside class="profile__nav" aria-label="Nawigacja ustawień">
        <nav>
            <a class="profile__nav-link" href="#overview">Mój profil</a>
            <a class="profile__nav-link" href="#security">Zabezpieczenia</a>
            <a class="profile__nav-link" href="#computers">Komputery</a>
        </nav>
    </aside>
    <div class="profile__content">
        <?php if ($pdoError): ?>
            <div class="alert alert--error">
                <strong>Brak połączenia z bazą danych.</strong>
                <span><?= htmlspecialchars($pdoError->getMessage()) ?></span>
            </div>
        <?php endif; ?>

        <section id="overview" class="profile-section">
            <header class="profile-section__header">
                <h2>Mój profil</h2>
                <p>Zarządzaj widocznymi informacjami o swoim koncie.</p>
            </header>
            <div class="profile-grid">
                <article class="profile-card profile-card--avatar">
                    <header>
                        <h3>Avatar</h3>
                        <p>Dodaj obraz, który będzie reprezentował Twoje konto.</p>
                    </header>
                    <div class="profile-avatar" data-avatar-preview>
                        <?php if ($avatarUrl): ?>
                            <img src="<?= htmlspecialchars($avatarUrl, ENT_QUOTES) ?>" alt="Avatar użytkownika" loading="lazy" />
                        <?php else: ?>
                            <span class="profile-avatar__placeholder" aria-hidden="true"><?= htmlspecialchars($initial) ?></span>
                        <?php endif; ?>
                    </div>
                    <form class="profile-form" data-avatar-form enctype="multipart/form-data" method="post">
                        <label class="profile-file">
                            <span>Wybierz nowy avatar</span>
                            <input type="file" name="avatar" accept="image/png,image/jpeg,image/gif,image/webp" required />
                        </label>
                        <div class="form-actions">
                            <button type="submit" class="btn btn--primary">Zapisz avatar</button>
                            <button type="button" class="btn btn--ghost" data-avatar-remove>Usuń avatar</button>
                        </div>
                        <p class="form-hint">Obsługiwane formaty: PNG, JPG, GIF, WebP. Maksymalnie 3 MB.</p>
                        <div class="form-feedback" data-avatar-feedback></div>
                    </form>
                </article>
                <article class="profile-card">
                    <header>
                        <h3>Dane publiczne</h3>
                        <p>Te informacje są widoczne dla administratorów i współpracowników.</p>
                    </header>
                    <form class="profile-form" data-profile-form novalidate>
                        <div class="form-grid">
                            <label>
                                <span>Nick</span>
                                <input type="text" name="nickname" maxlength="32" value="<?= htmlspecialchars($currentUser['nickname'] ?? '') ?>" autocomplete="nickname" required />
                            </label>
                            <label>
                                <span>Imię</span>
                                <input type="text" name="first_name" maxlength="80" value="<?= htmlspecialchars($profile['first_name'] ?? '') ?>" autocomplete="given-name" />
                            </label>
                            <label>
                                <span>Nazwisko</span>
                                <input type="text" name="last_name" maxlength="80" value="<?= htmlspecialchars($profile['last_name'] ?? '') ?>" autocomplete="family-name" />
                            </label>
                            <label>
                                <span>Discord</span>
                                <input type="text" name="discord" maxlength="80" value="<?= htmlspecialchars($profile['discord'] ?? '') ?>" placeholder="np. użytkownik#1234" />
                            </label>
                            <label>
                                <span>Strona WWW</span>
                                <input type="url" name="website" maxlength="255" value="<?= htmlspecialchars($profile['website'] ?? '') ?>" placeholder="https://example.com" />
                            </label>
                        </div>
                        <label class="form-full">
                            <span>Bio</span>
                            <textarea name="bio" rows="4" maxlength="2000" placeholder="Opisz siebie i swoją rolę w zespole."><?= htmlspecialchars($profile['bio'] ?? '') ?></textarea>
                        </label>
                        <div class="form-actions">
                            <button type="submit" class="btn btn--primary">Zapisz zmiany</button>
                        </div>
                        <div class="form-feedback" data-profile-feedback></div>
                    </form>
                </article>
            </div>
        </section>

        <section id="security" class="profile-section">
            <header class="profile-section__header">
                <h2>Zabezpieczenia</h2>
                <p>Zadbaj o bezpieczeństwo swojego konta i metod logowania.</p>
            </header>
            <div class="profile-grid">
                <article class="profile-card">
                    <header>
                        <h3>Adres e-mail</h3>
                        <p>Adres e-mail służy do odzyskiwania dostępu i komunikacji.</p>
                    </header>
                    <form class="profile-form" data-email-form novalidate>
                        <label class="form-full">
                            <span>Adres e-mail</span>
                            <input type="email" name="email" value="<?= htmlspecialchars($currentUser['email'] ?? '') ?>" placeholder="name@example.com" autocomplete="email" />
                        </label>
                        <label class="form-full">
                            <span>Hasło (opcjonalne)</span>
                            <input type="password" name="password" autocomplete="current-password" placeholder="Wprowadź hasło, aby potwierdzić zmianę" />
                        </label>
                        <div class="form-actions">
                            <button type="submit" class="btn btn--primary">Zapisz e-mail</button>
                            <button type="button" class="btn btn--ghost" data-email-webauthn>Użyj Windows Hello</button>
                        </div>
                        <div class="form-feedback" data-email-feedback></div>
                    </form>
                </article>
                <article class="profile-card">
                    <header>
                        <h3>Hasło</h3>
                        <p>Ustaw silne hasło, aby chronić swoje konto.</p>
                    </header>
                    <form class="profile-form" data-password-form novalidate>
                        <label class="form-full<?= $hasPassword ? '' : ' is-hidden' ?>" data-current-password-wrapper>
                            <span>Aktualne hasło<?= $hasPassword ? '' : ' (opcjonalne)' ?></span>
                            <input type="password" name="current_password" autocomplete="current-password" placeholder="Wprowadź obecne hasło" />
                        </label>
                        <label class="form-full">
                            <span>Nowe hasło</span>
                            <input type="password" name="new_password" autocomplete="new-password" minlength="8" required />
                        </label>
                        <label class="form-full">
                            <span>Powtórz nowe hasło</span>
                            <input type="password" name="confirm_password" autocomplete="new-password" minlength="8" />
                        </label>
                        <div class="form-actions">
                            <button type="submit" class="btn btn--primary">Zmień hasło</button>
                            <button type="button" class="btn btn--ghost" data-password-webauthn>Użyj Windows Hello</button>
                        </div>
                        <div class="form-feedback" data-password-feedback></div>
                    </form>
                </article>
                <article class="profile-card profile-card--keys">
                    <header>
                        <h3>Klucze bezpieczeństwa</h3>
                        <p>Dodaj dodatkowe klucze Windows Hello lub FIDO2, aby logować się bez hasła.</p>
                    </header>
                    <div class="security-keys" data-security-keys>
                        <?php if (!$credentials): ?>
                            <p class="muted">Nie dodano jeszcze żadnych kluczy bezpieczeństwa.</p>
                        <?php else: ?>
                            <ul class="security-keys__list">
                                <?php foreach ($credentials as $credential): ?>
                                    <li class="security-keys__item" data-key-id="<?= (int) $credential['id'] ?>">
                                        <div>
                                            <strong><?= htmlspecialchars($credential['name'] ?: 'Klucz bezpieczeństwa') ?></strong>
                                            <?php if (!empty($credential['created_at'])): ?>
                                                <span class="muted">dodano <?= htmlspecialchars($credential['created_at']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <button type="button" class="btn btn--ghost btn--small" data-key-remove>Usuń</button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <form class="profile-form" data-key-form>
                        <label class="form-full">
                            <span>Nazwa klucza</span>
                            <input type="text" name="key_name" maxlength="80" placeholder="Np. Laptop służbowy" />
                        </label>
                        <div class="form-actions">
                            <button type="button" class="btn btn--primary" data-key-add>Dodaj klucz Windows Hello</button>
                        </div>
                        <div class="form-feedback" data-key-feedback></div>
                    </form>
                </article>
                <article class="profile-card profile-card--totp" data-totp-card>
                    <header>
                        <h3>Weryfikacja dwuetapowa (TOTP)</h3>
                        <p>Skonfiguruj aplikację uwierzytelniającą (np. Microsoft Authenticator, Google Authenticator).</p>
                    </header>
                    <div class="totp-status" data-totp-status>
                        <?php if ($totpEnabled): ?>
                            <p><strong>2FA jest włączone.</strong><?php if ($totpEnabledAt): ?> Aktywne od <?= htmlspecialchars($totpEnabledAt) ?>.<?php endif; ?></p>
                            <?php if ($totpLabel): ?>
                                <p class="muted">Etykieta: <?= htmlspecialchars($totpLabel) ?></p>
                            <?php endif; ?>
                        <?php else: ?>
                            <p><strong>2FA jest wyłączone.</strong> Zalecamy włączenie weryfikacji dwuetapowej.</p>
                        <?php endif; ?>
                    </div>
                    <form class="profile-form" data-totp-form>
                        <label class="form-full">
                            <span>Hasło (opcjonalne)</span>
                            <input type="password" name="password" autocomplete="current-password" placeholder="Wprowadź hasło, aby potwierdzić" />
                        </label>
                        <label class="form-full">
                            <span>Etykieta w aplikacji</span>
                            <input type="text" name="label" maxlength="120" value="<?= htmlspecialchars($totpLabel ?? account_profile_prepare_label($currentUser, $profile ?? account_profile_defaults())) ?>" />
                        </label>
                        <div class="form-actions">
                            <button type="button" class="btn btn--primary" data-totp-generate>Generuj sekret</button>
                            <button type="button" class="btn btn--ghost" data-totp-webauthn>Użyj Windows Hello</button>
                            <button type="button" class="btn btn--ghost btn--danger" data-totp-disable<?php if (!$totpEnabled): ?> disabled<?php endif; ?>>Wyłącz 2FA</button>
                        </div>
                        <div class="totp-secret" data-totp-secret hidden>
                            <p>Nowy sekret:</p>
                            <code data-totp-secret-value></code>
                            <p><a data-totp-uri target="_blank" rel="noopener">Otwórz w aplikacji uwierzytelniającej</a></p>
                        </div>
                        <div class="form-feedback" data-totp-feedback></div>
                    </form>
                </article>
            </div>
        </section>

        <section id="computers" class="profile-section">
            <header class="profile-section__header">
                <h2>Komputery</h2>
                <p>Zarządzaj listą komputerów przypisanych do Twojego konta.</p>
            </header>
            <article class="profile-card" data-computers-card>
                <header>
                    <h3>Dodaj nowy komputer</h3>
                    <p>Wprowadź token wygenerowany przez aplikację agenta RemoteAccesor.</p>
                </header>
                <form class="profile-form" data-token-form>
                    <label class="form-full">
                        <span>Token komputera</span>
                        <input type="text" name="token" autocomplete="off" placeholder="Wklej token" required />
                    </label>
                    <div class="form-actions">
                        <button type="submit" class="btn btn--primary">Dodaj komputer</button>
                    </div>
                    <div class="form-feedback" data-token-feedback></div>
                </form>
            </article>
            <article class="profile-card">
                <header>
                    <h3>Twoje komputery</h3>
                    <p>Zarządzaj dostępem do przypisanych urządzeń.</p>
                </header>
                <?php if (!$computers): ?>
                    <p class="muted" data-computers-empty>Nie przypisano jeszcze żadnych komputerów do tego konta.</p>
                <?php else: ?>
                    <ul class="computer-list" data-computer-list>
                        <?php foreach ($computers as $computer): ?>
                            <?php
                            $displayName = $computer['custom_display_name'] ?? $computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer';
                            $status = $computer['status_summary']['label'] ?? 'Brak danych';
                            ?>
                            <li class="computer-list__item" data-application-id="<?= htmlspecialchars($computer['application_id']) ?>">
                                <div>
                                    <strong><?= htmlspecialchars($displayName) ?></strong>
                                    <span class="muted">ID: <?= htmlspecialchars($computer['application_id']) ?></span>
                                    <span class="status-chip status-chip--<?= htmlspecialchars($computer['status_summary']['state'] ?? 'unknown') ?>"><?= htmlspecialchars($status) ?></span>
                                </div>
                                <button type="button" class="btn btn--ghost btn--small" data-remove-computer>Usuń</button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <div class="form-feedback" data-computers-feedback></div>
            </article>
        </section>
    </div>
</main>
<footer class="profile-footer">
    <p>RemoteAccesor © <?= (new DateTimeImmutable())->format('Y') ?> TomekF1846. Wszystkie prawa zastrzeżone.</p>
</footer>
</body>
</html>

<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/lib/utils.php';
require_once __DIR__ . '/lib/computers.php';

$pdo = null;
$pdoError = null;
try {
    $pdo = systeminfo_pdo();
} catch (Throwable $exception) {
    $pdoError = $exception;
}

$accountId = (int) $currentUser['id'];
$account = $pdo ? auth_fetch_account_by_id($pdo, $accountId) : $currentUser;
$totpEntries = $pdo ? auth_fetch_totp_entries($pdo, $accountId) : [];
$webauthnCredentials = $pdo ? auth_fetch_webauthn_credentials($pdo, $accountId) : [];
$computers = [];
if ($pdo && !empty($account['agents'])) {
    foreach ($account['agents'] as $applicationId) {
        try {
            $computer = fetch_computer($pdo, (string) $applicationId);
            if ($computer) {
                $computers[] = $computer;
            }
        } catch (Throwable $e) {
            // Ignore missing agents.
        }
    }
}

$errors = [];
$successes = [];
$generatedTotp = null;
$reauthenticated = auth_has_recent_reauthentication($accountId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');

    if ($csrfToken === '' || !auth_validate_csrf($csrfToken)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    } elseif (!$pdo) {
        $errors[] = 'Brak połączenia z bazą danych. Spróbuj ponownie później.';
    } else {
        try {
            switch ($action) {
                case 'update_profile':
                    $nickname = trim((string) ($_POST['nickname'] ?? ''));
                    if ($nickname === '') {
                        throw new AuthException('Nick nie może być pusty.');
                    }

                    if ($nickname !== ($account['nickname'] ?? '')) {
                        auth_update_nickname($pdo, $accountId, $nickname);
                        $successes[] = 'Zaktualizowano nick konta.';
                    }

                    $previousProfile = $account['profile'] ?? [];
                    $updatedProfile = auth_update_account_profile($pdo, $accountId, [
                        'full_name' => $_POST['full_name'] ?? null,
                        'discord' => $_POST['discord'] ?? null,
                        'website' => $_POST['website'] ?? null,
                        'bio' => $_POST['bio'] ?? null,
                    ]);
                    if ($updatedProfile !== $previousProfile) {
                        $successes[] = 'Zapisano zmiany w profilu.';
                    }
                    $account['profile'] = $updatedProfile;
                    $account['full_name'] = $updatedProfile['full_name'];
                    $account['discord'] = $updatedProfile['discord'];
                    $account['website'] = $updatedProfile['website'];
                    $account['bio'] = $updatedProfile['bio'];
                    break;

                case 'update_avatar':
                    if (!isset($_FILES['avatar']) || ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                        throw new AuthException('Wybierz plik z avatarem.');
                    }
                    $newAvatar = auth_update_avatar($pdo, $accountId, $_FILES['avatar']);
                    $account['avatar_path'] = $newAvatar;
                    $account['avatar_url'] = auth_avatar_public_url($newAvatar);
                    $successes[] = 'Zaktualizowano avatar.';
                    break;

                case 'remove_avatar':
                    auth_remove_avatar($pdo, $accountId);
                    $account['avatar_path'] = null;
                    $account['avatar_url'] = null;
                    $successes[] = 'Usunięto avatar.';
                    break;

                case 'update_email':
                    $newEmail = trim((string) ($_POST['email'] ?? ''));
                    $password = (string) ($_POST['current_password'] ?? '');

                    if (!auth_has_recent_reauthentication($accountId)) {
                        if ($password === '') {
                            throw new AuthException('Potwierdź operację hasłem lub Windows Hello.');
                        }
                        if (!auth_verify_password($pdo, $accountId, $password)) {
                            throw new AuthException('Podane hasło jest nieprawidłowe.');
                        }
                        auth_mark_reauthentication($accountId);
                        $reauthenticated = true;
                    }

                    auth_require_recent_reauthentication($accountId);
                    $result = auth_update_email($pdo, $accountId, $newEmail !== '' ? $newEmail : null);
                    $account['email'] = $result['email'];
                    $successes[] = 'Adres e-mail został zaktualizowany.';
                    break;

                case 'update_password':
                    $newPassword = (string) ($_POST['new_password'] ?? '');
                    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
                    $currentPassword = (string) ($_POST['current_password'] ?? '');

                    if ($newPassword === '' || $confirmPassword === '') {
                        throw new AuthException('Podaj nowe hasło i jego potwierdzenie.');
                    }
                    if ($newPassword !== $confirmPassword) {
                        throw new AuthException('Nowe hasło i potwierdzenie muszą być identyczne.');
                    }

                    if (!auth_has_recent_reauthentication($accountId)) {
                        if ($currentPassword === '') {
                            throw new AuthException('Potwierdź operację hasłem lub Windows Hello.');
                        }
                        if (!auth_verify_password($pdo, $accountId, $currentPassword)) {
                            throw new AuthException('Podane hasło jest nieprawidłowe.');
                        }
                        auth_mark_reauthentication($accountId);
                        $reauthenticated = true;
                    }

                    auth_require_recent_reauthentication($accountId);
                    auth_update_password($pdo, $accountId, $newPassword);
                    $successes[] = 'Hasło konta zostało zmienione.';
                    break;

                case 'generate_totp':
                    $password = (string) ($_POST['totp_password'] ?? '');
                    if (!auth_has_recent_reauthentication($accountId)) {
                        if ($password === '') {
                            throw new AuthException('Podaj hasło lub użyj Windows Hello, aby utworzyć klucz 2FA.');
                        }
                        if (!auth_verify_password($pdo, $accountId, $password)) {
                            throw new AuthException('Podane hasło jest nieprawidłowe.');
                        }
                        auth_mark_reauthentication($accountId);
                        $reauthenticated = true;
                    }

                    auth_require_recent_reauthentication($accountId);
                    $label = trim((string) ($_POST['totp_label'] ?? '')); 
                    if ($label === '') {
                        $label = 'RemoteAccesor';
                    }
                    $secret = auth_generate_totp_secret();
                    $generated = auth_store_totp_secret($pdo, $accountId, $secret, $label);
                    $generatedTotp = [
                        'secret' => $secret,
                        'label' => $label,
                        'uri' => auth_totp_build_uri($secret, $account['email'] ?: $account['nickname'], 'RemoteAccesor'),
                        'current_code' => auth_totp_generate_code($secret),
                        'next_code' => auth_totp_generate_code($secret, time() + 30),
                    ];
                    $successes[] = 'Wygenerowano nowy klucz weryfikacji dwuetapowej.';
                    break;

                case 'revoke_totp':
                    $totpId = (int) ($_POST['totp_id'] ?? 0);
                    if ($totpId <= 0) {
                        throw new AuthException('Niepoprawny identyfikator klucza 2FA.');
                    }
                    $password = (string) ($_POST['totp_password'] ?? '');
                    if (!auth_has_recent_reauthentication($accountId)) {
                        if ($password === '') {
                            throw new AuthException('Podaj hasło lub użyj Windows Hello, aby wyłączyć 2FA.');
                        }
                        if (!auth_verify_password($pdo, $accountId, $password)) {
                            throw new AuthException('Podane hasło jest nieprawidłowe.');
                        }
                        auth_mark_reauthentication($accountId);
                        $reauthenticated = true;
                    }
                    auth_require_recent_reauthentication($accountId);
                    auth_revoke_totp($pdo, $accountId, $totpId);
                    $successes[] = 'Klucz 2FA został unieważniony.';
                    break;

                case 'remove_agent':
                    $applicationId = trim((string) ($_POST['application_id'] ?? ''));
                    if ($applicationId === '') {
                        throw new AuthException('Niepoprawny identyfikator komputera.');
                    }
                    $removed = auth_remove_agent_access($pdo, $accountId, $applicationId);
                    if ($removed) {
                        $successes[] = 'Komputer został usunięty z konta.';
                    } else {
                        $errors[] = 'Nie znaleziono wskazanego komputera na koncie.';
                    }
                    break;

                case 'add_agent':
                    $token = trim((string) ($_POST['agent_token'] ?? ''));
                    if ($token === '') {
                        throw new AuthException('Podaj token komputera.');
                    }
                    $result = auth_grant_agent_access($pdo, $accountId, $token);
                    if (!empty($result['granted'])) {
                        auth_log_account_change(
                            $pdo,
                            $accountId,
                            'computer_linked',
                            [],
                            ['application_id' => $result['agent']['application_id'] ?? null]
                        );
                        $successes[] = 'Dodano komputer do konta.';
                    } else {
                        $errors[] = 'Ten komputer jest już powiązany z Twoim kontem.';
                    }
                    break;

                default:
                    $errors[] = 'Nieobsługiwana akcja formularza.';
            }
        } catch (AuthException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable $exception) {
            $errors[] = 'Wystąpił nieoczekiwany błąd: ' . $exception->getMessage();
        }
    }

    if ($pdo) {
        $account = auth_fetch_account_by_id($pdo, $accountId);
        $totpEntries = auth_fetch_totp_entries($pdo, $accountId);
        $webauthnCredentials = auth_fetch_webauthn_credentials($pdo, $accountId);
        $computers = [];
        if (!empty($account['agents'])) {
            foreach ($account['agents'] as $applicationId) {
                try {
                    $computer = fetch_computer($pdo, (string) $applicationId);
                    if ($computer) {
                        $computers[] = $computer;
                    }
                } catch (Throwable $e) {
                    // ignore
                }
            }
        }
    }

    $currentUser = $account;
    $reauthenticated = auth_has_recent_reauthentication($accountId);
}

$activeTotpEntries = array_filter($totpEntries, static function (array $entry): bool {
    return empty($entry['revoked_at']);
});
$totpPreviews = [];
foreach ($activeTotpEntries as $entry) {
    $totpPreviews[] = [
        'id' => $entry['id'],
        'label' => $entry['label'] ?? null,
        'secret' => $entry['secret'],
        'uri' => auth_totp_build_uri($entry['secret'], $account['email'] ?: $account['nickname'], 'RemoteAccesor'),
        'current_code' => auth_totp_generate_code($entry['secret']),
        'next_code' => auth_totp_generate_code($entry['secret'], time() + 30),
        'created_at' => $entry['created_at'] ?? null,
    ];
}

$now = new DateTimeImmutable('now');
$stylesVersion = @filemtime(__DIR__ . '/assets/styles.css') ?: time();
$appScriptVersion = @filemtime(__DIR__ . '/assets/app.js') ?: time();
$profileScriptVersion = @filemtime(__DIR__ . '/assets/profile.js') ?: time();
$basePath = systeminfo_base_path();
$csrfToken = auth_generate_csrf();
$hasPassword = (bool) ($account['has_password'] ?? false);
$hasSecurityKeys = count($webauthnCredentials) > 0;
$hasTotp = count($activeTotpEntries) > 0;
$avatarUrl = $account['avatar_url'] ?? null;
$nickname = $account['nickname'] ?? 'Użytkownik';
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>RemoteAccesor – mój profil</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(systeminfo_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(systeminfo_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $appScriptVersion) ?>"></script>
    <script defer src="<?= htmlspecialchars(systeminfo_asset('profile.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $profileScriptVersion) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"></script>
</head>
<body class="layout layout--profile" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" data-reauthenticated="<?= $reauthenticated ? 'true' : 'false' ?>" data-reauth-start="<?= htmlspecialchars(systeminfo_url('API/account/reauth_start.php'), ENT_QUOTES) ?>" data-reauth-finish="<?= htmlspecialchars(systeminfo_url('API/account/reauth_finish.php'), ENT_QUOTES) ?>" data-security-start="<?= htmlspecialchars(systeminfo_url('API/account/start_security_key.php'), ENT_QUOTES) ?>" data-security-finish="<?= htmlspecialchars(systeminfo_url('API/account/finish_security_key.php'), ENT_QUOTES) ?>" data-security-remove="<?= htmlspecialchars(systeminfo_url('API/account/remove_security_key.php'), ENT_QUOTES) ?>">
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo">
            <img src="<?= htmlspecialchars(systeminfo_asset('img/logo.png'), ENT_QUOTES) ?>" alt="Logo RemoteAccesor" />
        </div>
        <div>
            <h1>RemoteAccesor</h1>
            <p class="topbar__alias">Nick: <?= htmlspecialchars($nickname) ?></p>
        </div>
    </div>
    <div class="topbar__meta">
        <span>Godzina i Data: <strong data-live-clock><?= $now->format('d.m.Y H:i:s') ?></strong></span>
        <div class="topbar__account" data-account>
            <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
                <?php if ($avatarUrl): ?>
                    <span class="topbar__avatar"><img src="<?= htmlspecialchars($avatarUrl, ENT_QUOTES) ?>" alt="Avatar użytkownika" /></span>
                <?php endif; ?>
                <span><?= htmlspecialchars($nickname) ?></span>
                <?php if (!empty($account['is_admin'])): ?>
                    <span class="badge badge--admin">Administrator</span>
                <?php endif; ?>
                <span class="topbar__caret" aria-hidden="true"></span>
            </button>
            <div class="topbar__dropdown" data-account-menu>
                <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('profile.php'), ENT_QUOTES) ?>">Mój profil</a>
                <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('profile.php#security'), ENT_QUOTES) ?>">Zabezpieczenia</a>
                <button type="button" class="topbar__dropdown-item" data-token-modal-open>Dodawanie komputera</button>
                <?php if (!empty($account['is_admin'])): ?>
                    <a class="topbar__dropdown-item" href="<?= htmlspecialchars(systeminfo_url('Admin/index.php'), ENT_QUOTES) ?>">Panel admina</a>
                <?php endif; ?>
                <a class="topbar__dropdown-item topbar__dropdown-item--danger" href="<?= htmlspecialchars(systeminfo_url('logout.php'), ENT_QUOTES) ?>">Wyloguj się</a>
            </div>
        </div>
    </div>
</header>
<main class="profile" id="profile" data-account-id="<?= $accountId ?>">
    <?php if ($pdoError): ?>
        <div class="profile-alert profile-alert--error">
            <strong>Brak połączenia z bazą danych.</strong>
            <p><?= htmlspecialchars($pdoError->getMessage()) ?></p>
        </div>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="profile-alert profile-alert--error" role="alert">
            <ul>
                <?php foreach ($errors as $message): ?>
                    <li><?= htmlspecialchars($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php if ($successes): ?>
        <div class="profile-alert profile-alert--success" role="status">
            <ul>
                <?php foreach ($successes as $message): ?>
                    <li><?= htmlspecialchars($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <section class="profile__grid">
        <article class="profile-card">
            <header class="profile-card__header">
                <h2>Dane konta</h2>
                <p>Zarządzaj danymi widocznymi dla administratorów.</p>
            </header>
            <form class="profile-form" method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                <input type="hidden" name="action" value="update_profile" />
                <div class="profile-form__group">
                    <label for="nickname">Nick</label>
                    <input type="text" id="nickname" name="nickname" maxlength="32" value="<?= htmlspecialchars($account['nickname'] ?? '') ?>" required />
                </div>
                <div class="profile-form__row">
                    <div class="profile-form__group">
                        <label for="full_name">Imię i nazwisko</label>
                        <input type="text" id="full_name" name="full_name" maxlength="120" value="<?= htmlspecialchars($account['full_name'] ?? '') ?>" />
                    </div>
                    <div class="profile-form__group">
                        <label for="discord">Discord</label>
                        <input type="text" id="discord" name="discord" maxlength="64" placeholder="np. RemoteAccesor#0001" value="<?= htmlspecialchars($account['discord'] ?? '') ?>" />
                    </div>
                </div>
                <div class="profile-form__group">
                    <label for="website">Strona internetowa</label>
                    <input type="url" id="website" name="website" maxlength="255" placeholder="https://example.com" value="<?= htmlspecialchars($account['website'] ?? '') ?>" />
                </div>
                <div class="profile-form__group">
                    <label for="bio">BIO</label>
                    <textarea id="bio" name="bio" rows="4" maxlength="1000" placeholder="Opisz siebie lub swój zespół."><?= htmlspecialchars($account['bio'] ?? '') ?></textarea>
                </div>
                <div class="profile-form__actions">
                    <button type="submit" class="btn btn--primary">Zapisz zmiany</button>
                </div>
            </form>
        </article>

        <article class="profile-card">
            <header class="profile-card__header">
                <h2>Avatar</h2>
                <p>Personalizuj swój profil widoczny dla innych.</p>
            </header>
            <div class="profile-avatar">
                <div class="profile-avatar__preview">
                    <?php if ($avatarUrl): ?>
                        <img src="<?= htmlspecialchars($avatarUrl, ENT_QUOTES) ?>" alt="Aktualny avatar" />
                    <?php else: ?>
                        <span class="profile-avatar__placeholder" aria-hidden="true"><?= htmlspecialchars(mb_substr($nickname, 0, 1)) ?></span>
                    <?php endif; ?>
                </div>
                <form class="profile-form" method="post" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <input type="hidden" name="action" value="update_avatar" />
                    <div class="profile-form__group">
                        <label for="avatar">Nowy avatar (PNG, JPG, WEBP, do 5 MB)</label>
                        <input type="file" id="avatar" name="avatar" accept="image/png,image/jpeg,image/webp" />
                    </div>
                    <div class="profile-form__actions">
                        <button type="submit" class="btn btn--primary">Zmień avatar</button>
                        <?php if ($avatarUrl): ?>
                            <button type="submit" class="btn btn--ghost" name="action" value="remove_avatar">Usuń avatar</button>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </article>

        <article class="profile-card">
            <header class="profile-card__header">
                <h2>Dane kontaktowe</h2>
                <p>Zmieniaj adres e-mail powiązany z kontem.</p>
            </header>
            <form class="profile-form" method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                <input type="hidden" name="action" value="update_email" />
                <div class="profile-form__group">
                    <label for="email">Adres e-mail</label>
                    <input type="email" id="email" name="email" value="<?= htmlspecialchars($account['email'] ?? '') ?>" placeholder="twoj.mail@example.com" />
                </div>
                <div class="profile-form__group">
                    <label for="current_password_email">Hasło (jeśli nie korzystasz z Windows Hello)</label>
                    <input type="password" id="current_password_email" name="current_password" autocomplete="current-password" />
                </div>
                <div class="profile-form__hint">Do potwierdzenia możesz użyć przycisku Windows Hello poniżej.</div>
                <div class="profile-form__actions">
                    <button type="submit" class="btn btn--primary">Zmień e-mail</button>
                    <button type="button" class="btn btn--ghost" data-action="webauthn-reauth">Windows Hello</button>
                </div>
            </form>
        </article>

        <article class="profile-card" id="security">
            <header class="profile-card__header">
                <h2>Zabezpieczenia konta</h2>
                <p>Zarządzaj hasłem, kluczami bezpieczeństwa i 2FA.</p>
            </header>
            <section class="profile-section">
                <h3>Zmiana hasła</h3>
                <form class="profile-form" method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <input type="hidden" name="action" value="update_password" />
                    <div class="profile-form__row">
                        <div class="profile-form__group">
                            <label for="new_password">Nowe hasło</label>
                            <input type="password" id="new_password" name="new_password" autocomplete="new-password" required />
                        </div>
                        <div class="profile-form__group">
                            <label for="confirm_password">Powtórz nowe hasło</label>
                            <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required />
                        </div>
                    </div>
                    <div class="profile-form__group">
                        <label for="current_password_security">Bieżące hasło (jeśli nie korzystasz z Windows Hello)</label>
                        <input type="password" id="current_password_security" name="current_password" autocomplete="current-password" />
                    </div>
                    <div class="profile-form__actions">
                        <button type="submit" class="btn btn--primary">Zmień hasło</button>
                        <button type="button" class="btn btn--ghost" data-action="webauthn-reauth">Windows Hello</button>
                    </div>
                </form>
            </section>

            <section class="profile-section">
                <h3>Klucze bezpieczeństwa Windows Hello</h3>
                <p>Dodaj dodatkowe klucze i zarządzaj istniejącymi.</p>
                <div class="profile-security-keys" data-security-keys>
                    <?php if ($webauthnCredentials): ?>
                        <ul class="profile-list">
                            <?php foreach ($webauthnCredentials as $credential): ?>
                                <li class="profile-list__item" data-key-id="<?= (int) $credential['id'] ?>">
                                    <span class="profile-list__name"><?= htmlspecialchars($credential['name'] ?? 'Windows Hello') ?></span>
                                    <span class="profile-list__meta">ID: <?= htmlspecialchars(substr(base64_encode((string) $credential['credential_id']), 0, 16)) ?>...</span>
                                    <button type="button" class="btn btn--ghost btn--small" data-remove-security-key="<?= (int) $credential['id'] ?>">Usuń</button>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="profile-empty">Nie dodano jeszcze żadnych kluczy bezpieczeństwa.</p>
                    <?php endif; ?>
                </div>
                <div class="profile-form__actions">
                    <button type="button" class="btn btn--primary" data-add-security-key>Dodaj klucz Windows Hello</button>
                </div>
                <p class="profile-hint">Nie możesz usunąć ostatniego klucza, jeśli nie masz ustawionego hasła.</p>
            </section>

            <section class="profile-section">
                <h3>Weryfikacja dwuetapowa (TOTP)</h3>
                <?php if ($generatedTotp): ?>
                    <div class="profile-highlight" role="status">
                        <h4>Nowy klucz 2FA</h4>
                        <p>Secret: <code><?= htmlspecialchars($generatedTotp['secret']) ?></code></p>
                        <p>Obecny kod: <strong><?= htmlspecialchars((string) $generatedTotp['current_code']) ?></strong></p>
                        <p>Następny kod: <strong><?= htmlspecialchars((string) $generatedTotp['next_code']) ?></strong></p>
                        <p><a href="<?= htmlspecialchars($generatedTotp['uri']) ?>">Otwórz w aplikacji uwierzytelniającej</a></p>
                    </div>
                <?php endif; ?>
                <?php if ($totpPreviews): ?>
                    <ul class="profile-list profile-list--stacked">
                        <?php foreach ($totpPreviews as $entry): ?>
                            <li class="profile-list__item">
                                <div>
                                    <span class="profile-list__name"><?= htmlspecialchars($entry['label'] ?? 'RemoteAccesor') ?></span>
                                    <span class="profile-list__meta">Secret: <?= htmlspecialchars($entry['secret']) ?></span>
                                    <span class="profile-list__meta">Aktualny kod: <?= htmlspecialchars((string) $entry['current_code']) ?> | Następny: <?= htmlspecialchars((string) $entry['next_code']) ?></span>
                                </div>
                                <form method="post" class="profile-inline-form">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                                    <input type="hidden" name="action" value="revoke_totp" />
                                    <input type="hidden" name="totp_id" value="<?= (int) $entry['id'] ?>" />
                                    <input type="password" name="totp_password" placeholder="Hasło" autocomplete="current-password" />
                                    <button type="submit" class="btn btn--ghost btn--small">Unieważnij</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="profile-empty">Nie skonfigurowano jeszcze weryfikacji dwuetapowej.</p>
                <?php endif; ?>
                <form class="profile-form profile-form--inline" method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                    <input type="hidden" name="action" value="generate_totp" />
                    <div class="profile-form__group">
                        <label for="totp_label">Etykieta klucza</label>
                        <input type="text" id="totp_label" name="totp_label" maxlength="120" placeholder="RemoteAccesor" />
                    </div>
                    <div class="profile-form__group">
                        <label for="totp_password">Hasło (jeśli nie używasz Windows Hello)</label>
                        <input type="password" id="totp_password" name="totp_password" autocomplete="current-password" />
                    </div>
                    <div class="profile-form__actions">
                        <button type="submit" class="btn btn--primary">Wygeneruj klucz 2FA</button>
                        <button type="button" class="btn btn--ghost" data-action="webauthn-reauth">Windows Hello</button>
                    </div>
                </form>
            </section>
        </article>
    </section>

    <section class="profile-section profile-section--wide">
        <header class="profile-section__header">
            <h2>Twoje komputery</h2>
            <p>Zarządzaj listą komputerów przypisanych do konta.</p>
        </header>
        <?php if ($computers): ?>
            <div class="profile-computers">
                <?php foreach ($computers as $computer): ?>
                    <?php
                        $applicationId = $computer['application_id'] ?? '';
                        $displayName = $computer['custom_display_name'] ?? ($computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer');
                        $state = $computer['status_summary']['state'] ?? 'unknown';
                        $stateLabel = $computer['status_summary']['label'] ?? 'Brak danych';
                    ?>
                    <article class="profile-computer profile-computer--<?= htmlspecialchars($state) ?>">
                        <div class="profile-computer__info">
                            <h3><?= htmlspecialchars($displayName) ?></h3>
                            <p>ID: <?= htmlspecialchars($applicationId) ?></p>
                            <span class="profile-computer__status">Status: <?= htmlspecialchars($stateLabel) ?></span>
                        </div>
                        <div class="profile-computer__actions">
                            <a class="btn btn--ghost btn--small" href="<?= htmlspecialchars(systeminfo_url('computer.php') . '?application_id=' . urlencode((string) $applicationId)) ?>">Otwórz</a>
                            <form method="post" class="profile-inline-form">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
                                <input type="hidden" name="action" value="remove_agent" />
                                <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>" />
                                <button type="submit" class="btn btn--ghost btn--small">Usuń</button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="profile-empty">Nie masz jeszcze przypisanych komputerów.</p>
        <?php endif; ?>
        <form class="profile-form profile-form--inline" method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" />
            <input type="hidden" name="action" value="add_agent" />
            <div class="profile-form__group">
                <label for="agent_token">Dodaj komputer przy pomocy tokenu</label>
                <input type="text" id="agent_token" name="agent_token" placeholder="Wklej token komputera" />
            </div>
            <div class="profile-form__actions">
                <button type="submit" class="btn btn--primary">Dodaj komputer</button>
                <button type="button" class="btn btn--ghost" data-token-modal-open>Pokaż instrukcję</button>
            </div>
        </form>
    </section>
</main>

<div class="modal" data-token-modal hidden>
    <div class="modal__overlay" data-token-modal-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="token-modal-title">
        <button type="button" class="modal__close" aria-label="Zamknij" data-token-modal-close></button>
        <div class="modal__content">
            <h2 id="token-modal-title">Rejestracja komputera</h2>
            <p>Wprowadź token z aplikacji agenta, aby połączyć komputer z kontem.</p>
            <form class="modal__form" data-token-form>
                <label for="modal-token">Token komputera</label>
                <input type="text" id="modal-token" name="token" autocomplete="off" />
                <div class="modal__actions">
                    <button type="button" class="btn btn--ghost" data-token-modal-close>Anuluj</button>
                    <button type="submit" class="btn btn--primary">Dodaj komputer</button>
                </div>
                <p class="modal__hint">Token znajdziesz w aplikacji RemoteAccesor Agent.</p>
            </form>
        </div>
    </div>
</div>

<footer class="layout__footer">
    <small>&copy; <?= date('Y') ?> RemoteAccesor. Wszelkie prawa zastrzeżone.</small>
</footer>
</body>
</html>

<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/account_profile.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/utils.php';

$pdo = remoteaccesor_pdo();
auth_ensure_user_id_column($pdo);
account_profile_ensure_schema($pdo);

$requestedId = isset($_GET['userid']) ? trim((string) $_GET['userid']) : '';
if ($requestedId === '') {
    remoteaccesor_render_error(
        'Nie znaleziono użytkownika',
        'Nie wskazano użytkownika do wyświetlenia.',
        404,
        null,
        null,
        null,
        remoteaccesor_url('index.php')
    );
}

$account = null;
try {
    $lookup = $pdo->prepare('SELECT id FROM accounts WHERE user_id = :user_id LIMIT 1');
    $lookup->execute([':user_id' => $requestedId]);
    $foundId = $lookup->fetchColumn();
    if ($foundId) {
        $account = account_profile_fetch_account($pdo, (int) $foundId);
    }
} catch (Throwable $exception) {
    remoteaccesor_render_error(
        'Błąd profilu',
        'Nie udało się pobrać danych profilu użytkownika.',
        500,
        $exception,
        null,
        null,
        remoteaccesor_url('index.php')
    );
}

if (!$account && ctype_digit($requestedId)) {
    $account = account_profile_fetch_account($pdo, (int) $requestedId);
}

if (!$account) {
    remoteaccesor_render_error(
        'Nie znaleziono użytkownika',
        'Profil użytkownika nie istnieje lub został usunięty.',
        404,
        null,
        null,
        null,
        remoteaccesor_url('index.php')
    );
}

$isAdmin = !empty($currentUser['is_admin']);
$profileUserIdentifier = trim((string) ($currentUser['user_id'] ?? ''));
if ($profileUserIdentifier === '' && isset($currentUser['id'])) {
    $profileUserIdentifier = (string) $currentUser['id'];
}
$profileUserUrl = $profileUserIdentifier !== ''
    ? remoteaccesor_url('Profil/user.php') . '?userid=' . rawurlencode($profileUserIdentifier)
    : null;
$isOwnProfile = ((int) $account['id']) === ((int) ($currentUser['id'] ?? 0));
$now = new DateTimeImmutable('now');
$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$profileStylesVersion = @filemtime(__DIR__ . '/../assets/user-profile.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$basePath = remoteaccesor_base_path();
$csrfToken = auth_generate_csrf();

$displayName = trim((string) ($account['nickname'] ?? ''));
if ($displayName === '') {
    $displayName = $account['user_id'] ?? ('Użytkownik #' . $account['id']);
}
$avatarUrl = account_profile_avatar_url($account);
$bannerUrl = account_profile_banner_url($account);
$bannerStyle = '';
if ($bannerUrl) {
    $encodedBannerUrl = json_encode($bannerUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);
    if (is_string($encodedBannerUrl)) {
        $bannerStyle = '--profile-banner-image: url(' . $encodedBannerUrl . ');';
    } else {
        $bannerUrl = null;
    }
}
$avatarInitialSource = $displayName !== '' ? $displayName : ($account['user_id'] ?? 'U');
if (function_exists('mb_substr')) {
    $avatarInitial = mb_strtoupper(mb_substr($avatarInitialSource, 0, 1));
} else {
    $avatarInitial = strtoupper(substr($avatarInitialSource, 0, 1));
}

$bioRaw = (string) ($account['bio'] ?? '');
$bio = trim($bioRaw);
$bioHtml = $bio !== ''
    ? nl2br(htmlspecialchars($bio, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false)
    : null;

$discordHandle = trim((string) ($account['discord_handle'] ?? ''));
$websiteUrl = trim((string) ($account['website_url'] ?? ''));
$websiteLabel = $websiteUrl;
if ($websiteUrl !== '') {
    $parsedHost = parse_url($websiteUrl, PHP_URL_HOST);
    if (is_string($parsedHost) && $parsedHost !== '') {
        $websiteLabel = $parsedHost;
    }
}

$joinedAtRaw = $account['created_at'] ?? null;
$joinedAtFormatted = null;
$joinedAtIso = null;
if (is_string($joinedAtRaw) && $joinedAtRaw !== '') {
    try {
        $joinedAt = new DateTimeImmutable($joinedAtRaw, new DateTimeZone('UTC'));
        $joinedAtIso = $joinedAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
        $joinedAtFormatted = $joinedAt->setTimezone(new DateTimeZone(date_default_timezone_get() ?: 'UTC'))
            ->format('d.m.Y H:i');
    } catch (Throwable $exception) {
        $joinedAtFormatted = null;
        $joinedAtIso = null;
    }
}

$updatedAtRaw = $account['updated_at'] ?? null;
$updatedAtFormatted = null;
$updatedAtIso = null;
if (is_string($updatedAtRaw) && $updatedAtRaw !== '') {
    try {
        $updatedAt = new DateTimeImmutable($updatedAtRaw, new DateTimeZone('UTC'));
        $updatedAtIso = $updatedAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
        $updatedAtFormatted = $updatedAt->setTimezone(new DateTimeZone(date_default_timezone_get() ?: 'UTC'))
            ->format('d.m.Y H:i');
    } catch (Throwable $exception) {
        $updatedAtFormatted = null;
        $updatedAtIso = null;
    }
}

$userIdDisplay = (string) ($account['user_id'] ?? $account['id']);
$profileUrl = remoteaccesor_url('profile.php');
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="author" content="tomekf1846" />
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>RemoteAccesor – profil <?= htmlspecialchars($displayName, ENT_QUOTES) ?></title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('styles.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('user-profile.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $profileStylesVersion) ?>">
    <script defer src="<?= htmlspecialchars(remoteaccesor_asset('app.js'), ENT_QUOTES) ?>?v=<?= urlencode((string) $scriptsVersion) ?>"></script>
</head>
<body class="layout layout--user-profile" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
<?php remoteaccesor_render_block_notice(); ?>
<header class="topbar">
    <div class="topbar__brand">
        <a href="<?= htmlspecialchars(remoteaccesor_url('index.php'), ENT_QUOTES) ?>" class="topbar__brand-link">
            <div class="topbar__logo topbar__logo--image">
                <img src="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>" alt="RemoteAccesor" loading="lazy" />
            </div>
            <div>
                <h1>RemoteAccesor</h1>
                <p>Centrum dowodzenia flotą komputerów</p>
            </div>
        </a>
    </div>
    <div class="topbar__meta topbar__meta--center">
        <span>Godzina i Data: <strong data-live-clock><?= $now->format('d.m.Y H:i:s') ?></strong></span>
    </div>
    <div class="topbar__actions">
        <div class="topbar__account" data-account>
            <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
                <span><?= htmlspecialchars($currentUser['nickname'] ?? 'Użytkownik') ?></span>
                <?php if ($isAdmin): ?>
                    <span class="badge badge--admin">Administrator</span>
                <?php endif; ?>
                <span class="topbar__caret" aria-hidden="true"></span>
            </button>
            <div class="topbar__dropdown" data-account-menu>
                <?php if ($isAdmin): ?>
                    <a href="<?= htmlspecialchars(remoteaccesor_url('Admin/index.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Panel Admina</a>
                <?php endif; ?>
                <?php if ($profileUserUrl !== null): ?>
                    <a href="<?= htmlspecialchars($profileUserUrl, ENT_QUOTES) ?>" class="topbar__dropdown-item">Mój Profil</a>
                <?php endif; ?>
                <a href="<?= htmlspecialchars(remoteaccesor_url('profile.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zarządzanie Profilem</a>
                <a href="<?= htmlspecialchars(remoteaccesor_url('profile.php#security'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zabezpieczenia</a>
                <?php if ($isAdmin): ?>
                    <a href="<?= htmlspecialchars(remoteaccesor_url('profile.php#computers'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Dodawanie Komputera</a>
                <?php else: ?>
                    <button type="button" class="topbar__dropdown-item" data-token-modal-open>Dodawanie Komputera</button>
                <?php endif; ?>
                <a href="<?= htmlspecialchars(remoteaccesor_url('logout.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Wyloguj się</a>
            </div>
        </div>
    </div>
</header>
<main class="profile-page">
    <section
        class="profile-banner"
        aria-labelledby="profile-heading"
        data-has-banner="<?= $bannerUrl ? '1' : '0' ?>"
        <?= $bannerStyle !== '' ? 'style="' . htmlspecialchars($bannerStyle, ENT_QUOTES) . '"' : '' ?>
    >
        <div class="profile-banner__content">
            <div class="profile-avatar" aria-hidden="true">
                <?php if ($avatarUrl): ?>
                    <img src="<?= htmlspecialchars($avatarUrl, ENT_QUOTES) ?>" alt="Avatar użytkownika" loading="lazy">
                <?php else: ?>
                    <span><?= htmlspecialchars($avatarInitial, ENT_QUOTES) ?></span>
                <?php endif; ?>
            </div>
            <div class="profile-banner__meta">
                <div class="profile-banner__name">
                    <h2 id="profile-heading"><?= htmlspecialchars($displayName, ENT_QUOTES) ?></h2>
                    <?php if ($isOwnProfile): ?>
                        <a class="profile-banner__edit" href="<?= htmlspecialchars($profileUrl, ENT_QUOTES) ?>" title="Edytuj mój profil" aria-label="Edytuj mój profil">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.71 7.04a1 1 0 0 0 0-1.41l-2.34-2.34a1 1 0 0 0-1.41 0L4 16.25V20h3.75Z" fill="currentColor"/><path d="M5 22h14a1 1 0 0 0 0-2H5a1 1 0 0 0 0 2Z" fill="currentColor"/></svg>
                        </a>
                    <?php endif; ?>
                </div>
                <p class="profile-banner__id">ID użytkownika: <strong><?= htmlspecialchars($userIdDisplay, ENT_QUOTES) ?></strong></p>
                <div class="profile-banner__bio">
                    <?php if ($bioHtml): ?>
                        <?= $bioHtml ?>
                    <?php else: ?>
                        <span class="profile-banner__bio-empty">Użytkownik nie dodał jeszcze opisu BIO.</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <section class="profile-panels">
        <article class="profile-card">
            <h3>Informacje o użytkowniku</h3>
            <dl class="profile-card__list">
                <div class="profile-card__row">
                    <dt>Nick</dt>
                    <dd><?= htmlspecialchars($displayName, ENT_QUOTES) ?></dd>
                </div>
                <div class="profile-card__row">
                    <dt>Discord</dt>
                    <dd>
                        <?php if ($discordHandle !== ''): ?>
                            <span><?= htmlspecialchars($discordHandle, ENT_QUOTES) ?></span>
                        <?php else: ?>
                            <span class="profile-card__muted">Nie podano</span>
                        <?php endif; ?>
                    </dd>
                </div>
                <div class="profile-card__row">
                    <dt>Strona WWW</dt>
                    <dd>
                        <?php if ($websiteUrl !== ''): ?>
                            <a href="<?= htmlspecialchars($websiteUrl, ENT_QUOTES) ?>" target="_blank" rel="noopener noreferrer">
                                <?= htmlspecialchars($websiteLabel, ENT_QUOTES) ?>
                            </a>
                        <?php else: ?>
                            <span class="profile-card__muted">Nie podano</span>
                        <?php endif; ?>
                    </dd>
                </div>
            </dl>
        </article>
        <article class="profile-card">
            <h3>Aktywność konta</h3>
            <dl class="profile-card__list">
                <div class="profile-card__row">
                    <dt>Dołączył</dt>
                    <dd>
                        <?php if ($joinedAtFormatted): ?>
                            <time datetime="<?= htmlspecialchars((string) $joinedAtIso, ENT_QUOTES) ?>" data-relative="<?= htmlspecialchars((string) $joinedAtIso, ENT_QUOTES) ?>" data-relative-suffix=" temu">
                                <?= htmlspecialchars($joinedAtFormatted, ENT_QUOTES) ?>
                            </time>
                        <?php else: ?>
                            <span class="profile-card__muted">Brak danych</span>
                        <?php endif; ?>
                    </dd>
                </div>
                <div class="profile-card__row">
                    <dt>Ostatnia aktualizacja</dt>
                    <dd>
                        <?php if ($updatedAtFormatted): ?>
                            <time datetime="<?= htmlspecialchars((string) $updatedAtIso, ENT_QUOTES) ?>" data-relative="<?= htmlspecialchars((string) $updatedAtIso, ENT_QUOTES) ?>" data-relative-suffix=" temu">
                                <?= htmlspecialchars($updatedAtFormatted, ENT_QUOTES) ?>
                            </time>
                        <?php else: ?>
                            <span class="profile-card__muted">Brak danych</span>
                        <?php endif; ?>
                    </dd>
                </div>
            </dl>
        </article>
    </section>
</main>
</body>
</html>

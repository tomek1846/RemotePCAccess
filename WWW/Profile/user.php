<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../lib/account_profile.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/utils.php';
require_once __DIR__ . '/../lib/roles.php';

$pdo = remoteaccesor_pdo();
auth_ensure_user_id_column($pdo);
account_profile_ensure_schema($pdo);

$requestedIdParamProvided = array_key_exists('userid', $_GET);
$requestedId = $requestedIdParamProvided ? trim((string) $_GET['userid']) : '';

if ($requestedIdParamProvided) {
    if ($requestedId === '' || !ctype_digit($requestedId)) {
        remoteaccesor_render_error(
            'Nieprawidłowe żądanie',
            'Podano nieprawidłowy identyfikator użytkownika.',
            400,
            null,
            null,
            null,
            remoteaccesor_url('index.php')
        );
    }
} else {
    $requestedId = trim((string) ($currentUser['user_id'] ?? ''));
    if ($requestedId === '') {
        $requestedId = isset($currentUser['id']) ? (string) $currentUser['id'] : '';
    }

    if ($requestedId === '') {
        remoteaccesor_render_error(
            'Nie znaleziono użytkownika',
            'Nie udało się ustalić profilu bieżącego użytkownika.',
            404,
            null,
            null,
            null,
            remoteaccesor_url('index.php')
        );
    }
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
    ? remoteaccesor_url('Profile/user.php') . '?userid=' . rawurlencode($profileUserIdentifier)
    : null;
$isOwnProfile = ((int) $account['id']) === ((int) ($currentUser['id'] ?? 0));
$now = new DateTimeImmutable('now');
$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$profileStylesVersion = @filemtime(__DIR__ . '/../assets/user-profile.css') ?: time();
$scriptsVersion = @filemtime(__DIR__ . '/../assets/app.js') ?: time();
$basePath = remoteaccesor_base_path();
$csrfToken = auth_generate_csrf();
$isPanelApp = panel_client_is_app();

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

$profileRoles = [];
foreach (($account['roles'] ?? []) as $role) {
    if (empty($role['display_in_profile'])) {
        continue;
    }
    $tokens = $role['badge_tokens'] ?? roles_badge_tokens($role['badge_config'] ?? roles_default_badge_config());
    $profileRoles[] = [
        'display_name' => $role['display_name'] ?? '',
        'style' => roles_style_attribute($tokens),
        'data_attributes' => roles_badge_data_attribute_string($tokens),
    ];
}

$discordHandle = trim((string) ($account['discord_handle'] ?? ''));
$websiteUrl = trim((string) ($account['website_url'] ?? ''));
$websiteLabel = $websiteUrl;
if ($websiteUrl !== '') {
    $parsedHost = parse_url($websiteUrl, PHP_URL_HOST);
    if (is_string($parsedHost) && $parsedHost !== '') {
        $websiteLabel = $parsedHost;
    }
}

$localTimezoneName = date_default_timezone_get() ?: 'UTC';
try {
    $localTimezone = new DateTimeZone($localTimezoneName);
} catch (Throwable $exception) {
    $localTimezone = new DateTimeZone('UTC');
}

$accessibleComputersRaw = account_profile_fetch_computers($pdo, (int) $account['id']);
$accessibleComputers = [];
foreach ($accessibleComputersRaw as $computer) {
    $displayName = trim((string) ($computer['computer_name'] ?? ''));
    if ($displayName === '') {
        $displayName = trim((string) ($computer['hostname'] ?? ''));
    }
    if ($displayName === '') {
        $displayName = trim((string) ($computer['application_id'] ?? ''));
    }
    if ($displayName === '') {
        $displayName = 'Agent #' . ((int) ($computer['id'] ?? 0));
    }

    $cpuModel = trim((string) ($computer['cpu_model'] ?? '')) ?: null;
    $ramValue = isset($computer['ram_mb']) ? (float) $computer['ram_mb'] : null;
    $ramIsUnknown = $ramValue === null || $ramValue <= 0;
    $ramFormatted = format_ram_mb($ramValue);

    $monitorCount = isset($computer['monitor_count']) ? (int) $computer['monitor_count'] : null;
    $monitorCountDisplay = null;
    if ($monitorCount !== null) {
        $monitorCountDisplay = $monitorCount === 0
            ? 'Brak monitorów'
            : sprintf('Liczba monitorów: %d', $monitorCount);
    }

    $monitorDetails = [];
    $monitors = $computer['monitors'] ?? [];
    if (is_array($monitors)) {
        foreach ($monitors as $monitor) {
            if (!is_array($monitor)) {
                continue;
            }

            $label = trim((string) ($monitor['label'] ?? ''));
            if ($label === '') {
                continue;
            }

            $extra = [];
            if (!empty($monitor['resolution'])) {
                $extra[] = trim((string) $monitor['resolution']);
            }
            if (!empty($monitor['size'])) {
                $extra[] = trim((string) $monitor['size']);
            }

            $monitorDetails[] = $extra ? ($label . ' (' . implode(', ', $extra) . ')') : $label;
        }
    }

    $hostname = trim((string) ($computer['hostname'] ?? ''));
    $identifier = trim((string) ($computer['application_id'] ?? ''));
    $secondary = [];
    if ($hostname !== '' && strcasecmp($hostname, $displayName) !== 0) {
        $secondary[] = 'Host: ' . $hostname;
    }
    if ($identifier !== '') {
        $secondary[] = 'ID agenta: ' . $identifier;
    }

    $createdAtIso = null;
    $createdAtFormatted = null;
    $createdAtRaw = $computer['created_at'] ?? null;
    if (is_string($createdAtRaw) && $createdAtRaw !== '') {
        try {
            $createdAt = new DateTimeImmutable($createdAtRaw, new DateTimeZone('UTC'));
            $createdAtIso = $createdAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
            $createdAtFormatted = $createdAt->setTimezone($localTimezone)->format('d.m.Y H:i');
        } catch (Throwable $exception) {
            $createdAtIso = null;
            $createdAtFormatted = null;
        }
    }

    $accessibleComputers[] = [
        'id' => (int) ($computer['id'] ?? 0),
        'display_name' => $displayName,
        'secondary' => $secondary,
        'cpu_model' => $cpuModel,
        'ram_formatted' => $ramFormatted,
        'ram_is_unknown' => $ramIsUnknown,
        'monitor_count_display' => $monitorCountDisplay,
        'monitor_details' => $monitorDetails,
        'has_monitor_data' => $monitorCountDisplay !== null || $monitorDetails !== [],
        'created_at_iso' => $createdAtIso,
        'created_at_formatted' => $createdAtFormatted,
    ];
}
unset($computer);
$accessibleComputerCount = count($accessibleComputers);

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
$profileUrl = remoteaccesor_url('Profile/profile.php');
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
<body class="layout layout--user-profile<?= $isPanelApp ? ' layout--panel-app' : '' ?>" data-base-url="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>" data-panel-client="<?= $isPanelApp ? 'app' : 'browser' ?>">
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
                <a href="<?= htmlspecialchars(remoteaccesor_url('Profile/profile.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zarządzanie Profilem</a>
                <a href="<?= htmlspecialchars(remoteaccesor_url('Profile/profile.php#security'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Zabezpieczenia</a>
                <?php if ($isAdmin): ?>
                    <a href="<?= htmlspecialchars(remoteaccesor_url('Profile/profile.php#computers'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Dodawanie Komputera</a>
                <?php endif; ?>
                <?php if (!$isPanelApp): ?>
                    <a href="<?= htmlspecialchars(remoteaccesor_url('logout.php'), ENT_QUOTES) ?>" class="topbar__dropdown-item">Wyloguj się</a>
                <?php endif; ?>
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
                <?php if ($profileRoles): ?>
                    <div class="profile-banner__roles">
                        <?php foreach ($profileRoles as $roleBadge): ?>
                            <span class="role-badge-wrapper" style="<?= htmlspecialchars($roleBadge['style']) ?>"<?= $roleBadge['data_attributes'] ?>>
                                <span class="role-badge"><?= htmlspecialchars($roleBadge['display_name']) ?></span>
                            </span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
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

    <section class="profile-card profile-card--computers" aria-labelledby="profile-computers-heading">
        <div class="profile-card__header">
            <h3 id="profile-computers-heading">
                Komputery z dostępem<?= $accessibleComputerCount ? ' (' . $accessibleComputerCount . ')' : '' ?>
            </h3>
        </div>
        <?php if ($accessibleComputers): ?>
            <div class="profile-computers__table-wrapper">
                <table class="profile-computers__table">
                    <thead>
                        <tr>
                            <th scope="col">Nazwa</th>
                            <th scope="col">Procesor</th>
                            <th scope="col">Pamięć RAM</th>
                            <th scope="col">Monitory</th>
                            <th scope="col">Data dodania</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($accessibleComputers as $computer): ?>
                            <tr>
                                <th scope="row">
                                    <div class="profile-computers__name"><?= htmlspecialchars($computer['display_name'], ENT_QUOTES) ?></div>
                                    <?php if (!empty($computer['secondary'])): ?>
                                        <div class="profile-computers__meta">
                                            <?php foreach ($computer['secondary'] as $meta): ?>
                                                <span><?= htmlspecialchars($meta, ENT_QUOTES) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </th>
                                <td data-label="Procesor">
                                    <?php if ($computer['cpu_model']): ?>
                                        <?= htmlspecialchars($computer['cpu_model'], ENT_QUOTES) ?>
                                    <?php else: ?>
                                        <span class="profile-card__muted">Brak danych</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Pamięć RAM">
                                    <?php if ($computer['ram_is_unknown']): ?>
                                        <span class="profile-card__muted"><?= htmlspecialchars($computer['ram_formatted'], ENT_QUOTES) ?></span>
                                    <?php else: ?>
                                        <?= htmlspecialchars($computer['ram_formatted'], ENT_QUOTES) ?>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Monitory">
                                    <?php if ($computer['has_monitor_data']): ?>
                                        <?php if ($computer['monitor_count_display'] !== null): ?>
                                            <div><?= htmlspecialchars($computer['monitor_count_display'], ENT_QUOTES) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($computer['monitor_details'])): ?>
                                            <ul class="profile-computers__monitor-list">
                                                <?php foreach ($computer['monitor_details'] as $monitorDetail): ?>
                                                    <li><?= htmlspecialchars($monitorDetail, ENT_QUOTES) ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="profile-card__muted">Brak danych</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Data dodania">
                                    <?php if ($computer['created_at_formatted']): ?>
                                        <time datetime="<?= htmlspecialchars((string) $computer['created_at_iso'], ENT_QUOTES) ?>" data-relative="<?= htmlspecialchars((string) $computer['created_at_iso'], ENT_QUOTES) ?>" data-relative-suffix=" temu">
                                            <?= htmlspecialchars($computer['created_at_formatted'], ENT_QUOTES) ?>
                                        </time>
                                    <?php else: ?>
                                        <span class="profile-card__muted">Brak danych</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="profile-computers__empty">Użytkownik nie ma jeszcze przypisanych komputerów.</p>
        <?php endif; ?>
    </section>
</main>
</body>
</html>

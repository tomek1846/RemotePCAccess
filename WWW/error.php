<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/utils.php';
require_once __DIR__ . '/lib/block_notice.php';

$defaultHomeUrl = 'https://remoteaccesor.tomekf1846.pl/';

if (!isset($errorCode)) {
    $errorCode = isset($_GET['code']) ? (int) $_GET['code'] : 500;
}
$errorCode = ($errorCode >= 400 && $errorCode <= 599) ? $errorCode : 500;

if (!isset($errorTitle) || trim((string) $errorTitle) === '') {
    $errorTitle = isset($_GET['title']) ? trim((string) $_GET['title']) : '';
    if ($errorTitle === '') {
        $messages = [
            401 => 'Nieautoryzowany dostęp',
            403 => 'Brak uprawnień',
            404 => 'Nie znaleziono strony',
            500 => 'Wewnętrzny błąd serwera',
        ];
        $errorTitle = $messages[$errorCode] ?? 'Wystąpił błąd';
    }
}

if (!isset($errorMessage) || trim((string) $errorMessage) === '') {
    $errorMessage = isset($_GET['message']) ? trim((string) $_GET['message']) : '';
    if ($errorMessage === '') {
        $defaults = [
            401 => 'Twoja sesja wygasła lub wymagane jest ponowne zalogowanie. Zaloguj się i spróbuj jeszcze raz.',
            403 => 'Nie posiadasz odpowiednich uprawnień, aby zobaczyć tę zawartość.',
            404 => 'Wygląda na to, że ta strona nie istnieje lub została przeniesiona.',
            500 => 'Wystąpił nieoczekiwany problem. Spróbuj ponownie za chwilę lub skontaktuj się z administratorem.',
        ];
        $errorMessage = $defaults[$errorCode] ?? 'Wystąpił nieoczekiwany problem. Spróbuj ponownie później.';
    }
}

if (!isset($errorDetails)) {
    $errorDetails = isset($_GET['details']) ? trim((string) $_GET['details']) : '';
    if ($errorDetails === '') {
        $errorDetails = null;
    }
}

if (!isset($homeUrl) || trim((string) $homeUrl) === '') {
    $homeUrl = $defaultHomeUrl;
}

if (!isset($errorBackUrl) || trim((string) $errorBackUrl) === '') {
    $errorBackUrl = isset($_GET['back']) ? trim((string) $_GET['back']) : '';
    if ($errorBackUrl === '') {
        $errorBackUrl = null;
    }
}

http_response_code($errorCode);

$stylesVersion = @filemtime(__DIR__ . '/assets/error.css') ?: time();
$badgeClass = 'error-shell__badge';
if ($errorCode >= 500) {
    $badgeClass .= ' error-shell__badge--danger';
} elseif ($errorCode >= 400) {
    $badgeClass .= ' error-shell__badge--warning';
} else {
    $badgeClass .= ' error-shell__badge--success';
}

$backButtonLabel = 'Powrót';
$homeButtonLabel = 'Strona Główna';
$homeUrlEscaped = htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8');
$errorTitleEscaped = htmlspecialchars($errorTitle, ENT_QUOTES, 'UTF-8');
$errorMessageEscaped = htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8');
$errorDetailsEscaped = $errorDetails !== null ? htmlspecialchars($errorDetails, ENT_QUOTES, 'UTF-8') : null;
$errorBackUrlEscaped = $errorBackUrl ? htmlspecialchars($errorBackUrl, ENT_QUOTES, 'UTF-8') : null;
$errorCodeLabel = htmlspecialchars((string) $errorCode, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex" />
    <title><?= $errorTitleEscaped ?> – RemoteAccesor</title>
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccesor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccesor_asset('error.css'), ENT_QUOTES) ?>?v=<?= urlencode((string) $stylesVersion) ?>">
</head>
<body>
<?php remoteaccesor_render_block_notice(); ?>
<main class="error-shell" role="main">
    <div class="error-shell__content">
        <span class="<?= $badgeClass ?>">
            <span class="error-shell__code">Kod <?= $errorCodeLabel ?></span>
            <span>RemoteAccesor</span>
        </span>
        <h1 class="error-shell__title"><?= $errorTitleEscaped ?></h1>
        <p class="error-shell__subtitle"><?= $errorMessageEscaped ?></p>
        <?php if ($errorDetailsEscaped): ?>
            <div class="error-shell__details" role="note">
                <strong>Szczegóły:</strong>
                <span><?= nl2br($errorDetailsEscaped) ?></span>
            </div>
        <?php endif; ?>
        <div class="error-shell__actions">
            <button type="button" class="error-button error-button--ghost" data-error-back><?= $backButtonLabel ?></button>
            <a class="error-button" href="<?= $homeUrlEscaped ?>"><?= $homeButtonLabel ?></a>
        </div>
        <footer class="error-shell__footer">
            <strong>Potrzebujesz pomocy?</strong> Skontaktuj się z administratorem systemu i podaj kod błędu <?= $errorCodeLabel ?>.
        </footer>
    </div>
</main>
<script>
(function () {
    function goBack() {
        if (window.history.length > 1) {
            window.history.back();
            return;
        }
        <?php if ($errorBackUrlEscaped): ?>
        window.location.href = "<?= $errorBackUrlEscaped ?>";
        <?php else: ?>
        window.location.href = "<?= $homeUrlEscaped ?>";
        <?php endif; ?>
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (target && target.hasAttribute('data-error-back')) {
            event.preventDefault();
            goBack();
        }
    });
})();
</script>
</body>
</html>

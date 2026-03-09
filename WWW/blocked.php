<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/utils.php';
require_once __DIR__ . '/lib/auth.php';

auth_start_session();
$notice = auth_take_block_notice();
if (!$notice) {
    header('Location: ' . remoteaccessor_url('login.php'));
    exit;
}

$blockedUntil = parse_datetime($notice['blocked_until'] ?? null);
$blockedAt = parse_datetime($notice['blocked_at'] ?? null);
$reason = $notice['blocked_reason'] ?? null;
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="author" content="tomekf1846">
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.ico'), ENT_QUOTES) ?>">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars(remoteaccessor_asset('img/logo.png'), ENT_QUOTES) ?>">
    <title>Konto zablokowane</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_asset('styles.css'), ENT_QUOTES) ?>">
</head>
<body class="blocked-layout">
    <main class="blocked">
        <h1>Konto zostało zablokowane</h1>
        <p>Skontaktuj się z administratorem w celu wyjaśnienia sytuacji. Do czasu odblokowania nie możesz korzystać z panelu.</p>
        <dl>
            <?php if (!empty($notice['nickname']) || !empty($notice['user_id'])): ?>
                <div>
                    <dt>Konto</dt>
                    <dd><?= htmlspecialchars($notice['nickname'] ?? $notice['user_id']) ?></dd>
                </div>
            <?php endif; ?>
            <?php if ($blockedAt instanceof DateTimeImmutable): ?>
                <div>
                    <dt>Data blokady</dt>
                    <dd><?= htmlspecialchars(format_datetime($blockedAt)) ?></dd>
                </div>
            <?php endif; ?>
            <?php if ($blockedUntil instanceof DateTimeImmutable): ?>
                <div>
                    <dt>Blokada wygasa</dt>
                    <dd><?= htmlspecialchars(format_datetime($blockedUntil)) ?></dd>
                </div>
            <?php endif; ?>
            <?php if ($reason): ?>
                <div>
                    <dt>Powód</dt>
                    <dd><?= nl2br(htmlspecialchars($reason)) ?></dd>
                </div>
            <?php endif; ?>
        </dl>
        <a class="btn" href="<?= htmlspecialchars(remoteaccessor_url('login.php'), ENT_QUOTES) ?>">Powrót do logowania</a>
    </main>
</body>
</html>

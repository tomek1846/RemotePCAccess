<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/utils.php';

function render_account_menu(array $currentUser, DateTimeImmutable $now): void
{
    $isAdmin = !empty($currentUser['is_admin']);
    $nickname = $currentUser['nickname'] ?? 'Użytkownik';
    $profileUrl = systeminfo_url('profile.php');
    $securityUrl = $profileUrl . '#security';
    $computersUrl = $profileUrl . '#computers';
    $logoutUrl = systeminfo_url('logout.php');
    $adminUrl = systeminfo_url('Admin/index.php');
    ?>
    <span>Godzina i Data: <strong data-live-clock><?= htmlspecialchars($now->format('d.m.Y H:i:s')) ?></strong></span>
    <div class="topbar__account" data-account>
        <button type="button" class="topbar__user" data-account-toggle aria-haspopup="true" aria-expanded="false">
            <span data-account-name><?= htmlspecialchars($nickname) ?></span>
            <?php if ($isAdmin): ?>
                <span class="badge badge--admin">Administrator</span>
            <?php endif; ?>
            <span class="topbar__caret" aria-hidden="true"></span>
        </button>
        <div class="topbar__dropdown" data-account-menu>
            <a class="topbar__dropdown-link" href="<?= htmlspecialchars($profileUrl, ENT_QUOTES) ?>">Mój profil</a>
            <a class="topbar__dropdown-link" href="<?= htmlspecialchars($securityUrl, ENT_QUOTES) ?>">Zabezpieczenia</a>
            <a class="topbar__dropdown-link" href="<?= htmlspecialchars($computersUrl, ENT_QUOTES) ?>">Dodawanie komputera</a>
            <?php if ($isAdmin): ?>
                <a class="topbar__dropdown-link" href="<?= htmlspecialchars($adminUrl, ENT_QUOTES) ?>">Panel admina</a>
            <?php endif; ?>
            <a class="topbar__dropdown-link topbar__dropdown-link--danger" href="<?= htmlspecialchars($logoutUrl, ENT_QUOTES) ?>">Wyloguj się</a>
        </div>
    </div>
    <?php
}

<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/computers.php';
require_once __DIR__ . '/../lib/utils.php';

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);

if (!isset($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_csrf'];

$pdoError = null;
$pdo = null;
$computers = [];

try {
    $pdo = systeminfo_pdo();
    $computers = fetch_computers($pdo);
} catch (Throwable $exception) {
    $pdoError = $exception;
}

$formErrors = [];
$formOverrides = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? '';
    $applicationId = isset($_POST['application_id']) ? trim((string) $_POST['application_id']) : '';
    $customName = isset($_POST['custom_display_name']) ? trim((string) $_POST['custom_display_name']) : '';
    $canManage = isset($_POST['can_manage']);
    $canRename = isset($_POST['can_rename']);

    $errors = [];

    if (!hash_equals($csrfToken, $token)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    }

    if ($applicationId === '') {
        $errors[] = 'Brakuje identyfikatora komputera.';
    }

    if ($customName !== '' && function_exists('mb_strlen') && mb_strlen($customName) > 120) {
        $errors[] = 'Własna nazwa może mieć maksymalnie 120 znaków.';
    }

    if (!$pdo || $pdoError) {
        $errors[] = 'Brak połączenia z bazą danych.';
    }

    if ($customName === '') {
        $customName = null;
    }

    if ($applicationId !== '') {
        $formOverrides[$applicationId] = [
            'custom_display_name' => $customName,
            'can_manage' => $canManage,
            'can_rename' => $canRename,
        ];
    }

    if (!$errors && $pdo) {
        try {
            save_custom_display_name($pdo, $applicationId, $customName, true);
            save_computer_permissions($pdo, $applicationId, [
                'can_manage' => $canManage,
                'can_rename' => $canRename,
            ]);

            $_SESSION['admin_flash'] = 'Zapisano uprawnienia dla komputera ' . $applicationId . '.';
            header('Location: ' . $_SERVER['REQUEST_URI']);
            exit;
        } catch (Throwable $exception) {
            $errors[] = 'Nie udało się zapisać zmian: ' . $exception->getMessage();
        }
    }

    if ($errors) {
        if ($applicationId !== '') {
            $formErrors[$applicationId] = $errors;
        } else {
            $formErrors['_global'] = $errors;
        }
    }

    if ($pdo && !$pdoError) {
        try {
            $computers = fetch_computers($pdo);
        } catch (Throwable $exception) {
            $pdoError = $exception;
        }
    }
}

$stylesVersion = @filemtime(__DIR__ . '/../assets/styles.css') ?: time();
$scriptVersion = @filemtime(__DIR__ . '/../assets/details.js') ?: time();

?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Panel administratora – Uprawnienia komputerów</title>
    <link rel="stylesheet" href="../assets/styles.css?v=<?= urlencode((string) $stylesVersion) ?>">
    <script defer src="../assets/details.js?v=<?= urlencode((string) $scriptVersion) ?>"></script>
</head>
<body class="layout layout--details">
<header class="topbar">
    <div class="topbar__brand">
        <div class="topbar__logo">ADM</div>
        <div>
            <h1>Panel administratora</h1>
            <p>Zarządzaj nazwami i uprawnieniami komputerów</p>
        </div>
    </div>
    <nav class="topbar__actions">
        <a class="btn" href="../index.php">&larr; Powrót do listy komputerów</a>
    </nav>
</header>
<main class="details">
    <?php if ($flash): ?>
        <div class="alert alert--success"><?= htmlspecialchars($flash) ?></div>
    <?php endif; ?>
    <?php if (!empty($formErrors['_global'])): ?>
        <div class="alert alert--error">
            <strong>Nie udało się zapisać zmian.</strong>
            <ul>
                <?php foreach ($formErrors['_global'] as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php if ($pdoError): ?>
        <div class="alert alert--error">
            <strong>Brak połączenia z bazą danych.</strong>
            <span><?= htmlspecialchars($pdoError->getMessage()) ?></span>
        </div>
    <?php endif; ?>
    <section class="details__primary">
        <?php if (!$computers): ?>
            <p class="empty-state">Brak komputerów do wyświetlenia.</p>
        <?php endif; ?>
        <?php foreach ($computers as $computer): ?>
            <?php
            $applicationId = $computer['application_id'] ?? '';
            $baseName = $computer['computer_name'] ?? $computer['hostname'] ?? 'Nieznany komputer';
            $customName = $computer['custom_display_name'] ?? null;
            $permissions = $computer['permissions'] ?? default_computer_permissions();
            $status = $computer['status_summary'] ?? ['state' => 'unknown', 'label' => 'Brak danych'];

            if (isset($formOverrides[$applicationId])) {
                $override = $formOverrides[$applicationId];
                $customName = $override['custom_display_name'];
                $permissions['can_manage'] = $override['can_manage'];
                $permissions['can_rename'] = $override['can_rename'];
            }

            $displayName = $customName ? $customName . ' (' . $baseName . ')' : $baseName;
            $statusState = htmlspecialchars(strtolower((string) ($status['state'] ?? 'unknown')));
            $statusLabel = htmlspecialchars($status['label'] ?? 'Brak danych');
            $errors = $formErrors[$applicationId] ?? [];
            ?>
            <article class="panel">
                <header class="panel__header">
                    <h2><?= htmlspecialchars($displayName) ?></h2>
                    <span class="status-chip status-chip--<?= $statusState ?>" aria-hidden="true"><?= $statusLabel ?></span>
                </header>
                <div class="panel__body panel__body--stack">
                    <form method="post" class="form">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="application_id" value="<?= htmlspecialchars($applicationId) ?>">
                        <div class="form__group">
                            <label class="form__label" for="custom_display_name_<?= htmlspecialchars($applicationId) ?>">Własna nazwa</label>
                            <input
                                type="text"
                                id="custom_display_name_<?= htmlspecialchars($applicationId) ?>"
                                name="custom_display_name"
                                maxlength="120"
                                value="<?= htmlspecialchars($customName ?? '') ?>"
                                placeholder="Pozostaw puste, aby użyć nazwy systemowej"
                            >
                            <p class="form__hint">Nazwa systemowa: <?= htmlspecialchars($baseName) ?>.</p>
                        </div>
                        <div class="form__group">
                            <label>
                                <input type="checkbox" name="can_manage" value="1" <?= $permissions['can_manage'] ? 'checked' : '' ?>>
                                Pozwól na zarządzanie komputerem
                            </label>
                            <p class="form__hint">Wyłączenie blokuje kolejkę poleceń, terminal, menedżer plików oraz inne zdalne akcje.</p>
                        </div>
                        <div class="form__group">
                            <label>
                                <input type="checkbox" name="can_rename" value="1" <?= $permissions['can_rename'] ? 'checked' : '' ?>>
                                Pozwól na zmianę nazwy z poziomu panelu użytkownika
                            </label>
                            <p class="form__hint">Gdy opcja jest odznaczona, użytkownicy widzą informację o zablokowanej zmianie nazwy.</p>
                        </div>
                        <?php if ($errors): ?>
                            <div class="alert alert--error">
                                <ul>
                                    <?php foreach ($errors as $error): ?>
                                        <li><?= htmlspecialchars($error) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>
                        <?php if (!$permissions['can_manage']): ?>
                            <p class="muted">Zarządzanie tym komputerem jest aktualnie zablokowane.</p>
                        <?php endif; ?>
                        <?php if (!$permissions['can_rename']): ?>
                            <p class="muted">Zmiana nazwy w panelu użytkownika jest wyłączona.</p>
                        <?php endif; ?>
                        <div class="form__actions">
                            <button type="submit" class="btn">Zapisz uprawnienia</button>
                        </div>
                    </form>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
</main>
</body>
</html>

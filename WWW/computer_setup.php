<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/lib/utils.php';
require_once __DIR__ . '/lib/computers.php';
require_once __DIR__ . '/lib/computer_onboarding.php';
require_once __DIR__ . '/lib/computer_categories.php';
require_once __DIR__ . '/lib/auth.php';

$applicationId = isset($_GET['application_id']) ? trim((string) $_GET['application_id']) : '';
if ($applicationId === '') {
    remoteaccessor_render_error(
        'Niepoprawne żądanie',
        'Brakuje parametru identyfikującego komputer (application_id).',
        400,
        null,
        null,
        null,
        remoteaccessor_url('index.php')
    );
}

$isAdmin = !empty($currentUser['is_admin']);
$accessibleAgents = $currentUser['agents'] ?? [];
if (!$isAdmin) {
    $allowedSet = array_flip(array_map('strval', $accessibleAgents));
    if (!isset($allowedSet[$applicationId])) {
        remoteaccessor_render_error(
            'Brak uprawnień',
            'Nie masz dostępu do tego komputera.',
            403,
            null,
            null,
            null,
            remoteaccessor_url()
        );
    }
}

try {
    $pdo = remoteaccessor_pdo();
} catch (Throwable $exception) {
    remoteaccessor_render_error(
        'Błąd bazy danych',
        'Nie udało się połączyć z bazą danych.',
        500,
        $exception,
        null,
        null,
        remoteaccessor_url()
    );
}

computer_onboarding_ensure_schema($pdo);

$isAlreadyConfigured = computer_onboarding_is_configured($pdo, $applicationId);
if ($isAlreadyConfigured) {
    header('Location: ' . remoteaccessor_url('computer.php') . '?application_id=' . urlencode($applicationId));
    exit;
}

$errors = [];
$csrfToken = auth_generate_csrf();
$accountId = isset($currentUser['id']) ? (int) $currentUser['id'] : 0;
$availableCategories = $accountId > 0 ? account_categories_fetch_all($pdo, $accountId) : [];
$selectedCategoryId = null;
$mode = 'normalny';
$computerName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (computer_onboarding_is_configured($pdo, $applicationId)) {
        header('Location: ' . remoteaccessor_url('computer.php') . '?application_id=' . urlencode($applicationId));
        exit;
    }

    $csrf = isset($_POST['csrf']) ? trim((string) $_POST['csrf']) : '';
    if (!auth_validate_csrf($csrf)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    }

    $password = isset($_POST['emergency_password']) ? trim((string) $_POST['emergency_password']) : '';
    $mode = isset($_POST['mode']) ? trim((string) $_POST['mode']) : 'normalny';
    $computerName = isset($_POST['computer_name']) ? trim((string) $_POST['computer_name']) : null;
    $category = isset($_POST['category']) ? (string) ($_POST['category'] ?? '') : '';
    $iconLink = null;
    $iconPath = null;
    $categoryIds = array_column($availableCategories, 'id');
    $selectedCategoryId = null;
    if ($category !== '' && ctype_digit($category)) {
        $candidate = (int) $category;
        if (in_array($candidate, $categoryIds, true)) {
            $selectedCategoryId = $candidate;
        } else {
            $errors[] = 'Wybrano nieprawidłową kategorię komputera.';
        }
    }

    if ($password === '' || strlen($password) < 6) {
        $errors[] = 'Hasło awaryjne jest wymagane (minimum 6 znaków).';
    }

    $allowedModes = ['cichy', 'normalny'];
    $mode = strtolower($mode);
    if (!in_array($mode, $allowedModes, true)) {
        $errors[] = 'Wybierz tryb Cichy lub Normalny.';
    }

    if (!empty($_FILES['icon_file']['tmp_name'])) {
        $tmpPath = $_FILES['icon_file']['tmp_name'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? finfo_file($finfo, $tmpPath) : null;
        if ($finfo) {
            finfo_close($finfo);
        }

        $allowedMimes = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/svg+xml' => 'svg',
        ];

        if ($mime && isset($allowedMimes[$mime])) {
            $targetDir = __DIR__ . '/storage/computer_icons';
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0775, true);
            }

            $safeApp = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $applicationId);
            $filename = $safeApp . '-' . time() . '.' . $allowedMimes[$mime];
            $destination = $targetDir . '/' . $filename;

            if (!move_uploaded_file($tmpPath, $destination)) {
                $errors[] = 'Nie udało się zapisać ikonki. Spróbuj ponownie.';
            } else {
                $iconPath = 'storage/computer_icons/' . $filename;
            }
        } else {
            $errors[] = 'Wyślij plik PNG, JPG, WEBP lub SVG jako ikonkę.';
        }
    }

    if (!$errors) {
        try {
            computer_onboarding_store(
                $pdo,
                $applicationId,
                $password,
                $mode,
                $computerName,
                null,
                null,
                $iconPath,
                $accountId ?: null
            );

            $agentId = resolve_agent_id($pdo, $applicationId);
            if ($agentId !== null) {
                if ($accountId > 0) {
                    if ($selectedCategoryId !== null) {
                        account_categories_assign($pdo, $accountId, $agentId, $selectedCategoryId);
                    } else {
                        account_categories_assign($pdo, $accountId, $agentId, null);
                    }
                }

                if ($computerName !== null && $computerName !== '') {
                    save_custom_display_name($pdo, $applicationId, $computerName, true);
                }
            }

            header('Location: ' . remoteaccessor_url('computer.php') . '?application_id=' . urlencode($applicationId));
            exit;
        } catch (Throwable $exception) {
            $errors[] = 'Nie udało się zapisać konfiguracji: ' . $exception->getMessage();
        }
    }
}

$logoUrl = remoteaccessor_asset('img/logo.png');
$background = remoteaccessor_asset('img/background.webp');
$copyright = '© ' . date('Y') . ' RemoteAccessor. Wszelkie prawa zastrzeżone.';
$setupTitle = 'Konfiguracja komputera';
$appUrl = remoteaccessor_url('index.php');
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="author" content="RemoteAccessor">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars($logoUrl, ENT_QUOTES) ?>">
    <title><?= htmlspecialchars($setupTitle) ?> – RemoteAccessor</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(remoteaccessor_asset('styles.css'), ENT_QUOTES) ?>">
    <style>
        :root {
            --setup-primary: #0ea5e9;
            --setup-surface: rgba(15, 23, 42, 0.8);
            --setup-muted: rgba(148, 163, 184, 0.92);
        }
        body.setup-layout {
            min-height: 100vh;
            margin: 0;
            background: radial-gradient(circle at 15% 20%, rgba(14, 165, 233, 0.18), transparent 30%),
                radial-gradient(circle at 80% 10%, rgba(99, 102, 241, 0.18), transparent 28%),
                #0f172a url('<?= htmlspecialchars($background, ENT_QUOTES) ?>') center/cover no-repeat fixed;
            color: #e2e8f0;
            font-family: 'Inter', system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 32px 16px;
        }
        .setup-shell {
            width: min(1100px, 100%);
            background: linear-gradient(135deg, rgba(15, 23, 42, 0.86), rgba(15, 23, 42, 0.94));
            border: 1px solid rgba(148, 163, 184, 0.2);
            border-radius: 28px;
            box-shadow: 0 30px 120px rgba(0, 0, 0, 0.35), 0 0 0 1px rgba(255, 255, 255, 0.02) inset;
            backdrop-filter: blur(16px);
            overflow: hidden;
        }
        .setup-topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 20px 24px;
            background: rgba(15, 23, 42, 0.85);
            border-bottom: 1px solid rgba(148, 163, 184, 0.18);
        }
        .setup-topbar__brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .setup-topbar__brand img {
            width: 36px;
            height: 36px;
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.05);
            padding: 6px;
        }
        .setup-topbar__title {
            display: flex;
            flex-direction: column;
            line-height: 1.2;
        }
        .setup-topbar__title strong {
            font-size: 17px;
            letter-spacing: 0.2px;
        }
        .setup-topbar__title span {
            color: var(--setup-muted);
            font-size: 13px;
        }
        .setup-hero {
            padding: 32px 28px;
            display: grid;
            grid-template-columns: minmax(280px, 360px) 1fr;
            gap: 32px;
            align-items: start;
        }
        .setup-hero__card {
            background: radial-gradient(circle at 30% 20%, rgba(14, 165, 233, 0.24), rgba(14, 165, 233, 0) 45%),
                linear-gradient(145deg, rgba(99, 102, 241, 0.14), rgba(14, 165, 233, 0.08));
            border: 1px solid rgba(148, 163, 184, 0.25);
            border-radius: 24px;
            padding: 24px;
            box-shadow: 0 20px 80px rgba(0, 0, 0, 0.24);
            position: relative;
            overflow: hidden;
        }
        .setup-hero__glow {
            position: absolute;
            inset: 0;
            background: radial-gradient(circle at 30% 30%, rgba(14, 165, 233, 0.45), transparent 40%);
            opacity: 0.5;
            filter: blur(18px);
            pointer-events: none;
        }
        .setup-hero__content {
            position: relative;
            z-index: 1;
        }
        .setup-hero h1 {
            margin: 0 0 12px;
            font-size: 28px;
        }
        .setup-hero p {
            margin: 0 0 16px;
            color: var(--setup-muted);
        }
        .setup-pill {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 10px 14px;
            background: rgba(14, 165, 233, 0.12);
            color: #e0f2fe;
            border-radius: 999px;
            font-size: 13px;
            letter-spacing: 0.2px;
        }
        .setup-pill span {
            background: rgba(14, 165, 233, 0.25);
            padding: 6px 10px;
            border-radius: 999px;
            font-weight: 600;
        }
        .setup-form {
            background: rgba(15, 23, 42, 0.55);
            border: 1px solid rgba(148, 163, 184, 0.2);
            border-radius: 24px;
            padding: 22px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 18px 16px;
            box-shadow: 0 16px 60px rgba(0, 0, 0, 0.3);
        }
        .setup-form label {
            display: flex;
            flex-direction: column;
            gap: 8px;
            color: #e2e8f0;
            font-weight: 600;
            font-size: 14px;
        }
        .setup-form small {
            color: var(--setup-muted);
            font-weight: 500;
        }
        .setup-input, .setup-select, .setup-file {
            width: 100%;
            border-radius: 14px;
            border: 1px solid rgba(148, 163, 184, 0.35);
            background: rgba(15, 23, 42, 0.85);
            color: #e2e8f0;
            padding: 12px 14px;
            font-size: 15px;
            transition: border-color 140ms ease, box-shadow 140ms ease;
        }
        .setup-input:focus, .setup-select:focus, .setup-file:focus-visible {
            outline: none;
            border-color: rgba(14, 165, 233, 0.9);
            box-shadow: 0 0 0 3px rgba(14, 165, 233, 0.25);
        }
        .setup-actions {
            grid-column: 1 / -1;
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            margin-top: 8px;
        }
        .btn-secondary, .btn-primary {
            border: none;
            border-radius: 12px;
            padding: 12px 18px;
            font-weight: 700;
            letter-spacing: 0.2px;
            cursor: pointer;
            transition: transform 140ms ease, box-shadow 140ms ease, opacity 140ms ease;
        }
        .btn-secondary {
            background: rgba(148, 163, 184, 0.12);
            color: #e2e8f0;
            border: 1px solid rgba(148, 163, 184, 0.35);
        }
        .btn-primary {
            background: linear-gradient(135deg, #0ea5e9, #6366f1);
            color: #0b1120;
            box-shadow: 0 12px 40px rgba(99, 102, 241, 0.35);
        }
        .btn-primary:hover, .btn-secondary:hover {
            transform: translateY(-1px);
            opacity: 0.95;
        }
        .setup-errors {
            grid-column: 1 / -1;
            background: rgba(248, 113, 113, 0.1);
            border: 1px solid rgba(248, 113, 113, 0.35);
            color: #fecdd3;
            padding: 12px 14px;
            border-radius: 12px;
            list-style: none;
            margin: 0;
        }
        .setup-footer {
            padding: 16px 24px 22px;
            color: var(--setup-muted);
            text-align: center;
            border-top: 1px solid rgba(148, 163, 184, 0.18);
            background: rgba(15, 23, 42, 0.85);
            font-size: 13px;
        }
        @media (max-width: 900px) {
            .setup-hero {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body class="setup-layout">
<main class="setup-shell" aria-labelledby="setup-title">
    <header class="setup-topbar">
        <div class="setup-topbar__brand">
            <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES) ?>" alt="RemoteAccessor" loading="lazy">
            <div class="setup-topbar__title">
                <strong>RemoteAccessor</strong>
                <span>bezpieczna konfiguracja komputera</span>
            </div>
        </div>
        <div class="setup-pill">
            <span>Nowy komputer</span> Pierwsza konfiguracja dla identyfikatora <?= htmlspecialchars($applicationId) ?>
        </div>
    </header>
    <section class="setup-hero">
        <div class="setup-hero__card">
            <div class="setup-hero__glow" aria-hidden="true"></div>
            <div class="setup-hero__content">
                <h1 id="setup-title">Dziękujemy za użycie RemoteAccessor</h1>
                <p>W kilku krokach opisz komputer i ustaw hasło awaryjne. Dane zapiszemy w panelu, aby odblokować dostęp administratora, tryb pracy oraz wyróżnić urządzenie ikoną.</p>
                <div class="setup-pill" aria-hidden="true">
                    <span>Cel</span> Jednorazowa konfiguracja wizytówki komputera
                </div>
            </div>
        </div>
        <form class="setup-form" method="post" action="<?= htmlspecialchars($_SERVER['REQUEST_URI'], ENT_QUOTES) ?>" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
            <?php if ($errors): ?>
                <ul class="setup-errors" role="alert">
                    <?php foreach ($errors as $error): ?>
                        <li><?= htmlspecialchars($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <label>
                Hasło do awaryjnego zarządzania
                <input class="setup-input" type="password" name="emergency_password" minlength="6" required placeholder="Wpisz silne hasło">
                <small>Wymagane, będzie potrzebne do odblokowania strony.</small>
            </label>
            <label>
                Tryb działania
                <select class="setup-select" name="mode" required>
                    <option value="cichy" <?= $mode === 'cichy' ? 'selected' : '' ?>>Cichy</option>
                    <option value="normalny" <?= $mode === 'normalny' ? 'selected' : '' ?>>Normalny</option>
                </select>
                <small>Ustaw, czy komputer pracuje dyskretnie, czy w trybie standardowym.</small>
            </label>
            <label>
                Nazwa komputera (opcjonalne)
                <input class="setup-input" type="text" name="computer_name" maxlength="190" placeholder="np. Laptop recepcji" value="<?= htmlspecialchars($computerName ?? '') ?>">
                <small>Pomoże szybciej zidentyfikować urządzenie.</small>
            </label>
            <label>
                Kategoria komputera (opcjonalne)
                <select class="setup-select" name="category">
                    <option value="">Brak kategorii</option>
                    <?php foreach ($availableCategories as $availableCategory): ?>
                        <option value="<?= (int) $availableCategory['id'] ?>" <?= $selectedCategoryId === (int) $availableCategory['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($availableCategory['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <small>Wybierz jedną z istniejących kategorii.</small>
            </label>
            <label>
                Ikonka (opcjonalne)
                <input class="setup-file" type="file" name="icon_file" accept="image/png,image/jpeg,image/webp,image/svg+xml">
                <small>Plik zostanie zapisany lokalnie i użyty jako ikonka komputera.</small>
            </label>
            <div class="setup-actions">
                <a class="btn-secondary" href="<?= htmlspecialchars($appUrl, ENT_QUOTES) ?>">Anuluj</a>
                <button class="btn-primary" type="submit">Zapisz konfigurację</button>
            </div>
        </form>
    </section>
    <footer class="setup-footer"><?= htmlspecialchars($copyright) ?></footer>
</main>
</body>
</html>

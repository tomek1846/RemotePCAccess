<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/admin.php';

function block_template_default_theme(): array
{
    return [
        'primary_color' => '#0ea5e9',
        'primary_color_dark' => '#60a5fa',
        'accent_color' => '#ef4444',
        'border_radius' => '28px',
        'shadow' => '0 32px 80px rgba(15, 23, 42, 0.25)',
    ];
}

function block_template_normalize_color($value, string $default): string
{
    $candidate = trim((string) ($value ?? ''));
    if ($candidate === '') {
        return $default;
    }
    if ($candidate[0] !== '#') {
        $candidate = '#' . ltrim($candidate, '#');
    }
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $candidate)) {
        return strtoupper($candidate);
    }

    return $default;
}

function block_template_normalize_radius($value, string $default): string
{
    $candidate = trim((string) ($value ?? ''));
    if ($candidate === '') {
        return $default;
    }
    if (!preg_match('/^[0-9]+(\.[0-9]+)?(px|rem|em|%)$/i', $candidate)) {
        return $default;
    }

    return $candidate;
}

function block_template_normalize_shadow($value, string $default): string
{
    $candidate = trim((string) ($value ?? ''));
    if ($candidate === '') {
        return $default;
    }

    return $candidate;
}

function block_template_default_html(): string
{
    return <<<'HTML'
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width,initial-scale=1" />
    <title>{{original_host}} — zablokowano przez RemoteAccesor</title>
    <!-- tutaj zmień kolor tła korzystając ze zmiennych CSS -->
    <style>
        :root {
            --lock-primary-color: {{theme_primary_color}};
            --lock-primary-dark: {{theme_primary_color_dark}};
            --lock-accent-color: {{theme_accent_color}};
            --lock-card-radius: {{theme_border_radius}};
            --lock-card-shadow: {{theme_shadow}};
        }

        * {
            box-sizing: border-box;
        }

        .sr-only {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border: 0;
        }

        body.lock-template {
            margin: 0;
            min-height: 100vh;
            font-family: 'Inter', 'Segoe UI', system-ui, -apple-system, sans-serif;
            background: linear-gradient(180deg, var(--lock-primary-color) 0%, var(--lock-primary-dark) 100%);
            color: #0f172a;
            display: flex;
            flex-direction: column;
        }

        header.lock-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: clamp(16px, 3vw, 32px);
            background-color: rgba(15, 23, 42, 0.08);
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.25);
            position: sticky;
            top: 0;
            z-index: 10;
            backdrop-filter: blur(12px);
        }

        header.lock-header .lock-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        header.lock-header .lock-brand img {
            width: clamp(40px, 4vw, 54px);
            height: clamp(40px, 4vw, 54px);
        }

        header.lock-header h1 {
            margin: 0;
            font-size: clamp(18px, 2.5vw, 26px);
            color: #ffffff;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        header.lock-header .lock-clock {
            font-size: clamp(16px, 2.5vw, 22px);
            color: #f8fafc;
            font-weight: 600;
        }

        main.lock-main {
            flex: 1;
            padding: clamp(32px, 5vw, 64px) clamp(16px, 5vw, 48px);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .lock-card {
            max-width: min(620px, 90vw);
            width: 100%;
            background: rgba(255, 255, 255, 0.96);
            padding: clamp(32px, 4vw, 48px);
            border-radius: var(--lock-card-radius);
            box-shadow: var(--lock-card-shadow);
            text-align: center;
            display: grid;
            gap: clamp(16px, 3vw, 24px);
            animation: cardEnter 420ms ease-out both;
        }

        .lock-icon {
            width: clamp(140px, 32vw, 200px);
            margin: 0 auto;
        }

        .lock-icon svg {
            width: 100%;
            height: auto;
            display: block;
        }

        .lock-icon svg circle {
            fill: var(--lock-accent-color);
        }

        .lock-icon svg rect {
            fill: #f8fafc;
        }

        .lock-icon svg {
            animation: pulse 2.4s ease-in-out infinite;
        }

        .lock-heading {
            font-size: clamp(26px, 5vw, 38px);
            line-height: 1.15;
            margin: 0;
            color: #0f172a;
        }

        .lock-heading strong {
            display: block;
            margin-top: 12px;
        }

        .lock-heading .mode-badge {
            /* użyj klasy .mode-badge by zmieniać kolor trybu */
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 6px 16px;
            border-radius: 999px;
            background: linear-gradient(135deg, var(--lock-primary-color), var(--lock-primary-dark));
            color: #fff;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            font-size: clamp(16px, 3vw, 20px);
            font-weight: 700;
        }

        .lock-reason {
            font-size: clamp(18px, 3vw, 22px);
            margin: 0;
            color: #475569;
        }

        .lock-reason strong {
            color: #0f172a;
            word-break: break-word;
        }

        .lock-actions {
            display: grid;
            gap: 12px;
            margin-top: 16px;
        }

        .lock-back {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 14px 24px;
            border-radius: 999px;
            border: none;
            background: #0f172a;
            color: #f8fafc;
            font-size: clamp(16px, 2.5vw, 20px);
            font-weight: 600;
            cursor: pointer;
            transition: transform 160ms ease, box-shadow 160ms ease;
            text-decoration: none;
        }

        .lock-back:hover,
        .lock-back:focus-visible {
            transform: translateY(-2px);
            box-shadow: 0 16px 32px rgba(15, 23, 42, 0.28);
        }

        .lock-back:focus-visible {
            outline: 2px solid var(--lock-primary-color);
            outline-offset: 3px;
        }

        .lock-unblock {
            color: #0f172a;
            font-size: 16px;
            text-decoration: underline;
            text-underline-offset: 6px;
        }

        .lock-modal {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.55);
            display: grid;
            place-items: center;
            padding: clamp(24px, 4vw, 48px);
        }

        .lock-modal__dialog {
            width: min(520px, 100%);
            background: #ffffff;
            border-radius: var(--lock-card-radius);
            box-shadow: 0 24px 64px rgba(15, 23, 42, 0.35);
            padding: clamp(24px, 4vw, 32px);
            display: grid;
            gap: 16px;
        }

        .lock-modal__dialog h2 {
            margin: 0;
            font-size: 24px;
            color: #0f172a;
        }

        .lock-modal__dialog textarea {
            min-height: 160px;
            resize: vertical;
            padding: 14px;
            border: 1px solid rgba(15, 23, 42, 0.12);
            border-radius: 16px;
            font-family: inherit;
            font-size: 16px;
        }

        .lock-modal__actions {
            display: flex;
            justify-content: flex-end;
            gap: 12px;
        }

        .lock-modal__button {
            border: none;
            border-radius: 999px;
            padding: 12px 22px;
            font-size: 16px;
            cursor: pointer;
            font-weight: 600;
        }

        .lock-modal__button--submit {
            background: var(--lock-primary-color);
            color: #fff;
        }

        .lock-modal__button--cancel {
            background: rgba(15, 23, 42, 0.08);
            color: #0f172a;
        }

        .lock-toast {
            position: fixed;
            right: clamp(16px, 4vw, 32px);
            bottom: clamp(16px, 4vw, 32px);
            background: rgba(15, 23, 42, 0.92);
            color: #f8fafc;
            padding: 14px 20px;
            border-radius: 14px;
            box-shadow: 0 16px 40px rgba(15, 23, 42, 0.4);
            font-size: 15px;
            opacity: 0;
            transform: translateY(20px);
            transition: opacity 180ms ease, transform 180ms ease;
        }

        .lock-toast.is-visible {
            opacity: 1;
            transform: translateY(0);
        }

        footer.lock-footer {
            padding: 24px;
            text-align: center;
            color: rgba(248, 250, 252, 0.85);
            font-size: 14px;
        }

        @keyframes pulse {
            0%, 100% {
                transform: scale(1);
                opacity: 1;
            }
            50% {
                transform: scale(1.06);
                opacity: 0.86;
            }
        }

        @keyframes cardEnter {
            from {
                opacity: 0;
                transform: translateY(18px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @media (max-width: 640px) {
            header.lock-header {
                flex-direction: column;
                gap: 16px;
                text-align: center;
            }

            header.lock-header .lock-brand {
                flex-direction: column;
            }

            .lock-modal__dialog {
                border-radius: 20px;
            }
        }
    </style>
</head>
<body class="lock-template" data-device-id="{{application_id}}" data-mode="{{mode}}" data-original-url="{{original_url}}" data-original-host="{{original_host}}" data-alerts-endpoint="{{alerts_endpoint}}" data-unblock-endpoint="{{unblock_endpoint}}" data-navigation-endpoint="{{navigation_endpoint}}" data-safe-home="{{safe_home}}">
    <header class="lock-header">
        <div class="lock-brand">
            <!-- tutaj ikona: podmień logo na inne jeżeli chcesz -->
            <img src="{{logo_url}}" alt="RemoteAccesor" />
            <h1>RemoteAccesor</h1>
        </div>
        <div class="lock-clock" data-live-clock aria-live="polite">--:--:--</div>
    </header>
    <main class="lock-main">
        <section class="lock-card" data-lock-card>
            <div class="lock-icon" aria-hidden="true">
                <!-- tutaj ikona STOP -->
                <svg viewBox="0 0 200 200" role="img" aria-labelledby="stop-icon-title">
                    <title id="stop-icon-title">Ikona zakazu</title>
                    <circle cx="100" cy="100" r="92" />
                    <rect x="46" y="88" width="108" height="24" rx="12" />
                </svg>
            </div>
            <h1 class="lock-heading" role="alert">
                Ten komputer działa w trybie
                <strong class="mode-badge">{{mode}}</strong>
            </h1>
            <p class="lock-reason">
                Dlatego strona: <strong>{{original_url}}</strong> została zablokowana.
            </p>
            <div class="lock-actions">
                <a href="{{safe_home}}" class="lock-back" data-safe-home rel="noopener noreferrer">Powrót do bezpiecznej strony</a>
                <a href="#" class="lock-unblock" data-open-modal>Zgłoś błąd / Poproś o odblokowanie</a>
            </div>
        </section>
    </main>
    <footer class="lock-footer">
        RemoteAccesor &bull; Zabezpieczenia treści &bull; {{original_host}}
    </footer>
    <div class="lock-modal" data-modal hidden>
        <div class="lock-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="modal-title">
            <h2 id="modal-title">Zgłoszenie odblokowania</h2>
            <p>Opisz, dlaczego ta strona powinna zostać odblokowana lub zgłoś błąd blokady.</p>
            <label>
                <span class="sr-only">Powód zgłoszenia</span>
                <textarea data-modal-reason placeholder="Twoja wiadomość dla administratora"></textarea>
            </label>
            <div class="lock-modal__actions">
                <button type="button" class="lock-modal__button lock-modal__button--cancel" data-modal-close>Zamknij</button>
                <button type="button" class="lock-modal__button lock-modal__button--submit" data-modal-submit>Wyślij zgłoszenie</button>
            </div>
        </div>
    </div>
    <div class="lock-toast" data-toast hidden></div>
    <script>
        (function () {
            const docTitle = '{{original_host}} — zablokowano przez RemoteAccesor';
            if (document.title !== docTitle) {
                document.title = docTitle;
            }

            const body = document.body;
            const liveClock = document.querySelector('[data-live-clock]');
            const modal = document.querySelector('[data-modal]');
            const toast = document.querySelector('[data-toast]');
            const reasonField = modal ? modal.querySelector('[data-modal-reason]') : null;
            const safeHomeLink = document.querySelector('[data-safe-home]');
            const unblockLink = document.querySelector('[data-open-modal]');
            const closeButton = modal ? modal.querySelector('[data-modal-close]') : null;
            const submitButton = modal ? modal.querySelector('[data-modal-submit]') : null;
            const queueKey = 'remoteaccesor.lock.alerts.queue';

            const deviceId = body.dataset.deviceId || '';
            const mode = body.dataset.mode || '';
            const originalUrl = body.dataset.originalUrl || '';
            const originalHost = body.dataset.originalHost || '';
            const alertsEndpoint = body.dataset.alertsEndpoint || '/API/alerts.php';
            const unblockEndpoint = body.dataset.unblockEndpoint || '/API/unblock_request.php';
            const navigationEndpoint = body.dataset.navigationEndpoint || '/API/navigation.php';
            const safeHome = body.dataset.safeHome || '';

            const formatClock = (date) => {
                return date.toLocaleTimeString('pl-PL', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            };

            if (liveClock) {
                const updateClock = () => {
                    liveClock.textContent = formatClock(new Date());
                };
                updateClock();
                setInterval(updateClock, 1000);
            }

            const readQueue = () => {
                try {
                    const raw = window.localStorage.getItem(queueKey);
                    if (!raw) {
                        return [];
                    }
                    const parsed = JSON.parse(raw);
                    return Array.isArray(parsed) ? parsed : [];
                } catch (error) {
                    return [];
                }
            };

            const writeQueue = (queue) => {
                try {
                    window.localStorage.setItem(queueKey, JSON.stringify(queue.slice(-25)));
                } catch (error) {
                    /* ignore quota errors */
                }
            };

            const flushQueue = () => {
                const queue = readQueue();
                if (!queue.length) {
                    return;
                }
                const next = queue.shift();
                if (!next) {
                    writeQueue(queue);
                    return;
                }
                sendAlert(next, 0).finally(() => {
                    writeQueue(queue);
                    if (queue.length) {
                        setTimeout(flushQueue, 1500);
                    }
                });
            };

            const sendAlert = (payload, attempt) => {
                const maxAttempts = 4;
                return fetch(alertsEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                    credentials: 'omit',
                }).then((response) => {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                }).catch((error) => {
                    if (attempt < maxAttempts) {
                        return new Promise((resolve) => {
                            setTimeout(() => resolve(sendAlert(payload, attempt + 1)), 1000 * (attempt + 1));
                        });
                    }
                    const queue = readQueue();
                    queue.push(payload);
                    writeQueue(queue);
                });
            };

            sendAlert({
                application_id: deviceId || null,
                mode: mode || null,
                original_url: originalUrl || null,
                original_host: originalHost || null,
                ts: new Date().toISOString(),
            }).finally(() => {
                flushQueue();
            });

            const showToast = (message) => {
                if (!toast) {
                    return;
                }
                toast.textContent = message;
                toast.hidden = false;
                toast.classList.add('is-visible');
                setTimeout(() => {
                    toast.classList.remove('is-visible');
                    setTimeout(() => {
                        toast.hidden = true;
                    }, 220);
                }, 3600);
            };

            const openModal = () => {
                if (!modal) {
                    return;
                }
                modal.hidden = false;
                modal.style.opacity = '0';
                requestAnimationFrame(() => {
                    modal.style.transition = 'opacity 160ms ease';
                    modal.style.opacity = '1';
                });
                if (reasonField) {
                    reasonField.focus();
                }
            };

            const closeModal = () => {
                if (!modal) {
                    return;
                }
                modal.style.opacity = '0';
                setTimeout(() => {
                    modal.hidden = true;
                    modal.style.transition = '';
                }, 160);
            };

            const submitModal = () => {
                if (!modal || !reasonField) {
                    return;
                }
                const reason = reasonField.value.trim();
                if (reason.length < 5) {
                    showToast('Opisz powód blokady (minimum 5 znaków).');
                    reasonField.focus();
                    return;
                }
                const payload = {
                    application_id: deviceId || null,
                    original_url: originalUrl || null,
                    original_host: originalHost || null,
                    reason,
                    submitted_at: new Date().toISOString(),
                };
                fetch(unblockEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                    credentials: 'omit',
                }).then((response) => {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    return response.json().catch(() => ({}));
                }).then(() => {
                    showToast('Zgłoszenie zostało wysłane do administratora.');
                    reasonField.value = '';
                    closeModal();
                }).catch(() => {
                    showToast('Brak połączenia – spróbuj ponownie później.');
                });
            };

            const goSafe = (event) => {
                event.preventDefault();
                const destination = safeHome || (safeHomeLink ? (safeHomeLink.getAttribute('href') || '') : '');
                const payload = {
                    application_id: deviceId || null,
                    destination: destination || null,
                    original_url: originalUrl || null,
                    clicked_at: new Date().toISOString(),
                };
                fetch(navigationEndpoint, {
                    method: 'PUT',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                    credentials: 'omit',
                }).catch(() => {
                    /* fire and forget */
                }).finally(() => {
                    if (destination) {
                        window.location.assign(destination);
                    } else if (window.history.length > 1) {
                        window.history.back();
                    } else {
                        window.location.assign('about:blank');
                    }
                });
            };

            if (safeHomeLink) {
                safeHomeLink.addEventListener('click', goSafe);
            }

            if (unblockLink) {
                unblockLink.addEventListener('click', (event) => {
                    event.preventDefault();
                    openModal();
                });
            }

            if (closeButton) {
                closeButton.addEventListener('click', () => closeModal());
            }

            if (submitButton) {
                submitButton.addEventListener('click', () => submitModal());
            }

            if (modal) {
                modal.addEventListener('click', (event) => {
                    if (event.target === modal) {
                        closeModal();
                    }
                });
                document.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape' && !modal.hidden) {
                        closeModal();
                    }
                });
            }
        })();
    </script>
</body>
</html>
HTML;
}

function block_template_ensure_tables(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_templates (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            template_html LONGTEXT NOT NULL,
            theme_json LONGTEXT DEFAULT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            updated_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_templates_created FOREIGN KEY (created_by) REFERENCES accounts(id) ON DELETE SET NULL,
            CONSTRAINT fk_lock_templates_updated FOREIGN KEY (updated_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_templates (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            template_html LONGTEXT NOT NULL,
            theme_json LONGTEXT DEFAULT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            updated_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_templates_created FOREIGN KEY (created_by) REFERENCES accounts(id) ON DELETE SET NULL,
            CONSTRAINT fk_lock_templates_updated FOREIGN KEY (updated_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_template_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            template_html LONGTEXT NOT NULL,
            theme_json LONGTEXT DEFAULT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_template_history_account FOREIGN KEY (created_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_template_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            template_html LONGTEXT NOT NULL,
            theme_json LONGTEXT DEFAULT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_template_history_account FOREIGN KEY (created_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_device_modes (
            application_id VARCHAR(191) NOT NULL PRIMARY KEY,
            mode VARCHAR(191) NOT NULL,
            safe_home VARCHAR(1024) DEFAULT NULL,
            updated_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_device_modes_account FOREIGN KEY (updated_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_device_modes (
            application_id VARCHAR(191) NOT NULL PRIMARY KEY,
            mode VARCHAR(191) NOT NULL,
            safe_home VARCHAR(1024) DEFAULT NULL,
            updated_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_lock_device_modes_account FOREIGN KEY (updated_by) REFERENCES accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_alerts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            mode VARCHAR(191) DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            original_host VARCHAR(255) DEFAULT NULL,
            payload_json LONGTEXT DEFAULT NULL,
            reported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_alerts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            mode VARCHAR(191) DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            original_host VARCHAR(255) DEFAULT NULL,
            payload_json LONGTEXT DEFAULT NULL,
            reported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_unblock_requests (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            original_host VARCHAR(255) DEFAULT NULL,
            reason LONGTEXT DEFAULT NULL,
            status VARCHAR(32) DEFAULT "pending",
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_unblock_requests (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            original_host VARCHAR(255) DEFAULT NULL,
            reason LONGTEXT DEFAULT NULL,
            status VARCHAR(32) DEFAULT "pending",
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_navigation_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            destination LONGTEXT DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $exception) {
        if (!($exception instanceof PDOException) || $exception->getCode() !== '42000') {
            throw $exception;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lock_navigation_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            application_id VARCHAR(191) DEFAULT NULL,
            destination LONGTEXT DEFAULT NULL,
            original_url LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    $ensured = true;
}

function block_template_decode_theme(?string $json): array
{
    $defaults = block_template_default_theme();
    if ($json === null || $json === '') {
        return $defaults;
    }

    try {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        return $defaults;
    }

    if (!is_array($decoded)) {
        return $defaults;
    }

    return array_merge($defaults, array_filter($decoded, 'is_scalar'));
}

function block_template_encode_theme(array $theme): string
{
    $defaults = block_template_default_theme();
    $merged = array_merge($defaults, $theme);
    $merged['primary_color'] = block_template_normalize_color($merged['primary_color'] ?? null, $defaults['primary_color']);
    $merged['primary_color_dark'] = block_template_normalize_color($merged['primary_color_dark'] ?? null, $defaults['primary_color_dark']);
    $merged['accent_color'] = block_template_normalize_color($merged['accent_color'] ?? null, $defaults['accent_color']);
    $merged['border_radius'] = block_template_normalize_radius($merged['border_radius'] ?? null, $defaults['border_radius']);
    $merged['shadow'] = block_template_normalize_shadow($merged['shadow'] ?? null, $defaults['shadow']);

    return json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function block_template_get_current(PDO $pdo, bool $bootstrap = true): array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->query('SELECT id, template_html, theme_json, updated_at, created_at FROM lock_templates ORDER BY id DESC LIMIT 1');
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$row && $bootstrap) {
        $defaults = block_template_default_theme();
        $html = block_template_default_html();
        block_template_save($pdo, $html, $defaults, null, false);
        return block_template_get_current($pdo, false);
    }

    if (!$row) {
        return [
            'id' => null,
            'template_html' => block_template_default_html(),
            'theme' => block_template_default_theme(),
            'updated_at' => null,
            'created_at' => null,
        ];
    }

    return [
        'id' => (int) $row['id'],
        'template_html' => (string) $row['template_html'],
        'theme' => block_template_decode_theme($row['theme_json'] ?? null),
        'updated_at' => $row['updated_at'] ?? null,
        'created_at' => $row['created_at'] ?? null,
    ];
}

function block_template_save(PDO $pdo, string $html, array $theme, ?int $accountId, bool $createHistory = true): array
{
    block_template_ensure_tables($pdo);

    $cleanHtml = trim($html);
    if ($cleanHtml === '') {
        throw new InvalidArgumentException('Szablon nie może być pusty.');
    }

    try {
        $themeJson = block_template_encode_theme($theme);
    } catch (Throwable $exception) {
        throw new InvalidArgumentException('Nie udało się zapisać ustawień motywu.', 0, $exception);
    }

    $pdo->beginTransaction();
    try {
        $current = block_template_get_current($pdo, false);
        if ($createHistory && $current && $current['id']) {
            $historyStmt = $pdo->prepare('INSERT INTO lock_template_history (template_html, theme_json, created_by) VALUES (:html, :theme, :account)');
            $historyStmt->execute([
                ':html' => $current['template_html'],
                ':theme' => json_encode($current['theme'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':account' => $accountId,
            ]);
        }

        if ($current && $current['id']) {
            $stmt = $pdo->prepare('UPDATE lock_templates SET template_html = :html, theme_json = :theme, updated_by = :account WHERE id = :id');
            $stmt->execute([
                ':html' => $cleanHtml,
                ':theme' => $themeJson,
                ':account' => $accountId,
                ':id' => $current['id'],
            ]);
            $pdo->commit();
            admin_log_action('lock_template.updated', ['account_id' => $accountId]);
            return block_template_get_current($pdo, false);
        }

        $stmt = $pdo->prepare('INSERT INTO lock_templates (template_html, theme_json, created_by, updated_by) VALUES (:html, :theme, :created_account, :updated_account)');
        $stmt->execute([
            ':html' => $cleanHtml,
            ':theme' => $themeJson,
            ':created_account' => $accountId,
            ':updated_account' => $accountId,
        ]);
        $pdo->commit();
        admin_log_action('lock_template.created', ['account_id' => $accountId]);
        return block_template_get_current($pdo, false);
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function block_template_history(PDO $pdo, int $limit = 10): array
{
    block_template_ensure_tables($pdo);
    $limit = max(1, min(50, $limit));
    $stmt = $pdo->prepare('SELECT id, template_html, theme_json, created_at FROM lock_template_history ORDER BY id DESC LIMIT :limit');
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $history = [];
    foreach ($rows as $row) {
        $history[] = [
            'id' => (int) $row['id'],
            'template_html' => (string) $row['template_html'],
            'theme' => block_template_decode_theme($row['theme_json'] ?? null),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    return $history;
}

function block_template_restore_version(PDO $pdo, int $versionId, ?int $accountId): array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('SELECT template_html, theme_json FROM lock_template_history WHERE id = :id');
    $stmt->execute([':id' => $versionId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$row) {
        throw new InvalidArgumentException('Nie znaleziono wskazanej wersji.');
    }

    $theme = block_template_decode_theme($row['theme_json'] ?? null);
    $current = block_template_save($pdo, (string) $row['template_html'], $theme, $accountId, false);
    admin_log_action('lock_template.restored', ['version_id' => $versionId, 'account_id' => $accountId]);

    return $current;
}

function block_template_get_device_mode(PDO $pdo, string $applicationId): ?array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('SELECT application_id, mode, safe_home, updated_at FROM lock_device_modes WHERE application_id = :app LIMIT 1');
    $stmt->execute([':app' => $applicationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$row) {
        return null;
    }

    return [
        'application_id' => (string) $row['application_id'],
        'mode' => (string) $row['mode'],
        'safe_home' => $row['safe_home'] ?? null,
        'updated_at' => $row['updated_at'] ?? null,
    ];
}

function block_template_list_device_modes(PDO $pdo, array $applicationIds): array
{
    block_template_ensure_tables($pdo);
    if (!$applicationIds) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($applicationIds), '?'));
    $stmt = $pdo->prepare('SELECT application_id, mode, safe_home, updated_at FROM lock_device_modes WHERE application_id IN (' . $placeholders . ')');
    foreach ($applicationIds as $index => $value) {
        $stmt->bindValue($index + 1, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $result = [];
    foreach ($rows as $row) {
        $result[$row['application_id']] = [
            'mode' => (string) $row['mode'],
            'safe_home' => $row['safe_home'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    return $result;
}

function block_template_set_device_mode(PDO $pdo, string $applicationId, string $mode, ?string $safeHome, ?int $accountId): void
{
    block_template_ensure_tables($pdo);
    $normalizedMode = trim($mode);
    if ($normalizedMode === '') {
        throw new InvalidArgumentException('Tryb musi zostać podany.');
    }
    $normalizedSafe = trim((string) ($safeHome ?? ''));
    if ($normalizedSafe === '') {
        $normalizedSafe = null;
    } elseif (!filter_var($normalizedSafe, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('Adres docelowy jest nieprawidłowy.');
    }

    $existing = block_template_get_device_mode($pdo, $applicationId);
    if ($existing) {
        $stmt = $pdo->prepare('UPDATE lock_device_modes SET mode = :mode, safe_home = :home, updated_by = :account WHERE application_id = :app');
        $stmt->execute([
            ':mode' => $normalizedMode,
            ':home' => $normalizedSafe,
            ':account' => $accountId,
            ':app' => $applicationId,
        ]);
    } else {
        $stmt = $pdo->prepare('INSERT INTO lock_device_modes (application_id, mode, safe_home, updated_by) VALUES (:app, :mode, :home, :account)');
        $stmt->execute([
            ':app' => $applicationId,
            ':mode' => $normalizedMode,
            ':home' => $normalizedSafe,
            ':account' => $accountId,
        ]);
    }

    admin_log_action('lock_template.device_mode_updated', [
        'application_id' => $applicationId,
        'mode' => $normalizedMode,
        'account_id' => $accountId,
    ]);
}

function block_template_log_alert(PDO $pdo, array $payload): void
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('INSERT INTO lock_alerts (application_id, mode, original_url, original_host, payload_json) VALUES (:app, :mode, :url, :host, :payload)');
    $stmt->execute([
        ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
        ':mode' => isset($payload['mode']) ? (string) $payload['mode'] : null,
        ':url' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
        ':host' => isset($payload['original_host']) ? (string) $payload['original_host'] : null,
        ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
}

function block_template_log_unblock_request(PDO $pdo, array $payload): array
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('INSERT INTO lock_unblock_requests (application_id, original_url, original_host, reason) VALUES (:app, :url, :host, :reason)');
    $stmt->execute([
        ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
        ':url' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
        ':host' => isset($payload['original_host']) ? (string) $payload['original_host'] : null,
        ':reason' => isset($payload['reason']) ? (string) $payload['reason'] : null,
    ]);

    $id = (int) $pdo->lastInsertId();
    return [
        'id' => $id,
    ];
}

function block_template_log_navigation(PDO $pdo, array $payload): void
{
    block_template_ensure_tables($pdo);
    $stmt = $pdo->prepare('INSERT INTO lock_navigation_events (application_id, destination, original_url) VALUES (:app, :destination, :original)');
    $stmt->execute([
        ':app' => isset($payload['application_id']) ? (string) $payload['application_id'] : null,
        ':destination' => isset($payload['destination']) ? (string) $payload['destination'] : null,
        ':original' => isset($payload['original_url']) ? (string) $payload['original_url'] : null,
    ]);
}

function block_template_render(string $templateHtml, array $context): string
{
    $map = [];
    foreach ($context as $key => $value) {
        $map['{{' . $key . '}}'] = (string) $value;
    }

    return strtr($templateHtml, $map);
}

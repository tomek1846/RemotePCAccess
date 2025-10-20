<?php

declare(strict_types=1);

function remoteaccesor_set_block_notice(?array $notice): void
{
    $GLOBALS['remoteaccesor_block_notice'] = $notice;
}

function remoteaccesor_get_block_notice(): ?array
{
    $notice = $GLOBALS['remoteaccesor_block_notice'] ?? null;

    return is_array($notice) ? $notice : null;
}

function remoteaccesor_render_block_notice(?array $notice = null): void
{
    $notice = $notice ?? remoteaccesor_get_block_notice();
    if (!$notice) {
        return;
    }

    $logoutUrl = function_exists('remoteaccesor_url') ? remoteaccesor_url('logout.php') : '/logout.php';
    $statusLabel = $notice['status_label'] ?? 'Konto zablokowane';
    $statusType = strtolower((string) ($notice['blocked_type'] ?? 'permanent'));
    $subtitle = $statusType === 'temporary'
        ? 'Dostęp do panelu został tymczasowo wstrzymany przez administratora.'
        : 'Dostęp do panelu został trwale wstrzymany przez administratora.';
    $durationDisplay = $notice['duration_display'] ?? null;
    $blockedAtDisplay = $notice['blocked_at_display'] ?? null;
    $blockedUntilDisplay = $notice['blocked_until_display'] ?? null;
    $reason = $notice['blocked_reason'] ?? null;
    $blockedByLabel = $notice['blocked_by_label'] ?? null;
    $noticeJson = '{}';
    if (function_exists('json_encode')) {
        try {
            $noticeJson = json_encode(
                $notice,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (Throwable $exception) {
            $noticeJson = '{}';
        }
    }
    $blockedByLabel = $blockedByLabel ?: null;
    if (!empty($notice['blocked_by_hidden'])) {
        $blockedByLabel = 'Ukryto przez administratora';
    }
    ?>
    <div class="ban-overlay" id="ban-overlay" data-ban-overlay data-logout-url="<?= htmlspecialchars($logoutUrl, ENT_QUOTES) ?>"
         data-notice='<?= htmlspecialchars($noticeJson, ENT_QUOTES) ?>'>
        <div class="ban-overlay__dialog" data-ban-overlay-dialog role="dialog" aria-modal="true"
             aria-labelledby="ban-overlay-title" aria-describedby="ban-overlay-description">
            <div class="ban-overlay__icon" aria-hidden="true">🚫</div>
            <h1 class="ban-overlay__title" id="ban-overlay-title"><?= htmlspecialchars($statusLabel) ?></h1>
            <p class="ban-overlay__subtitle" id="ban-overlay-description"><?= htmlspecialchars($subtitle) ?></p>
            <dl class="ban-overlay__details">
                <?php if ($durationDisplay): ?>
                    <div class="ban-overlay__detail">
                        <dt>Czas trwania</dt>
                        <dd><?= htmlspecialchars($durationDisplay) ?></dd>
                    </div>
                <?php endif; ?>
                <?php if ($blockedAtDisplay): ?>
                    <div class="ban-overlay__detail">
                        <dt>Data blokady</dt>
                        <dd><?= htmlspecialchars($blockedAtDisplay) ?></dd>
                    </div>
                <?php endif; ?>
                <?php if ($statusType === 'temporary' && $blockedUntilDisplay): ?>
                    <div class="ban-overlay__detail">
                        <dt>Blokada wygasa</dt>
                        <dd><?= htmlspecialchars($blockedUntilDisplay) ?></dd>
                    </div>
                <?php endif; ?>
                <?php if ($reason): ?>
                    <div class="ban-overlay__detail">
                        <dt>Powód blokady</dt>
                        <dd><?= nl2br(htmlspecialchars((string) $reason, ENT_QUOTES)) ?></dd>
                    </div>
                <?php endif; ?>
                <?php if ($blockedByLabel): ?>
                    <div class="ban-overlay__detail">
                        <dt>Nałożył</dt>
                        <dd><?= htmlspecialchars($blockedByLabel) ?></dd>
                    </div>
                <?php endif; ?>
            </dl>
            <div class="ban-overlay__actions">
                <a class="ban-overlay__logout" data-ban-logout href="<?= htmlspecialchars($logoutUrl, ENT_QUOTES) ?>">Wyloguj się</a>
            </div>
            <p class="ban-overlay__note">Panel został zabezpieczony. Skontaktuj się z administratorem w celu odblokowania konta.</p>
        </div>
    </div>
    <script>
        (function () {
            if (window.__remoteaccesorBanOverlayInitialized) {
                return;
            }
            window.__remoteaccesorBanOverlayInitialized = true;
            const overlay = document.getElementById('ban-overlay');
            if (!overlay) {
                return;
            }
            const dialog = overlay.querySelector('[data-ban-overlay-dialog]');
            const logoutButton = overlay.querySelector('[data-ban-logout]');
            const noticeAttr = overlay.getAttribute('data-notice') || '{}';
            let noticeData = {};
            try {
                noticeData = JSON.parse(noticeAttr);
            } catch (error) {
                noticeData = {};
            }
            window.remoteaccesorBanNotice = noticeData;
            document.dispatchEvent(new CustomEvent('remoteaccesor:ban-active', { detail: noticeData }));
            const root = document.documentElement;
            if (root) {
                root.classList.add('ban-overlay-root');
            }
            if (document.body) {
                document.body.classList.add('ban-overlay-active');
                document.body.setAttribute('data-ban-active', '1');
                document.body.style.overflow = 'hidden';
            }
            const blockEvent = (event) => {
                if (!dialog || !dialog.contains(event.target)) {
                    event.preventDefault();
                    event.stopPropagation();
                }
            };
            const eventTypes = ['click', 'mousedown', 'mouseup', 'touchstart', 'touchend', 'pointerdown', 'pointerup', 'contextmenu', 'wheel'];
            eventTypes.forEach((type) => {
                document.addEventListener(type, blockEvent, true);
            });
            document.addEventListener('keydown', (event) => {
                if (!dialog || !dialog.contains(event.target)) {
                    event.preventDefault();
                    event.stopPropagation();
                }
                if (event.key === 'Tab' && dialog) {
                    const focusable = dialog.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])');
                    if (focusable.length === 0) {
                        event.preventDefault();
                        return;
                    }
                    const first = focusable[0];
                    const last = focusable[focusable.length - 1];
                    if (event.shiftKey && document.activeElement === first) {
                        event.preventDefault();
                        last.focus();
                    } else if (!event.shiftKey && document.activeElement === last) {
                        event.preventDefault();
                        first.focus();
                    }
                }
            }, true);
            const elementNode = typeof Node !== 'undefined' ? Node.ELEMENT_NODE : 1;
            const shouldSkip = (element) => {
                if (!element || !element.tagName) {
                    return false;
                }
                const tag = element.tagName.toLowerCase();
                return tag === 'body' || tag === 'html';
            };
            const sanitize = (rootNode) => {
                if (!rootNode || typeof rootNode.querySelectorAll !== 'function') {
                    return;
                }
                const replacements = [
                    { selector: '[data-application-id]', value: 'KONTO ZABLOKOWANE' },
                    { selector: '[data-display-name]', value: 'KONTO ZABLOKOWANE' },
                    { selector: '[data-system-name]', value: 'KONTO ZABLOKOWANE' }
                ];
                replacements.forEach(({ selector, value }) => {
                    rootNode.querySelectorAll(selector).forEach((element) => {
                        if (shouldSkip(element)) {
                            return;
                        }
                        if (element.dataset.banSanitized === '1') {
                            return;
                        }
                        element.dataset.banSanitized = '1';
                        element.textContent = value;
                    });
                });
                const locationSelectors = ['[data-location]', '[data-location-value]', '[data-location-empty]', '[data-location-coords]'];
                locationSelectors.forEach((selector) => {
                    rootNode.querySelectorAll(selector).forEach((element) => {
                        if (shouldSkip(element)) {
                            return;
                        }
                        if (element.dataset.banSanitized === '1') {
                            return;
                        }
                        element.dataset.banSanitized = '1';
                        element.textContent = 'Ukryto';
                    });
                });
            };
            sanitize(document);
            const observer = new MutationObserver((mutations) => {
                mutations.forEach((mutation) => {
                    mutation.addedNodes.forEach((node) => {
                        if (node && node.nodeType === elementNode) {
                            sanitize(node);
                        }
                    });
                });
            });
            observer.observe(document.body || document.documentElement, { childList: true, subtree: true });
            const ensureOverlay = () => {
                if (!document.body || document.body.contains(overlay)) {
                    return;
                }
                const redirectUrl = overlay.getAttribute('data-logout-url');
                if (redirectUrl) {
                    window.location.href = redirectUrl;
                }
            };
            window.setInterval(ensureOverlay, 1500);
            if (logoutButton) {
                logoutButton.focus({ preventScroll: true });
            }
        })();
    </script>
    <?php
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/panel_client.php';

function remoteaccessor_set_block_notice(?array $notice): void
{
    $GLOBALS['remoteaccessor_block_notice'] = $notice;
}

function remoteaccessor_get_block_notice(): ?array
{
    $notice = $GLOBALS['remoteaccessor_block_notice'] ?? null;

    return is_array($notice) ? $notice : null;
}

function remoteaccessor_render_block_notice(?array $notice = null): void
{
    $notice = $notice ?? remoteaccessor_get_block_notice();
    $notice = is_array($notice) ? $notice : null;

    $logoutUrl = function_exists('remoteaccessor_url') ? remoteaccessor_url('logout.php') : '/logout.php';
    $statusUrl = function_exists('remoteaccessor_url') ? remoteaccessor_url('API/account/block_status.php') : '/API/account/block_status.php';

    $noticeAttributeJson = '{}';
    $noticeScriptJson = 'null';
    if ($notice !== null && function_exists('json_encode')) {
        try {
            $encoded = json_encode(
                $notice,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            if (is_string($encoded)) {
                $noticeAttributeJson = $encoded;
                $noticeScriptJson = $encoded;
            }
        } catch (Throwable $exception) {
            $noticeAttributeJson = '{}';
            $noticeScriptJson = 'null';
        }
    }

    $logoutUrlJson = 'null';
    $statusUrlJson = 'null';
    if (function_exists('json_encode')) {
        try {
            $logoutUrlJson = json_encode(
                $logoutUrl,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (Throwable $exception) {
            $logoutUrlJson = 'null';
        }

        try {
            $statusUrlJson = json_encode(
                $statusUrl,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (Throwable $exception) {
            $statusUrlJson = 'null';
        }
    }

    if ($notice !== null):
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
    ?>
    <div class="ban-overlay" id="ban-overlay" data-ban-overlay data-logout-url="<?= htmlspecialchars($logoutUrl, ENT_QUOTES) ?>"
         data-status-url="<?= htmlspecialchars($statusUrl, ENT_QUOTES) ?>"
         data-notice='<?= htmlspecialchars($noticeAttributeJson, ENT_QUOTES) ?>'>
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
            <?php if (!panel_client_is_app()): ?>
                <div class="ban-overlay__actions">
                    <a class="ban-overlay__logout" data-ban-logout href="<?= htmlspecialchars($logoutUrl, ENT_QUOTES) ?>">Wyloguj się</a>
                </div>
            <?php endif; ?>
            <p class="ban-overlay__note">Panel został zabezpieczony. Skontaktuj się z administratorem w celu odblokowania konta.</p>
        </div>
    </div>
    <?php endif; ?>
    <script>
        (function () {
            const config = {
                statusUrl: <?= $statusUrlJson ?>,
                logoutUrl: <?= $logoutUrlJson ?>,
                initialNotice: <?= $noticeScriptJson ?>,
            };

            const eventTypes = ['click', 'mousedown', 'mouseup', 'touchstart', 'touchend', 'pointerdown', 'pointerup', 'contextmenu', 'wheel'];
            const elementNode = typeof Node !== 'undefined' ? Node.ELEMENT_NODE : 1;
            const ensureArray = (value) => (Array.isArray(value) ? value : []);

            let manager = window.remoteaccessorBanOverlayManager;
            if (!manager) {
                manager = {
                    overlay: null,
                    dialog: null,
                    logoutButton: null,
                    titleElement: null,
                    subtitleElement: null,
                    detailsElement: null,
                    notice: null,
                    statusUrl: null,
                    logoutUrl: null,
                    activePollInterval: 1000,
                    blockedPollInterval: 60000,
                    retryPollInterval: 10000,
                    pollTimer: null,
                    ensureTimer: null,
                    mutationObserver: null,
                    blockEventHandler: null,
                    keydownHandler: null,
                    fetching: false,
                    elementNode,
                    eventTypes,
                };
            }

            manager.shouldSkip = function (element) {
                if (!element || !element.tagName) {
                    return false;
                }
                const tag = element.tagName.toLowerCase();
                return tag === 'body' || tag === 'html';
            };

            manager.sanitize = function (rootNode) {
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
                        if (manager.shouldSkip(element) || element.dataset.banSanitized === '1') {
                            return;
                        }
                        element.dataset.banSanitized = '1';
                        element.textContent = value;
                    });
                });
                const locationSelectors = ['[data-location]', '[data-location-value]', '[data-location-empty]', '[data-location-coords]'];
                locationSelectors.forEach((selector) => {
                    rootNode.querySelectorAll(selector).forEach((element) => {
                        if (manager.shouldSkip(element) || element.dataset.banSanitized === '1') {
                            return;
                        }
                        element.dataset.banSanitized = '1';
                        element.textContent = 'Ukryto';
                    });
                });
            };

            manager.ensureOverlayAttached = function () {
                if (!manager.overlay) {
                    return;
                }
                if (document.body && document.body.contains(manager.overlay)) {
                    return;
                }
                if (manager.logoutUrl) {
                    window.location.href = manager.logoutUrl;
                }
            };

            manager.focusLogout = function () {
                if (!manager.logoutButton || typeof manager.logoutButton.focus !== 'function') {
                    return;
                }
                try {
                    manager.logoutButton.focus({ preventScroll: true });
                } catch (error) {
                    manager.logoutButton.focus();
                }
            };

            manager.appendDetail = function (container, label, value, multiline) {
                if (value === null || value === undefined || value === '') {
                    return false;
                }
                const wrapper = document.createElement('div');
                wrapper.className = 'ban-overlay__detail';
                const dt = document.createElement('dt');
                dt.textContent = label;
                wrapper.appendChild(dt);
                const dd = document.createElement('dd');
                if (multiline) {
                    const lines = String(value).split(/\r?\n/);
                    lines.forEach((line, index) => {
                        dd.appendChild(document.createTextNode(line));
                        if (index < lines.length - 1) {
                            dd.appendChild(document.createElement('br'));
                        }
                    });
                } else {
                    dd.textContent = value;
                }
                wrapper.appendChild(dd);
                container.appendChild(wrapper);
                return true;
            };

            manager.populateOverlay = function (notice) {
                const data = notice && typeof notice === 'object' ? notice : {};
                manager.notice = data;
                if (manager.overlay) {
                    try {
                        manager.overlay.dataset.notice = JSON.stringify(data);
                    } catch (error) {
                        manager.overlay.dataset.notice = '{}';
                    }
                    if (manager.logoutUrl) {
                        manager.overlay.setAttribute('data-logout-url', manager.logoutUrl);
                    }
                    if (manager.statusUrl) {
                        manager.overlay.setAttribute('data-status-url', manager.statusUrl);
                    }
                }
                if (manager.titleElement) {
                    manager.titleElement.textContent = data.status_label || 'Konto zablokowane';
                }
                const statusType = String(data.blocked_type || 'permanent').toLowerCase();
                if (manager.subtitleElement) {
                    manager.subtitleElement.textContent = statusType === 'temporary'
                        ? 'Dostęp do panelu został tymczasowo wstrzymany przez administratora.'
                        : 'Dostęp do panelu został trwale wstrzymany przez administratora.';
                }
                if (manager.logoutButton && manager.logoutUrl) {
                    manager.logoutButton.setAttribute('href', manager.logoutUrl);
                }
                if (manager.detailsElement) {
                    manager.detailsElement.innerHTML = '';
                    let hasDetails = false;
                    hasDetails = manager.appendDetail(manager.detailsElement, 'Czas trwania', data.duration_display) || hasDetails;
                    hasDetails = manager.appendDetail(manager.detailsElement, 'Data blokady', data.blocked_at_display) || hasDetails;
                    if (statusType === 'temporary') {
                        hasDetails = manager.appendDetail(manager.detailsElement, 'Blokada wygasa', data.blocked_until_display) || hasDetails;
                    }
                    hasDetails = manager.appendDetail(manager.detailsElement, 'Powód blokady', data.blocked_reason, true) || hasDetails;
                    hasDetails = manager.appendDetail(manager.detailsElement, 'Nałożył', data.blocked_by_label) || hasDetails;
                    manager.detailsElement.style.display = hasDetails ? '' : 'none';
                }
            };

            manager.addGlobalGuards = function () {
                const root = document.documentElement;
                if (root) {
                    root.classList.add('ban-overlay-root');
                }
                if (document.body) {
                    document.body.classList.add('ban-overlay-active');
                    document.body.setAttribute('data-ban-active', '1');
                    document.body.style.overflow = 'hidden';
                }
                if (!manager.blockEventHandler) {
                    manager.blockEventHandler = function (event) {
                        if (!manager.dialog || manager.dialog.contains(event.target)) {
                            return;
                        }
                        event.preventDefault();
                        event.stopPropagation();
                    };
                    manager.eventTypes.forEach((type) => {
                        document.addEventListener(type, manager.blockEventHandler, true);
                    });
                }
                if (!manager.keydownHandler) {
                    manager.keydownHandler = function (event) {
                        if (!manager.dialog || !manager.dialog.contains(event.target)) {
                            event.preventDefault();
                            event.stopPropagation();
                        }
                        if (event.key === 'Tab' && manager.dialog) {
                            const focusable = manager.dialog.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])');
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
                    };
                    document.addEventListener('keydown', manager.keydownHandler, true);
                }
                if (!manager.mutationObserver) {
                    manager.mutationObserver = new MutationObserver((mutations) => {
                        mutations.forEach((mutation) => {
                            ensureArray(mutation.addedNodes).forEach((node) => {
                                if (node && node.nodeType === manager.elementNode) {
                                    manager.sanitize(node);
                                }
                            });
                        });
                    });
                }
                const observeTarget = document.body || document.documentElement;
                if (observeTarget) {
                    manager.mutationObserver.observe(observeTarget, { childList: true, subtree: true });
                }
                manager.sanitize(document);
                if (manager.ensureTimer === null) {
                    manager.ensureTimer = window.setInterval(manager.ensureOverlayAttached, 1500);
                }
            };

            manager.removeGlobalGuards = function () {
                manager.eventTypes.forEach((type) => {
                    if (manager.blockEventHandler) {
                        document.removeEventListener(type, manager.blockEventHandler, true);
                    }
                });
                if (manager.keydownHandler) {
                    document.removeEventListener('keydown', manager.keydownHandler, true);
                }
                if (manager.mutationObserver) {
                    manager.mutationObserver.disconnect();
                    manager.mutationObserver = null;
                }
                manager.blockEventHandler = null;
                manager.keydownHandler = null;
                if (manager.ensureTimer !== null) {
                    window.clearInterval(manager.ensureTimer);
                    manager.ensureTimer = null;
                }
                const root = document.documentElement;
                if (root) {
                    root.classList.remove('ban-overlay-root');
                }
                if (document.body) {
                    document.body.classList.remove('ban-overlay-active');
                    document.body.removeAttribute('data-ban-active');
                    document.body.style.overflow = '';
                }
            };

            manager.createOverlay = function (notice) {
                const overlay = document.createElement('div');
                overlay.className = 'ban-overlay';
                overlay.id = 'ban-overlay';
                overlay.setAttribute('data-ban-overlay', '');
                if (manager.logoutUrl) {
                    overlay.setAttribute('data-logout-url', manager.logoutUrl);
                }
                if (manager.statusUrl) {
                    overlay.setAttribute('data-status-url', manager.statusUrl);
                }
                overlay.dataset.notice = '{}';

                const dialog = document.createElement('div');
                dialog.className = 'ban-overlay__dialog';
                dialog.setAttribute('data-ban-overlay-dialog', '');
                dialog.setAttribute('role', 'dialog');
                dialog.setAttribute('aria-modal', 'true');
                dialog.setAttribute('aria-labelledby', 'ban-overlay-title');
                dialog.setAttribute('aria-describedby', 'ban-overlay-description');
                overlay.appendChild(dialog);

                const icon = document.createElement('div');
                icon.className = 'ban-overlay__icon';
                icon.setAttribute('aria-hidden', 'true');
                icon.textContent = '🚫';
                dialog.appendChild(icon);

                const title = document.createElement('h1');
                title.className = 'ban-overlay__title';
                title.id = 'ban-overlay-title';
                dialog.appendChild(title);

                const subtitle = document.createElement('p');
                subtitle.className = 'ban-overlay__subtitle';
                subtitle.id = 'ban-overlay-description';
                dialog.appendChild(subtitle);

                const details = document.createElement('dl');
                details.className = 'ban-overlay__details';
                dialog.appendChild(details);

                const actions = document.createElement('div');
                actions.className = 'ban-overlay__actions';
                dialog.appendChild(actions);

                const logout = document.createElement('a');
                logout.className = 'ban-overlay__logout';
                logout.setAttribute('data-ban-logout', '');
                logout.setAttribute('href', manager.logoutUrl || '#');
                logout.textContent = 'Wyloguj się';
                actions.appendChild(logout);

                const note = document.createElement('p');
                note.className = 'ban-overlay__note';
                note.textContent = 'Panel został zabezpieczony. Skontaktuj się z administratorem w celu odblokowania konta.';
                dialog.appendChild(note);

                manager.overlay = overlay;
                manager.dialog = dialog;
                manager.logoutButton = logout;
                manager.titleElement = title;
                manager.subtitleElement = subtitle;
                manager.detailsElement = details;

                if (document.body) {
                    document.body.appendChild(overlay);
                }

                manager.populateOverlay(notice);
            };

            manager.handleBlocked = function (notice) {
                const data = notice && typeof notice === 'object' ? notice : {};
                if (!manager.overlay || !document.getElementById('ban-overlay')) {
                    manager.createOverlay(data);
                } else {
                    manager.overlay = document.getElementById('ban-overlay');
                    manager.dialog = manager.overlay.querySelector('[data-ban-overlay-dialog]');
                    manager.logoutButton = manager.overlay.querySelector('[data-ban-logout]');
                    manager.titleElement = manager.overlay.querySelector('.ban-overlay__title');
                    manager.subtitleElement = manager.overlay.querySelector('.ban-overlay__subtitle');
                    manager.detailsElement = manager.overlay.querySelector('.ban-overlay__details');
                    manager.populateOverlay(data);
                }
                manager.addGlobalGuards();
                window.remoteaccessorBanNotice = data;
                try {
                    document.dispatchEvent(new CustomEvent('remoteaccessor:ban-active', { detail: data }));
                } catch (error) {
                    /* Ignore event errors. */
                }
                manager.focusLogout();
            };

            manager.handleUnblocked = function () {
                window.remoteaccessorBanNotice = null;
                try {
                    document.dispatchEvent(new CustomEvent('remoteaccessor:ban-cleared'));
                } catch (error) {
                    /* Ignore event errors. */
                }
                if (manager.overlay && manager.overlay.parentNode) {
                    manager.overlay.parentNode.removeChild(manager.overlay);
                }
                manager.overlay = null;
                manager.dialog = null;
                manager.logoutButton = null;
                manager.titleElement = null;
                manager.subtitleElement = null;
                manager.detailsElement = null;
                manager.notice = null;
                manager.removeGlobalGuards();
            };

            manager.handleResponse = function (payload) {
                if (!payload || typeof payload !== 'object') {
                    return null;
                }
                if (payload.blocked) {
                    const notice = payload.notice && typeof payload.notice === 'object' ? payload.notice : {};
                    manager.handleBlocked(notice);
                    return true;
                }
                manager.handleUnblocked();
                return false;
            };

            manager.scheduleNextPoll = function (delay) {
                if (typeof window.setTimeout !== 'function') {
                    return;
                }
                if (manager.pollTimer !== null) {
                    window.clearTimeout(manager.pollTimer);
                    manager.pollTimer = null;
                }
                manager.pollTimer = window.setTimeout(() => {
                    manager.pollTimer = null;
                    manager.fetchStatus();
                }, delay);
            };

            manager.fetchStatus = function () {
                if (!manager.statusUrl || typeof window.fetch !== 'function' || manager.fetching) {
                    return;
                }
                manager.fetching = true;
                fetch(manager.statusUrl, {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Accept': 'application/json',
                    },
                }).then((response) => {
                    if (response.status === 423) {
                        return response.json().catch(() => ({ blocked: true }));
                    }
                    if (!response.ok) {
                        const error = new Error(String(response.status));
                        error.status = response.status;
                        throw error;
                    }
                    return response.json();
                }).then((payload) => {
                    const result = manager.handleResponse(payload);
                    if (result === true) {
                        manager.scheduleNextPoll(manager.blockedPollInterval);
                    } else if (result === false) {
                        manager.scheduleNextPoll(manager.activePollInterval);
                    } else {
                        manager.scheduleNextPoll(manager.retryPollInterval);
                    }
                }).catch((error) => {
                    if (error && error.status === 423) {
                        const result = manager.handleResponse({ blocked: true });
                        if (result === true) {
                            manager.scheduleNextPoll(manager.blockedPollInterval);
                            return;
                        }
                    }
                    manager.scheduleNextPoll(manager.retryPollInterval);
                }).finally(() => {
                    manager.fetching = false;
                });
            };

            manager.startPolling = function () {
                if (!manager.statusUrl || typeof window.fetch !== 'function') {
                    return;
                }
                if (manager.pollTimer !== null) {
                    window.clearTimeout(manager.pollTimer);
                    manager.pollTimer = null;
                }
                manager.fetchStatus();
            };

            manager.initFromDom = function () {
                const existing = document.getElementById('ban-overlay');
                if (!existing) {
                    return;
                }
                manager.overlay = existing;
                manager.dialog = existing.querySelector('[data-ban-overlay-dialog]');
                manager.logoutButton = existing.querySelector('[data-ban-logout]');
                manager.titleElement = existing.querySelector('.ban-overlay__title');
                manager.subtitleElement = existing.querySelector('.ban-overlay__subtitle');
                manager.detailsElement = existing.querySelector('.ban-overlay__details');
                const attrStatus = existing.getAttribute('data-status-url');
                if (attrStatus && !manager.statusUrl) {
                    manager.statusUrl = attrStatus;
                }
                const attrLogout = existing.getAttribute('data-logout-url');
                if (attrLogout && !manager.logoutUrl) {
                    manager.logoutUrl = attrLogout;
                }
                const noticeAttr = existing.getAttribute('data-notice') || '{}';
                let noticeData = {};
                try {
                    noticeData = JSON.parse(noticeAttr);
                } catch (error) {
                    noticeData = {};
                }
                manager.handleBlocked(noticeData);
            };

            manager.setConfig = function (cfg) {
                if (!cfg || typeof cfg !== 'object') {
                    return;
                }
                if (typeof cfg.statusUrl === 'string' && cfg.statusUrl !== '') {
                    manager.statusUrl = cfg.statusUrl;
                }
                if (typeof cfg.logoutUrl === 'string' && cfg.logoutUrl !== '') {
                    manager.logoutUrl = cfg.logoutUrl;
                }
                if (cfg.initialNotice && typeof cfg.initialNotice === 'object') {
                    manager.handleBlocked(cfg.initialNotice);
                }
            };

            manager.start = function () {
                manager.startPolling();
            };

            window.remoteaccessorBanOverlayManager = manager;

            if (manager.ensureTimer === undefined) {
                manager.ensureTimer = null;
            }
            if (manager.pollTimer === undefined) {
                manager.pollTimer = null;
            }

            manager.initFromDom();
            manager.setConfig(config);
            manager.start();
        })();
    </script>
    <?php
}

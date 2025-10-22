(() => {
    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const pad = (value) => value.toString().padStart(2, '0');

    const startLiveClock = () => {
        const targets = document.querySelectorAll('[data-live-clock]');
        if (!targets.length) {
            return;
        }
        const update = () => {
            const now = new Date();
            const formatted = `${pad(now.getDate())}.${pad(now.getMonth() + 1)}.${now.getFullYear()} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;
            targets.forEach((node) => {
                node.textContent = formatted;
                node.setAttribute('data-live-clock-iso', now.toISOString());
            });
        };
        update();
        window.setInterval(update, 1000);
    };

    const initAccountMenu = () => {
        const account = document.querySelector('[data-account]');
        if (!account) {
            return;
        }
        const toggle = account.querySelector('[data-account-toggle]');
        const menu = account.querySelector('[data-account-menu]');
        if (!toggle || !menu) {
            return;
        }

        let open = false;
        const closeMenu = () => {
            menu.classList.remove('is-open');
            toggle.setAttribute('aria-expanded', 'false');
            open = false;
        };
        const openMenu = () => {
            menu.classList.add('is-open');
            toggle.setAttribute('aria-expanded', 'true');
            open = true;
        };

        toggle.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            if (open) {
                closeMenu();
            } else {
                openMenu();
            }
        });

        document.addEventListener('click', (event) => {
            if (!open) {
                return;
            }
            if (!account.contains(event.target)) {
                closeMenu();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && open) {
                closeMenu();
                toggle.focus();
            }
        });
    };

    const initDashboardActions = () => {
        document.querySelectorAll('.dashboard-action').forEach((element) => {
            element.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    element.click();
                    event.preventDefault();
                }
            });
        });
    };

    const initWindows = () => {
        const windows = Array.from(document.querySelectorAll('[data-window]'));
        if (!windows.length) {
            return;
        }

        const getLabels = (toggle) => ({
            open: toggle.getAttribute('data-window-label-open') || 'Zwiń',
            closed: toggle.getAttribute('data-window-label-closed') || 'Pokaż',
        });

        const setState = (windowElement, toggle, body, labels, shouldOpen) => {
            const toggleText = toggle.querySelector('.dashboard-window__toggle-text');
            windowElement.classList.toggle('is-collapsed', !shouldOpen);
            toggle.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
            if (toggleText) {
                toggleText.textContent = shouldOpen ? labels.open : labels.closed;
            }
            if (shouldOpen) {
                body.removeAttribute('hidden');
            } else {
                body.setAttribute('hidden', '');
            }
        };

        windows.forEach((windowElement) => {
            const toggle = windowElement.querySelector('[data-window-toggle]');
            const body = windowElement.querySelector('[data-window-body]');
            if (!toggle || !body) {
                return;
            }

            const labels = getLabels(toggle);
            const initialOpen = !windowElement.classList.contains('is-collapsed') && !body.hasAttribute('hidden');
            setState(windowElement, toggle, body, labels, initialOpen);

            toggle.addEventListener('click', (event) => {
                event.preventDefault();
                const isExpanded = toggle.getAttribute('aria-expanded') === 'true';
                setState(windowElement, toggle, body, labels, !isExpanded);
            });
        });
    };

    ready(() => {
        startLiveClock();
        initAccountMenu();
        initDashboardActions();
        initWindows();
    });
})();

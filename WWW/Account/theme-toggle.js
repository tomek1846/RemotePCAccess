(() => {
    const body = document.body;
    if (!body) {
        return;
    }

    const storageKey = 'remoteaccessor-theme';
    const toggle = document.querySelector('[data-theme-toggle]');
    const iconNode = document.querySelector('[data-theme-icon]');
    const labelNode = document.querySelector('[data-theme-label]');

    const applyTheme = (theme) => {
        const mode = theme === 'light' ? 'light' : 'dark';
        body.dataset.theme = mode;
        if (iconNode) {
            iconNode.textContent = mode === 'light' ? '☀️' : '🌙';
        }
        if (labelNode) {
            labelNode.textContent = mode === 'light' ? 'Włącz ciemny tryb' : 'Włącz jasny tryb';
        }
        if (toggle) {
            toggle.setAttribute('aria-pressed', mode === 'light' ? 'true' : 'false');
        }
    };

    const stored = (() => {
        try {
            return window.localStorage.getItem(storageKey);
        } catch (error) {
            console.warn('Nie udało się odczytać preferencji motywu:', error);
            return null;
        }
    })();

    const mediaQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: light)') : null;

    if (stored === 'light' || stored === 'dark') {
        applyTheme(stored);
    } else if (mediaQuery?.matches) {
        applyTheme('light');
    } else {
        applyTheme(body.dataset.theme || 'dark');
    }

    mediaQuery?.addEventListener('change', (event) => {
        try {
            if (window.localStorage.getItem(storageKey)) {
                return;
            }
        } catch (error) {
            console.warn('Nie udało się sprawdzić pamięci localStorage:', error);
        }
        applyTheme(event.matches ? 'light' : 'dark');
    });

    toggle?.addEventListener('click', (event) => {
        event.preventDefault();
        const current = body.dataset.theme === 'light' ? 'light' : 'dark';
        const next = current === 'light' ? 'dark' : 'light';
        try {
            window.localStorage.setItem(storageKey, next);
        } catch (error) {
            console.warn('Nie udało się zapisać preferencji motywu:', error);
        }
        applyTheme(next);
    });

    window.addEventListener('storage', (event) => {
        if (event.key !== storageKey) {
            return;
        }
        const next = event.newValue === 'light' ? 'light' : 'dark';
        applyTheme(next);
    });
})();

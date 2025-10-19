(() => {
    const clockNode = document.querySelector('[data-admin-clock]');
    if (clockNode) {
        const formatter = typeof Intl !== 'undefined' && Intl.DateTimeFormat
            ? new Intl.DateTimeFormat(undefined, {
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
            })
            : null;
        const updateClock = () => {
            const now = new Date();
            if (formatter) {
                clockNode.textContent = formatter.format(now);
            } else {
                clockNode.textContent = now.toLocaleTimeString();
            }
        };
        updateClock();
        window.setInterval(updateClock, 1000);
    }

    document.querySelectorAll('.dashboard-action').forEach((element) => {
        element.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                element.click();
                event.preventDefault();
            }
        });
    });
})();

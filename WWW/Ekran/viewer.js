(() => {
    const attachStream = (video, source) => {
        if (!video || !source) {
            return null;
        }

        if (window.Hls && window.Hls.isSupported()) {
            const hls = new window.Hls({
                lowLatencyMode: true,
                enableWorker: true,
            });
            hls.loadSource(source);
            hls.attachMedia(video);
            hls.on(window.Hls.Events.ERROR, (event, data) => {
                if (data?.fatal) {
                    hls.destroy();
                    setTimeout(() => attachStream(video, source), 2000);
                }
            });
            video.play().catch(() => {
                /* Autoplay will be triggered once the user interacts. */
            });
            return hls;
        }

        if (video.canPlayType('application/vnd.apple.mpegurl')) {
            video.src = source;
            video.play().catch(() => {
                /* Autoplay permissions required. */
            });
            return null;
        }

        video.src = source;
        return null;
    };

    document.addEventListener('DOMContentLoaded', () => {
        const container = document.querySelector('[data-stream-container]');
        if (!container) {
            return;
        }

        const available = document.body.dataset.streamAvailable === 'true';
        if (!available) {
            return;
        }

        const video = container.querySelector('[data-stream-video]');
        const source = video?.dataset.streamSrc;
        if (!video || !source) {
            return;
        }

        let handle = attachStream(video, source);

        const status = () => container.dataset.streamStatus;
        const tryReconnect = () => {
            if (status() === 'online') {
                if (handle && handle.destroy) {
                    handle.destroy();
                }
                handle = attachStream(video, source);
            }
        };

        setInterval(() => {
            if (status() !== 'online') {
                return;
            }
            if (video.paused || video.readyState < 2) {
                tryReconnect();
            }
        }, 10000);
    });
})();

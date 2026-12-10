import Hls from 'hls.js';

const players = new Map();

function createPlayer(tile, csrf) {
    const video = tile.querySelector('video');
    const status = tile.querySelector('[data-status]');
    const quality = tile.querySelector('[data-quality]');
    let player = null;
    let controller = null;
    let generation = 0;

    function stop(message = 'Dihentikan') {
        generation++;
        controller?.abort();
        controller = null;
        player?.destroy();
        player = null;
        video.pause();
        video.removeAttribute('src');
        video.load();
        status.textContent = message;
    }

    async function start(forcedQuality) {
        stop('Menyiapkan koneksi…');
        if (forcedQuality) quality.value = forcedQuality;
        const current = generation;
        controller = new AbortController();
        const pending = controller;
        try {
            const response = await fetch(tile.dataset[quality.value], {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'},
                signal: pending.signal,
            });
            if (!response.ok) throw new Error('unavailable');
            const data = await response.json();
            if (current !== generation) return;
            const source = new URL(data.url, location.href);
            if (source.origin !== location.origin || !source.pathname.includes('/cctv/')) throw new Error('invalid URL');
            status.textContent = 'Menunggu video kamera…';
            if (Hls.isSupported()) {
                player = new Hls({
                    enableWorker: true,
                    lowLatencyMode: false,
                    maxBufferLength: 10,
                    backBufferLength: 0,
                    manifestLoadPolicy: { default: { maxTimeToFirstByteMs: 20000, maxLoadTimeMs: 25000, timeoutRetry: {maxNumRetry: 2,retryDelayMs: 1000,maxRetryDelayMs: 4000}, errorRetry: {maxNumRetry: 2,retryDelayMs: 1000,maxRetryDelayMs: 4000} }},
                });
                player.on(Hls.Events.ERROR, (_, info) => {
                    if (current === generation && info.fatal) stop('Video tidak tersedia. Periksa RTSP, codec H.264, dan gateway; coba lagi.');
                });
                player.on(Hls.Events.MANIFEST_PARSED, () => {
                    if (current === generation) video.play().catch(() => { status.textContent = 'Tekan Play pada video untuk memulai.'; });
                });
                player.loadSource(source.href);
                player.attachMedia(video);
            } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
                video.src = source.href;
                video.play().catch(() => { status.textContent = 'Tekan Play pada video untuk memulai.'; });
            } else {
                stop('Browser tidak mendukung HLS.');
            }
        } catch (error) {
            if (current === generation && error.name !== 'AbortError') stop('Live View tidak tersedia. Periksa pengaturan dan gateway MediaMTX.');
        }
    }

    const onPlaying = () => { status.textContent = 'Sedang diputar'; };
    const onError = () => {
        if (video.getAttribute('src') && video.error) stop('Video tidak dapat diputar. Periksa codec dan koneksi.');
    };
    const onStart = () => start();
    const onStop = () => stop();
    video.addEventListener('playing', onPlaying);
    video.addEventListener('error', onError);
    tile.querySelector('[data-start]').addEventListener('click', onStart);
    tile.querySelector('[data-stop]').addEventListener('click', onStop);

    return {
        start, stop,
        destroy() {
            stop();
            video.removeEventListener('playing', onPlaying);
            video.removeEventListener('error', onError);
            tile.querySelector('[data-start]').removeEventListener('click', onStart);
            tile.querySelector('[data-stop]').removeEventListener('click', onStop);
        },
    };
}

let batch = 0;
function init() {
    const grid = document.querySelector('[data-cctv-grid]');
    if (!grid || grid.dataset.cctvReady) return;
    grid.dataset.cctvReady = '1';
    grid.querySelectorAll('[data-cctv-player]').forEach(tile => {
        players.set(tile, createPlayer(tile, grid.dataset.csrf));
    });
    grid.querySelector('[data-cctv-all]')?.addEventListener('click', async () => {
        const current = ++batch;
        const group = [...players.values()];
        for (let i = 0; i < group.length && current === batch; i += 4) {
            await Promise.all(group.slice(i, i + 4).map(p => p.start('sd')));
        }
    });
    grid.querySelector('[data-cctv-stop-all]')?.addEventListener('click', () => {
        batch++;
        players.forEach(p => p.stop());
    });
}

function cleanup() {
    batch++;
    players.forEach(p => p.destroy());
    players.clear();
}

document.addEventListener('livewire:navigating', cleanup);
document.addEventListener('livewire:navigated', init);
window.addEventListener('pagehide', cleanup);
init();

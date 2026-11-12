/**
 * PWA service worker registration.
 *
 * virtual:pwa-register can't be used here: it registers "./sw.js"
 * resolved against the PAGE url, which under a subdirectory install
 * (https://host/pay/) becomes /pay/sw.js — the SPA fallback answers it
 * with text/html and registration silently rejects, taking the whole
 * offline layer with it. This code ships inside /build/assets/*.js, so
 * import.meta.url always resolves to the real /build/sw.js regardless
 * of the mount path.
 *
 * The worker script sits under /build/ while the pages it must control
 * live above it — the explicit scope asks for the app root, which the
 * SW spec only accepts when the script response sends
 * Service-Worker-Allowed (see public/.htaccess).
 *
 * Mirrors registerType: 'autoUpdate' — a freshly installed update gets
 * the SKIP_WAITING message workbox listens for, and once it activates
 * the page reloads so shell and precache stay on the same build. The
 * first-ever install (no prior controller) does NOT reload.
 */
export function registerServiceWorker() {
    const swUrl = new URL(/* @vite-ignore */ '../sw.js', import.meta.url).href;
    const scope = new URL(/* @vite-ignore */ '../../', import.meta.url).href;
    const hadController = Boolean(navigator.serviceWorker.controller);
    let reloading = false;

    navigator.serviceWorker
        .register(swUrl, { scope, type: 'classic' })
        .then((registration) => {
            registration.update();

            registration.addEventListener('updatefound', () => {
                const worker = registration.installing;
                worker?.addEventListener('statechange', () => {
                    if (worker.state === 'installed' && navigator.serviceWorker.controller) {
                        worker.postMessage({ type: 'SKIP_WAITING' });
                    }
                    if (worker.state === 'activated' && hadController && !reloading) {
                        reloading = true;
                        window.location.reload();
                    }
                });
            });
        })
        .catch(() => {});
}

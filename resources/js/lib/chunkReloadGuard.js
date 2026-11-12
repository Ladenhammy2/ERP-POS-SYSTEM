/**
 * Stale-build recovery for lazy chunks.
 *
 * Every page is a React.lazy() dynamic import over a content-hashed
 * chunk. Rebuilding public/build (emptyOutDir wipes then rewrites every
 * asset) or a deploy can leave a loaded page holding import specifiers
 * for files that briefly — or permanently — do not exist. The next
 * navigation then rejects with "Failed to fetch dynamically imported
 * module" and, with no error boundary above <Suspense>, the app dies.
 *
 * Vite wraps built dynamic imports in a preload helper that dispatches
 * `vite:preloadError` before the rejection propagates — the documented
 * hook for exactly this failure. Reloading once lands the page on a
 * consistent build; the sessionStorage cooldown keeps a genuinely
 * missing chunk from looping reloads.
 */
const RELOAD_KEY = 'pay:chunk-reload-at';
const RELOAD_COOLDOWN_MS = 15000;

const reloadOnce = () => {
    const last = Number(sessionStorage.getItem(RELOAD_KEY) || 0);
    if (Date.now() - last < RELOAD_COOLDOWN_MS) return false;
    sessionStorage.setItem(RELOAD_KEY, String(Date.now()));
    window.location.reload();
    return true;
};

export function installChunkReloadGuard() {
    window.addEventListener('vite:preloadError', (event) => {
        // Only suppress the original error when actually reloading —
        // a cooldown-blocked failure should still surface in the console.
        if (reloadOnce()) event.preventDefault();
    });

    // Dev-server imports and non-preload rejections don't emit
    // vite:preloadError — match the browsers' own failure messages
    // (Chrome/Firefox: "dynamically imported module", Safari: "module
    // script failed").
    window.addEventListener('unhandledrejection', (event) => {
        if (/dynamically imported module|module script failed/i.test(event.reason?.message || '')) {
            reloadOnce();
        }
    });
}

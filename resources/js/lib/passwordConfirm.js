/**
 * SA-05 — server-side password confirmation for sensitive actions.
 *
 * Routes behind `password.confirm` answer 423 when the session's
 * auth.password_confirmed_at marker is missing or older than
 * AUTH_PASSWORD_TIMEOUT. This interceptor catches that 423, raises the
 * ConfirmPasswordGate modal (via `app:password-confirm-required`), waits
 * for the gate to POST api/auth/verify-password, then replays the
 * ORIGINAL request — the caller sees one transparent retry, not a failed
 * action.
 *
 * Concurrency: parallel 423s share ONE modal — the first opens it, the
 * rest await the same promise. A request that 423s just after a confirm
 * resolved (its response raced the marker write) retries silently once
 * instead of re-prompting; if that still 423s the modal path is next.
 * Cancelling the modal rejects every waiter with its original error.
 */

let shared = null;          // { promise, resolve, reject } — open modal
let lastConfirmedAt = 0;    // ms — last successful confirm (client clock)
const FRESH_MS = 15_000;

function confirmWindow() {
    if (!shared) {
        let resolve; let reject;
        const promise = new Promise((res, rej) => { resolve = res; reject = rej; });
        shared = { promise, resolve, reject };
        window.dispatchEvent(new Event('app:password-confirm-required'));
    }
    return shared.promise;
}

/** The gate (app.jsx) calls this once the modal has an outcome. */
export function resolvePasswordConfirm(success) {
    const s = shared;
    shared = null;
    if (!s) return;
    if (success) {
        lastConfirmedAt = Date.now();
        s.resolve();
    } else {
        s.reject();
    }
}

export function installPasswordConfirm(instance) {
    instance.interceptors.response.use(null, async (error) => {
        const { response, config } = error;
        if (response?.status !== 423 || !config) {
            return Promise.reject(error);
        }

        // Marker was confirmed moments ago — this 423 raced it. One
        // silent retry; a second 423 falls through to the modal path.
        if (!config.__pwSilentRetried && Date.now() - lastConfirmedAt < FRESH_MS) {
            config.__pwSilentRetried = true;
            return instance(config);
        }

        if (config.__pwConfirmRetried) {
            return Promise.reject(error);
        }
        config.__pwConfirmRetried = true;

        try {
            await confirmWindow();
        } catch {
            // Modal cancelled — surface the original 423 to the caller.
            return Promise.reject(error);
        }

        return instance(config);
    });
}

/**
 * CSRF handling for axios.
 *
 * The token is NOT pinned as an X-CSRF-TOKEN default header: Laravel
 * prefers that header over the XSRF-TOKEN cookie, so a value read once
 * from the <meta> tag goes stale the moment the session expires, is
 * killed server-side, or is rotated by another tab — and every POST then
 * 419s. Instead axios sends X-XSRF-TOKEN from the cookie, which Laravel
 * re-issues on every response, so it is always current.
 *
 * The interceptor covers what's left (e.g. a session that died with no
 * response in between): on a 419 it fetches a fresh token once and
 * retries the original request.
 */

/** Keep the <meta> tag in sync for non-axios callers. */
export function syncCsrfMeta(token) {
    if (!token) return;
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) meta.setAttribute('content', token);
}

/**
 * Dead-session recovery. A 401 mid-session (idle past SESSION_LIFETIME,
 * session killed server-side, cookie cleared) used to surface as a bare
 * "Failed to load" toast on whatever page mounted next — the SPA kept
 * showing a logged-in shell while every request failed. Instead we flag it
 * and dispatch `app:session-expired`; App.jsx listens and returns to the
 * login screen. Fires on every 401 — the handler no-ops when nobody is
 * logged in, so api/login's own 401s and the mount-time api/user probe are
 * harmless.
 */
export function installSessionRecovery(instance) {
    let probing = null;
    const expire = () => {
        window.__sessionExpired = true;
        window.dispatchEvent(new Event('app:session-expired'));
    };

    instance.interceptors.response.use(null, async (error) => {
        const { response, config } = error;
        if (response?.status !== 401 || !config) {
            return Promise.reject(error);
        }

        // api/user IS the session probe — a 401 there needs no second opinion.
        // Exact match: api/users/* (search, lookup) are ordinary endpoints and
        // must go through the probe like everything else.
        if (/^api\/user(?:[?#]|$)/.test((config.url || '').replace(/^\//, ''))) {
            expire();
            return Promise.reject(error);
        }

        // Verify before declaring the session dead: a transient 401 (cookie
        // write race, a request that outlived a rotated session row) must not
        // bounce the user to login. One shared probe serves a burst of
        // parallel 401s; the request still rejects so the page can react.
        try {
            probing ??= instance.get('api/user').finally(() => { probing = null; });
            await probing;
        } catch (probeErr) {
            if (probeErr?.response?.status === 401) expire();
        }
        return Promise.reject(error);
    });
}

export function installCsrfRecovery(instance, refreshUrl = 'csrf-token') {
    let inflight = null;

    instance.interceptors.response.use(null, async (error) => {
        const { response, config } = error;
        if (response?.status !== 419 || !config || config.__csrfRetried || config.url === refreshUrl) {
            return Promise.reject(error);
        }
        config.__csrfRetried = true;

        try {
            // Concurrent 419s share one refresh round-trip.
            inflight ??= instance.get(refreshUrl).finally(() => { inflight = null; });
            const { data } = await inflight;
            syncCsrfMeta(data?.csrf_token);
        } catch {
            return Promise.reject(error);
        }

        // Drop any stale token header so the retry picks up the fresh cookie.
        config.headers?.delete?.('X-CSRF-TOKEN');
        config.headers?.delete?.('X-XSRF-TOKEN');
        return instance(config);
    });
}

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

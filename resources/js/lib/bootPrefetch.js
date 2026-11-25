import axios from 'axios';

/**
 * Boot-time prefetch for api/company/current.
 *
 * The request is started in parallel with api/user (see app.jsx) instead of
 * waiting for the authed shell to mount CompanySettingsProvider — on the
 * common path (no company switch) the provider then consumes the already
 * in-flight promise and saves a full round-trip.
 *
 * The promise resolves to the company payload (res.data.data). Consumers
 * that need post-switch/post-login freshness must resetCompanyPrefetch()
 * first — a promise resolved against the OLD session context is otherwise
 * served verbatim.
 */

let companyPromise = null;

export function prefetchCompanyCurrent() {
    if (!companyPromise) {
        companyPromise = axios
            .get('api/company/current')
            .then((res) => res.data?.data ?? null);
    }
    return companyPromise;
}

/** Drop the shared promise — next call issues a fresh request. */
export function resetCompanyPrefetch() {
    companyPromise = null;
}

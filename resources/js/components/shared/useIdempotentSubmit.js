import { useCallback, useRef } from 'react';

const newId = () => {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    // Fallback for non-secure contexts (plain-http LAN terminals).
    return 'req-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
};

/**
 * Checkout / document-create idempotency for forms.
 *
 * Every create endpoint accepts `client_request_id`; the server keeps a
 * UNIQUE (company_id, client_request_id) index, so the same key can only
 * ever produce ONE row. This hook mints a key per submission attempt:
 *
 *   - `requestId()`       the key to send — stable across retries of the
 *                          same attempt (network error, validation 422),
 *                          so a resend lands on the original row instead
 *                          of allocating a second invoice.
 *   - `rotateRequestId()` call after a SUCCESSFUL save so the next
 *                          document from the same mounted form gets a
 *                          fresh key.
 *   - `guard(fn)`         ref-based re-entry lock — drops a second call
 *                          while the first is still in flight (double
 *                          click, Enter + click) before React has had a
 *                          chance to re-render the disabled button.
 *
 *   const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
 *   const handleSave = () => guard(async () => {
 *       await axios.post('api/sales', { ...payload, client_request_id: requestId() });
 *       rotateRequestId();
 *   });
 */
export function useIdempotentSubmit() {
    const keyRef = useRef(newId());
    const inFlightRef = useRef(false);

    const requestId = useCallback(() => keyRef.current, []);

    const rotateRequestId = useCallback(() => {
        keyRef.current = newId();
    }, []);

    const guard = useCallback(async (fn) => {
        if (inFlightRef.current) return undefined;
        inFlightRef.current = true;
        try {
            return await fn();
        } finally {
            inFlightRef.current = false;
        }
    }, []);

    return { requestId, rotateRequestId, guard };
}

export default useIdempotentSubmit;

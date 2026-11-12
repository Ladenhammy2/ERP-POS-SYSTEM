/**
 * Toast for a failed mount-time/initial data load.
 *
 * 401s stay silent — the global session-expired interceptor bounces the app
 * to the login screen, and a toast there is just noise. Other 4xx surface
 * the server's own message (429 "Too many requests", 403 scope denials) so
 * actionable failures say what they are; 5xx and network errors keep the
 * caller's generic fallback (the raw exception text helps nobody).
 */
export function toastLoadError(toast, err, fallback) {
    const status = err?.response?.status;
    if (status === 401) return;
    const serverMessage = status >= 400 && status < 500 ? err.response?.data?.message : null;
    toast.error(serverMessage || fallback);
}

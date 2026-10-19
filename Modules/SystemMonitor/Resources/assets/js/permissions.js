/**
 * System Monitor permission helpers — mirror User::hasPermission so the
 * UI renders exactly what the backend would allow.
 *
 * canImplied — ordinary codes: direct grant OR any ancestor `{ns}.manage`
 *              (system_monitor.manage implies system_monitor.view).
 * canExact   — literal grant only (reserved; the module has no
 *              exact-match codes today).
 *
 * An empty permission list means "unrestricted context" (tests/dev) and
 * passes — the backend remains authoritative.
 */
export const canImplied = (permissions, code) => {
    if (!permissions || permissions.length === 0) return true;
    if (permissions.includes(code)) return true;
    const parts = code.split('.');
    for (let i = 1; i < parts.length; i++) {
        if (permissions.includes(parts.slice(0, i).join('.') + '.manage')) return true;
    }
    return false;
};

export const canExact = (permissions, code) =>
    !permissions || permissions.length === 0 || permissions.includes(code);

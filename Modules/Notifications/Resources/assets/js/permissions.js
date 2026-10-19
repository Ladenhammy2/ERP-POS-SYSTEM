/**
 * Notification Center permission helpers — mirror User::hasPermission so the
 * UI renders exactly what the backend would allow.
 *
 * canImplied — ordinary codes: direct grant OR any ancestor `{ns}.manage`
 *              (notifications.manage implies notifications.center/logs/send…).
 * canExact   — sensitive codes listed in config/security.php
 *              exact_match_permissions (notifications.override): literal
 *              grant only — never implied.
 *
 * An empty permission list means "unrestricted context" (tests/dev) and
 * passes — the backend remains authoritative.
 */
const EXACT_MATCH = ['notifications.override'];

export const canImplied = (permissions, code) => {
    if (!permissions || permissions.length === 0) return true;
    if (permissions.includes(code)) return true;
    if (EXACT_MATCH.includes(code)) return false;
    const parts = code.split('.');
    for (let i = 1; i < parts.length; i++) {
        if (permissions.includes(parts.slice(0, i).join('.') + '.manage')) return true;
    }
    return false;
};

export const canExact = (permissions, code) =>
    !permissions || permissions.length === 0 || permissions.includes(code);

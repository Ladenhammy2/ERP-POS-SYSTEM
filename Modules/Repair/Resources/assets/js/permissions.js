/**
 * Repair permission checks that mirror User::hasPermission.
 *
 * The frontend's literal `permissions.includes(code)` can't express
 * {ns}.manage implication: a `repair.manage` holder has full access
 * server-side but used to render no nav/tabs, while several controls
 * OR'd `repair.manage` into codes that are exact-match (never implied).
 *
 * canImplied — manage-chain implication, mirroring the backend loop:
 *   repair.manage            → any non-exact repair.* code
 *   repair.job_sheets.manage → repair.job_sheets.* (incl. .status, .view)
 *
 * canExact — literal grant only (plus the existing empty-list fallback):
 *   for codes in config('security.exact_match_permissions').
 */
const EXACT_MATCH = new Set([
    'repair.reveal_credentials',
    'repair.refund_deposits',
    'repair.void_invoices',
    'repair.release_unpaid',
    'export.view',
]);

export function canImplied(permissions, code) {
    if (!permissions?.length) return true;
    if (permissions.includes(code)) return true;
    if (EXACT_MATCH.has(code)) return false;
    const parts = code.split('.');
    for (let i = 1; i < parts.length; i++) {
        if (permissions.includes(parts.slice(0, i).join('.') + '.manage')) {
            return true;
        }
    }
    return false;
}

export function canExact(permissions, code) {
    return !permissions?.length || permissions.includes(code);
}

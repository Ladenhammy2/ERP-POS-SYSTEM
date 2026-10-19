/**
 * Accounting permission checks that mirror User::hasPermission.
 *
 * The frontend's literal `permissions.includes(code)` can't express
 * {ns}.manage implication: an `accounting.manage` holder is granted
 * `accounting.view`/`accounting.reports` server-side but used to render
 * no nav entry and no view-gated tabs; conversely `journals.approve`,
 * `journals.void`, `accounting.mappings` and `accounting.manage` are
 * exact-match SoD codes that a `.manage` grant must NOT imply.
 *
 * canImplied — manage-chain implication, mirroring the backend loop:
 *   accounting.manage → accounting.view / accounting.reports
 *   (journals.* / accounts.manage / payments.manage stay their own
 *   ladders — `accounting` is not their prefix)
 *
 * canExact — literal grant only (plus the existing empty-list fallback):
 *   for codes in config('security.exact_match_permissions').
 */
const EXACT_MATCH = new Set([
    'journals.approve',
    'journals.void',
    'accounting.mappings',
    'accounting.manage',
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

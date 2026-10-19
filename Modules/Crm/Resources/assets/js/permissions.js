/**
 * CRM permission checks that mirror User::hasPermission.
 *
 * The frontend's literal `permissions.includes(code)` can't express
 * {ns}.manage implication: a `crm.manage` holder has full access
 * server-side but used to render no nav/tabs, while `canDelete` OR'd
 * `crm.manage` into a code that is exact-match (never implied).
 *
 * canImplied — manage-chain implication, mirroring the backend loop:
 *   crm.manage → any non-exact crm.* code
 *
 * canExact — literal grant only (plus the existing empty-list fallback):
 *   for codes in config('security.exact_match_permissions').
 */
const EXACT_MATCH = new Set([
    'crm.export',
    'crm.portal.manage',
    'crm.contacts.delete',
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

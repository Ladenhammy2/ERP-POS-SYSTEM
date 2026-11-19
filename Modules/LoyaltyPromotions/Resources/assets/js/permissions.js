/**
 * Loyalty & Promotions permission checks mirroring the CRM module's
 * manage-chain implication: `loyalty.manage` grants every non-exact
 * loyalty.* code server-side, so the frontend mirrors it here.
 */
const EXACT_MATCH = new Set([
    'loyalty.export',
    'loyalty.adjust',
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

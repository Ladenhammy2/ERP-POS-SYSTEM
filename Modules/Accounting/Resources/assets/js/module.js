/**
 * Accounting module manifest — picked up by resources/js/moduleRegistry.js
 * via import.meta.glob. Pages mount in the SPA by nav key; removing this
 * folder simply drops the 'accounting' key from the registry.
 */
export default {
    name: 'Accounting',
    pages: {
        accounting: () => import('./index.js'),
    },
};

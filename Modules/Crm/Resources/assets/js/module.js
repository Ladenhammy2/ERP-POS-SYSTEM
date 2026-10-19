/**
 * CRM module manifest — picked up by resources/js/moduleRegistry.js
 * via import.meta.glob. Removing this folder simply drops the 'crm'
 * key from the registry and the pages unmount.
 */
export default {
    name: 'Crm',
    pages: {
        crm: () => import('./index.js'),
    },
};

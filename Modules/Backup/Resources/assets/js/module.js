/**
 * Backup module manifest — picked up by resources/js/moduleRegistry.js
 * via import.meta.glob. Removing this folder simply drops the 'backup'
 * key from the registry and the page unmounts.
 */
export default {
    name: 'Backup',
    pages: {
        backup: () => import('./index.js'),
    },
};

/**
 * Repair module manifest — picked up by resources/js/moduleRegistry.js
 * via import.meta.glob. Removing this folder simply drops the
 * 'repair.center' key from the registry and the page unmounts.
 */
export default {
    name: 'Repair',
    pages: {
        'repair.center': () => import('./index.js'),
    },
};

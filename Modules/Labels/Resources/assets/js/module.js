/**
 * Labels module manifest — picked up by resources/js/moduleRegistry.js
 * via import.meta.glob. Removing this folder simply drops the
 * 'pos.labels' key from the registry and the page unmounts.
 */
export default {
    name: 'Labels',
    pages: {
        'pos.labels': () => import('./index.js'),
    },
};

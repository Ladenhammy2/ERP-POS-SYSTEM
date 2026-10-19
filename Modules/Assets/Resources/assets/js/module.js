/**
 * Assets module manifest — picked up by resources/js/moduleRegistry.js
 * via import.meta.glob. Removing this folder simply drops the 'assets'
 * key from the registry and the page unmounts.
 */
export default {
    name: 'Assets',
    pages: {
        assets: () => import('./index.js'),
    },
};

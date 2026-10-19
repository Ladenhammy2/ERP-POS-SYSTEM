/**
 * Superadmin module manifest — picked up by resources/js/moduleRegistry.js
 * via import.meta.glob. Removing this folder drops all three nav keys
 * from the registry and the pages unmount cleanly.
 *
 *  - 'superadmin'      → platform-owner console (is_superadmin only)
 *  - 'my.subscription' → tenant billing page
 *  - 'sa.register'     → public self-registration (mounted by Login)
 */
export default {
    name: 'Superadmin',
    pages: {
        'superadmin': () => import('./index.js'),
        'my.subscription': () => import('./index.js'),
        'sa.register': () => import('./index.js'),
    },
};

/**
 * Notifications module manifest — picked up by resources/js/moduleRegistry.js
 * via import.meta.glob. Removing this folder simply drops the
 * 'notifications.center' key from the registry and the page unmounts.
 * ('notifications' alone is the core bell page — the center uses the
 * namespaced key.)
 */
export default {
    name: 'Notifications',
    pages: {
        'notifications.center': () => import('./index.js'),
    },
};

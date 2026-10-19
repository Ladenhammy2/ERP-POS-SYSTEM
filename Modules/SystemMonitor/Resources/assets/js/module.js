/**
 * System Monitor module manifest — picked up by resources/js/moduleRegistry.js
 * via import.meta.glob. Removing this folder simply drops the
 * 'system.monitor' key from the registry and the page unmounts.
 */
export default {
    name: 'SystemMonitor',
    pages: {
        'system.monitor': () => import('./index.js'),
    },
};

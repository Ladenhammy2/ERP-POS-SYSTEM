import { useSyncExternalStore } from 'react';
import axios from 'axios';

/**
 * Shared store of enabled plug-and-play module names, loaded once from
 * GET api/modules/enabled. Nav items tagged with `module: '<Name>'` are
 * hidden when the module isn't enabled — or while the list is loading.
 */
let enabledModules = null;
let fetchPromise = null;
const listeners = new Set();

// app.jsx fires app:login on sign-in AND sign-out. Reset the singleton so a
// boot-time warm fetch made as a guest (401 → []) or under the previous
// session/company never survives into the new session.
window.addEventListener('app:login', () => {
    enabledModules = null;
    fetchPromise = null;
});

export function fetchEnabledModules() {
    if (!fetchPromise) {
        fetchPromise = axios
            .get('api/modules/enabled')
            .then((response) => {
                enabledModules = Array.isArray(response.data) ? response.data : [];
            })
            .catch(() => {
                enabledModules = [];
            })
            .finally(() => {
                listeners.forEach((listener) => listener());
            });
    }
    return fetchPromise;
}

export function getEnabledModules() {
    fetchEnabledModules();
    return enabledModules;
}

export function useEnabledModules() {
    return useSyncExternalStore(
        (callback) => {
            listeners.add(callback);
            fetchEnabledModules();
            return () => listeners.delete(callback);
        },
        () => enabledModules
    );
}

/** Is a nav item (possibly module-owned) allowed to render? */
export function isModuleItemVisible(item) {
    return !item?.module || (enabledModules?.includes(item.module) ?? false);
}

/**
 * Enabled module manifests keyed by name ({ Crm: {version, alias, ...} }),
 * loaded once from GET api/modules — used by the footer to show the active
 * module's version.
 */
let moduleMeta = null;
let metaFetchPromise = null;
const metaListeners = new Set();

export function useModuleMeta() {
    return useSyncExternalStore(
        (callback) => {
            metaListeners.add(callback);
            if (!metaFetchPromise) {
                metaFetchPromise = axios
                    .get('api/modules')
                    .then((response) => {
                        const list = Array.isArray(response.data) ? response.data : [];
                        moduleMeta = Object.fromEntries(list.map((m) => [m.name, m]));
                    })
                    .catch(() => {
                        moduleMeta = {};
                    })
                    .finally(() => {
                        metaListeners.forEach((listener) => listener());
                    });
            }
            return () => metaListeners.delete(callback);
        },
        () => moduleMeta
    );
}

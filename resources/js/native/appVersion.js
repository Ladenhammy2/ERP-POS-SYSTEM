import { Capacitor } from '@capacitor/core';
import { App } from '@capacitor/app';
import pkg from '../../../package.json';

let cached = null;

/**
 * Resolves the app version string (e.g. "1.3.0").
 * Native APK → the real versionName via @capacitor/app.
 * Browser → package.json `version` baked into the bundle.
 */
export function getAppVersion() {
    if (cached) return Promise.resolve(cached);
    if (Capacitor.isNativePlatform()) {
        return App.getInfo()
            .then((info) => (cached = info.version || pkg.version))
            .catch(() => (cached = pkg.version));
    }
    cached = pkg.version;
    return Promise.resolve(cached);
}

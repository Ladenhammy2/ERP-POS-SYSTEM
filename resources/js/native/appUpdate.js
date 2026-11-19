import { Capacitor } from '@capacitor/core';
import { App } from '@capacitor/app';

/**
 * In-app update check (Android only — browsers always run the deployed code).
 *
 * The server publishes public/app-version.json (regenerated on every deploy
 * by scripts/build-deploy.ps1 from package.json + build.gradle). The check
 * compares the installed APK's versionCode — App.getInfo().build — against
 * the published one. versionCode is compared, not versionName, because it is
 * the integer Android itself uses to decide whether an APK can install in
 * place over the existing app.
 *
 * Returns null when up to date, on web, or when the manifest can't be read —
 * a broken/unreachable manifest must never break the app. Otherwise:
 *   { version, apkUrl, mandatory }
 * `mandatory` is true when the manifest's minVersionCode exceeds the
 * installed build — the prompt drops its "Later" button for force-updates.
 */
export async function checkAppUpdate() {
    try {
        if (!Capacitor.isNativePlatform()) return null;

        const [info, res] = await Promise.all([
            App.getInfo(),
            fetch('app-version.json', { cache: 'no-store' }),
        ]);
        if (!res.ok) return null;

        const latest = await res.json();
        const installedCode = parseInt(info.build, 10) || 0;
        const latestCode = parseInt(latest?.versionCode, 10) || 0;
        if (!latestCode || installedCode >= latestCode) return null;

        return {
            version: latest.version || '',
            // Relative URL — resolve against the server origin the WebView
            // already loads, so the same build works on prod and dev hosts.
            apkUrl: new URL(latest.apkUrl || 'downloads/sehacore.apk', window.location.href).href,
            mandatory: installedCode < (parseInt(latest.minVersionCode, 10) || 0),
        };
    } catch {
        return null;
    }
}

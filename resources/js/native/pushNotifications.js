import axios from 'axios';
import { Capacitor } from '@capacitor/core';
import { fetchEnabledModules, getEnabledModules } from '../navigation/enabledModules';

/**
 * Mobile push registration for the Capacitor shell.
 *
 * No-op in a desktop browser, and when the Notifications module is disabled
 * (its notifications/api/push-tokens endpoints only exist with the module).
 * The device token is posted to the server on every launch so the device is
 * always attributed to whoever is signed in on it; logout removes it.
 */
const TOKEN_KEY = 'push_token';
export const ANDROID_CHANNEL_ID = 'sehacore_alerts';
let listenersBound = false;

export const isNativeApp = () => Capacitor.isNativePlatform();

async function pushAvailable() {
    if (!isNativeApp()) return false;
    await fetchEnabledModules();
    return getEnabledModules()?.includes('Notifications') ?? false;
}

export async function registerPush() {
    try {
        if (!(await pushAvailable())) return;
        const { PushNotifications } = await import('@capacitor/push-notifications');

        if (!listenersBound) {
            listenersBound = true;
            await PushNotifications.addListener('registration', async ({ value }) => {
                localStorage.setItem(TOKEN_KEY, value);
                try {
                    await axios.post('notifications/api/push-tokens', { token: value, platform: Capacitor.getPlatform() });
                } catch {
                    // retried on next launch
                }
            });
            await PushNotifications.addListener('registrationError', (e) => console.warn('Push registration failed', e?.error));
            // Foreground pushes don't raise a system notification — refresh
            // the bell instead. Tapping a notification opens the bell.
            await PushNotifications.addListener('pushNotificationReceived', () =>
                window.dispatchEvent(new CustomEvent('app:notifications-refresh')));
            await PushNotifications.addListener('pushNotificationActionPerformed', () =>
                window.dispatchEvent(new CustomEvent('app:notifications-open')));
        }

        if (Capacitor.getPlatform() === 'android') {
            await PushNotifications.createChannel({
                id: ANDROID_CHANNEL_ID,
                name: 'Alerts',
                description: 'Sales, stock and security alerts',
                importance: 4,
                visibility: 0,
            });
        }

        let perm = await PushNotifications.checkPermissions();
        if (perm.receive === 'prompt' || perm.receive === 'prompt-with-rationale') {
            perm = await PushNotifications.requestPermissions();
        }
        if (perm.receive !== 'granted') return;

        await PushNotifications.register();
    } catch (e) {
        console.warn('Push setup skipped', e);
    }
}

export async function unregisterPush() {
    const token = localStorage.getItem(TOKEN_KEY);
    if (!token || !(await pushAvailable())) return;
    try {
        await axios.delete('notifications/api/push-tokens', { data: { token } });
    } catch {
        // the next sign-in on this device re-assigns the token anyway
    }
    localStorage.removeItem(TOKEN_KEY);
}

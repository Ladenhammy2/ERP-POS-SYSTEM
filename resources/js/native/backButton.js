import { Capacitor } from '@capacitor/core';
import { App } from '@capacitor/app';

/**
 * Android hardware back button.
 *
 * The app's navigator is a SPA key system (Dashboard/EmployeePortal call
 * window.history.pushState per navigation and listen to popstate), so
 * hardware back should just pop the WebView history — which fires popstate
 * and restores the previous page.
 *
 * We track navigation depth ourselves: each pushState is one level deep,
 * each popstate unwinds it. depth > 0 → history.back() (previous page);
 * depth === 0 → exit the app (we're on a top-level page).
 *
 * Must be initialized BEFORE the React app renders so the pushState
 * wrapper catches every navigation.
 */
let depth = 0;
let initialized = false;

// Overlays (drawer, modals, pickers) can consume the hardware back press
// before it falls through to history navigation. Checked LIFO so the most
// recently opened overlay closes first. Return true = event consumed.
const backInterceptors = new Set();

export function registerBackInterceptor(fn) {
    backInterceptors.add(fn);
    return () => backInterceptors.delete(fn);
}

export function initBackButton() {
    if (initialized || !Capacitor.isNativePlatform()) return;
    initialized = true;

    const origPushState = history.pushState.bind(history);
    history.pushState = (...args) => {
        depth++;
        return origPushState(...args);
    };

    window.addEventListener('popstate', () => {
        depth = Math.max(0, depth - 1);
    });

    App.addListener('backButton', () => {
        for (const fn of [...backInterceptors].reverse()) {
            if (fn() === true) return;
        }
        if (depth > 0) {
            window.history.back();
        } else {
            App.exitApp();
        }
    });
}

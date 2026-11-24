import './bootstrap';
import '../css/app.css';

import React from 'react';
import { createRoot } from 'react-dom/client';
import { Capacitor } from '@capacitor/core';
import { StatusBar, Style } from '@capacitor/status-bar';
import { SplashScreen as NativeSplash } from '@capacitor/splash-screen';
import App from './App';
import { ToastProvider, ThemeProvider, LocaleProvider } from './components/shared';
import { initBackButton } from './native/backButton';
import { installNativePrintShim } from './native/print';
import { installChunkReloadGuard } from './lib/chunkReloadGuard';
import { registerServiceWorker } from './lib/serviceWorker';

// Service worker — precaches the build and serves the last-cached app
// shell on failed navigations so the POS terminal opens while offline.
// Native WebViews already bundle the assets; a SW there gains nothing.
if (!Capacitor.isNativePlatform() && 'serviceWorker' in navigator) {
    registerServiceWorker();
}

// A rebuild/deploy swaps every hashed chunk — a page open across it
// fails its next lazy import with "Failed to fetch dynamically
// imported module". Reload once instead of dying on a blank panel.
installChunkReloadGuard();

// Native-only polish: keep the WebView below the status bar and match its
// color to the app header. No-op in plain browsers.
if (Capacitor.isNativePlatform()) {
    // Hardware back button must be registered before the app renders so the
    // pushState wrapper sees every navigation entry.
    initBackButton();
    // window.print()/iframe.print() are no-ops in a WebView — route every
    // HTML-side print through cordova-plugin-printer (Android PrintManager).
    installNativePrintShim();
    // launchAutoHide is off — SplashScreen.jsx calls hide() once the
    // branded splash is painted. This timeout is the failsafe so a JS
    // failure can never leave the launch splash stuck forever.
    setTimeout(() => {
        NativeSplash.hide({ fadeOutDuration: 300 }).catch(() => {});
    }, 15000);
    try {
        StatusBar.setOverlaysWebView({ overlay: false });
        StatusBar.setBackgroundColor({ color: '#ffffff' });
        StatusBar.setStyle({ style: Style.Dark });
    } catch {
        /* plugin not installed on this build */
    }
}

const rootElement = document.getElementById('root');
const root = createRoot(rootElement);
root.render(
    <React.StrictMode>
        <ThemeProvider>
            <LocaleProvider>
                <ToastProvider>
                    <App />
                </ToastProvider>
            </LocaleProvider>
        </ThemeProvider>
    </React.StrictMode>
);

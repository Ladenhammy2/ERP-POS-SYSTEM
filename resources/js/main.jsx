import './bootstrap';
import '../css/app.css';

import React from 'react';
import { createRoot } from 'react-dom/client';
import { Capacitor } from '@capacitor/core';
import { StatusBar, Style } from '@capacitor/status-bar';
import { SplashScreen as NativeSplash } from '@capacitor/splash-screen';
import App from './App';
import { ToastProvider, ThemeProvider } from './components/shared';
import { initBackButton } from './native/backButton';

// Native-only polish: keep the WebView below the status bar and match its
// color to the app header. No-op in plain browsers.
if (Capacitor.isNativePlatform()) {
    // Hardware back button must be registered before the app renders so the
    // pushState wrapper sees every navigation entry.
    initBackButton();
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
            <ToastProvider>
                <App />
            </ToastProvider>
        </ThemeProvider>
    </React.StrictMode>
);

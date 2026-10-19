import React, { useEffect } from 'react';
import { Capacitor } from '@capacitor/core';
import { SplashScreen as NativeSplash } from '@capacitor/splash-screen';

/**
 * Branded boot splash: app name, logo, indeterminate progress bar.
 * Rendered as a fixed overlay on top of the app while the initial auth
 * check runs, then fades out (exiting) before unmounting.
 *
 * Always white — it takes over from the native launch splash (also white),
 * so dark-mode phones don't see a dark gap while the app boots.
 */
export default function SplashScreen({ exiting = false }) {
    const appName = import.meta.env.VITE_APP_NAME || 'Seha Core';

    // Handoff point: our splash is painted, so the native launch splash
    // (kept up via launchAutoHide:false) can fade away now.
    useEffect(() => {
        if (!Capacitor.isNativePlatform()) return;
        NativeSplash.hide({ fadeOutDuration: 300 }).catch(() => {});
    }, []);

    return (
        <div
            className={`fixed inset-0 z-[100] flex flex-col items-center justify-center bg-white px-6 transition-opacity duration-300 ease-out ${
                exiting ? 'opacity-0 pointer-events-none' : 'opacity-100'
            }`}
            aria-hidden={exiting}
        >
            <div className="splash-in flex flex-col items-center">
                <h1 className="text-2xl sm:text-3xl font-extrabold tracking-[0.18em] uppercase text-slate-800 text-center">
                    {appName}
                </h1>
                <div className="splash-pulse mt-8 w-24 h-24 rounded-3xl bg-white shadow-xl shadow-cyan-900/10 border border-slate-100 flex items-center justify-center">
                    <img
                        src="app-logo.png"
                        alt={appName}
                        className="w-16 h-16 object-contain"
                    />
                </div>
            </div>

            <div className="splash-in mt-10 w-44 h-1 rounded-full bg-slate-100 overflow-hidden" style={{ animationDelay: '150ms' }}>
                <div className="splash-bar h-full w-1/2 rounded-full bg-gradient-to-r from-[#0795ad] to-[#14b8cf]" />
            </div>
            <p className="splash-in mt-3 text-[11px] font-medium uppercase tracking-[0.3em] text-slate-400" style={{ animationDelay: '250ms' }}>
                Loading
            </p>
        </div>
    );
}
